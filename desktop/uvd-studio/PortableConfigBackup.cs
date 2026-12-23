// UVD V4.1 RC01 — Portable cross-machine encrypted configuration backup & recovery.
// Uses AES-256-GCM + PBKDF2-SHA256 (310,000 iterations) with user-provided passphrase.
// Unlike Windows DPAPI CurrentUser, this archive can be safely restored on another computer.
// Passphrase is never stored on disk or sent to WebView2/JavaScript.

using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace FinAI.UvdStudio;

public sealed record PortableBackupEnvelope(
    string Format,
    int Iterations,
    string SaltBase64,
    string NonceBase64,
    string TagBase64,
    string CipherBase64);

public static class PortableConfigBackup
{
    public const string FormatId = "finai-uvd-backup-aes256gcm-v1";
    public const int DefaultIterations = 310_000;
    public const int MinPassphraseLength = 12;

    public static string EncryptBackup(string configJson, string passphrase)
    {
        if (string.IsNullOrWhiteSpace(configJson))
            throw new ArgumentException("Konfiguracija je prazna.", nameof(configJson));
        if (string.IsNullOrEmpty(passphrase) || passphrase.Length < MinPassphraseLength)
            throw new ArgumentException($"Geslo mora imeti vsaj {MinPassphraseLength} znakov.", nameof(passphrase));

        var salt = RandomNumberGenerator.GetBytes(16);
        var nonce = RandomNumberGenerator.GetBytes(12);
        var key = Rfc2898DeriveBytes.Pbkdf2(
            Encoding.UTF8.GetBytes(passphrase),
            salt,
            DefaultIterations,
            HashAlgorithmName.SHA256,
            32);

        try
        {
            var plain = Encoding.UTF8.GetBytes(configJson);
            var cipher = new byte[plain.Length];
            var tag = new byte[16];
            using var aes = new AesGcm(key, 16);
            aes.Encrypt(nonce, plain, cipher, tag);

            var envelope = new PortableBackupEnvelope(
                FormatId,
                DefaultIterations,
                Convert.ToBase64String(salt),
                Convert.ToBase64String(nonce),
                Convert.ToBase64String(tag),
                Convert.ToBase64String(cipher));
            return JsonSerializer.Serialize(envelope, new JsonSerializerOptions { WriteIndented = true });
        }
        finally
        {
            CryptographicOperations.ZeroMemory(key);
        }
    }

    public static string DecryptBackup(string envelopeJson, string passphrase)
    {
        var envelope = JsonSerializer.Deserialize<PortableBackupEnvelope>(envelopeJson)
            ?? throw new InvalidDataException("Neveljavna varnostna kopija.");
        if (!string.Equals(envelope.Format, FormatId, StringComparison.Ordinal))
            throw new InvalidDataException($"Nepodprt format varnostne kopije: {envelope.Format}");
        if (envelope.Iterations < 100_000 || envelope.Iterations > 1_000_000)
            throw new InvalidDataException("Neveljavno število PBKDF2 iteracij.");

        var salt = Convert.FromBase64String(envelope.SaltBase64);
        var nonce = Convert.FromBase64String(envelope.NonceBase64);
        var tag = Convert.FromBase64String(envelope.TagBase64);
        var cipher = Convert.FromBase64String(envelope.CipherBase64);

        var key = Rfc2898DeriveBytes.Pbkdf2(
            Encoding.UTF8.GetBytes(passphrase),
            salt,
            envelope.Iterations,
            HashAlgorithmName.SHA256,
            32);

        try
        {
            var plain = new byte[cipher.Length];
            using var aes = new AesGcm(key, 16);
            aes.Decrypt(nonce, cipher, tag, plain);
            return Encoding.UTF8.GetString(plain);
        }
        finally
        {
            CryptographicOperations.ZeroMemory(key);
        }
    }
}
