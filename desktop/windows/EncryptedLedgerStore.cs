using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Security.Cryptography;
using System.Text;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

/// <summary>
/// OFFLINE-02C encrypted test-only ledger, physically separate from legacy
/// plaintext journal sandbox and DPAPI draft database. No UI or network API.
/// Every SQL connection requires a locally DPAPI-protected random database key.
/// Uses SQLite3 Multiple Ciphers, never stock unencrypted SQLite.
/// </summary>
internal sealed partial class EncryptedLedgerStore : IDisposable
{
    internal sealed record Line(string Account, long DebitCents, long CreditCents);

    internal sealed class Session
    {
        internal EncryptedLedgerStore Owner { get; }
        internal string UserId { get; }
        internal DateTimeOffset ExpiresAtUtc { get; }
        internal bool Revoked { get; private set; }
        internal Session(EncryptedLedgerStore owner, string userId)
        {
            Owner = owner;
            UserId = userId;
            ExpiresAtUtc = DateTimeOffset.UtcNow.AddMinutes(15);
        }
        public void Revoke() => Revoked = true;
        internal bool IsActive => !Revoked && DateTimeOffset.UtcNow < ExpiresAtUtc;
    }

    private static readonly byte[] Entropy =
        "e-integrator.offline.ledger.key.v1"u8.ToArray();
    private const int PasswordRounds = 600_000;
    private const int MaxEntries = 100;
    private readonly string databasePath;
    private readonly FileStream exclusiveLock;
    private byte[] databaseKey;
    private bool disposed;

    private EncryptedLedgerStore(string directory)
    {
        var root = Path.GetFullPath(directory);
        databasePath = Path.Combine(root, "secure-ledger.db");
        var keyPath = Path.Combine(root, "secure-ledger.key");
        if (!File.Exists(databasePath) || !File.Exists(keyPath))
            throw new InvalidOperationException("Encrypted database/key pair is missing: fail closed");

        // One local process at a time until multi-process migration safety is audited.
        exclusiveLock = new FileStream(Path.Combine(root, "secure-ledger.lock"),
            FileMode.OpenOrCreate, FileAccess.ReadWrite, FileShare.None);
        try
        {
            var wrapped = File.ReadAllBytes(keyPath);
            databaseKey = ProtectedData.Unprotect(wrapped, Entropy,
                DataProtectionScope.CurrentUser);
            if (databaseKey.Length != 32)
                throw new CryptographicException("Invalid protected database key length");
            using var db = OpenDb();
            using var cmd = db.CreateCommand();
            cmd.CommandText = "SELECT value FROM ledger_meta WHERE name='schema_version';";
            if ((string?)cmd.ExecuteScalar() != "1")
                throw new InvalidDataException("Unsupported encrypted ledger schema");
            if (!VerifyEncryptedFileHeader())
                throw new InvalidDataException("Plaintext database is forbidden");
        }
        catch
        {
            CryptographicOperations.ZeroMemory(databaseKey ?? Array.Empty<byte>());
            exclusiveLock.Dispose();
            throw;
        }
    }

