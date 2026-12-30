// RC08 — durable DPAPI personal profiles, scoped active selection, revision recovery.
// This store cannot grant a FinAI role or publish system profiles.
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
    private readonly string _lockPath;
    private const int MaxPayload = 262_144;
    private const int MaxCatalog = 64 * 1024 * 1024;

    private sealed class Catalog
    {
        public Catalog() { }
        public Dictionary<string, UvdProfileEntry> Profiles { get; set; } = new(StringComparer.Ordinal);
        // Keep legacy RC02 field for a safe, owner-checked migration.
        public string? ActiveProfileId { get; set; }
        public Dictionary<string, string> ActiveByScope { get; set; } = new(StringComparer.Ordinal);
    }

    public ProfileStore(string? customRoot = null)
    {
        var dir = Path.GetFullPath(customRoot ?? Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "e-integrator", "UvdStudio", "Profiles"));
        Directory.CreateDirectory(dir);
        _storePath = Path.Combine(dir, "profiles.dpapi.bin");
        _backupPath = Path.Combine(dir, "profiles.last-valid.dpapi.bin");
        _lockPath = Path.Combine(dir, "profiles.lock");
    }

    // FileShare.None is a cross-instance Windows lock. Do not delete the lock file:
    // replacing its filename would allow two instances to lock different files.
    private FileStream AcquireLock()
    {
        for (var attempt = 0; ; attempt++)
        {
            try { return new FileStream(_lockPath, FileMode.OpenOrCreate, FileAccess.ReadWrite, FileShare.None); }
            catch (IOException) when (attempt < 50) { System.Threading.Thread.Sleep(50); }
        }
    }

    private static string ScopeKey(string tenant, string user)
    {
        if (string.IsNullOrWhiteSpace(tenant) || string.IsNullOrWhiteSpace(user))
            throw new ArgumentException("Potreben je lokalni obseg podjetja in uporabnika.");
        return JsonSerializer.Serialize(new[] { tenant, user });
    }

    private static bool Owns(UvdProfileEntry p, string tenant, string user) =>
        p.Layer == "user" && p.TenantId == tenant && p.OwnerUserId == user;

    private static bool ValidPayload(string json)
    {
        if (json is null || Encoding.UTF8.GetByteCount(json) > MaxPayload) return false;
        try
        {
            using var doc = JsonDocument.Parse(json);
            return doc.RootElement.ValueKind == JsonValueKind.Object;
        }
        catch (JsonException) { return false; }
    }

    private static Catalog? ReadCatalog(string path)
    {
        if (!File.Exists(path)) return null;
        try
        {
            if (new FileInfo(path).Length > MaxCatalog) return null;
            var plain = ProtectedData.Unprotect(File.ReadAllBytes(path), null, DataProtectionScope.CurrentUser);
            var cat = JsonSerializer.Deserialize<Catalog>(plain);
            if (cat?.Profiles is null || cat.ActiveByScope is null) return null;
            foreach (var (id, p) in cat.Profiles)
            {
                if (p is null || p.Id != id || string.IsNullOrWhiteSpace(id) ||
                    string.IsNullOrWhiteSpace(p.TenantId) || string.IsNullOrWhiteSpace(p.OwnerUserId) ||
                    p.Revision < 1 || p.History is null || p.History.Count != p.Revision ||
                    !ValidPayload(p.PayloadJson)) return null;
                for (var i = 0; i < p.History.Count; i++)
                {
                    if (p.History[i] is null || p.History[i].Revision != i + 1 ||
                        !ValidPayload(p.History[i].Json)) return null;
                }
                if (p.History[^1].Json != p.PayloadJson) return null;
            }
            return cat;
        }
        catch (Exception ex) when (ex is IOException or CryptographicException or JsonException or UnauthorizedAccessException)
        { return null; }
    }

    private Catalog LoadCatalog()
    {
        var cat = ReadCatalog(_storePath) ?? ReadCatalog(_backupPath);
        if (cat is not null) return cat;
        if (File.Exists(_storePath) || File.Exists(_backupPath))
            throw new InvalidDataException("Poškodovana hramba profilov; varnostna kopija ni veljavna. Podatki niso prepisani.");
        return new Catalog();
    }

    private static void WriteAtomic(string path, byte[] bytes)
    {
        var tmp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            using (var stream = new FileStream(tmp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
            {
                stream.Write(bytes);
                stream.Flush(flushToDisk: true);
            }
            File.Move(tmp, path, overwrite: true);
        }
        finally { if (File.Exists(tmp)) File.Delete(tmp); }
    }

    private void SaveAtomic(Catalog cat)
    {
        var plain = JsonSerializer.SerializeToUtf8Bytes(cat);
        if (plain.Length >= MaxCatalog - 4096) throw new InvalidDataException("Katalog profilov je prevelik.");
        var cipher = ProtectedData.Protect(plain, null, DataProtectionScope.CurrentUser);
        // Preserve the previous VALID snapshot before committing. Never overwrite
        // a good recovery file with a corrupted primary.
        if (ReadCatalog(_storePath) is not null)
            WriteAtomic(_backupPath, File.ReadAllBytes(_storePath));
        WriteAtomic(_storePath, cipher);
    }

    private static UvdProfileEntry NewEntry(string tenant, string user, string name, string json, bool isDefault = false)
    {
        if (!ValidPayload(json)) throw new InvalidDataException("Neveljavna JSON konfiguracija profila.");
        var now = DateTime.UtcNow.ToString("O");
        return new UvdProfileEntry
        {
            Id = "prof-" + Guid.NewGuid().ToString("N"), Name = string.IsNullOrWhiteSpace(name) ? "Nov profil" : name.Trim(),
            TenantId = tenant, OwnerUserId = user, Layer = "user", IsDefault = isDefault,
            UpdatedAtUtc = now, PayloadJson = json,
            History = { new ConfigRevision(1, user, "Nov profil", now, json) },
        };
    }

    // Existing legacy personal profiles stay available only to their exact owner.
    // A tenant or user with no profile receives its own persisted starter.
    private UvdProfileEntry EnsureActive(Catalog cat, string tenant, string user)
    {
        var key = ScopeKey(tenant, user);
        if (cat.ActiveByScope.TryGetValue(key, out var saved) &&
            cat.Profiles.TryGetValue(saved, out var current) && Owns(current, tenant, user)) return current;
        var active = cat.ActiveProfileId is not null && cat.Profiles.TryGetValue(cat.ActiveProfileId, out var legacy) &&
            Owns(legacy, tenant, user) ? legacy :
            cat.Profiles.Values.Where(p => Owns(p, tenant, user)).OrderByDescending(p => p.IsDefault).ThenBy(p => p.Id, StringComparer.Ordinal).FirstOrDefault();
        if (active is null)
        {
            active = NewEntry(tenant, user, "Privzeti profil",
                """{"schemaVersion":"4.1.0","theme":"dark","locale":"sl","density":"comfortable"}""", true);
            cat.Profiles.Add(active.Id, active);
        }
        cat.ActiveByScope[key] = active.Id;
        SaveAtomic(cat);
        return active;
    }

    public IReadOnlyList<UvdProfileEntry> ListProfiles(string tenantId, string userId)
    {
        using var guard = AcquireLock();
        var cat = LoadCatalog();
        EnsureActive(cat, tenantId, userId);
        return cat.Profiles.Values.Where(p => Owns(p, tenantId, userId))
            .OrderByDescending(p => p.IsDefault).ThenBy(p => p.Name, StringComparer.OrdinalIgnoreCase).ToList();
    }

    public UvdProfileEntry GetActive(string tenantId, string userId)
    {
        using var guard = AcquireLock();
        return EnsureActive(LoadCatalog(), tenantId, userId);
    }

    public bool SetActive(string tenantId, string userId, string profileId)
    {
        using var guard = AcquireLock();
        var key = ScopeKey(tenantId, userId);
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var profile) || !Owns(profile, tenantId, userId)) return false;
        cat.ActiveByScope[key] = profileId;
        SaveAtomic(cat);
        return true;
    }

    public UvdProfileEntry CreateProfile(string tenantId, string userId, string name, string payloadJson)
    {
        using var guard = AcquireLock();
        var key = ScopeKey(tenantId, userId);
        var cat = LoadCatalog();
        var entry = NewEntry(tenantId, userId, name, payloadJson, !cat.Profiles.Values.Any(p => Owns(p, tenantId, userId)));
        cat.Profiles.Add(entry.Id, entry);
        cat.ActiveByScope[key] = entry.Id;
        SaveAtomic(cat);
        return entry;
    }

    public (bool Ok, string Error, UvdProfileEntry? Entry) SaveProfile(string tenantId, string userId, string profileId, string payloadJson, int expectedRevision, string note = "Shranjeno")
    {
        if (!ValidPayload(payloadJson)) return (false, "INVALID_PAYLOAD", null);
        using var guard = AcquireLock();
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var entry) || !Owns(entry, tenantId, userId))
            return (false, "PROFILE_NOT_FOUND_OR_DENIED", null);
        if (entry.Revision != expectedRevision) return (false, "REVISION_CONFLICT", entry);
        AppendRevision(entry, userId, payloadJson, note);
        SaveAtomic(cat);
        return (true, string.Empty, entry);
    }

    private static void AppendRevision(UvdProfileEntry p, string user, string payload, string note)
    {
        p.Revision++;
        p.UpdatedAtUtc = DateTime.UtcNow.ToString("O");
        p.PayloadJson = payload;
        p.History.Add(new ConfigRevision(p.Revision, user, note, p.UpdatedAtUtc, payload));
    }

    public (bool Ok, string Error, UvdProfileEntry? Entry) RestoreRevision(string tenantId, string userId, string profileId, int sourceRevision, int expectedRevision)
    {
        using var guard = AcquireLock();
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var entry) || !Owns(entry, tenantId, userId))
            return (false, "PROFILE_NOT_FOUND_OR_DENIED", null);
        if (entry.Revision != expectedRevision) return (false, "REVISION_CONFLICT", entry);
        if (sourceRevision < 1 || sourceRevision > entry.Revision) return (false, "REVISION_NOT_FOUND", null);
        AppendRevision(entry, userId, entry.History[sourceRevision - 1].Json, $"Obnova rev. {sourceRevision}");
        SaveAtomic(cat);
        return (true, string.Empty, entry);
    }

    public UvdProfileEntry? DuplicateProfile(string tenantId, string userId, string profileId)
    {
        using var guard = AcquireLock();
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var src) || !Owns(src, tenantId, userId)) return null;
        var copy = NewEntry(tenantId, userId, src.Name + " (kopija)", src.PayloadJson);
        cat.Profiles.Add(copy.Id, copy);
        cat.ActiveByScope[ScopeKey(tenantId, userId)] = copy.Id;
        SaveAtomic(cat);
        return copy;
    }

    public bool SetDefault(string tenantId, string userId, string profileId)
    {
        using var guard = AcquireLock();
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var target) || !Owns(target, tenantId, userId)) return false;
        foreach (var p in cat.Profiles.Values.Where(x => Owns(x, tenantId, userId))) p.IsDefault = p.Id == profileId;
        SaveAtomic(cat);
        return true;
    }

    public bool DeleteProfile(string tenantId, string userId, string profileId)
    {
        using var guard = AcquireLock();
        var key = ScopeKey(tenantId, userId);
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var target) || !Owns(target, tenantId, userId)) return false;
        var remaining = cat.Profiles.Values.Where(p => Owns(p, tenantId, userId) && p.Id != profileId)
            .OrderByDescending(p => p.IsDefault).ThenBy(p => p.Id, StringComparer.Ordinal).ToList();
        if (remaining.Count == 0) return false;
        cat.Profiles.Remove(profileId);
        if (target.IsDefault) remaining[0].IsDefault = true;
        if (cat.ActiveByScope.TryGetValue(key, out var active) && active == profileId)
            cat.ActiveByScope[key] = remaining[0].Id;
        SaveAtomic(cat);
        return true;
    }

    public void ExportProfileFile(string tenantId, string userId, string profileId, string targetPath)
    {
        using var guard = AcquireLock();
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var entry) || !Owns(entry, tenantId, userId))
            throw new InvalidOperationException("Profil ni najden.");
        var envelope = new
        {
            format = "uvd-profile-v1", schemaVersion = "4.1.0", exportedAt = DateTime.UtcNow.ToString("O"),
            profile = new { name = entry.Name, layer = entry.Layer, sourceRevision = entry.Revision, payloadJson = entry.PayloadJson },
        };
        WriteAtomic(targetPath, JsonSerializer.SerializeToUtf8Bytes(envelope, new JsonSerializerOptions { WriteIndented = true }));
    }

    public (bool Ok, string Error, UvdProfileEntry? Entry) ImportProfileFile(string tenantId, string userId, string sourcePath)
    {
        if (!File.Exists(sourcePath)) return (false, "FILE_NOT_FOUND", null);
        if (new FileInfo(sourcePath).Length > 524_288) return (false, "PAYLOAD_TOO_LARGE", null);
        var raw = File.ReadAllText(sourcePath, Encoding.UTF8);
        try
        {
            using var doc = JsonDocument.Parse(raw);
            var root = doc.RootElement;
            if (root.ValueKind != JsonValueKind.Object) return (false, "INVALID_JSON", null);
            if (root.TryGetProperty("format", out var format))
            {
                if (format.ValueKind != JsonValueKind.String || format.GetString() != "uvd-profile-v1" ||
                    !root.TryGetProperty("schemaVersion", out var schema) || schema.ValueKind != JsonValueKind.String || schema.GetString() != "4.1.0" ||
                    !root.TryGetProperty("profile", out var prof) || prof.ValueKind != JsonValueKind.Object)
                    return (false, "UNSUPPORTED_FORMAT", null);
                if (!prof.TryGetProperty("payloadJson", out var payload) || payload.ValueKind != JsonValueKind.String ||
                    !ValidPayload(payload.GetString()!))
                    return (false, "INVALID_PAYLOAD", null);
                var name = prof.TryGetProperty("name", out var n) && n.ValueKind == JsonValueKind.String ? n.GetString()! : "Uvožen profil";
                // Imported scope/layer is never trusted or copied.
                return (true, string.Empty, CreateProfile(tenantId, userId, name, payload.GetString()!));
            }
            // RC01 compatibility: only legacy versioned layout object.
            if (!root.TryGetProperty("schemaVersion", out var legacySchema) || legacySchema.ValueKind != JsonValueKind.String ||
                legacySchema.GetString() != "4.1.0" || !ValidPayload(raw)) return (false, "UNSUPPORTED_FORMAT", null);
            return (true, string.Empty, CreateProfile(tenantId, userId, "Uvožen RC01 profil", raw));
        }
        catch (JsonException) { return (false, "INVALID_JSON", null); }
    }

    public void ExportEncryptedPortableBackup(string tenantId, string userId, string profileId, string targetPath, string passphrase)
    {
        using var guard = AcquireLock();
        var cat = LoadCatalog();
        if (!cat.Profiles.TryGetValue(profileId, out var entry) || !Owns(entry, tenantId, userId))
            throw new InvalidOperationException("Profil ni najden.");
        WriteAtomic(targetPath, Encoding.UTF8.GetBytes(PortableConfigBackup.EncryptBackup(entry.PayloadJson, passphrase)));
    }
}
