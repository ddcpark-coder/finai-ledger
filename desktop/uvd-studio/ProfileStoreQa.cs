using System.Text;

namespace FinAI.UvdStudio;

internal static class ProfileStoreQa
{
    internal static void Run()
    {
        var root = Path.Combine(Path.GetTempPath(), "finai-uvd-profile-qa-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        try
        {
            const string tenant = "synthetic-company-1", alice = "alice", bob = "bob";
            const string firstJson = """{"schemaVersion":"4.1.0","theme":"light","locale":"en","density":"compact"}""";
            const string secondJson = """{"schemaVersion":"4.1.0","theme":"dark","locale":"sl","density":"comfortable"}""";
            var a = new ProfileStore(root);
            var original = a.GetActive(tenant, alice);
            var chosen = a.CreateProfile(tenant, alice, "synthetic-secret-marker", firstJson);
            var b = new ProfileStore(root);
            Require(b.GetActive(tenant, alice).Id == chosen.Id, "restart active selection");
            Require(b.SetActive(tenant, alice, original.Id), "select original");
            Require(a.GetActive(tenant, alice).Id == original.Id, "second instance selection");
            Require(a.SetActive(tenant, alice, chosen.Id), "select chosen");

            var bobProfile = b.GetActive(tenant, bob);
            var other = b.GetActive("synthetic-company-2", alice);
            Require(bobProfile.Id != chosen.Id && other.Id != chosen.Id, "scoped seeded profile");
            Require(b.ListProfiles(tenant, bob).All(x => x.OwnerUserId == bob), "user list isolation");
            Require(!b.SetActive(tenant, bob, chosen.Id) && !b.SetDefault(tenant, bob, chosen.Id), "wrong-owner selection");
            Require(!b.DeleteProfile(tenant, bob, chosen.Id) && b.DuplicateProfile(tenant, bob, chosen.Id) is null, "wrong-owner mutation");
            Require(!b.SaveProfile(tenant, bob, chosen.Id, secondJson, 1).Ok, "wrong-owner save");
            Require(!a.RestoreRevision("synthetic-company-2", alice, chosen.Id, 1, 1).Ok, "wrong-tenant restore");
            try
            {
                b.ExportProfileFile(tenant, bob, chosen.Id, Path.Combine(root, "bad.uvdprofile"));
                throw new Exception("wrong-owner export accepted");
            }
            catch (InvalidOperationException) { }
            Require(a.GetActive(tenant, alice).Id == chosen.Id, "per-user active selection");
            Require(!a.SaveProfile(tenant, alice, chosen.Id, "[]", 1).Ok, "non-object rejected");

            // Competing writes from distinct store instances: exactly one commits.
            var resultA = Task.Run(() => a.SaveProfile(tenant, alice, chosen.Id, secondJson, 1));
            var resultB = Task.Run(() => b.SaveProfile(tenant, alice, chosen.Id, """{"theme":"dark","locale":"en"}""", 1));
            Task.WaitAll(resultA, resultB);
            Require(resultA.Result.Ok ^ resultB.Result.Ok, "cross-instance OCC");
            var saved = new ProfileStore(root).GetActive(tenant, alice);
            Require(saved.Revision == 2 && saved.History.Count == 2, "one durable history revision");
            var restored = a.RestoreRevision(tenant, alice, chosen.Id, 1, 2);
            Require(restored.Ok && restored.Entry!.Revision == 3 && restored.Entry.PayloadJson == firstJson &&
                restored.Entry.History.Count == 3, "restore creates new revision");

            var transfer = Path.Combine(root, "synthetic.uvdprofile");
            a.ExportProfileFile(tenant, alice, chosen.Id, transfer);
            var imported = b.ImportProfileFile(tenant, bob, transfer);
            Require(imported.Ok && imported.Entry!.OwnerUserId == bob && imported.Entry.Layer == "user" &&
                imported.Entry.PayloadJson == firstJson && imported.Entry.Id != chosen.Id, "safe import is a fresh personal copy");
            File.WriteAllText(transfer, """{"format":"unknown","profile":{"payloadJson":"{}"}}""");
            Require(!b.ImportProfileFile(tenant, bob, transfer).Ok, "unknown import rejected");

            var path = Path.Combine(root, "profiles.dpapi.bin");
            var backup = Path.Combine(root, "profiles.last-valid.dpapi.bin");
            Require(!Encoding.UTF8.GetString(File.ReadAllBytes(path)).Contains("synthetic-secret-marker", StringComparison.Ordinal), "encrypted catalog");
            File.WriteAllText(path, "corrupt");
            // Previous valid snapshot contains Alice's completed revision 3.
            var recovered = new ProfileStore(root).GetActive(tenant, alice);
            Require(recovered.Id == chosen.Id && recovered.Revision == 3 && recovered.PayloadJson == firstJson, "last-valid recovery");
            File.WriteAllText(backup, "also corrupt");
            try
            {
                new ProfileStore(root).GetActive(tenant, alice);
                throw new Exception("corrupted catalog silently replaced");
            }
            catch (InvalidDataException) { }
            Require(File.ReadAllText(path) == "corrupt", "fail closed on corruption");
        }
        finally { Directory.Delete(root, recursive: true); }
    }

    private static void Require(bool condition, string name)
    {
        if (!condition) throw new InvalidOperationException("PROFILE_QA_FAILED: " + name);
    }
}
