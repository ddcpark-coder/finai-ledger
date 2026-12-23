// UVD V4.1 VD-SP02 — WinForms native control layout adapter prototype (PoC).
// Safely adjusts position, size, and visibility of EXPLICITLY allowlisted controls only.
// No arbitrary reflection, no accounting or business logic mutations.

using System.Drawing;
using System.Windows.Forms;

namespace EIntegrator.Desktop.Uvd;

public sealed record UvdControlPlacement(
    string ControlKey,
    int X,
    int Y,
    int Width,
    int Height,
    bool Visible);

public sealed class UvdNativeLayoutAdapter
{
    private readonly Dictionary<string, Control> _allowlistedControls = new(StringComparer.Ordinal);
    private readonly Control _hostContainer;

    public UvdNativeLayoutAdapter(Control hostContainer)
    {
        _hostContainer = hostContainer ?? throw new ArgumentNullException(nameof(hostContainer));
    }

    public void RegisterAllowedControl(string key, Control control)
    {
        if (string.IsNullOrWhiteSpace(key))
            throw new ArgumentException("Control key is required.", nameof(key));
        _allowlistedControls[key] = control ?? throw new ArgumentNullException(nameof(control));
    }

    /// <summary>
    /// Scales logical 96-DPI pixel coordinates for target Windows DPI (e.g., 96 = 100%, 120 = 125%, 144 = 150%).
    /// </summary>
    public static int ScaleForDpi(int logicalPx, int deviceDpi)
    {
        var safeDpi = Math.Clamp(deviceDpi, 72, 384);
        return (int)Math.Round(logicalPx * (safeDpi / 96.0));
    }

    public bool TryApplyPlacement(UvdControlPlacement placement, out string error)
    {
        if (!_allowlistedControls.TryGetValue(placement.ControlKey, out var control))
        {
            error = $"DISALLOWED_CONTROL:{placement.ControlKey}";
            return false;
        }

        var dpi = _hostContainer.DeviceDpi > 0 ? _hostContainer.DeviceDpi : 96;
        var scaledX = Math.Max(0, ScaleForDpi(placement.X, dpi));
        var scaledY = Math.Max(0, ScaleForDpi(placement.Y, dpi));
        var scaledW = Math.Max(ScaleForDpi(48, dpi), ScaleForDpi(placement.Width, dpi));
        var scaledH = Math.Max(ScaleForDpi(24, dpi), ScaleForDpi(placement.Height, dpi));

        var maxW = Math.Max(scaledW, _hostContainer.ClientSize.Width);
        var maxH = Math.Max(scaledH, _hostContainer.ClientSize.Height);

        var clampedX = Math.Clamp(scaledX, 0, Math.Max(0, maxW - scaledW));
        var clampedY = Math.Clamp(scaledY, 0, Math.Max(0, maxH - scaledH));

        control.SuspendLayout();
        try
        {
            control.Location = new Point(clampedX, clampedY);
            control.Size = new Size(scaledW, scaledH);
            control.Visible = placement.Visible;
        }
        finally
        {
            control.ResumeLayout(performLayout: true);
        }

        error = string.Empty;
        return true;
    }
}
