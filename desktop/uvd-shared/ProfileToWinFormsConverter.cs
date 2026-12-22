// UVD V4.1 RC03.1 — Converts an ENTIRE active UvdProfileEntry (PayloadJson LayoutNode +
// theme + density + nativeWinForms overrides) into a declarative, allowlisted Windows
// runtime configuration document for real registered FinAI WinForms controls.
// Zero hardcoded static control dictionaries; preserves locked security controls.

using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace EIntegrator.Desktop.Uvd;

public sealed record UvdRuntimeWriteResult(
    bool Ok,
    string Path,
    string BackupPath,
    int ControlCount,
    string Sha256,
    IReadOnlyList<string>? UnsupportedItems = null,
    string? Error = null);

public static class ProfileToWinFormsConverter
{
    public const string SchemaVersion = "4.2.0-rc04";

    private static readonly HashSet<string> SecurityLockedIds = new(StringComparer.Ordinal)
    {
        "win.toolbar.secureOrders",
    };

    private static readonly HashSet<string> RegisteredControlIds = new(StringComparer.Ordinal)
    {
        "win.layout.root",
        "win.layout.top",
        "win.toolbar.brand",
        "win.toolbar.status",
        "win.toolbar.secureOrders",
        "win.toolbar.export",
        "win.toolbar.restore",
        "win.toolbar.refresh",
        "win.toolbar.zoomOut",
        "win.toolbar.zoomReset",
        "win.toolbar.zoomIn",
    };

    public static string EncodeSegment(string value)
    {
        var bytes = Encoding.UTF8.GetBytes(value.Trim());
        return Convert.ToHexString(bytes).ToLowerInvariant();
    }

    public static string GetScopedRuntimePath(string tenantId, string userId, string screenId, string mode = "A")
    {
        var root = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio");
        var scopeDir = string.Equals(mode, "B", StringComparison.OrdinalIgnoreCase)
            ? Path.Combine(root, "system-distribution", $"c-{EncodeSegment(tenantId)}")
            : Path.Combine(root, "runtime", $"c-{EncodeSegment(tenantId)}", $"u-{EncodeSegment(userId)}");
        return Path.Combine(scopeDir, $"s-{EncodeSegment(screenId)}.json");
    }

    public static (Dictionary<string, Dictionary<string, object?>> Controls, IReadOnlyList<string> UnsupportedItems) ExtractControlPatchesWithReport(string payloadJson, string fallbackTheme)
    {
        var controls = new Dictionary<string, Dictionary<string, object?>>(StringComparer.Ordinal);
        var unsupported = new List<string>();
        if (string.IsNullOrWhiteSpace(payloadJson))
        {
            EnsureSecurityLocks(controls);
            return (controls, unsupported);
        }

        using var doc = JsonDocument.Parse(payloadJson);
        var root = doc.RootElement;

        // 1. Walk canonical recursive LayoutNode tree (root.root or root.layout.root)
        if (TryGetLayoutRoot(root, out var layoutRoot))
        {
            WalkLayoutNode(layoutRoot, controls, unsupported, depth: 0);
        }

        // 2. Apply explicit nativeWinForms.controls overrides if present
        if (root.TryGetProperty("nativeWinForms", out var nwf) &&
            nwf.ValueKind == JsonValueKind.Object &&
            nwf.TryGetProperty("controls", out var nwfControls) &&
            nwfControls.ValueKind == JsonValueKind.Object)
        {
            foreach (var prop in nwfControls.EnumerateObject())
            {
                if (!RegisteredControlIds.Contains(prop.Name) || prop.Value.ValueKind != JsonValueKind.Object)
                {
                    unsupported.Add($"unregistered-control:{prop.Name}");
                    continue;
                }
                var (patch, badProps) = ParseControlObjectWithReport(prop.Name, prop.Value);
                unsupported.AddRange(badProps);
                MergePatch(controls, prop.Name, patch);
            }
        }

        // 3. Apply density-aware toolbar padding when density is explicitly set
        if (TryGetString(root, "density", out var density))
        {
            var pad = string.Equals(density, "compact", StringComparison.OrdinalIgnoreCase)
                ? new[] { 8, 4, 8, 4 }
                : new[] { 16, 8, 16, 8 };
            MergePatch(controls, "win.layout.top", new Dictionary<string, object?> { ["padding"] = pad });
        }

        // 4. Always enforce security-locked controls
        EnsureSecurityLocks(controls);
        return (controls, unsupported);
    }

    public static Dictionary<string, Dictionary<string, object?>> ExtractControlPatches(string payloadJson, string fallbackTheme)
        => ExtractControlPatchesWithReport(payloadJson, fallbackTheme).Controls;

