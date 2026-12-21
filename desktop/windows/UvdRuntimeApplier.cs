// UVD V4.1 RC03 — Safe presentation-only runtime config applier for the real FinAI Windows MainWindow.
// Reads optional %LocalAppData%\e-integrator\UvdStudio\runtime-windows.json.
// Never modifies accounting logic, crypto dialogs, permissions, or WebView2 security boundaries.

using System;
using System.Drawing;
using System.IO;
using System.Text.Json;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

internal static class UvdRuntimeApplier
{
    private sealed class RuntimePayload
    {
        public string? Mode { get; set; }
        public string? ProfileName { get; set; }
        public string? Theme { get; set; }
        public string? BrandText { get; set; }
        public bool? SafeMode { get; set; }
    }

    internal static void ApplySafe(Form window, Label brandLabel, Label statusLabel)
    {
        try
        {
            var path = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "e-integrator", "UvdStudio", "runtime-windows.json");
            if (!File.Exists(path)) return;

            var json = File.ReadAllText(path);
            if (json.Length > 65_536) return;

            var payload = JsonSerializer.Deserialize<RuntimePayload>(json, new JsonSerializerOptions
            {
                PropertyNameCaseInsensitive = true,
            });
            if (payload is null || payload.SafeMode == true) return;

            if (!string.IsNullOrWhiteSpace(payload.BrandText) && payload.BrandText.Length <= 48)
                brandLabel.Text = payload.BrandText;

            if (string.Equals(payload.Theme, "light", StringComparison.OrdinalIgnoreCase))
                window.BackColor = Color.FromArgb(244, 247, 251);

            if (!string.IsNullOrWhiteSpace(payload.ProfileName))
                statusLabel.Text = $"UVD {payload.Mode ?? "A"} · {payload.ProfileName}";
        }
        catch
        {
            // Fail safe to built-in FinAI defaults on any malformed or unreadable config.
        }
    }
}
