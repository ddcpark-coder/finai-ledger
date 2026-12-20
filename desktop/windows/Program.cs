using System;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

internal static class Program
{
    [STAThread]
    private static int Main(string[] args)
    {
        if (args.Length == 1 && args[0] == "--self-test")
        {
            try
            {
                return LocalDraftStore.SelfTest() ? 0 : 1;
            }
            catch (Exception)
            {
                return 2; // No private local-path or encrypted-content disclosure.
            }
        }

        if (args.Length == 1 && args[0] == "--ledger-self-test")
        {
            try
            {
                return OfflineJournalSandbox.SelfTest() ? 0 : 3;
            }
            catch (Exception)
            {
                return 4; // No account/transaction details in diagnostic output.
            }
        }

        if (args.Length == 1 && args[0] == "--backup-self-test")
        {
            try
            {
                return PortableDraftBackup.SelfTest() ? 0 : 5;
            }
            catch (Exception)
            {
                return 6; // Avoid disclosing private local-path or backup contents.
            }
        }

        if (args.Length == 1 && args[0] == "--encrypted-ledger-self-test")
        {
            try
            {
                return EncryptedLedgerStore.SelfTest() ? 0 : 7;
            }
            catch (Exception)
            {
                return 8; // No private key material or local paths in output.
            }
        }

        if (args.Length == 1 && args[0] == "--ledger-recovery-self-test")
        {
            try
            {
                return PortableEncryptedLedgerBackup.SelfTest() ? 0 : 50 + PortableEncryptedLedgerBackup.QaPhase;
            }
            catch (IOException) { return 200 + PortableEncryptedLedgerBackup.QaPhase; }
            catch (System.Security.Cryptography.CryptographicException) { return 300 + PortableEncryptedLedgerBackup.QaPhase; }
            catch (Microsoft.Data.Sqlite.SqliteException) { return 400 + PortableEncryptedLedgerBackup.QaPhase; }
            catch (InvalidOperationException) { return 500 + PortableEncryptedLedgerBackup.QaPhase; }
            catch (Exception)
            {
                return 100 + PortableEncryptedLedgerBackup.QaPhase; // Only phase number, never plaintext.
            }
        }

        if (args.Length == 1 && args[0] == "--delivery-queue-self-test")
        {
            try { return SyntheticDeliveryQueue.SelfTest() ? 0 : 11; }
            catch (Exception) { return 12; } // Never expose encrypted payloads.
        }

        if (args.Length == 1 && args[0] == "--offline-sync-queue-self-test")
        {
            try { return SyntheticOfflineSyncOutbox.SelfTest() ? 0 : 35; }
            catch (Exception) { return 36; } // No key, payload or path disclosure.
        }

        if (args.Length == 1 && args[0] == "--signed-ack-self-test")
        {
            try { return SyntheticWindowsAckReview.SelfTest() ? 0 : 37; }
            catch (Exception) { return 38; } // No encrypted contents or keys in logs.
        }

        if (args.Length == 1 && args[0] == "--mobile-import-self-test")
        {
            try { return SyntheticMobileOutboxImport.SelfTest() ? 0 : 13; }
            catch (Exception) { return 14; } // No disclosure of imported encrypted bytes.
        }

        if (args.Length == 1 && args[0] == "--synthetic-order-draft-self-test")
        {
            try { return EncryptedLedgerStore.SyntheticOrderDraftSelfTest() ? 0 : 60 + EncryptedLedgerStore.SyntheticOrderQaPhase; }
            catch (Exception) { return 120 + EncryptedLedgerStore.SyntheticOrderQaPhase; } // Phase only, never keys or paths.
        }

        if (args.Length == 1 && args[0] == "--qa-installer-seed")
        {
            try { return OfflineInstallerUpgradeQa.Seed() ? 0 : 17; }
            catch (UnauthorizedAccessException) { return 21; }
            catch (IOException) { return 22; }
            catch (System.Security.Cryptography.CryptographicException) { return 23; }
            catch (Microsoft.Data.Sqlite.SqliteException) { return 24; }
            catch (InvalidOperationException) { return 25; }
            catch (Exception) { return 26; } // Only category code, no secrets/paths.
        }

        if (args.Length == 1 && args[0] == "--qa-installer-verify")
        {
            try { return OfflineInstallerUpgradeQa.VerifyAfterReinstall() ? 0 : 19; }
            catch (Exception) { return 20; } // Never log local decrypted bytes.
        }

        if (args.Length == 1 && args[0] == "--purchase-review-self-test")
        {
            try { return PurchaseReviewQa.SelfTest() ? 0 : 151; }
            catch (Exception) { return 152; }
        }

        if (args.Length == 1 && args[0] == "--production-review-self-test")
        {
            try { return ProductionReviewQa.SelfTest() ? 0 : 153; }
            catch (Exception) { return 154; }
        }

        ApplicationConfiguration.Initialize();
        if (args.Length == 1 && args[0] == "--qa-desktop-startup")
        {
            using var window = new MainWindow(startupQa: true);
            using var timeout = new System.Windows.Forms.Timer { Interval = 60000 };
            timeout.Tick += (_, _) => { timeout.Stop(); window.Close(); };
            timeout.Start();
            Application.Run(window);
            return window.StartupQaResult;
        }
        Application.Run(new MainWindow());
        return 0;
    }
}