    private static bool TryGetLayoutRoot(JsonElement root, out JsonElement layoutRoot)
    {
        if (root.ValueKind == JsonValueKind.Object)
        {
            if (root.TryGetProperty("root", out layoutRoot) && layoutRoot.ValueKind == JsonValueKind.Object)
                return true;
            if (root.TryGetProperty("layout", out var layout) &&
                layout.ValueKind == JsonValueKind.Object &&
                layout.TryGetProperty("root", out layoutRoot) &&
                layoutRoot.ValueKind == JsonValueKind.Object)
                return true;
        }
        layoutRoot = default;
        return false;
    }

    private static void WalkLayoutNode(JsonElement node, Dictionary<string, Dictionary<string, object?>> controls, List<string> unsupported, int depth)
    {
        if (depth > 6 || node.ValueKind != JsonValueKind.Object) return;

        string? id = null;
        if (TryGetString(node, "slotId", out var slotId)) id = slotId;
        else if (TryGetString(node, "targetComponentId", out var targetId)) id = targetId;
        else if (node.TryGetProperty("props", out var idProps) && idProps.ValueKind == JsonValueKind.Object &&
                 TryGetString(idProps, "slotId", out var pSlotId)) id = pSlotId;
        else if (TryGetString(node, "id", out var rawId)) id = rawId;

        if (!string.IsNullOrWhiteSpace(id) && RegisteredControlIds.Contains(id))
        {
            var patch = new Dictionary<string, object?>();
            if (node.TryGetProperty("visible", out var vis) && vis.ValueKind is JsonValueKind.True or JsonValueKind.False)
                patch["visible"] = vis.GetBoolean();
            if (node.TryGetProperty("enabled", out var en) && en.ValueKind is JsonValueKind.True or JsonValueKind.False)
                patch["enabled"] = en.GetBoolean();
            if (TryGetString(node, "label", out var label) && label.Length <= 80)
                patch["text"] = label;
            if (node.TryGetProperty("props", out var props) && props.ValueKind == JsonValueKind.Object &&
                TryGetString(props, "title", out var title) && title.Length <= 80)
                patch["text"] = title;

            if (node.TryGetProperty("style", out var style) && style.ValueKind == JsonValueKind.Object)
            {
                if (TryGetString(style, "background", out var bg) || TryGetString(style, "bg", out bg))
                    patch["backColor"] = bg;
                if (TryGetString(style, "color", out var fg) || TryGetString(style, "fg", out fg))
                    patch["foreColor"] = fg;
                if (style.TryGetProperty("fontSize", out var fs) && fs.TryGetSingle(out var fsVal))
                    patch["fontSize"] = fsVal;
                if (TryGetString(style, "fontWeight", out var fw))
                    patch["fontStyle"] = fw is "bold" or "700" or "800" ? "bold" : "regular";
                if (style.TryGetProperty("padding", out var pad) && pad.TryGetInt32(out var padVal))
                    patch["padding"] = new[] { padVal, padVal, padVal, padVal };
            }

            if (node.TryGetProperty("geometry", out var geom) && geom.ValueKind == JsonValueKind.Object)
            {
                if (geom.TryGetProperty("x", out var gx) && gx.TryGetInt32(out var col))
                    patch["columnIndex"] = col;
                if (geom.TryGetProperty("y", out var gy) && gy.TryGetInt32(out var row))
                    patch["rowIndex"] = row;
                if (geom.TryGetProperty("w", out var gw) && gw.TryGetInt32(out var cSpan))
                    patch["columnSpan"] = cSpan;
                if (geom.TryGetProperty("h", out var gh) && gh.TryGetInt32(out var rSpan))
                    patch["rowSpan"] = rSpan;
            }

            if (patch.Count > 0) MergePatch(controls, id, patch);
        }
        else if (!string.IsNullOrWhiteSpace(id) && depth > 0)
        {
            unsupported.Add($"unmapped-node:{id}");
        }

        if (node.TryGetProperty("children", out var children) && children.ValueKind == JsonValueKind.Array)
        {
            foreach (var child in children.EnumerateArray())
            {
                WalkLayoutNode(child, controls, unsupported, depth + 1);
            }
        }
    }

