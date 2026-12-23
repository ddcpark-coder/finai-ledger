// UVD V4.1 VD-SP02 (hardened) — Offline WebView2 bridge prototype (PoC).
// Enforces full origin (scheme + host + default port 443), navigation allowlist,
// verified host identity, deny-by-default permissions, safe draft key format,
// strict message envelope schema, and 256 KiB UTF-8 byte limit.
// Never exposes secrets, SQLite keys, or direct database access to JavaScript.

using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using Microsoft.Web.WebView2.Core;

namespace EIntegrator.Desktop.Uvd;

public sealed record UvdHostIdentity(
    string TenantId,
    string UserId,
    string Role,
    IReadOnlySet<string> Permissions,
    bool Verified);

public sealed class UvdWebView2Bridge
{
    public const string VirtualHost = "uvd.finai.local";
    public const int AllowedPort = 443;
    public const string AllowedOrigin = "https://uvd.finai.local";
    public const int MaxMessageUtf8Bytes = 262_144; // 256 KiB

    private static readonly Regex SafeKeyRegex = new("^[a-zA-Z0-9._:-]{1,80}$", RegexOptions.Compiled);

    private static readonly HashSet<string> AllowedMessageTypes = new(StringComparer.Ordinal)
    {
        "uvd:ping",
        "uvd:loadDraft",
        "uvd:saveDraft",
    };

    private static readonly HashSet<string> AllowedEnvelopeKeys = new(StringComparer.Ordinal)
    {
        "type",
        "key",
        "payload",
    };

    private readonly Func<string, string?> _loadDraft;
    private readonly Action<string, string> _saveDraft;
    private readonly UvdHostIdentity _identity;

    public UvdWebView2Bridge(
        Func<string, string?> loadDraft,
        Action<string, string> saveDraft,
        UvdHostIdentity identity)
    {
        _loadDraft = loadDraft ?? throw new ArgumentNullException(nameof(loadDraft));
        _saveDraft = saveDraft ?? throw new ArgumentNullException(nameof(saveDraft));
        _identity = identity ?? throw new ArgumentNullException(nameof(identity));
    }

    public static bool IsAllowedOrigin(string sourceUri)
    {
        if (!Uri.TryCreate(sourceUri, UriKind.Absolute, out var uri))
            return false;
        return string.Equals(uri.Scheme, "https", StringComparison.OrdinalIgnoreCase)
               && string.Equals(uri.Host, VirtualHost, StringComparison.OrdinalIgnoreCase)
               && uri.Port == AllowedPort;
    }

    public static bool IsSafeDraftKey(string key)
    {
        return !string.IsNullOrEmpty(key)
               && !key.Contains("..", StringComparison.Ordinal)
               && SafeKeyRegex.IsMatch(key);
    }

    public void ConfigureOfflineHost(CoreWebView2 core, string localStaticRoot)
    {
        if (string.IsNullOrWhiteSpace(localStaticRoot) || !Directory.Exists(localStaticRoot))
            throw new DirectoryNotFoundException("Lokalna mapa UVD statičnega izvoza ne obstaja.");

        core.SetVirtualHostNameToFolderMapping(
            VirtualHost,
            localStaticRoot,
            CoreWebView2HostResourceAccessKind.DenyCors);

        core.NavigationStarting += (_, args) =>
        {
            if (!IsAllowedOrigin(args.Uri))
                args.Cancel = true;
        };

        core.WebMessageReceived += OnWebMessageReceived;
    }

    public (bool Accepted, string ResponseJson) ValidateAndHandleMessage(string sourceUri, string rawJson)
    {
        if (!IsAllowedOrigin(sourceUri))
            return (false, "{\"ok\":false,\"error\":\"FORBIDDEN_ORIGIN\"}");

        if (!_identity.Verified || string.IsNullOrWhiteSpace(_identity.TenantId) || string.IsNullOrWhiteSpace(_identity.UserId))
            return (false, "{\"ok\":false,\"error\":\"UNVERIFIED_IDENTITY\"}");

        if (Encoding.UTF8.GetByteCount(rawJson) > MaxMessageUtf8Bytes)
            return (false, "{\"ok\":false,\"error\":\"PAYLOAD_TOO_LARGE\"}");

        try
        {
            using var doc = JsonDocument.Parse(rawJson);
            if (doc.RootElement.ValueKind != JsonValueKind.Object)
                return (false, "{\"ok\":false,\"error\":\"INVALID_MESSAGE\"}");

            foreach (var prop in doc.RootElement.EnumerateObject())
            {
                if (!AllowedEnvelopeKeys.Contains(prop.Name))
                    return (false, "{\"ok\":false,\"error\":\"UNEXPECTED_PROPERTY\"}");
            }

            if (!doc.RootElement.TryGetProperty("type", out var typeProp) || typeProp.ValueKind != JsonValueKind.String)
                return (false, "{\"ok\":false,\"error\":\"INVALID_MESSAGE\"}");

            var type = typeProp.GetString() ?? string.Empty;
            if (!AllowedMessageTypes.Contains(type))
                return (false, "{\"ok\":false,\"error\":\"DISALLOWED_MESSAGE_TYPE\"}");

            if (type == "uvd:ping")
                return (true, "{\"ok\":true,\"type\":\"uvd:pong\",\"offline\":true}");

            var rawKey = doc.RootElement.TryGetProperty("key", out var keyProp) && keyProp.ValueKind == JsonValueKind.String
                ? keyProp.GetString() ?? "default"
                : "default";

            if (!IsSafeDraftKey(rawKey))
                return (false, "{\"ok\":false,\"error\":\"INVALID_DRAFT_KEY\"}");

            var scopedKey = $"tenant:{_identity.TenantId}:user:{_identity.UserId}:{rawKey}";

            if (type == "uvd:loadDraft")
            {
                if (!_identity.Permissions.Contains("uvd.read"))
                    return (false, "{\"ok\":false,\"error\":\"PERMISSION_DENIED\"}");

                var draft = _loadDraft(scopedKey);
                var payload = JsonSerializer.Serialize(new { ok = true, type = "uvd:draftLoaded", key = rawKey, draft });
                return (true, payload);
            }

            if (type == "uvd:saveDraft")
            {
                if (!_identity.Permissions.Contains("uvd.customize"))
                    return (false, "{\"ok\":false,\"error\":\"PERMISSION_DENIED\"}");

                if (!doc.RootElement.TryGetProperty("payload", out var payloadProp) || payloadProp.ValueKind != JsonValueKind.String)
                    return (false, "{\"ok\":false,\"error\":\"INVALID_PAYLOAD\"}");

                _saveDraft(scopedKey, payloadProp.GetString() ?? "{}");
                return (true, "{\"ok\":true,\"type\":\"uvd:draftSaved\"}");
            }

            return (false, "{\"ok\":false,\"error\":\"INVALID_PAYLOAD\"}");
        }
        catch (JsonException)
        {
            return (false, "{\"ok\":false,\"error\":\"JSON_PARSE_ERROR\"}");
        }
    }

    private void OnWebMessageReceived(object? sender, CoreWebView2WebMessageReceivedEventArgs args)
    {
        if (sender is not CoreWebView2 core) return;
        var (_, responseJson) = ValidateAndHandleMessage(args.Source, args.WebMessageAsJson);
        core.PostWebMessageAsJson(responseJson);
    }
}
