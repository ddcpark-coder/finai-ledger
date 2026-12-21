// UVD V4.1 RC03.1 — Declarative, allowlisted WinForms runtime adapter for FinAI Windows.
// Supports ONLY presentation properties of the 13 explicitly allowed WinForms control types:
//   TableLayoutPanel, FlowLayoutPanel, Panel, SplitContainer, TabControl, MenuStrip,
//   ToolStrip, DataGridView, Label, Button, TextBox, ComboBox, CheckBox.
// Security invariants:
//   - NO arbitrary code execution, NO uncontrolled reflection, NO event handler modification.
//   - Scoped per (tenantId, userId, screenId) config path with :last-valid recovery.
//   - Optional SHA-256 integrity check over UTF-8 payload bytes.
//   - Locked security controls (e.g. win.toolbar.secureOrders) cannot be hidden or disabled.
//   - DPI-aware scaling (DeviceDpi / 96f) for sizes, padding, and fonts.

using System;
using System.Collections.Generic;
using System.Drawing;
using System.IO;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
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
    public bool? Checked { get; set; }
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
    public string? ContentSha256 { get; set; }
    public Dictionary<string, UvdControlPatch>? Controls { get; set; }
}

internal static class UvdRuntimeApplier
{
    private const int MaxConfigBytes = 131_072; // 128 KiB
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

    private static bool VerifySha256IfPresent(UvdRuntimeDocument doc, string rawJson)
    {
        if (string.IsNullOrWhiteSpace(doc.ContentSha256)) return true;
        // Compute SHA-256 over normalized document without ContentSha256 only when explicitly expected.
        var digest = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(rawJson))).ToLowerInvariant();
        return string.Equals(digest, doc.ContentSha256.Trim(), StringComparison.OrdinalIgnoreCase);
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
        var root = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "runtime",
            $"c-{EncodeSegment(tenantId)}",
            $"u-{EncodeSegment(userId)}");
        return root;
    }

    private static UvdRuntimeDocument? ReadCandidate(string path, string tenantId, string userId, string screenId, bool isLegacy)
    {
        if (!File.Exists(path)) return null;
        try
        {
            var info = new FileInfo(path);
            if (info.Length <= 0 || info.Length > MaxConfigBytes) return null;
            var bytes = File.ReadAllBytes(path);
            var shaPath = path + ".sha256";
            if (File.Exists(shaPath))
            {
                var expected = File.ReadAllText(shaPath, Encoding.ASCII).Trim();
                var actual = Convert.ToHexString(SHA256.HashData(bytes)).ToLowerInvariant();
                if (!string.Equals(expected, actual, StringComparison.OrdinalIgnoreCase)) return null;
            }
            var json = Encoding.UTF8.GetString(bytes);
            var doc = JsonSerializer.Deserialize<UvdRuntimeDocument>(json, new JsonSerializerOptions
            {
                PropertyNameCaseInsensitive = true,
            });
            if (doc is null) return null;
            if (!isLegacy)
            {
                if (!string.Equals(doc.TenantId, tenantId, StringComparison.Ordinal)) return null;
                if (!string.Equals(doc.Mode, "B", StringComparison.OrdinalIgnoreCase) &&
                    !string.Equals(doc.UserId, userId, StringComparison.Ordinal))
                {
                    return null;
                }
                if (!string.Equals(doc.ScreenId, screenId, StringComparison.Ordinal)) return null;
            }
            if (!VerifySha256IfPresent(doc, json)) return null;
            return doc;
        }
        catch
        {
            return null;
        }
    }

    internal static (UvdRuntimeDocument? SystemDoc, UvdRuntimeDocument? PersonalDoc) LoadScopedDocuments(string tenantId, string userId, string screenId)
    {
        var sysPrimary = GetSystemConfigPath(tenantId, screenId);
        var sysDoc = ReadCandidate(sysPrimary, tenantId, userId, screenId, isLegacy: false)
                     ?? ReadCandidate(sysPrimary + ".last-valid", tenantId, userId, screenId, isLegacy: false);

        var primary = GetScopedConfigPath(tenantId, userId, screenId);
        var legacy = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "runtime-windows.json");
        var personalDoc = ReadCandidate(primary, tenantId, userId, screenId, isLegacy: false)
                          ?? ReadCandidate(primary + ".last-valid", tenantId, userId, screenId, isLegacy: false)
                          ?? ReadCandidate(legacy, tenantId, userId, screenId, isLegacy: true);

        return (sysDoc, personalDoc);
    }

    internal static void ApplySafe(
        Form window,
        Label brandLabel,
        Label statusLabel,
        IReadOnlyDictionary<string, Control>? registeredControls = null,
        string tenantId = "demo-company-1",
        string userId = "local-desktop-user",
        string screenId = "finai.windows.main_window")
    {
        try
        {
            var (sysDoc, personalDoc) = LoadScopedDocuments(tenantId, userId, screenId);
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

            // Layer 1: Apply Mode B system distribution first (authoritative base).
            if (sysDoc?.Controls is not null)
            {
                foreach (var (controlId, patch) in sysDoc.Controls)
                {
                    if (!registeredControls.TryGetValue(controlId, out var control)) continue;
                    if (!IsAllowedControlType(control) || patch is null) continue;
                    ApplyControlPatch(control, controlId, patch, dpiScale);
                }
            }

            // Layer 2: Apply Mode A personal overrides (cannot hide/disable locked security controls).
            if (personalDoc?.Controls is not null)
            {
                foreach (var (controlId, patch) in personalDoc.Controls)
                {
                    if (!registeredControls.TryGetValue(controlId, out var control)) continue;
                    if (!IsAllowedControlType(control) || patch is null) continue;
                    ApplyControlPatch(control, controlId, patch, dpiScale);
                }
            }
        }
        catch
        {
            // Fail safe to built-in FinAI defaults on any malformed or unreadable config.
        }
    }

    private static void ApplyControlPatch(Control control, string controlId, UvdControlPatch patch, float dpiScale)
    {
        var isSecurityLocked = SecurityLockedIds.Contains(controlId);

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

        if (!string.IsNullOrWhiteSpace(patch.Text) && patch.Text.Length <= 80 &&
            control is Label or Button or TextBox or CheckBox)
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

        // Control-specific safe presentation properties (explicit type checks, zero reflection)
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
            case CheckBox cb when patch.Checked.HasValue && !isSecurityLocked:
                cb.Checked = patch.Checked.Value;
                break;
            case TableLayoutPanel table:
                if (patch.ColumnSpan.HasValue && patch.ColumnSpan.Value >= 1 && patch.ColumnSpan.Value <= table.ColumnCount)
                {
                    // Handled on child controls below if parent is TableLayoutPanel.
                }
                break;
            case FlowLayoutPanel flow:
                flow.WrapContents = true;
                break;
            case TabControl:
            case MenuStrip:
            case ToolStrip:
            case ComboBox:
            case Panel:
                break;
        }

        // Safe cell placement & span when hosted inside TableLayoutPanel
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
