// UVD V4.2 RC04 (SEC09–SEC13) — Declarative, allowlisted WinForms runtime adapter.
// Supports ONLY presentation properties of the 13 explicitly allowed WinForms control types:
//   TableLayoutPanel, FlowLayoutPanel, Panel, SplitContainer, TabControl, MenuStrip,
//   ToolStrip, DataGridView, Label, Button, TextBox, ComboBox, CheckBox.
// Security invariants:
//   - SEC09: NO identity bypass for legacy configs; only controlled owned migration.
//   - SEC10: MANDATORY sidecar .sha256 integrity verification (single unified 64-hex UTF-8 format).
//   - SEC11: FORBIDS modifying business values (Checked, TextBox.Text).
//   - SEC12: Full pre-apply validation + snapshot/rollback of ALL mutated control properties on error.
//   - SEC13: System profile B requires verified provenance, mode, permission, and authority hook
//            (a local file alone is NOT proof of system authority).

using System;
using System.Collections.Generic;
using System.Drawing;
using System.IO;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

internal sealed class UvdControlPatch
{
    public string? Text { get; set; }
    public bool? Visible { get; set; }
    public bool? Enabled { get; set; }
    public string? BackColor { get; set; }
    public string? ForeColor { get; set; }
    public float? FontSize { get; set; }
    public string? FontStyle { get; set; }
    public string? FontFamily { get; set; }
    public int[]? Padding { get; set; }
    public int[]? Margin { get; set; }
    public string? Dock { get; set; }
    public int? Width { get; set; }
    public int? Height { get; set; }
    public int? TabOrder { get; set; }
    public int? SplitterDistance { get; set; }
    public int? ColumnIndex { get; set; }
    public int? RowIndex { get; set; }
    public int? ColumnSpan { get; set; }
    public int? RowSpan { get; set; }
    public bool? ShowHeaders { get; set; }
    public int? RowHeight { get; set; }
    // SEC11: Business value properties (e.g. CheckBox.Checked) are intentionally NOT modeled or applied.
}

internal sealed class UvdRuntimeDocument
{
    public string? SchemaVersion { get; set; }
    public string? Mode { get; set; }
    public string? TenantId { get; set; }
    public string? UserId { get; set; }
    public string? ScreenId { get; set; }
    public string? ProfileName { get; set; }
    public string? Theme { get; set; }
    public bool? SafeMode { get; set; }
    // SEC13: Provenance metadata for system profile B verification.
    public string? PublishedBy { get; set; }
    public string? PublisherRole { get; set; }
    public string? PublisherPermission { get; set; }
    public string? SourceKind { get; set; }
    public Dictionary<string, UvdControlPatch>? Controls { get; set; }
}

internal sealed record ControlSnapshot(
    Control Control,
    bool Visible,
    bool Enabled,
    Color BackColor,
    Color ForeColor,
    Font Font,
    Padding Padding,
    Padding Margin,
    DockStyle Dock,
    int Width,
    int Height,
    int TabIndex,
    string? Text,
    int? SplitterDistance = null,
    bool? ShowHeaders = null,
    int? RowHeight = null,
    bool? WrapContents = null,
    TableLayoutPanelCellPosition? CellPos = null,
    int? ColSpan = null,
    int? RowSpan = null);

internal static class UvdRuntimeApplier
{
    private const int MaxConfigBytes = 131_072; // 128 KiB
    private static readonly Regex Sha256HexRe = new("^[0-9a-f]{64}$", RegexOptions.Compiled);

    private static readonly HashSet<string> SecurityLockedIds = new(StringComparer.Ordinal)
    {
        "win.toolbar.secureOrders",
    };

    private static readonly HashSet<string> AllowedFontFamilies = new(StringComparer.OrdinalIgnoreCase)
    {
        "Segoe UI", "Arial", "Calibri", "Consolas", "Tahoma", "Verdana",
    };

    private static readonly Type[] AllowedControlTypes =
    {
        typeof(TableLayoutPanel),
        typeof(FlowLayoutPanel),
        typeof(Panel),
        typeof(SplitContainer),
        typeof(TabControl),
        typeof(MenuStrip),
        typeof(ToolStrip),
        typeof(DataGridView),
        typeof(Label),
        typeof(Button),
        typeof(TextBox),
        typeof(ComboBox),
        typeof(CheckBox),
    };

