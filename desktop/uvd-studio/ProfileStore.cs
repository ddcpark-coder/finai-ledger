// UVD V4.1 RC02 — Windows standalone ProfileStore with atomic DPAPI persistence,
// unlimited profiles, revision history + OCC, .uvdprofile import/export, and
// cross-machine AES-256-GCM portable backups via PortableConfigBackup.

using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace FinAI.UvdStudio;

public sealed class UvdProfileEntry
{
    public string Id { get; set; } = string.Empty;
    public string Name { get; set; } = string.Empty;
    public string TenantId { get; set; } = "demo-company-1";
    public string OwnerUserId { get; set; } = "local-desktop-user";
    public string Layer { get; set; } = "user";
    public int Revision { get; set; } = 1;
    public bool IsDefault { get; set; }
    public string UpdatedAtUtc { get; set; } = DateTime.UtcNow.ToString("O");
    public string PayloadJson { get; set; } = "{}";
    public List<ConfigRevision> History { get; set; } = new();
}

public sealed class ProfileStore
{
    private readonly string _storePath;
    private readonly string _backupPath;
    private readonly object _sync = new();

    private sealed class Catalog
    {
        public Dictionary<string, UvdProfileEntry> Profiles { get; set; } = new(StringComparer.Ordinal);
        public string? ActiveProfileId { get; set; }
    }