    private static (Dictionary<string, object?> Patch, List<string> UnsupportedProps) ParseControlObjectWithReport(string controlId, JsonElement obj)
    {
        var patch = new Dictionary<string, object?>();
        var bad = new List<string>();
        foreach (var prop in obj.EnumerateObject())
        {
            switch (prop.Name)
            {
                case "text" when prop.Value.ValueKind == JsonValueKind.String:
                    patch["text"] = prop.Value.GetString();
                    break;
                case "visible" when prop.Value.ValueKind is JsonValueKind.True or JsonValueKind.False:
                    patch["visible"] = prop.Value.GetBoolean();
                    break;
                case "enabled" when prop.Value.ValueKind is JsonValueKind.True or JsonValueKind.False:
                    patch["enabled"] = prop.Value.GetBoolean();
                    break;
                case "backColor" when prop.Value.ValueKind == JsonValueKind.String:
                    patch["backColor"] = prop.Value.GetString();
                    break;
                case "foreColor" when prop.Value.ValueKind == JsonValueKind.String:
                    patch["foreColor"] = prop.Value.GetString();
                    break;
                case "fontSize" when prop.Value.TryGetSingle(out var fsVal):
                    patch["fontSize"] = fsVal;
                    break;
                case "fontStyle" when prop.Value.ValueKind == JsonValueKind.String:
                    patch["fontStyle"] = prop.Value.GetString();
                    break;
                case "tabOrder" when prop.Value.TryGetInt32(out var toVal):
                    patch["tabOrder"] = toVal;
                    break;
                case "width" when prop.Value.TryGetInt32(out var wVal):
                    patch["width"] = wVal;
                    break;
                case "height" when prop.Value.TryGetInt32(out var hVal):
                    patch["height"] = hVal;
                    break;
                default:
                    bad.Add($"unsupported-prop:{controlId}.{prop.Name}");
                    break;
            }
        }
        return (patch, bad);
    }

    private static void MergePatch(Dictionary<string, Dictionary<string, object?>> target, string controlId, Dictionary<string, object?> patch)
    {
        if (!target.TryGetValue(controlId, out var existing))
        {
            existing = new Dictionary<string, object?>(StringComparer.Ordinal);
            target[controlId] = existing;
        }
        foreach (var (k, v) in patch)
        {
            existing[k] = v;
        }
    }

    private static void EnsureSecurityLocks(Dictionary<string, Dictionary<string, object?>> controls)
    {
        foreach (var lockedId in SecurityLockedIds)
        {
            MergePatch(controls, lockedId, new Dictionary<string, object?>
            {
                ["visible"] = true,
                ["enabled"] = true,
            });
        }
    }

    private static bool TryGetString(JsonElement el, string name, out string value)
    {
        if (el.TryGetProperty(name, out var prop) && prop.ValueKind == JsonValueKind.String)
        {
            var s = prop.GetString();
            if (!string.IsNullOrWhiteSpace(s))
            {
                value = s;
                return true;
            }
        }
        value = string.Empty;
        return false;
    }

    public static string ExtractTheme(string payloadJson, string fallbackTheme)
    {
        try
        {
            using var doc = JsonDocument.Parse(payloadJson);
            if (TryGetString(doc.RootElement, "theme", out var theme) && (theme == "light" || theme == "dark"))
                return theme;
            if (doc.RootElement.TryGetProperty("layout", out var layout) &&
                layout.ValueKind == JsonValueKind.Object &&
                TryGetString(layout, "theme", out var lTheme) && (lTheme == "light" || lTheme == "dark"))
                return lTheme;
        }
        catch { }
        return fallbackTheme;
    }

