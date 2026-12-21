// UVD V4.1 VD-SP02 — Offline WebView2 bridge prototype (PoC).
// Serves static local UVD export via virtual host with DenyCors.
// Enforces strict origin check, message type allowlist, and UTF-8 byte limit.
// Never exposes secrets, SQLite keys, or direct database access to JavaScript.

using System.Text;
using System.Text.Json;
using Microsoft.Web.WebView2.Core;

namespace EIntegrator.Desktop.Uvd;

public sealed class UvdWebView2Bridge
{
    public const string VirtualHost = "uvd.finai.local";
    public const string AllowedOrigin = "https://uvd.finai.local";
    public const int MaxMessageUtf8Bytes = 262_144; // 256 KiB

    private static readonly HashSet<string> AllowedMessageTypes = new(StringComparer.Ordinal)
    {
        "uvd:ping",
        "uvd:loadDraft",
        "uvd:saveDraft",
    };

    private readonly Func<string, string?> _loadDraft;
    private readonly Action<string, string> _saveDraft;

    public UvdWebView2Bridge(Func<string, string?> loadDraft, Action<string, string> saveDraft)
    {
        _loadDraft = loadDraft ?? throw new ArgumentNullException(nameof(loadDraft));
        _saveDraft = saveDraft ?? throw new ArgumentNullException(nameof(saveDraft));
    }

    public void ConfigureOfflineHost(CoreWebView2 core, string localStaticRoot)
    {
        if (string.IsNullOrWhiteSpace(localStaticRoot) || !Directory.Exists(localStaticRoot))
            throw new DirectoryNotFoundException("Lokalna mapa UVD statičnega izvoza ne obstaja.");

        core.SetVirtualHostNameToFolderMapping(
            VirtualHost,
            localStaticRoot,
            CoreWebView2HostResourceAccessKind.DenyCors);

        core.WebMessageReceived += OnWebMessageReceived;
    }

    public (bool Accepted, string ResponseJson) ValidateAndHandleMessage(string sourceUri, string rawJson)
    {
        if (!Uri.TryCreate(sourceUri, UriKind.Absolute, out var uri) ||
            !string.Equals($"{uri.Scheme}://{uri.Host}", AllowedOrigin, StringComparison.OrdinalIgnoreCase))
        {
            return (false, "{\"ok\":false,\"error\":\"FORBIDDEN_ORIGIN\"}");
        }

        if (Encoding.UTF8.GetByteCount(rawJson) > MaxMessageUtf8Bytes)
        {
            return (false, "{\"ok\":false,\"error\":\"PAYLOAD_TOO_LARGE\"}");
        }

        try
        {
            using var doc = JsonDocument.Parse(rawJson);
            if (doc.RootElement.ValueKind != JsonValueKind.Object ||
                !doc.RootElement.TryGetProperty("type", out var typeProp) ||
                typeProp.ValueKind != JsonValueKind.String)
            {
                return (false, "{\"ok\":false,\"error\":\"INVALID_MESSAGE\"}");
            }

            var type = typeProp.GetString() ?? string.Empty;
            if (!AllowedMessageTypes.Contains(type))
            {
                return (false, "{\"ok\":false,\"error\":\"DISALLOWED_MESSAGE_TYPE\"}");
            }

            if (type == "uvd:ping")
            {
                return (true, "{\"ok\":true,\"type\":\"uvd:pong\",\"offline\":true}");
            }

            var key = doc.RootElement.TryGetProperty("key", out var keyProp) && keyProp.ValueKind == JsonValueKind.String
                ? keyProp.GetString() ?? "default"
                : "default";

            if (type == "uvd:loadDraft")
            {
                var draft = _loadDraft(key);
                var payload = JsonSerializer.Serialize(new { ok = true, type = "uvd:draftLoaded", key, draft });
                return (true, payload);
            }

            if (type == "uvd:saveDraft" &&
                doc.RootElement.TryGetProperty("payload", out var payloadProp) &&
                payloadProp.ValueKind == JsonValueKind.String)
            {
                _saveDraft(key, payloadProp.GetString() ?? "{}");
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
