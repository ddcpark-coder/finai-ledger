// UVD V4.1 VD-SP04 — Encrypted local configuration store (Windows DPAPI CurrentUser).
// Supports revision history, optimistic concurrency control (OCC), conflict detection,
// last-valid recovery, and safe JSON import/export. Synthetic/demo configs only.

using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace FinAI.UvdStudio;

public sealed record ConfigRevision(int Revision, string Author, string Note, string TimestampUtc, string Json);

public sealed class EncryptedConfigStore
{
    public const int MaxPayloadUtf8Bytes = 262_144;
    private readonly string _rootDir;
    private readonly object _sync = new();

    public EncryptedConfigStore(string? customRoot = null)
    {
        _rootDir = customRoot ?? Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "Configs");
        Directory.CreateDirectory(_rootDir);
    }

    private string SafePath(string tenantId, string key)
    {
        var t = Sanitize(tenantId);
        var k = Sanitize(key);
        return Path.Combine(_rootDir, $"{t}__{k}.dpapi.bin");
    }

    private static string Sanitize(string input)
    {
        var sb = new StringBuilder(input.Length);
        foreach (var ch in input)
            sb.Append(char.IsLetterOrDigit(ch) || ch is '-' or '_' ? ch : '_');
        return sb.Length > 0 ? sb.ToString() : "default";
    }

    private static byte[] ProtectBytes(byte[] plain)
        => ProtectedData.Protect(plain, optionalEntropy: null, DataProtectionScope.CurrentUser);

    private static byte[] UnprotectBytes(byte[] cipher)
        => ProtectedData.Unprotect(cipher, optionalEntropy: null, DataProtectionScope.CurrentUser);

    private sealed class Bucket
    {
        public List<ConfigRevision> Revisions { get; set; } = new();
        public int? PublishedRevision { get; set; }
        public string? LastValidJson { get; set; }
    }

    private Bucket LoadBucket(string path)
    {
        if (!File.Exists(path)) return new Bucket();
        try
        {
            var plain = UnprotectBytes(File.ReadAllBytes(path));
            return JsonSerializer.Deserialize<Bucket>(plain) ?? new Bucket();
        }
        catch
        {
            // Corrupted or unreadable file; fail closed without crashing the editor.
            return new Bucket();
        }
    }

    private static void SaveBucket(string path, Bucket bucket)
    {
        var plain = JsonSerializer.SerializeToUtf8Bytes(bucket);
        var cipher = ProtectBytes(plain);
        var tmp = path + ".tmp";
        File.WriteAllBytes(tmp, cipher);
        File.Move(tmp, path, overwrite: true);
    }

    public (bool Ok, int Revision, string Error) SaveRevision(
        string tenantId,
        string key,
        string configJson,
        int expectedRevision,
        string author,
        string note)
    {
        if (Encoding.UTF8.GetByteCount(configJson) > MaxPayloadUtf8Bytes)
            return (false, 0, "PAYLOAD_TOO_LARGE");

        try
        {
            using var _ = JsonDocument.Parse(configJson);
        }
        catch (JsonException)
        {
            return (false, 0, "INVALID_JSON");
        }

        lock (_sync)
        {
            var path = SafePath(tenantId, key);
            var bucket = LoadBucket(path);
            var current = bucket.Revisions.Count > 0 ? bucket.Revisions[^1].Revision : 0;

            if (expectedRevision != current)
                return (false, current, $"REVISION_CONFLICT:{expectedRevision}!={current}");

            var next = current + 1;
            bucket.Revisions.Add(new ConfigRevision(next, author, note, DateTime.UtcNow.ToString("O"), configJson));
            bucket.LastValidJson = configJson;
            SaveBucket(path, bucket);
            return (true, next, string.Empty);
        }
    }

    public string? LoadLatestValid(string tenantId, string key)
    {
        lock (_sync)
        {
            var bucket = LoadBucket(SafePath(tenantId, key));
            return bucket.LastValidJson;
        }
    }

    public IReadOnlyList<ConfigRevision> GetHistory(string tenantId, string key)
    {
        lock (_sync)
        {
            return LoadBucket(SafePath(tenantId, key)).Revisions.AsReadOnly();
        }
    }

    public bool ExportToFile(string tenantId, string key, string targetFile)
    {
        var json = LoadLatestValid(tenantId, key);
        if (json is null) return false;
        File.WriteAllText(targetFile, json, Encoding.UTF8);
        return true;
    }

    public (bool Ok, int Revision, string Error) ImportFromFile(string tenantId, string key, string sourceFile, int expectedRevision, string author)
    {
        if (!File.Exists(sourceFile)) return (false, 0, "FILE_NOT_FOUND");
        var json = File.ReadAllText(sourceFile, Encoding.UTF8);
        return SaveRevision(tenantId, key, json, expectedRevision, author, "Imported from JSON file");
    }
}