    /// <summary>
    /// Create only in a new, empty private directory. Never migrate/open the
    /// unencrypted journal-sandbox.db or legacy draft database implicitly.
    /// Key material is never persisted in plaintext or supplied by JavaScript.
    /// </summary>
    public static EncryptedLedgerStore CreateNew(string directory,
                                                 string adminLogin, string adminPassphrase)
    {
        ValidatePassword(adminPassphrase);
        var login = NormalizeLogin(adminLogin);
        var root = Path.GetFullPath(directory);
        if (Directory.Exists(root) && Directory.EnumerateFileSystemEntries(root).Any())
            throw new IOException("Encrypted ledger requires an empty directory");
        Directory.CreateDirectory(root);
        var dbPath = Path.Combine(root, "secure-ledger.db");
        var keyPath = Path.Combine(root, "secure-ledger.key");
        var key = RandomNumberGenerator.GetBytes(32);
        try
        {
            var wrapped = ProtectedData.Protect(key, Entropy, DataProtectionScope.CurrentUser);
            using (var writer = new FileStream(keyPath, FileMode.CreateNew,
                FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
            {
                writer.Write(wrapped);
                writer.Flush(flushToDisk: true);
            }

            // Initialize before reopening through the strict version gate.
            SQLitePCL.Batteries_V2.Init();
            using (var db = OpenDbAt(dbPath, key, create: true))
            using (var cmd = db.CreateCommand())
            {
                cmd.CommandText = """
                    CREATE TABLE ledger_meta(name TEXT NOT NULL PRIMARY KEY,value TEXT NOT NULL);
                    INSERT INTO ledger_meta(name,value) VALUES('schema_version','1');
                    CREATE TABLE local_users (
                      user_id TEXT PRIMARY KEY NOT NULL,
                      login TEXT NOT NULL UNIQUE,
                      salt BLOB NOT NULL,
                      password_hash BLOB NOT NULL
                    );
                    CREATE TABLE companies (
                      company_id TEXT PRIMARY KEY NOT NULL,
                      label TEXT NOT NULL
                    );
                    CREATE TABLE memberships (
                      user_id TEXT NOT NULL,
                      company_id TEXT NOT NULL,
                      role TEXT NOT NULL CHECK(role IN ('admin','accountant','viewer')),
                      PRIMARY KEY(user_id,company_id),
                      FOREIGN KEY(user_id) REFERENCES local_users(user_id) ON DELETE RESTRICT,
                      FOREIGN KEY(company_id) REFERENCES companies(company_id) ON DELETE RESTRICT
                    );
                    CREATE TABLE accounts (
                      company_id TEXT NOT NULL,
                      code TEXT NOT NULL,
                      PRIMARY KEY(company_id,code),
                      FOREIGN KEY(company_id) REFERENCES companies(company_id) ON DELETE RESTRICT
                    );
                    CREATE TABLE journals (
                      journal_id TEXT NOT NULL PRIMARY KEY,
                      company_id TEXT NOT NULL,
                      actor_user_id TEXT NOT NULL,
                      idempotency_key TEXT NOT NULL,
                      memo TEXT NOT NULL,
                      created_utc TEXT NOT NULL,
                      sealed INTEGER NOT NULL DEFAULT 0 CHECK(sealed IN (0,1)),
                      UNIQUE(company_id,journal_id),
                      UNIQUE(company_id,idempotency_key),
                      FOREIGN KEY(company_id) REFERENCES companies(company_id) ON DELETE RESTRICT,
                      FOREIGN KEY(actor_user_id,company_id)
                        REFERENCES memberships(user_id,company_id) ON DELETE RESTRICT
                    );
                    CREATE TABLE journal_lines (
                      company_id TEXT NOT NULL,
                      journal_id TEXT NOT NULL,
                      line_no INTEGER NOT NULL,
                      account_code TEXT NOT NULL,
                      debit_cents INTEGER NOT NULL,
                      credit_cents INTEGER NOT NULL,
                      PRIMARY KEY(journal_id,line_no),
                      FOREIGN KEY(company_id,journal_id) REFERENCES journals(company_id,journal_id)
                        ON DELETE RESTRICT,
                      FOREIGN KEY(company_id,account_code) REFERENCES accounts(company_id,code)
                        ON DELETE RESTRICT,
                      CHECK(
                        (debit_cents>0 AND credit_cents=0)
                        OR (credit_cents>0 AND debit_cents=0)
                      )
                    );
                    CREATE TABLE audit_events (
                      event_id INTEGER PRIMARY KEY AUTOINCREMENT,
                      company_id TEXT NOT NULL,
                      actor_user_id TEXT NOT NULL,
                      action TEXT NOT NULL,
                      subject_id TEXT NOT NULL,
                      created_utc TEXT NOT NULL,
                      prev_mac TEXT NOT NULL,
                      chain_mac TEXT NOT NULL,
                      FOREIGN KEY(company_id) REFERENCES companies(company_id) ON DELETE RESTRICT
                    );
                    CREATE TRIGGER journals_no_delete BEFORE DELETE ON journals
                      BEGIN SELECT RAISE(ABORT,'sealed records cannot be deleted'); END;
                    CREATE TRIGGER journals_no_update BEFORE UPDATE ON journals
                    WHEN NOT (OLD.sealed=0 AND NEW.sealed=1
                      AND OLD.journal_id=NEW.journal_id
                      AND OLD.company_id=NEW.company_id
                      AND OLD.actor_user_id=NEW.actor_user_id
                      AND OLD.idempotency_key=NEW.idempotency_key
                      AND OLD.memo=NEW.memo AND OLD.created_utc=NEW.created_utc)
                      BEGIN SELECT RAISE(ABORT,'sealed records cannot be updated'); END;
                    CREATE TRIGGER lines_no_update BEFORE UPDATE ON journal_lines
                      BEGIN SELECT RAISE(ABORT,'posted lines cannot be updated'); END;
                    CREATE TRIGGER lines_no_delete BEFORE DELETE ON journal_lines
                      BEGIN SELECT RAISE(ABORT,'posted lines cannot be deleted'); END;
                    CREATE TRIGGER lines_no_append AFTER INSERT ON journal_lines
                    WHEN (SELECT sealed FROM journals WHERE journal_id=NEW.journal_id)<>0
                      BEGIN SELECT RAISE(ABORT,'cannot append a sealed journal'); END;
                    CREATE TRIGGER audit_no_update BEFORE UPDATE ON audit_events
                      BEGIN SELECT RAISE(ABORT,'audit is append only'); END;
                    CREATE TRIGGER audit_no_delete BEFORE DELETE ON audit_events
                      BEGIN SELECT RAISE(ABORT,'audit is append only'); END;
                    """;
                cmd.ExecuteNonQuery();
                var userId = Guid.NewGuid().ToString("D");
                var salt = RandomNumberGenerator.GetBytes(16);
                var hash = HashPassword(adminPassphrase, salt);
                try
                {
                    using var add = db.CreateCommand();
                    add.CommandText = """
                        INSERT INTO local_users(user_id,login,salt,password_hash)
                        VALUES($id,$login,$salt,$hash);
                        """;
                    add.Parameters.AddWithValue("$id", userId);
                    add.Parameters.AddWithValue("$login", login);
                    add.Parameters.AddWithValue("$salt", salt);
                    add.Parameters.AddWithValue("$hash", hash);
                    add.ExecuteNonQuery();
                }
                finally
                {
                    CryptographicOperations.ZeroMemory(hash);
                }
            }
        }
        finally
        {
            CryptographicOperations.ZeroMemory(key);
        }
        return new EncryptedLedgerStore(root);
    }

    public static EncryptedLedgerStore OpenExisting(string directory) =>
        new(directory);

    private SqliteConnection OpenDb()
    {
        if (disposed) throw new ObjectDisposedException(nameof(EncryptedLedgerStore));
        return OpenDbAt(databasePath, databaseKey);
    }

    private static SqliteConnection OpenDbAt(string path, byte[] key, bool create = false)
    {
        SQLitePCL.Batteries_V2.Init();
        var options = new SqliteConnectionStringBuilder
        {
            DataSource = path,
            Password = Convert.ToHexString(key),
            Mode = create ? SqliteOpenMode.ReadWriteCreate : SqliteOpenMode.ReadWrite,
            Pooling = false
        };
        var db = new SqliteConnection(options.ToString());
        db.Open();
        try
        {
            using var pragma = db.CreateCommand();
            // DELETE journal avoids persistent WAL copies; the cipher protects
            // database rollback journals too. No mmap or plaintext temp DB.
            pragma.CommandText = """
                PRAGMA journal_mode=DELETE;
                PRAGMA foreign_keys=ON;
                PRAGMA secure_delete=ON;
                PRAGMA trusted_schema=OFF;
                PRAGMA temp_store=MEMORY;
                PRAGMA mmap_size=0;
                PRAGMA encrypt_temp_db=ON;
                """;
            pragma.ExecuteNonQuery();
            using var version = db.CreateCommand();
            version.CommandText = "SELECT sqlite3mc_version();";
            if (version.ExecuteScalar() is not string cipherVersion ||
                string.IsNullOrWhiteSpace(cipherVersion))
                throw new InvalidOperationException("Expected SQLite3MC encryption provider");
            return db;
        }
        catch
        {
            db.Dispose();
            throw;
        }
    }

    private bool VerifyEncryptedFileHeader()
    {
        using var file = new FileStream(databasePath, FileMode.Open, FileAccess.Read,
            FileShare.ReadWrite);
        var header = new byte[16];
        if (file.Read(header) != header.Length) return false;
        return !header.AsSpan().SequenceEqual("SQLite format 3\0"u8);
    }

    private static string NormalizeLogin(string login)
    {
        if (string.IsNullOrWhiteSpace(login)) throw new ArgumentException("Login required");
        var canonical = login.Trim().ToLowerInvariant();
        if (canonical.Length is < 3 or > 60 ||
            !canonical.All(ch => char.IsAsciiLetterLower(ch) || char.IsDigit(ch) ||
                                 ch is '.' or '-' or '_'))
            throw new ArgumentException("Invalid local login");
        return canonical;
    }

    private static void ValidatePassword(string password)
    {
        if (password is null || password.Length < 16 || password.Length > 1024 ||
            string.IsNullOrWhiteSpace(password))
            throw new ArgumentException("Local passphrase must contain 16-1024 characters");
    }

    private static string ValidateUuid(string id)
    {
        if (!Guid.TryParseExact(id, "D", out var guid))
            throw new ArgumentException("Expected UUID identifier");
        return guid.ToString("D");
    }

    private static byte[] HashPassword(string passphrase, byte[] salt) =>
        Rfc2898DeriveBytes.Pbkdf2(passphrase, salt, PasswordRounds,
            HashAlgorithmName.SHA256, 32);

    public Session? Authenticate(string login, string password)
    {
        var canonical = NormalizeLogin(login);
        if (password is null) throw new ArgumentException("Password required");
        using var db = OpenDb();
        using var cmd = db.CreateCommand();
        cmd.CommandText = "SELECT user_id,salt,password_hash FROM local_users WHERE login=$login;";
        cmd.Parameters.AddWithValue("$login", canonical);
        using var reader = cmd.ExecuteReader();
        if (!reader.Read()) return null;
        var userId = reader.GetString(0);
        var salt = (byte[])reader[1];
        var expected = (byte[])reader[2];
        var actual = HashPassword(password, salt);
        try
        {
            return CryptographicOperations.FixedTimeEquals(actual, expected)
                ? new Session(this, userId) : null;
        }
        finally
        {
            CryptographicOperations.ZeroMemory(actual);
        }
    }

    private string RequireRole(SqliteConnection db, Session session, string companyId,
                               bool write)
    {
        companyId = ValidateUuid(companyId);
        if (session is null || !session.IsActive || disposed ||
            !ReferenceEquals(session.Owner, this))
            throw new UnauthorizedAccessException("Expired, revoked or invalid local session");
        using var cmd = db.CreateCommand();
        cmd.CommandText = """
            SELECT role FROM memberships
            WHERE company_id=$company AND user_id=$user;
            """;
        cmd.Parameters.AddWithValue("$company", companyId);
        cmd.Parameters.AddWithValue("$user", session.UserId);
        var role = cmd.ExecuteScalar() as string;
        if (role is null || (write && role == "viewer"))
            throw new UnauthorizedAccessException("Company access denied");
        return role;
    }

    public string CreateCompany(Session admin, string label)
    {
        if (string.IsNullOrWhiteSpace(label) || label.Length > 100)
            throw new ArgumentException("Invalid synthetic company");
        if (admin is null || !admin.IsActive || disposed ||
            !ReferenceEquals(admin.Owner, this))
            throw new UnauthorizedAccessException("Expired, revoked or invalid local session");
        var companyId = Guid.NewGuid().ToString("D");
        using var db = OpenDb();
        using var tx = db.BeginTransaction();
        using (var cmd = db.CreateCommand())
        {
            cmd.Transaction = tx;
            cmd.CommandText = "INSERT INTO companies(company_id,label) VALUES($id,$label);";
            cmd.Parameters.AddWithValue("$id", companyId);
            cmd.Parameters.AddWithValue("$label", label);
            cmd.ExecuteNonQuery();
        }
        using (var cmd = db.CreateCommand())
        {
            cmd.Transaction = tx;
            cmd.CommandText = """
                INSERT INTO memberships(user_id,company_id,role)
                VALUES($user,$company,'admin');
                """;
            cmd.Parameters.AddWithValue("$user", admin.UserId);
            cmd.Parameters.AddWithValue("$company", companyId);
            cmd.ExecuteNonQuery();
        }
        tx.Commit();
        return companyId;
    }

    public string AddUser(Session admin, string companyId, string login,
                          string passphrase, string role)
    {
        ValidatePassword(passphrase);
        var normalized = NormalizeLogin(login);
        if (role is not ("admin" or "accountant" or "viewer"))
            throw new ArgumentException("Unsupported user role");
        using var db = OpenDb();
        if (RequireRole(db, admin, companyId, write: true) != "admin")
            throw new UnauthorizedAccessException("Only local company admin can invite users");
        var userId = Guid.NewGuid().ToString("D");
        var salt = RandomNumberGenerator.GetBytes(16);
        var hash = HashPassword(passphrase, salt);
        try
        {
            using var tx = db.BeginTransaction();
            using (var add = db.CreateCommand())
            {
                add.Transaction = tx;
                add.CommandText = """
                    INSERT INTO local_users(user_id,login,salt,password_hash)
                    VALUES($user,$login,$salt,$hash);
                    """;
                add.Parameters.AddWithValue("$user", userId);
                add.Parameters.AddWithValue("$login", normalized);
                add.Parameters.AddWithValue("$salt", salt);
                add.Parameters.AddWithValue("$hash", hash);
                add.ExecuteNonQuery();
            }
            using (var grant = db.CreateCommand())
            {
                grant.Transaction = tx;
                grant.CommandText = """
                    INSERT INTO memberships(user_id,company_id,role)
                    VALUES($user,$company,$role);
                    """;
                grant.Parameters.AddWithValue("$user", userId);
                grant.Parameters.AddWithValue("$company", ValidateUuid(companyId));
                grant.Parameters.AddWithValue("$role", role);
                grant.ExecuteNonQuery();
            }
            tx.Commit();
            return userId;
        }
        finally
        {
            CryptographicOperations.ZeroMemory(hash);
        }
    }

    public void RegisterAccount(Session session, string companyId, string code)
    {
        if (code is null || code.Length is < 4 or > 6 || !code.All(char.IsDigit))
            throw new ArgumentException("Invalid test account number");
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: true);
        using var cmd = db.CreateCommand();
        cmd.CommandText = "INSERT INTO accounts(company_id,code) VALUES($company,$code);";
        cmd.Parameters.AddWithValue("$company", ValidateUuid(companyId));
        cmd.Parameters.AddWithValue("$code", code);
        cmd.ExecuteNonQuery();
    }

    /// <summary>
    /// QA-only idempotent setup for the native encrypted ledger preview.
    /// Fixed synthetic chart of accounts. No network, WebView2 input or real data.
    /// </summary>
    public void EnsureSyntheticPreviewAccounts(Session session, string companyId)
    {
        companyId = ValidateUuid(companyId);
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: true);
        using var tx = db.BeginTransaction();
        foreach (var code in new[] { "1200", "2600" })
        {
            using var cmd = db.CreateCommand();
            cmd.Transaction = tx;
            cmd.CommandText = """
                INSERT OR IGNORE INTO accounts(company_id,code) VALUES($company,$code);
                """;
            cmd.Parameters.AddWithValue("$company", companyId);
            cmd.Parameters.AddWithValue("$code", code);
            cmd.ExecuteNonQuery();
        }
        tx.Commit();
    }