    public static UvdRuntimeWriteResult WriteAtomic(
        string tenantId,
        string userId,
        string screenId,
        string profileName,
        string payloadJson,
        string fallbackTheme,
        string mode = "A",
        string? publisherRole = null,
        IReadOnlySet<string>? publisherPermissions = null)
    {
        try
        {
            var isSystem = string.Equals(mode, "B", StringComparison.OrdinalIgnoreCase);
            if (isSystem && (publisherPermissions is null || !publisherPermissions.Contains("uvd.publish")))
            {
                return new UvdRuntimeWriteResult(false, string.Empty, string.Empty, 0, string.Empty, Error: "PERMISSION_DENIED: uvd.publish required for Mode B.");
            }

            var theme = ExtractTheme(payloadJson, fallbackTheme);
            var (controls, unsupportedItems) = ExtractControlPatchesWithReport(payloadJson, fallbackTheme);
            var finalPath = GetScopedRuntimePath(tenantId, userId, screenId, isSystem ? "B" : "A");
            var dir = Path.GetDirectoryName(finalPath)!;
            Directory.CreateDirectory(dir);
            var backupPath = finalPath + ".last-valid";
            var tmpPath = finalPath + ".tmp";

            var bodyObj = new Dictionary<string, object?>
            {
                ["schemaVersion"] = SchemaVersion,
                ["mode"] = isSystem ? "B" : "A",
                ["tenantId"] = tenantId,
                ["userId"] = isSystem ? "__system__" : userId,
                ["screenId"] = screenId,
                ["profileName"] = profileName,
                ["theme"] = theme,
                ["safeMode"] = false,
                ["publishedBy"] = userId,
                ["publisherRole"] = publisherRole ?? (isSystem ? "admin" : "user"),
                ["publisherPermission"] = isSystem ? "uvd.publish" : "uvd.customize",
                ["sourceKind"] = isSystem ? "trusted-system-distribution" : "personal-runtime",
                ["activatedAtUtc"] = DateTime.UtcNow.ToString("O"),
                ["controls"] = controls,
            };
            var canonicalJson = JsonSerializer.Serialize(bodyObj);
            var jsonBytes = Encoding.UTF8.GetBytes(canonicalJson);
            var sha256 = Convert.ToHexString(SHA256.HashData(jsonBytes)).ToLowerInvariant();
            var shaPath = finalPath + ".sha256";
            var backupShaPath = backupPath + ".sha256";
            var txPath = finalPath + ".tx";

            // SEC20: Verify existing .json + .sha256 integrity BEFORE overwriting .last-valid backup.
            var existingVerified = false;
            if (File.Exists(finalPath) && File.Exists(shaPath))
            {
                var existingBytes = File.ReadAllBytes(finalPath);
                var existingSha = File.ReadAllText(shaPath, Encoding.ASCII).Trim().ToLowerInvariant();
                var computedSha = Convert.ToHexString(SHA256.HashData(existingBytes)).ToLowerInvariant();
                existingVerified = existingSha.Length == 64 &&
                    CryptographicOperations.FixedTimeEquals(
                        Encoding.ASCII.GetBytes(existingSha),
                        Encoding.ASCII.GetBytes(computedSha));
            }

            // SEC21: Pair WAL marker around atomic replacement of .json + .sha256.
            File.WriteAllText(txPath, "activate", Encoding.ASCII);
            if (existingVerified)
            {
                File.Copy(finalPath, backupPath, overwrite: true);
                File.Copy(shaPath, backupShaPath, overwrite: true);
            }
            File.WriteAllBytes(tmpPath, jsonBytes);
            File.WriteAllText(shaPath + ".tmp", sha256, Encoding.ASCII);
            File.Move(tmpPath, finalPath, overwrite: true);
            File.Move(shaPath + ".tmp", shaPath, overwrite: true);
            if (File.Exists(txPath)) File.Delete(txPath);
            return new UvdRuntimeWriteResult(true, finalPath, backupPath, controls.Count, sha256, UnsupportedItems: unsupportedItems);
        }
        catch (Exception ex)
        {
            return new UvdRuntimeWriteResult(false, string.Empty, string.Empty, 0, string.Empty, Error: ex.Message);
        }
    }

    public static bool RollbackLastValid(string tenantId, string userId, string screenId, string mode = "A")
    {
        var finalPath = GetScopedRuntimePath(tenantId, userId, screenId, mode);
        var backupPath = finalPath + ".last-valid";
        var backupSha = backupPath + ".sha256";
        var shaPath = finalPath + ".sha256";
        var txPath = finalPath + ".tx";
        if (!File.Exists(backupPath) || !File.Exists(backupSha)) return false;

        // SEC20: Verify integrity of .last-valid before rolling back.
        var bytes = File.ReadAllBytes(backupPath);
        var expectedSha = File.ReadAllText(backupSha, Encoding.ASCII).Trim().ToLowerInvariant();
        var actualSha = Convert.ToHexString(SHA256.HashData(bytes)).ToLowerInvariant();
        if (expectedSha.Length != 64 || !CryptographicOperations.FixedTimeEquals(
                Encoding.ASCII.GetBytes(expectedSha),
                Encoding.ASCII.GetBytes(actualSha)))
        {
            return false;
        }

        // SEC21: Transactional pair WAL around rollback restore.
        File.WriteAllText(txPath, "rollback", Encoding.ASCII);
        var tmpPath = finalPath + ".rollback.tmp";
        var tmpSha = shaPath + ".rollback.tmp";
        File.WriteAllBytes(tmpPath, bytes);
        File.WriteAllText(tmpSha, actualSha, Encoding.ASCII);
        File.Move(tmpPath, finalPath, overwrite: true);
        File.Move(tmpSha, shaPath, overwrite: true);
        if (File.Exists(txPath)) File.Delete(txPath);
        return true;
    }
}
