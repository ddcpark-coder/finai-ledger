// UVD V4.3 RC05.1 (SEC19) — Authenticated FinAI session identity provider.
// Environment variables alone are NOT proof of authenticity and are marked unverified.
// Exposes SessionChanged so MainWindow reacts immediately to session switch or sign-out.

namespace EIntegrator.Desktop.Uvd;

public sealed record ResolvedRuntimeIdentity(
    string TenantId,
    string UserId,
    string Source,
    bool Authenticated,
    string Role = "user",
    bool CanPublishSystem = false);

public static class RuntimeIdentityProvider
{
    private static readonly object Sync = new();
    private static ResolvedRuntimeIdentity? _verifiedSession;

    public static event Action<ResolvedRuntimeIdentity>? SessionChanged;

    public static void RegisterAuthenticatedSession(
        string tenantId,
        string userId,
        bool verifiedByAuthHost,
        string role = "user",
        IReadOnlySet<string>? permissions = null)
    {
        if (!verifiedByAuthHost)
        {
            throw new InvalidOperationException("UNVERIFIED_SESSION: seja mora biti potrjena s strani avtentikacijskega gostitelja.");
        }
        if (string.IsNullOrWhiteSpace(tenantId) || string.IsNullOrWhiteSpace(userId))
        {
            throw new ArgumentException("tenantId in userId sta obvezna.");
        }
        var canPublish = permissions is not null && permissions.Contains("uvd.publish");
        ResolvedRuntimeIdentity snapshot;
        lock (Sync)
        {
            snapshot = new ResolvedRuntimeIdentity(
                tenantId.Trim(),
                userId.Trim(),
                "authenticated-session",
                Authenticated: true,
                Role: string.IsNullOrWhiteSpace(role) ? "user" : role.Trim(),
                CanPublishSystem: canPublish);
            _verifiedSession = snapshot;
        }
        SessionChanged?.Invoke(snapshot);
    }

    public static void ClearAuthenticatedSession()
    {
        lock (Sync)
        {
            _verifiedSession = null;
        }
        SessionChanged?.Invoke(ResolveCurrent());
    }

    public static ResolvedRuntimeIdentity ResolveCurrent()
    {
        lock (Sync)
        {
            if (_verifiedSession is not null) return _verifiedSession;
        }

        // Environment variables alone are NOT trusted as authenticated authority.
        var envTenant = Environment.GetEnvironmentVariable("FINAI_TENANT_ID");
        var envUser = Environment.GetEnvironmentVariable("FINAI_USER_ID");
        if (!string.IsNullOrWhiteSpace(envTenant) && !string.IsNullOrWhiteSpace(envUser))
        {
            return new ResolvedRuntimeIdentity(envTenant.Trim(), envUser.Trim(), "unverified-env-hint", Authenticated: false);
        }

        var machine = Environment.MachineName;
        var user = Environment.UserName;
        var osScopeTenant = string.IsNullOrWhiteSpace(machine) ? "local-workstation" : $"ws-{machine.ToLowerInvariant()}";
        var osScopeUser = string.IsNullOrWhiteSpace(user) ? "os-user" : $"{Environment.UserDomainName}\\{user}";
        return new ResolvedRuntimeIdentity(osScopeTenant, osScopeUser, "unverified-os-fallback", Authenticated: false);
    }
}