    private static void CheckLines(IReadOnlyList<Line> lines)
    {
        if (lines is null || lines.Count is < 2 or > MaxEntries)
            throw new ArgumentException("2-100 journal lines are required");
        long debits = 0, credits = 0;
        checked
        {
            foreach (var line in lines)
            {
                if (line.Account is null || line.Account.Length is < 4 or > 6 ||
                    !line.Account.All(char.IsDigit) ||
                    !((line.DebitCents > 0 && line.CreditCents == 0) ||
                      (line.CreditCents > 0 && line.DebitCents == 0)))
                    throw new ArgumentException("Invalid positive one-sided journal line");
                debits += line.DebitCents;
                credits += line.CreditCents;
            }
        }
        if (debits == 0 || debits != credits)
            throw new ArgumentException("Unbalanced double-entry journal");
    }

    /// <summary>
    /// NEXT27: read-only check inside the encrypted offline ledger.
    /// Uses the current short-lived local session and tenant's registered
    /// synthetic accounts. No transaction, journal, audit or network write.
    /// A successful preview is NEVER permission to skip checks during Post().
    /// </summary>
    internal sealed record JournalPreview(long DebitCents, long CreditCents,
                                          int LineCount, bool PostingAllowed);

    public JournalPreview Preview(Session session, string companyId,
                                  IReadOnlyList<Line> lines)
    {
        companyId = ValidateUuid(companyId);
        CheckLines(lines);
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: true);

