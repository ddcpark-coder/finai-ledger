using System;
using System.Globalization;
using System.IO;

namespace EIntegrator.Desktop;

internal static class DesktopDisplayPreferences
{
    private static string PreferencePath => Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
        "e-integrator", "Desktop", "preferences", "zoom.txt");

    internal static double LoadZoom()
    {
        try
        {
            var path = PreferencePath;
            if (!File.Exists(path) || new FileInfo(path).Length > 32) return 1.0;
            return double.TryParse(File.ReadAllText(path), NumberStyles.Float,
                CultureInfo.InvariantCulture, out var value)
                && double.IsFinite(value) && value >= 0.8 && value <= 1.6
                ? Math.Round(value, 1) : 1.0;
        }
        catch (IOException) { return 1.0; }
        catch (UnauthorizedAccessException) { return 1.0; }
    }

    internal static void SaveZoom(double value)
    {
        if (!double.IsFinite(value) || value < 0.8 || value > 1.6) return;
        string? temporary = null;
        try
        {
            var path = PreferencePath;
            Directory.CreateDirectory(Path.GetDirectoryName(path)!);
            temporary = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
            File.WriteAllText(temporary, value.ToString("F1", CultureInfo.InvariantCulture));
            File.Move(temporary, path, overwrite: true);
        }
        catch (IOException) { }
        catch (UnauthorizedAccessException) { }
        finally
        {
            if (temporary != null)
            {
                try { File.Delete(temporary); }
                catch (IOException) { }
                catch (UnauthorizedAccessException) { }
            }
        }
    }
}
