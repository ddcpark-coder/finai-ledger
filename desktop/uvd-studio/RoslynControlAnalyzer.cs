// UVD V4.1 VD-SP05 — Safe read-only WinForms control declaration analyzer (PoC).
// Parses C# field declarations via regex allowlist (ready to swap with Microsoft.CodeAnalysis.CSharp Roslyn AST
// when NuGet package is approved). Never executes code or modifies project files.

using System.Text.RegularExpressions;

namespace FinAI.UvdStudio.Discovery;

public sealed record DiscoveredWinFormsControl(string ControlType, string Name, bool Approved);

public static class RoslynControlAnalyzer
{
    private static readonly HashSet<string> AllowedTypes = new(StringComparer.Ordinal)
    {
        "Label", "TextBox", "Button", "DataGridView", "ComboBox", "CheckBox", "Panel", "TabControl",
    };

    private static readonly Regex FieldRegex = new(
        @"\b(?:private|protected|public|internal)\s+(?:readonly\s+)?(Label|TextBox|Button|DataGridView|ComboBox|CheckBox|Panel|TabControl)\s+(_?[A-Za-z][A-Za-z0-9_]*)\s*[=;]",
        RegexOptions.Compiled);

    public static IReadOnlyList<DiscoveredWinFormsControl> AnalyzeSource(string csharpSource)
    {
        if (string.IsNullOrWhiteSpace(csharpSource))
            return Array.Empty<DiscoveredWinFormsControl>();

        var found = new List<DiscoveredWinFormsControl>();
        var seen = new HashSet<string>(StringComparer.Ordinal);
        foreach (Match match in FieldRegex.Matches(csharpSource))
        {
            var typeName = match.Groups[1].Value;
            var name = match.Groups[2].Value;
            if (!AllowedTypes.Contains(typeName)) continue;
            if (!seen.Add($"{typeName}:{name}")) continue;
            found.Add(new DiscoveredWinFormsControl(typeName, name, Approved: false));
        }
        return found;
    }
}
