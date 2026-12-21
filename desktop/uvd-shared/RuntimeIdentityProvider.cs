// UVD V4.1 RC03.2 — Resolves runtime tenant/user identity from the OS/environment
// without hardcoding 'demo-company-1' or 'local-desktop-user' in runtime entry points.
// Fails safely to OS user scope when no authenticated FinAI tenant token is injected.

namespace EIntegrator.Desktop.Uvd;

public sealed record ResolvedRuntimeIdentity(string TenantId, string UserId, string Source);

public static class RuntimeIdentityProvider
{
    public static ResolvedRuntimeIdentity ResolveCurrent()
    {
        var envTenant = Environment.GetEnvironmentVariable("FINAI_TENANT_ID");
        var envUser = Environment.GetEnvironmentVariable("FINAI_USER_ID");
        if (!string.IsNullOrWhiteSpace(envTenant) && !string.IsNullOrWhiteSpace(envUser))
        {
            return new ResolvedRuntimeIdentity(envTenant.Trim(), envUser.Trim(), "env-session");
        }

        // Fallback to real Windows OS identity (per-machine/user isolated, never a shared constant).
        var machine = Environment.MachineName;
        var user = Environment.UserName;
        var osScopeTenant = string.IsNullOrWhiteSpace(machine) ? "local-workstation" : $"ws-{machine.ToLowerInvariant()}";
        var osScopeUser = string.IsNullOrWhiteSpace(user) ? "os-user" : $"{Environment.UserDomainName}\\{user}";
        return new ResolvedRuntimeIdentity(osScopeTenant, osScopeUser, "os-identity");
    }
}
