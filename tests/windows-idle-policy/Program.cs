using EIntegrator.Desktop;

static void Require(bool condition)
{
    if (!condition) throw new InvalidOperationException("Idle policy assertion failed");
}

var policy = new LocalSessionIdlePolicy();
Require(policy.IsExpired(0));
policy.Start(1000);
Require(!policy.IsExpired(300999));
Require(policy.IsExpired(301000));
Require(!policy.TryRecordActivity(301000));
Require(!policy.TryRecordActivity(301001));
policy.Start(400000);
Require(policy.TryRecordActivity(699999));
Require(!policy.IsExpired(999998));
Require(policy.IsExpired(999999));
policy.Start(1000000);
Require(!policy.TryRecordActivity(999999));
policy.Start(1100000);
policy.Stop();
Require(policy.IsExpired(1100000));
Console.WriteLine("FINAI_WINDOWS_IDLE_POLICY=PASS");
