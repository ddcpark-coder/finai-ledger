namespace EIntegrator.Desktop;

internal sealed class LocalSessionIdlePolicy
{
    internal const long LimitMs = 5 * 60 * 1000;
    private long? last;
    internal void Start(long now) => last = now;
    internal void Stop() => last = null;
    internal bool IsExpired(long now) =>
        last is not long previous || now < previous || now - previous >= LimitMs;
    internal bool TryRecordActivity(long now)
    {
        if (IsExpired(now)) { Stop(); return false; }
        last = now;
        return true;
    }
}