        long debit = 0, credit = 0;
        checked
        {
            foreach (var line in lines)
            {
                if (line.DebitCents > 1_000_000_000_000L ||
                    line.CreditCents > 1_000_000_000_000L)
                    throw new ArgumentException("Synthetic preview line exceeds allowed range");

                using var query = db.CreateCommand();
                query.CommandText = """
                    SELECT 1 FROM accounts
                    WHERE company_id=$company AND code=$code LIMIT 1;
                    """;
                query.Parameters.AddWithValue("$company", companyId);
                query.Parameters.AddWithValue("$code", line.Account);
                if (query.ExecuteScalar() is null)
                    throw new ArgumentException("Unregistered account in synthetic company");

                debit += line.DebitCents;
                credit += line.CreditCents;
            }
        }
        // CheckLines() also enforces positive one-sided amounts and equality.
        if (debit <= 0 || debit != credit)
            throw new ArgumentException("Unbalanced synthetic preview");
        return new JournalPreview(debit, credit, lines.Count, PostingAllowed: false);
    }


    // Synthetic UTC accounting period close. A monotonic, sealed audit marker
    // is the authority; the SQLite trigger also protects older app binaries.
    private static string? PeriodClosedThrough(SqliteConnection db,SqliteTransaction? tx,string company)
    {
        using var cmd=db.CreateCommand();
        cmd.Transaction=tx;
        cmd.CommandText="SELECT MAX(subject_id) FROM audit_events WHERE company_id=$c AND action='period.close'";
        cmd.Parameters.AddWithValue("$c",company);
        var value=cmd.ExecuteScalar() as string;
        if(value is not null && !DateTime.TryParseExact(value,"yyyy-MM",CultureInfo.InvariantCulture,
            DateTimeStyles.None,out _)) throw new InvalidDataException("Invalid period marker");
        return value;
    }

    internal string? ReadClosedThrough(Session session,string company)
    {
        company=ValidateUuid(company);
        using var db=OpenDb();
        RequireRole(db,session,company,write:false);
        if(!VerifyAudit(session,company)) throw new InvalidDataException("Audit verification failed");
        return PeriodClosedThrough(db,null,company);
    }

    internal void ClosePeriod(Session session,string company,string month)
    {
        company=ValidateUuid(company);
        if(!DateTime.TryParseExact(month,"yyyy-MM",CultureInfo.InvariantCulture,DateTimeStyles.None,out var date) ||
           date.ToString("yyyy-MM",CultureInfo.InvariantCulture)!=month ||
           string.CompareOrdinal(month,DateTimeOffset.UtcNow.ToString("yyyy-MM",CultureInfo.InvariantCulture))>0)
            throw new ArgumentException("Expected a current or past UTC month");
        using var db=OpenDb();
        if(RequireRole(db,session,company,write:true)!="admin")
            throw new UnauthorizedAccessException("Period close requires company administrator");
        if(!VerifyAudit(session,company)) throw new InvalidDataException("Audit verification failed");
        using var tx=db.BeginTransaction();
        var prior=PeriodClosedThrough(db,tx,company);
        if(prior is not null && string.CompareOrdinal(month,prior)<=0)
        {
            if(prior==month) return;
            throw new InvalidOperationException("Period closure cannot move backwards");
        }
        // Persisted trigger protects every journal insert, including old binaries
        // after a rollback. No destructive schema migration or reopening path.
        using(var cmd=db.CreateCommand())
        {
            cmd.Transaction=tx;
            cmd.CommandText="""
                CREATE TRIGGER IF NOT EXISTS journals_closed_period_guard
                BEFORE INSERT ON journals
                WHEN EXISTS (SELECT 1 FROM audit_events
                  WHERE company_id=NEW.company_id AND action='period.close'
                    AND subject_id>=substr(NEW.created_utc,1,7))
                BEGIN SELECT RAISE(ABORT,'closed synthetic accounting period'); END;
                """;
            cmd.ExecuteNonQuery();
        }
        AppendAudit(db,tx,company,session.UserId,"period.close",month,
            DateTimeOffset.UtcNow.ToString("O",CultureInfo.InvariantCulture));
        tx.Commit();
    }

    public string Post(Session session, string companyId, string idempotencyKey,
                       string memo, IReadOnlyList<Line> lines)
    {
        companyId = ValidateUuid(companyId);
        idempotencyKey = ValidateUuid(idempotencyKey);
        if (string.IsNullOrWhiteSpace(memo) || memo.Length > 160)
            throw new ArgumentException("Invalid synthetic journal description");
        CheckLines(lines);
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: true);
        using var tx = db.BeginTransaction();
        var created = DateTimeOffset.UtcNow.ToString("O", CultureInfo.InvariantCulture);
        var journalId = PostJournalInTransaction(db,tx,session,companyId,idempotencyKey,memo,lines,created);
        tx.Commit();
        return journalId;
    }

    // Shared atomic posting primitive; callers must authorize the session and own the transaction.
    private string PostJournalInTransaction(SqliteConnection db,SqliteTransaction tx,Session session,
        string companyId,string idempotencyKey,string memo,IReadOnlyList<Line> lines,string created)
    {
        CheckLines(lines);
        if(FlowKey(db,tx,companyId,idempotencyKey))
            throw new InvalidOperationException("Osnutek je že vezan na delne dobave.");
        var journalId = Guid.NewGuid().ToString("D");
        var closed=PeriodClosedThrough(db,tx,companyId);
        if(closed is not null && string.CompareOrdinal(created[..7],closed)<=0)
            throw new InvalidOperationException("Synthetic accounting period is closed");
        using (var cmd = db.CreateCommand())
        {
            cmd.Transaction = tx;
            cmd.CommandText = """
                INSERT INTO journals(journal_id,company_id,actor_user_id,idempotency_key,
                                     memo,created_utc,sealed)
                VALUES($id,$company,$user,$key,$memo,$date,0);
                """;
            cmd.Parameters.AddWithValue("$id", journalId);
            cmd.Parameters.AddWithValue("$company", companyId);
            cmd.Parameters.AddWithValue("$user", session.UserId);
            cmd.Parameters.AddWithValue("$key", idempotencyKey);
            cmd.Parameters.AddWithValue("$memo", memo);
            cmd.Parameters.AddWithValue("$date", created);
            cmd.ExecuteNonQuery();
        }
        for (var i = 0; i < lines.Count; i++)
        {
            var line = lines[i];
            using var cmd = db.CreateCommand();
            cmd.Transaction = tx;
            cmd.CommandText = """
                INSERT INTO journal_lines(company_id,journal_id,line_no,account_code,
                                          debit_cents,credit_cents)
                VALUES($company,$journal,$number,$account,$debit,$credit);
                """;
            cmd.Parameters.AddWithValue("$company", companyId);
            cmd.Parameters.AddWithValue("$journal", journalId);
            cmd.Parameters.AddWithValue("$number", i + 1);
            cmd.Parameters.AddWithValue("$account", line.Account);
            cmd.Parameters.AddWithValue("$debit", line.DebitCents);
            cmd.Parameters.AddWithValue("$credit", line.CreditCents);
            cmd.ExecuteNonQuery();
        }
        using (var seal = db.CreateCommand())
        {
            seal.Transaction = tx;
            seal.CommandText = """
                UPDATE journals SET sealed=1
                WHERE journal_id=$id AND company_id=$company AND sealed=0;
                """;
            seal.Parameters.AddWithValue("$id", journalId);
            seal.Parameters.AddWithValue("$company", companyId);
            if (seal.ExecuteNonQuery() != 1)
                throw new InvalidDataException("Could not seal journal");
        }
        AppendAudit(db, tx, companyId, session.UserId, "journal.post", journalId, created);
        return journalId;
    }

    private void AppendAudit(SqliteConnection db, SqliteTransaction tx, string companyId,
                             string actor, string action, string subject, string created)
    {
        string previous;
        using (var select = db.CreateCommand())
        {
            select.Transaction = tx;
            select.CommandText = """
                SELECT chain_mac FROM audit_events WHERE company_id=$company
                ORDER BY event_id DESC LIMIT 1;
                """;
            select.Parameters.AddWithValue("$company", companyId);
            previous = (string?)select.ExecuteScalar() ?? new string('0', 64);
        }
        var mac = ComputeMac(companyId, actor, action, subject, created, previous);
        using var cmd = db.CreateCommand();
        cmd.Transaction = tx;
        cmd.CommandText = """
            INSERT INTO audit_events(company_id,actor_user_id,action,subject_id,
                                     created_utc,prev_mac,chain_mac)
            VALUES($company,$actor,$action,$subject,$created,$prev,$mac);
            """;
        cmd.Parameters.AddWithValue("$company", companyId);
        cmd.Parameters.AddWithValue("$actor", actor);
        cmd.Parameters.AddWithValue("$action", action);
        cmd.Parameters.AddWithValue("$subject", subject);
        cmd.Parameters.AddWithValue("$created", created);
        cmd.Parameters.AddWithValue("$prev", previous);
        cmd.Parameters.AddWithValue("$mac", mac);
        cmd.ExecuteNonQuery();
    }

    private string ComputeMac(string company, string actor, string action,
                              string subject, string created, string prev)
    {
        // Domain-separated keyed integrity chain, not a remote immutable audit anchor.
        var key = HMACSHA256.HashData(databaseKey,
            "finai.offline.audit.hmac.v1"u8.ToArray());
        try
        {
            var message = Encoding.UTF8.GetBytes(
                string.Join("|", company, actor, action, subject, created, prev));
            return Convert.ToHexString(HMACSHA256.HashData(key, message));
        }
        finally { CryptographicOperations.ZeroMemory(key); }
    }

    public bool VerifyAudit(Session session, string companyId)
    {
        companyId = ValidateUuid(companyId);
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: false);
        using var cmd = db.CreateCommand();
        cmd.CommandText = """
            SELECT actor_user_id,action,subject_id,created_utc,prev_mac,chain_mac
            FROM audit_events WHERE company_id=$company ORDER BY event_id;
            """;
        cmd.Parameters.AddWithValue("$company", companyId);
        using var reader = cmd.ExecuteReader();
        var prior = new string('0', 64);
        while (reader.Read())
        {
            var mac = reader.GetString(5);
            var actual = ComputeMac(companyId, reader.GetString(0), reader.GetString(1),
                reader.GetString(2), reader.GetString(3), prior);
            if (reader.GetString(4) != prior ||
                !CryptographicOperations.FixedTimeEquals(
                    Convert.FromHexString(mac), Convert.FromHexString(actual)))
                return false;
            prior = mac;
        }
        return true;
    }

    public IReadOnlyList<Line> Lines(Session session, string companyId, string journalId)
    {
        companyId = ValidateUuid(companyId);
        journalId = ValidateUuid(journalId);
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: false);
        using var cmd = db.CreateCommand();
        cmd.CommandText = """
            SELECT account_code,debit_cents,credit_cents FROM journal_lines
            WHERE company_id=$company AND journal_id=$journal ORDER BY line_no;
            """;
        cmd.Parameters.AddWithValue("$company", companyId);
        cmd.Parameters.AddWithValue("$journal", journalId);
        var result = new List<Line>();
        using var reader = cmd.ExecuteReader();
        while (reader.Read())
            result.Add(new Line(reader.GetString(0), reader.GetInt64(1), reader.GetInt64(2)));
        return result;
    }

    /// <summary>
    /// Capture a consistent, ENCRYPTED SQLite database snapshot while the local
    /// journal is exclusively locked. No raw SQL plaintext or key leaves memory
    /// except to the password-protected portable backup builder.
    /// </summary>
    internal (byte[] CipherDatabase, byte[] Key) CaptureCipherSnapshot(int maxBytes)
    {
        if (maxBytes < 4096 || maxBytes > 64 * 1024 * 1024)
            throw new ArgumentOutOfRangeException(nameof(maxBytes));
        // A raw File.ReadAllBytes while SQLite holds BEGIN EXCLUSIVE fails on
        // Windows byte-range locks. Use SQLite's atomic online backup instead,
        // writing through the SAME SQLite3MC encrypted provider and key.
        // Neither the temporary database nor portable output is plaintext.
        var parent = Path.GetDirectoryName(databasePath)
            ?? throw new InvalidDataException("Encrypted ledger root missing");
        var snapshotPath = Path.Combine(parent,
            ".finai-cipher-snapshot-" + Guid.NewGuid().ToString("N") + ".db");
        if (File.Exists(snapshotPath) || Directory.Exists(snapshotPath))
            throw new IOException("Encrypted snapshot path unexpectedly exists");
        try
        {
            using (var source = OpenDb())
            {
                CheckHealth(source);
                using (var target = OpenDbAt(snapshotPath, databaseKey, create: true))
                {
                    source.BackupDatabase(target);
                    CheckHealth(target); // Verify destination cipher + all audits.
                }
            }
            if (File.Exists(snapshotPath + "-wal") ||
                File.Exists(snapshotPath + "-shm") ||
                File.Exists(snapshotPath + "-journal"))
                throw new InvalidDataException("Encrypted snapshot has unfinalized sidecars");
            var size = new FileInfo(snapshotPath).Length;
            if (size < 4096 || size > maxBytes)
                throw new InvalidDataException("Encrypted snapshot exceeds allowed size");
            var cipher = File.ReadAllBytes(snapshotPath);
            if (cipher.Length != size ||
                cipher.AsSpan(0, 16).SequenceEqual("SQLite format 3\0"u8))
                throw new InvalidDataException("Snapshot is not a valid encrypted SQLite3MC file");
            return (cipher, (byte[])databaseKey.Clone());
        }
        finally
        {
            // The temporary file is encrypted and remains solely under this
            // already-opened local vault; deletion is mandatory even on failure.
            if (File.Exists(snapshotPath)) File.Delete(snapshotPath);
            foreach (var suffix in new[] { "-journal", "-wal", "-shm" })
                if (File.Exists(snapshotPath + suffix)) File.Delete(snapshotPath + suffix);
        }
    }

    /// <summary>Validates cipher, referential integrity and all local audit chains.</summary>
    public bool VerifyRecoveryIntegrity()
    {
        using var db = OpenDb();
        return CheckHealth(db);
    }

    private bool CheckHealth(SqliteConnection db)
    {
        using (var integrity = db.CreateCommand())
        {
            integrity.CommandText = "PRAGMA quick_check;";
            if ((string?)integrity.ExecuteScalar() != "ok")
                throw new InvalidDataException("SQLite encrypted database integrity failure");
        }
        using (var keys = db.CreateCommand())
        {
            keys.CommandText = "PRAGMA foreign_key_check;";
            using var reader = keys.ExecuteReader();
            if (reader.Read()) throw new InvalidDataException("Foreign key integrity failure");
        }

        // Optional NEXT13B encrypted order-draft extension, including older v1 stores.
        VerifySyntheticOrderDraftIntegrity(db);

        using var companies = db.CreateCommand();
        companies.CommandText = "SELECT company_id FROM companies ORDER BY company_id;";
        var ids = new List<string>();
        using (var reader = companies.ExecuteReader())
            while (reader.Read()) ids.Add(reader.GetString(0));
        foreach (var company in ids)
        {
            using var audit = db.CreateCommand();
            audit.CommandText = """
                SELECT actor_user_id,action,subject_id,created_utc,prev_mac,chain_mac
                FROM audit_events WHERE company_id=$company ORDER BY event_id;
                """;
            audit.Parameters.AddWithValue("$company", company);
            using var reader = audit.ExecuteReader();
            var previous = new string('0', 64);
            while (reader.Read())
            {
                var got = reader.GetString(5);
                var expected = ComputeMac(company, reader.GetString(0), reader.GetString(1),
                    reader.GetString(2), reader.GetString(3), previous);
                if (reader.GetString(4) != previous ||
                    !CryptographicOperations.FixedTimeEquals(
                        Convert.FromHexString(got), Convert.FromHexString(expected)))
                    throw new InvalidDataException("Local audit integrity failure");
                previous = got;
            }
        }
        return true;
    }

    /// <summary>
    /// Internal restore path: no existing target data. The only caller is the
    /// fully authenticated portable recovery; the recovered key is wrapped with
    /// Windows DPAPI for the NEW local user profile.
    /// </summary>
    internal static void StageRecoveredCipher(string emptyStagingDirectory,
                                               byte[] encryptedDatabase, byte[] cipherKey)
    {
        if (!Directory.Exists(emptyStagingDirectory) ||
            Directory.EnumerateFileSystemEntries(emptyStagingDirectory).Any() ||
            cipherKey.Length != 32 || encryptedDatabase.Length < 4096 ||
            encryptedDatabase.AsSpan(0, 16).SequenceEqual("SQLite format 3\0"u8))
            throw new InvalidDataException("Unsafe encrypted recovery staging directory");
        var wrapped = ProtectedData.Protect(cipherKey, Entropy,
            DataProtectionScope.CurrentUser);
        try
        {
            using (var db = new FileStream(Path.Combine(emptyStagingDirectory, "secure-ledger.db"),
                FileMode.CreateNew, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
            {
                db.Write(encryptedDatabase);
                db.Flush(flushToDisk: true);
            }
            using (var key = new FileStream(Path.Combine(emptyStagingDirectory, "secure-ledger.key"),
                FileMode.CreateNew, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
            {
                key.Write(wrapped);
                key.Flush(flushToDisk: true);
            }
        }
        finally { CryptographicOperations.ZeroMemory(wrapped); }
        using var verified = OpenExisting(emptyStagingDirectory);
        if (!verified.VerifyRecoveryIntegrity())
            throw new InvalidDataException("Recovered database failed integrity checks");
    }

    public void Dispose()
    {
        if (disposed) return;
        disposed = true;
        CryptographicOperations.ZeroMemory(databaseKey);
        exclusiveLock.Dispose();
    }

    private static bool Rejected(Action action)
    {
        try { action(); return false; }
        catch (ArgumentException) { return true; }
        catch (InvalidDataException) { return true; }
        catch (InvalidOperationException) { return true; }
        catch (UnauthorizedAccessException) { return true; }
        catch (SqliteException) { return true; }
        catch (CryptographicException) { return true; }
    }

    public static bool SelfTest()
    {
        var root = Path.Combine(Path.GetTempPath(),
            "finai-encrypted-ledger-qa-" + Guid.NewGuid().ToString("N"));
        const string adminPassword = "QA-only-strong-admin-passphrase-2026";
        const string staffPassword = "QA-only-strong-staff-passphrase-2026";
        const string viewerPassword = "QA-only-strong-viewer-passphrase-2026";
        const string marker = "TEST_CIPHER_TEXT_MUST_NEVER_BE_VISIBLE_2026";
        try
        {
            using (var store = CreateNew(root, "qa.admin", adminPassword))
            {
                var admin = store.Authenticate("qa.admin", adminPassword);
                if (admin is null ||
                    store.Authenticate("qa.admin", "synthetic-incorrect-password") is not null)
                    return false;
                var a = store.CreateCompany(admin, "Sintetično podjetje A");
                var b = store.CreateCompany(admin, "Sintetično podjetje B");
                store.RegisterAccount(admin, a, "1200");
                store.RegisterAccount(admin, a, "2600");
                store.RegisterAccount(admin, b, "1200");
                store.RegisterAccount(admin, b, "4300");
                store.AddUser(admin, a, "qa.staff", staffPassword, "accountant");
                store.AddUser(admin, a, "qa.viewer", viewerPassword, "viewer");
                var staff = store.Authenticate("qa.staff", staffPassword);
                var viewer = store.Authenticate("qa.viewer", viewerPassword);
                if (staff is not null)
                {
                    store.EnsureSyntheticPreviewAccounts(staff, a);
                    store.EnsureSyntheticPreviewAccounts(staff, a); // idempotent
                }
                if (staff is null || viewer is null) return false;
                // Read-only encrypted preflight: balances, tenant, roles,
                // registered accounts; NO journal or audit record created.
                var sample = new[] {
                    new Line("1200", 12345, 0),
                    new Line("2600", 0, 12345)
                };
                var preview = store.Preview(staff, a, sample);
                if (preview.DebitCents != 12345 || preview.CreditCents != 12345 ||
                    preview.LineCount != 2 || preview.PostingAllowed)
                    return false;
                using (var check = store.OpenDb())
                using (var sql = check.CreateCommand())
                {
                    sql.CommandText = "SELECT COUNT(*) FROM journals;";
                    if (Convert.ToInt64(sql.ExecuteScalar()) != 0) return false;
                    sql.CommandText = "SELECT COUNT(*) FROM audit_events;";
                    if (Convert.ToInt64(sql.ExecuteScalar()) != 0) return false;
                }
                if (!Rejected(() => store.Preview(viewer, a, sample)) ||
                    !Rejected(() => store.Preview(staff, b, sample)) ||
                    !Rejected(() => store.Preview(staff, a, [
                        new Line("1200", 12345, 0), new Line("4300", 0, 12345)])) ||
                    !Rejected(() => store.Preview(staff, a, [
                        new Line("1200", 12345, 0), new Line("2600", 0, 12344)])) ||
                    !Rejected(() => store.Preview(staff, a, [
                        new Line("1200", 1_000_000_000_001L, 0),
                        new Line("2600", 0, 1_000_000_000_001L)])))
                    return false;
                var journal = store.Post(staff, a, Guid.NewGuid().ToString("D"),
                    marker, sample);
                if (store.Lines(viewer, a, journal).Count != 2 ||
                    !Rejected(() => store.Post(viewer, a, Guid.NewGuid().ToString("D"),
                        "Viewer must not post",
                        [new Line("1200", 100, 0), new Line("2600", 0, 100)])))
                    return false;
                if (!Rejected(() => store.Lines(staff, b, journal)) ||
                    !Rejected(() => store.RegisterAccount(staff, b, "4300")) ||
                    !Rejected(() => store.Post(staff, a, Guid.NewGuid().ToString("D"),
                        "Wrong tenant account",
                        [new Line("1200", 100, 0), new Line("4300", 0, 100)])) ||
                    !Rejected(() => store.Post(staff, a, Guid.NewGuid().ToString("D"),
                        "Unbalanced",
                        [new Line("1200", 100, 0), new Line("2600", 0, 99)])))
                    return false;
                var duplicateKey = Guid.NewGuid().ToString("D");
                store.Post(staff, a, duplicateKey, "Idempotent first",
                    [new Line("1200", 100, 0), new Line("2600", 0, 100)]);
                if (!Rejected(() => store.Post(staff, a, duplicateKey, "Duplicate",
                    [new Line("1200", 100, 0), new Line("2600", 0, 100)])))
                    return false;
                // NEXT49C: targeted trial balance checks using the existing encrypted fixture.
                store.RegisterAccount(admin, a, "9999");
                store.Post(admin, b, Guid.NewGuid().ToString("D"), "Other tenant",
                    [new Line("1200", 789, 0), new Line("4300", 0, 789)]);
                var balance = store.ReadTrialBalance(viewer, a);
                if (!balance.Balanced || balance.DebitCents != 12445 || balance.CreditCents != 12445 ||
                    balance.Accounts.Count != 3 ||
                    balance.Accounts.Single(row => row.Account == "1200").NetCents != 12445 ||
                    balance.Accounts.Single(row => row.Account == "2600").NetCents != -12445 ||
                    balance.Accounts.Single(row => row.Account == "9999").NetCents != 0 ||
                    store.ReadTrialBalance(admin, b).DebitCents != 789 ||
                    !Rejected(() => store.ReadTrialBalance(viewer, b)))
                    return false;
                // NEXT49C2: reuse the existing synthetic encrypted fixture.
                var card = store.ReadAccountCard(viewer, a, "1200");
                var creditCard = store.ReadAccountCard(viewer, a, "2600");
                var emptyCard = store.ReadAccountCard(viewer, a, "9999");
                if (card.Lines.Count != 2 || card.DebitCents != 12445 ||
                    card.CreditCents != 0 || card.BalanceCents != 12445 ||
                    card.Lines[^1].RunningBalanceCents != 12445 ||
                    card.Lines.Any(line => line.CreditCents != 0) ||
                    creditCard.DebitCents != 0 || creditCard.CreditCents != 12445 ||
                    creditCard.BalanceCents != -12445 || creditCard.Lines.Count != 2 ||
                    creditCard.Lines[^1].RunningBalanceCents != -12445 ||
                    emptyCard.Lines.Count != 0 || emptyCard.BalanceCents != 0 ||
                    store.ReadAccountCard(admin, b, "1200").BalanceCents != 789 ||
                    !Rejected(() => store.ReadAccountCard(viewer, b, "1200")) ||
                    !Rejected(() => store.ReadAccountCard(viewer, a, "4300")))
                    return false;
                long running = 0;
                foreach (var line in card.Lines)
                {
                    running = checked(running + line.DebitCents - line.CreditCents);
                    if (line.RunningBalanceCents != running) return false;
                }
                // NEXT49C3-C4: journal history creation-time boundaries and tenant isolation.
                var history = store.ReadJournalHistory(viewer, a);
                if (history.Count != 2 || history.Sum(row => row.DebitCents) != 12445 ||
                    history.Sum(row => row.CreditCents) != 12445 ||
                    history.Any(row => row.LineCount != 2 || row.DebitCents != row.CreditCents) ||
                    store.ReadJournalHistory(admin, b).Count != 1 ||
                    store.ReadJournalHistory(admin, b)[0].DebitCents != 789 ||
                    !Rejected(() => store.ReadJournalHistory(viewer, b))) return false;
                var first = DateTimeOffset.ParseExact(history[0].CreatedUtc, "O", CultureInfo.InvariantCulture);
                var last = DateTimeOffset.ParseExact(history[^1].CreatedUtc, "O", CultureInfo.InvariantCulture);
                if (store.ReadJournalHistory(viewer, a, first, last.AddTicks(1)).Count != 2 ||
                    store.ReadJournalHistory(viewer, a, null, first).Count != 0 ||
                    store.ReadJournalHistory(viewer, a, last.AddTicks(1), null).Count != 0 ||
                    !Rejected(() => store.ReadJournalHistory(viewer, a, first, first)) ||
                    !Rejected(() => store.ReadJournalHistory(viewer, a, last.AddTicks(1), first)))
                    return false;
                // NEXT49C5: inspect sealed journal detail using existing fixtures.
                var detail = store.ReadJournalDetail(viewer, a, journal);
                var foreignJournal = store.ReadJournalHistory(admin, b)[0].JournalId;
                if (detail.Id != journal || detail.Memo != marker || detail.Lines.Count != 2 ||
                    detail.DebitCents != 12345 || detail.CreditCents != 12345 ||
                    detail.Lines[0] != new JournalDetailLine(1,"1200",12345,0) ||
                    detail.Lines[1] != new JournalDetailLine(2,"2600",0,12345) ||
                    !Rejected(() => store.ReadJournalDetail(viewer, b, foreignJournal)) ||
                    !Rejected(() => store.ReadJournalDetail(admin, a, foreignJournal)) ||
                    !Rejected(() => store.ReadJournalDetail(viewer, a, Guid.NewGuid().ToString("D"))))
                    return false;
                viewer.Revoke();
                if (!Rejected(() => store.ReadJournalDetail(viewer, a, journal))) return false;
                if (!Rejected(() => store.ReadTrialBalance(viewer, a)) ||
                    !Rejected(() => store.ReadAccountCard(viewer, a, "1200")) ||
                    !Rejected(() => store.ReadJournalHistory(viewer, a))) return false;
                if (!store.VerifyAudit(admin, a) || !store.VerifyAudit(admin, b))
                    return false;
                if (!VerifyR31SharedCase(store, admin)) return false;
            }

            var database = Path.Combine(root, "secure-ledger.db");
            var keyFile = Path.Combine(root, "secure-ledger.key");
            var bytes = File.ReadAllBytes(database);
            if (Encoding.UTF8.GetString(bytes).Contains(marker, StringComparison.Ordinal) ||
                bytes.AsSpan(0, 16).SequenceEqual("SQLite format 3\0"u8) ||
                File.ReadAllBytes(keyFile).AsSpan().IndexOf(
                    Encoding.UTF8.GetBytes("QA-only-strong-admin-passphrase-2026")) >= 0)
                return false;

            using (var reopened = OpenExisting(root))
            {
                var admin = reopened.Authenticate("qa.admin", adminPassword);
                if (admin is null || !reopened.VerifyAudit(admin,
                    ReadCompanyIdForTest(reopened, "Sintetično podjetje A")))
                    return false;
            }

            // A valid but unrelated DPAPI key must NOT transparently open an
            // existing encrypted database (and no plaintext fallback is allowed).
            var savedKey = File.ReadAllBytes(keyFile);
            var incorrect = RandomNumberGenerator.GetBytes(32);
            var wrappedWrong = ProtectedData.Protect(incorrect, Entropy,
                DataProtectionScope.CurrentUser);
            File.WriteAllBytes(keyFile, wrappedWrong);
            if (!Rejected(() => { using var _ = OpenExisting(root); }))
                return false;
            File.WriteAllBytes(keyFile, savedKey);
            using var final = OpenExisting(root);
            return final.Authenticate("qa.admin", adminPassword) is not null;
        }
        finally
        {
            if (Directory.Exists(root)) Directory.Delete(root, recursive: true);
        }
    }

    private static string ReadCompanyIdForTest(EncryptedLedgerStore store, string label)
    {
        using var db = store.OpenDb();
        using var cmd = db.CreateCommand();
        cmd.CommandText = "SELECT company_id FROM companies WHERE label=$label;";
        cmd.Parameters.AddWithValue("$label", label);
        return (string?)cmd.ExecuteScalar() ?? throw new InvalidDataException("Missing test company");
    }
}