    private static string EncodeSegment(string value)
    {
        var bytes = Encoding.UTF8.GetBytes(value.Trim());
        return Convert.ToHexString(bytes).ToLowerInvariant();
    }

    internal static string GetScopedConfigPath(string tenantId, string userId, string screenId)
    {
        var root = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "runtime");
        return Path.Combine(
            root,
            $"c-{EncodeSegment(tenantId)}",
            $"u-{EncodeSegment(userId)}",
            $"s-{EncodeSegment(screenId)}.json");
    }

    internal static string GetSystemConfigPath(string tenantId, string screenId)
    {
        var root = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "system-distribution");
        return Path.Combine(
            root,
            $"c-{EncodeSegment(tenantId)}",
            $"s-{EncodeSegment(screenId)}.json");
    }

    internal static string GetWatchDirectory(string tenantId, string userId)
    {
        return Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "runtime",
            $"c-{EncodeSegment(tenantId)}",
            $"u-{EncodeSegment(userId)}");
    }

    internal static bool IsAllowedControlType(Control control)
    {
        var t = control.GetType();
        foreach (var allowed in AllowedControlTypes)
        {
            if (allowed == t || allowed.IsAssignableFrom(t)) return true;
        }
        return false;
    }

    private static Color? ParseHexColor(string? raw)
    {
        if (string.IsNullOrWhiteSpace(raw)) return null;
        var s = raw.Trim();
        if (!s.StartsWith('#') || (s.Length != 7 && s.Length != 4)) return null;
        try
        {
            return ColorTranslator.FromHtml(s);
        }
        catch
        {
            return null;
        }
    }

    private static Padding? ParsePadding(int[]? values, float dpiScale)
    {
        if (values is null || values.Length != 4) return null;
        int Clamp(int v) => Math.Clamp((int)Math.Round(v * dpiScale), 0, 64);
        return new Padding(Clamp(values[0]), Clamp(values[1]), Clamp(values[2]), Clamp(values[3]));
    }

    private static DockStyle? ParseDock(string? dock) => dock?.Trim().ToLowerInvariant() switch
    {
        "none" => DockStyle.None,
        "top" => DockStyle.Top,
        "bottom" => DockStyle.Bottom,
        "left" => DockStyle.Left,
        "right" => DockStyle.Right,
        "fill" => DockStyle.Fill,
        _ => null,
    };

    // SEC10: Single unified mandatory SHA-256 sidecar verification (<file>.sha256).
    private static bool VerifyMandatorySha256Sidecar(string path, byte[] fileBytes)
    {
        var shaPath = path + ".sha256";
        if (!File.Exists(shaPath)) return false;
        var expected = File.ReadAllText(shaPath, Encoding.ASCII).Trim().ToLowerInvariant();
        if (!Sha256HexRe.IsMatch(expected)) return false;
        var actual = Convert.ToHexString(SHA256.HashData(fileBytes)).ToLowerInvariant();
        return CryptographicOperations.FixedTimeEquals(
            Encoding.ASCII.GetBytes(expected),
            Encoding.ASCII.GetBytes(actual));
    }

    // SEC12: Full document validation before touching ANY UI control.
    internal static bool ValidateDocument(UvdRuntimeDocument doc, string expectedTenantId, string expectedUserId, string expectedScreenId, bool expectSystemMode)
    {
        if (string.IsNullOrWhiteSpace(doc.SchemaVersion)) return false;
        if (!string.Equals(doc.TenantId, expectedTenantId, StringComparison.Ordinal)) return false;
        if (!string.Equals(doc.ScreenId, expectedScreenId, StringComparison.Ordinal)) return false;

        if (expectSystemMode)
        {
            // SEC13: Strict Mode B origin/permission/mode checks.
            if (!string.Equals(doc.Mode, "B", StringComparison.Ordinal)) return false;
            if (!string.Equals(doc.UserId, "__system__", StringComparison.Ordinal)) return false;
            if (string.IsNullOrWhiteSpace(doc.PublishedBy)) return false;
            if (!string.Equals(doc.PublisherPermission, "uvd.publish", StringComparison.Ordinal)) return false;
            if (!string.Equals(doc.SourceKind, "trusted-system-distribution", StringComparison.Ordinal)) return false;
        }
        else
        {
            if (!string.Equals(doc.Mode, "A", StringComparison.Ordinal)) return false;
            if (!string.Equals(doc.UserId, expectedUserId, StringComparison.Ordinal)) return false;
        }

        if (doc.Controls is null) return true;
        foreach (var (_, patch) in doc.Controls)
        {
            if (patch is null) return false;
            if (patch.BackColor is not null && ParseHexColor(patch.BackColor) is null) return false;
            if (patch.ForeColor is not null && ParseHexColor(patch.ForeColor) is null) return false;
            if (patch.Dock is not null && ParseDock(patch.Dock) is null) return false;
            if (patch.Padding is not null && patch.Padding.Length != 4) return false;
            if (patch.Margin is not null && patch.Margin.Length != 4) return false;
            if (patch.Text is not null && patch.Text.Length > 80) return false;
        }
        return true;
    }

    // SEC09: Controlled migration of an owned legacy runtime-windows.json file.
    // NEVER bypasses tenantId/userId/screenId verification.
    internal static void MigrateLegacyConfigIfOwned(string tenantId, string userId, string screenId)
    {
        var legacy = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "runtime-windows.json");
        var scoped = GetScopedConfigPath(tenantId, userId, screenId);
        if (File.Exists(scoped) || !File.Exists(legacy)) return;

        try
        {
            var bytes = File.ReadAllBytes(legacy);
            if (bytes.Length <= 0 || bytes.Length > MaxConfigBytes) return;
            var json = Encoding.UTF8.GetString(bytes);
            var doc = JsonSerializer.Deserialize<UvdRuntimeDocument>(json, new JsonSerializerOptions
            {
                PropertyNameCaseInsensitive = true,
            });
            // Require explicit matching ownership before migrating.
            if (doc is null || !ValidateDocument(doc, tenantId, userId, screenId, expectSystemMode: false)) return;

            Directory.CreateDirectory(Path.GetDirectoryName(scoped)!);
            var sha = Convert.ToHexString(SHA256.HashData(bytes)).ToLowerInvariant();
            File.WriteAllBytes(scoped + ".migrate.tmp", bytes);
            File.Move(scoped + ".migrate.tmp", scoped, overwrite: true);
            File.WriteAllText(scoped + ".sha256.tmp", sha, Encoding.ASCII);
            File.Move(scoped + ".sha256.tmp", scoped + ".sha256", overwrite: true);
        }
        catch
        {
            // Refuse unverified or malformed legacy configs safely.
        }
    }

    private static UvdRuntimeDocument? ReadVerifiedCandidate(
        string path,
        string tenantId,
        string userId,
        string screenId,
        bool expectSystemMode,
        Func<UvdRuntimeDocument, bool>? verifySystemAuthority)
    {
        if (!File.Exists(path)) return null;
        // Reject half-committed pair if a .tx WAL marker is still present (caller falls back to .last-valid).
        if (!path.EndsWith(".last-valid", StringComparison.Ordinal) && File.Exists(path + ".tx")) return null;
        try
        {
            var info = new FileInfo(path);
            if (info.Length <= 0 || info.Length > MaxConfigBytes) return null;
            var bytes = File.ReadAllBytes(path);
            if (!VerifyMandatorySha256Sidecar(path, bytes)) return null;

            var json = Encoding.UTF8.GetString(bytes);
            var doc = JsonSerializer.Deserialize<UvdRuntimeDocument>(json, new JsonSerializerOptions
            {
                PropertyNameCaseInsensitive = true,
            });
            if (doc is null) return null;
            if (!ValidateDocument(doc, tenantId, userId, screenId, expectSystemMode)) return null;

            // SEC13: A local file alone is NOT proof of system authority.
            // Without an explicit positive authority verifier, Mode B local files are NOT trusted as authoritative.
            if (expectSystemMode && (verifySystemAuthority is null || !verifySystemAuthority(doc)))
                return null;

            return doc;
        }
        catch
        {
            return null;
        }
    }

    internal static (UvdRuntimeDocument? SystemDoc, UvdRuntimeDocument? PersonalDoc) LoadScopedDocuments(
        string tenantId,
        string userId,
        string screenId,
        Func<UvdRuntimeDocument, bool>? verifySystemAuthority = null)
    {
        MigrateLegacyConfigIfOwned(tenantId, userId, screenId);

        var sysPrimary = GetSystemConfigPath(tenantId, screenId);
        var sysDoc = ReadVerifiedCandidate(sysPrimary, tenantId, userId, screenId, expectSystemMode: true, verifySystemAuthority)
                     ?? ReadVerifiedCandidate(sysPrimary + ".last-valid", tenantId, userId, screenId, expectSystemMode: true, verifySystemAuthority);

        var primary = GetScopedConfigPath(tenantId, userId, screenId);
        var personalDoc = ReadVerifiedCandidate(primary, tenantId, userId, screenId, expectSystemMode: false, verifySystemAuthority: null)
                          ?? ReadVerifiedCandidate(primary + ".last-valid", tenantId, userId, screenId, expectSystemMode: false, verifySystemAuthority: null);

        return (sysDoc, personalDoc);
    }

    private static HashSet<Control> BuildLockedAncestors(IReadOnlyDictionary<string, Control>? registeredControls)
    {
        var locked = new HashSet<Control>();
        if (registeredControls is null) return locked;
        foreach (var id in SecurityLockedIds)
        {
            if (!registeredControls.TryGetValue(id, out var ctrl)) continue;
            var current = ctrl;
            while (current is not null)
            {
                locked.Add(current);
                current = current.Parent;
            }
        }
        return locked;
    }

    private static List<ControlSnapshot> CaptureSnapshots(IReadOnlyDictionary<string, Control>? registeredControls)
    {
        var snaps = new List<ControlSnapshot>();
        if (registeredControls is null) return snaps;
        foreach (var control in registeredControls.Values)
        {
            int? splitterDist = control is SplitContainer sc ? sc.SplitterDistance : null;
            bool? showHeaders = control is DataGridView dg1 ? dg1.ColumnHeadersVisible : null;
            int? rowHeight = control is DataGridView dg2 ? dg2.RowTemplate.Height : null;
            bool? wrapContents = control is FlowLayoutPanel flp ? flp.WrapContents : null;
            TableLayoutPanelCellPosition? cellPos = control.Parent is TableLayoutPanel t1 ? t1.GetCellPosition(control) : null;
            int? colSpan = control.Parent is TableLayoutPanel t2 ? t2.GetColumnSpan(control) : null;
            int? rowSpan = control.Parent is TableLayoutPanel t3 ? t3.GetRowSpan(control) : null;

            snaps.Add(new ControlSnapshot(
                control,
                control.Visible,
                control.Enabled,
                control.BackColor,
                control.ForeColor,
                control.Font,
                control.Padding,
                control.Margin,
                control.Dock,
                control.Width,
                control.Height,
                control.TabIndex,
                control is Label or Button or CheckBox ? control.Text : null,
                splitterDist,
                showHeaders,
                rowHeight,
                wrapContents,
                cellPos,
                colSpan,
                rowSpan));
        }
        return snaps;
    }

    private static void RestoreSnapshots(IEnumerable<ControlSnapshot> snaps)
    {
        foreach (var s in snaps)
        {
            try
            {
                s.Control.Visible = s.Visible;
                s.Control.Enabled = s.Enabled;
                s.Control.BackColor = s.BackColor;
                s.Control.ForeColor = s.ForeColor;
                s.Control.Font = s.Font;
                s.Control.Padding = s.Padding;
                s.Control.Margin = s.Margin;
                s.Control.Dock = s.Dock;
                s.Control.Width = s.Width;
                s.Control.Height = s.Height;
                s.Control.TabIndex = s.TabIndex;
                if (s.Text is not null) s.Control.Text = s.Text;
                if (s.Control is SplitContainer sc && s.SplitterDistance.HasValue) sc.SplitterDistance = s.SplitterDistance.Value;
                if (s.Control is DataGridView dg)
                {
                    if (s.ShowHeaders.HasValue) dg.ColumnHeadersVisible = s.ShowHeaders.Value;
                    if (s.RowHeight.HasValue) dg.RowTemplate.Height = s.RowHeight.Value;
                }
                if (s.Control is FlowLayoutPanel flp && s.WrapContents.HasValue) flp.WrapContents = s.WrapContents.Value;
                if (s.Control.Parent is TableLayoutPanel parentTable)
                {
                    if (s.CellPos.HasValue) parentTable.SetCellPosition(s.Control, s.CellPos.Value);
                    if (s.ColSpan.HasValue) parentTable.SetColumnSpan(s.Control, s.ColSpan.Value);
                    if (s.RowSpan.HasValue) parentTable.SetRowSpan(s.Control, s.RowSpan.Value);
                }
            }
            catch { }
        }
    }

    internal static void ApplySafe(
        Form window,
        Label brandLabel,
        Label statusLabel,
        IReadOnlyDictionary<string, Control>? registeredControls = null,
        string tenantId = "",
        string userId = "",
        string screenId = "finai.windows.main_window",
        Func<UvdRuntimeDocument, bool>? verifySystemAuthority = null,
        bool authenticated = false)
    {
        if (string.IsNullOrWhiteSpace(tenantId) || string.IsNullOrWhiteSpace(userId)) return;

        var origBack = window.BackColor;
        var origFore = window.ForeColor;
        var origStatus = statusLabel.Text;
        var snapshots = CaptureSnapshots(registeredControls);
        var lockedAncestors = BuildLockedAncestors(registeredControls);

        try
        {
            // SEC19: Require authenticated session before consulting elevated Mode B system authority.
            var effectiveVerifier = authenticated ? verifySystemAuthority : null;
            var (sysDoc, personalDoc) = LoadScopedDocuments(tenantId, userId, screenId, effectiveVerifier);
            var activeDoc = personalDoc ?? sysDoc;
            if (activeDoc is null || activeDoc.SafeMode == true) return;

            var dpiScale = Math.Clamp(window.DeviceDpi / 96f, 0.75f, 3.0f);

            if (string.Equals(activeDoc.Theme, "light", StringComparison.OrdinalIgnoreCase))
            {
                window.BackColor = Color.FromArgb(244, 247, 251);
                window.ForeColor = Color.FromArgb(20, 32, 48);
            }
            else if (string.Equals(activeDoc.Theme, "dark", StringComparison.OrdinalIgnoreCase))
            {
                window.BackColor = Color.FromArgb(7, 17, 29);
                window.ForeColor = Color.White;
            }

            if (!string.IsNullOrWhiteSpace(activeDoc.ProfileName))
            {
                statusLabel.Text = $"UVD {activeDoc.Mode ?? "A"} · {activeDoc.ProfileName}";
            }

            if (registeredControls is null) return;

            if (sysDoc?.Controls is not null)
            {
                foreach (var (controlId, patch) in sysDoc.Controls)
                {
                    if (!registeredControls.TryGetValue(controlId, out var control)) continue;
                    if (!IsAllowedControlType(control) || patch is null) continue;
                    ApplyControlPatch(control, controlId, patch, dpiScale, lockedAncestors);
                }
            }

            if (personalDoc?.Controls is not null)
            {
                foreach (var (controlId, patch) in personalDoc.Controls)
                {
                    if (!registeredControls.TryGetValue(controlId, out var control)) continue;
                    if (!IsAllowedControlType(control) || patch is null) continue;
                    ApplyControlPatch(control, controlId, patch, dpiScale, lockedAncestors);
                }
            }
        }
        catch
        {
            // SEC12: Roll back ALL modified control and window properties on any error.
            window.BackColor = origBack;
            window.ForeColor = origFore;
            statusLabel.Text = origStatus;
            RestoreSnapshots(snapshots);
        }
    }

    private static void ApplyControlPatch(Control control, string controlId, UvdControlPatch patch, float dpiScale, HashSet<Control> lockedAncestors)
    {
        var isSecurityLocked = SecurityLockedIds.Contains(controlId) || lockedAncestors.Contains(control);

        if (!isSecurityLocked)
        {
            if (patch.Visible.HasValue) control.Visible = patch.Visible.Value;
            if (patch.Enabled.HasValue) control.Enabled = patch.Enabled.Value;
        }

        if (ParseHexColor(patch.BackColor) is { } bg) control.BackColor = bg;
        if (ParseHexColor(patch.ForeColor) is { } fg) control.ForeColor = fg;
        if (ParsePadding(patch.Padding, dpiScale) is { } pad) control.Padding = pad;
        if (ParsePadding(patch.Margin, dpiScale) is { } mar) control.Margin = mar;
        if (ParseDock(patch.Dock) is { } dock) control.Dock = dock;

        if (patch.Width.HasValue) control.Width = Math.Clamp((int)Math.Round(patch.Width.Value * dpiScale), 24, 2400);
        if (patch.Height.HasValue) control.Height = Math.Clamp((int)Math.Round(patch.Height.Value * dpiScale), 20, 1600);
        if (patch.TabOrder.HasValue) control.TabIndex = Math.Clamp(patch.TabOrder.Value, 0, 1000);

        // SEC11: Never overwrite business TextBox contents or CheckBox.Checked state.
        if (!string.IsNullOrWhiteSpace(patch.Text) && patch.Text.Length <= 80 &&
            !isSecurityLocked && control is Label or Button or CheckBox)
        {
            control.Text = patch.Text;
        }

        if (patch.FontSize.HasValue || !string.IsNullOrWhiteSpace(patch.FontFamily) || !string.IsNullOrWhiteSpace(patch.FontStyle))
        {
            var family = (!string.IsNullOrWhiteSpace(patch.FontFamily) && AllowedFontFamilies.Contains(patch.FontFamily))
                ? patch.FontFamily
                : control.Font.FontFamily.Name;
            var size = Math.Clamp(patch.FontSize ?? control.Font.Size, 7f, 28f);
            var style = patch.FontStyle?.ToLowerInvariant() switch
            {
                "bold" => FontStyle.Bold,
                "italic" => FontStyle.Italic,
                "regular" => FontStyle.Regular,
                _ => control.Font.Style,
            };
            control.Font = new Font(family, size, style);
        }

        switch (control)
        {
            case SplitContainer split when patch.SplitterDistance.HasValue:
                var max = Math.Max(40, split.Orientation == Orientation.Vertical ? split.Width - 40 : split.Height - 40);
                split.SplitterDistance = Math.Clamp((int)Math.Round(patch.SplitterDistance.Value * dpiScale), 40, max);
                break;
            case DataGridView grid:
                if (patch.ShowHeaders.HasValue) grid.ColumnHeadersVisible = patch.ShowHeaders.Value;
                if (patch.RowHeight.HasValue) grid.RowTemplate.Height = Math.Clamp((int)Math.Round(patch.RowHeight.Value * dpiScale), 18, 96);
                break;
            case FlowLayoutPanel flow:
                flow.WrapContents = true;
                break;
            case TableLayoutPanel:
            case TabControl:
            case MenuStrip:
            case ToolStrip:
            case ComboBox:
            case Panel:
            case CheckBox:
            case TextBox:
                break;
        }

        if (control.Parent is TableLayoutPanel parentTable)
        {
            if (patch.ColumnIndex.HasValue && patch.RowIndex.HasValue)
            {
                var col = Math.Clamp(patch.ColumnIndex.Value, 0, Math.Max(0, parentTable.ColumnCount - 1));
                var row = Math.Clamp(patch.RowIndex.Value, 0, Math.Max(0, parentTable.RowCount - 1));
                parentTable.SetCellPosition(control, new TableLayoutPanelCellPosition(col, row));
            }
            if (patch.ColumnSpan.HasValue)
            {
                parentTable.SetColumnSpan(control, Math.Clamp(patch.ColumnSpan.Value, 1, Math.Max(1, parentTable.ColumnCount)));
            }
            if (patch.RowSpan.HasValue)
            {
                parentTable.SetRowSpan(control, Math.Clamp(patch.RowSpan.Value, 1, Math.Max(1, parentTable.RowCount)));
            }
        }
    }
}