    public ProfileStore(string? customRoot = null)
    {
        var dir = customRoot ?? Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "Profiles");
        Directory.CreateDirectory(dir);
        _storePath = Path.Combine(dir, "profiles.dpapi.bin");
        _backupPath = Path.Combine(dir, "profiles.last-valid.dpapi.bin");
    }

    private Catalog LoadCatalog()
    {
        foreach (var path in new[] { _storePath, _backupPath })
        {
            if (!File.Exists(path)) continue;
            try
            {
                var plain = ProtectedData.Unprotect(File.ReadAllBytes(path), null, DataProtectionScope.CurrentUser);
                var cat = JsonSerializer.Deserialize<Catalog>(plain);
                if (cat is not null && cat.Profiles.Count > 0) return cat;
            }
            catch
            {
                // Try backup file on corruption.
            }
        }
        return EnsureSeeded(new Catalog());
    }

    private static Catalog EnsureSeeded(Catalog cat)
    {
        if (cat.Profiles.Count > 0) return cat;
        var id = "prof-default";
        var now = DateTime.UtcNow.ToString("O");
        var starterJson = "{\"schemaVersion\":\"4.1.0\",\"title\":\"Privzeti profil\",\"theme\":\"dark\",\"locale\":\"sl\"}";
        cat.Profiles[id] = new UvdProfileEntry
        {
            Id = id,
            Name = "Privzeti profil",
            Revision = 1,
            IsDefault = true,
            UpdatedAtUtc = now,
            PayloadJson = starterJson,
            History = { new ConfigRevision(1, "system", "Začetni profil RC02", now, starterJson) },
        };
        cat.ActiveProfileId = id;
        return cat;
    }

    private void SaveAtomic(Catalog cat)
    {
        var plain = JsonSerializer.SerializeToUtf8Bytes(cat);
        var cipher = ProtectedData.Protect(plain, null, DataProtectionScope.CurrentUser);
        var tmp = _storePath + ".tmp";
        File.WriteAllBytes(tmp, cipher);
        File.Move(tmp, _storePath, overwrite: true);
        File.WriteAllBytes(_backupPath, cipher);
    }

    public IReadOnlyList<UvdProfileEntry> ListProfiles(string tenantId, string userId)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            return cat.Profiles.Values
                .Where(p => p.TenantId == tenantId && (p.Layer != "user" || p.OwnerUserId == userId))
                .OrderByDescending(p => p.IsDefault)
                .ThenBy(p => p.Name, StringComparer.OrdinalIgnoreCase)
                .ToList();
        }
    }

    public UvdProfileEntry GetActive(string tenantId, string userId)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            if (cat.ActiveProfileId is not null && cat.Profiles.TryGetValue(cat.ActiveProfileId, out var active) && active.TenantId == tenantId)
                return active;
            var fallback = cat.Profiles.Values.First(p => p.TenantId == tenantId);
            cat.ActiveProfileId = fallback.Id;
            SaveAtomic(cat);
            return fallback;
        }
    }

    public UvdProfileEntry CreateProfile(string tenantId, string userId, string name, string payloadJson)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            var id = $"prof-{DateTime.UtcNow:yyyyMMddHHmmssfff}-{Guid.NewGuid().ToString("N")[..4]}";
            var now = DateTime.UtcNow.ToString("O");
            var entry = new UvdProfileEntry
            {
                Id = id,
                Name = string.IsNullOrWhiteSpace(name) ? "Nov profil" : name.Trim(),
                TenantId = tenantId,
                OwnerUserId = userId,
                Layer = "user",
                Revision = 1,
                UpdatedAtUtc = now,
                PayloadJson = payloadJson,
                History = { new ConfigRevision(1, userId, "Nov profil", now, payloadJson) },
            };
            cat.Profiles[id] = entry;
            cat.ActiveProfileId = id;
            SaveAtomic(cat);
            return entry;
        }
    }

    public (bool Ok, string Error, UvdProfileEntry? Entry) SaveProfile(string tenantId, string userId, string profileId, string payloadJson, int expectedRevision, string note = "Shranjeno")
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            if (!cat.Profiles.TryGetValue(profileId, out var entry)) return (false, "PROFILE_NOT_FOUND", null);
            if (entry.TenantId != tenantId || (entry.Layer == "user" && entry.OwnerUserId != userId))
                return (false, "ISOLATION_VIOLATION", null);
            if (entry.Revision != expectedRevision)
                return (false, $"REVISION_CONFLICT:{expectedRevision}!={entry.Revision}", entry);

            var next = entry.Revision + 1;
            var now = DateTime.UtcNow.ToString("O");
            entry.Revision = next;
            entry.UpdatedAtUtc = now;
            entry.PayloadJson = payloadJson;
            entry.History.Add(new ConfigRevision(next, userId, note, now, payloadJson));
            cat.ActiveProfileId = profileId;
            SaveAtomic(cat);
            return (true, string.Empty, entry);
        }
    }

    public UvdProfileEntry? DuplicateProfile(string tenantId, string userId, string profileId)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            if (!cat.Profiles.TryGetValue(profileId, out var src) || src.TenantId != tenantId) return null;
            return CreateProfile(tenantId, userId, $"{src.Name} (kopija)", src.PayloadJson);
        }
    }

    public bool SetDefault(string tenantId, string userId, string profileId)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            if (!cat.Profiles.TryGetValue(profileId, out var target) || target.TenantId != tenantId) return false;
            foreach (var p in cat.Profiles.Values.Where(x => x.TenantId == tenantId && x.OwnerUserId == userId))
                p.IsDefault = p.Id == profileId;
            SaveAtomic(cat);
            return true;
        }
    }

    public bool DeleteProfile(string tenantId, string userId, string profileId)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            var visible = cat.Profiles.Values.Where(x => x.TenantId == tenantId && x.OwnerUserId == userId).ToList();
            if (visible.Count <= 1) return false;
            if (!cat.Profiles.Remove(profileId)) return false;
            if (cat.ActiveProfileId == profileId)
                cat.ActiveProfileId = visible.First(x => x.Id != profileId).Id;
            SaveAtomic(cat);
            return true;
        }
    }

    public void ExportProfileFile(string tenantId, string profileId, string targetPath)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            if (!cat.Profiles.TryGetValue(profileId, out var entry) || entry.TenantId != tenantId)
                throw new InvalidOperationException("Profil ni najden.");
            var envelope = new
            {
                format = "uvd-profile-v1",
                schemaVersion = "4.1.0",
                exportedAt = DateTime.UtcNow.ToString("O"),
                profile = new { name = entry.Name, layer = entry.Layer, sourceRevision = entry.Revision, payloadJson = entry.PayloadJson },
            };
            File.WriteAllText(targetPath, JsonSerializer.Serialize(envelope, new JsonSerializerOptions { WriteIndented = true }), Encoding.UTF8);
        }
    }

    public (bool Ok, string Error, UvdProfileEntry? Entry) ImportProfileFile(string tenantId, string userId, string sourcePath)
    {
        if (!File.Exists(sourcePath)) return (false, "FILE_NOT_FOUND", null);
        var raw = File.ReadAllText(sourcePath, Encoding.UTF8);
        if (Encoding.UTF8.GetByteCount(raw) > 524_288) return (false, "PAYLOAD_TOO_LARGE", null);
        try
        {
            using var doc = JsonDocument.Parse(raw);
            if (doc.RootElement.TryGetProperty("profile", out var profEl) &&
                profEl.TryGetProperty("payloadJson", out var pj))
            {
                var name = profEl.TryGetProperty("name", out var nEl) ? nEl.GetString() ?? "Uvožen profil" : "Uvožen profil";
                return (true, string.Empty, CreateProfile(tenantId, userId, name, pj.GetString() ?? "{}"));
            }
            // RC01 compatibility: raw LayoutNode JSON
            return (true, string.Empty, CreateProfile(tenantId, userId, "Uvožen RC01 profil", raw));
        }
        catch (JsonException)
        {
            return (false, "INVALID_JSON", null);
        }
    }

    public void ExportEncryptedPortableBackup(string tenantId, string profileId, string targetPath, string passphrase)
    {
        lock (_sync)
        {
            var cat = LoadCatalog();
            if (!cat.Profiles.TryGetValue(profileId, out var entry) || entry.TenantId != tenantId)
                throw new InvalidOperationException("Profil ni najden.");
            var encrypted = PortableConfigBackup.EncryptBackup(entry.PayloadJson, passphrase);
            File.WriteAllText(targetPath, encrypted, Encoding.UTF8);
        }
    }
}
