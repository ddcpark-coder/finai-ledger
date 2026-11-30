# Master Release Control — internal evidence snapshot

Recorded observations, not live monitoring or authorization. Web run 46494458764 recorded FINAI_LIVE_SMOKE=PASS and FINAI_HIPERM_PUBLISH=PASS. API run 46439570454 recorded FINAI_API_STAGE=PASS and FINAI_API_PROMOTE=PASS. Windows run 46432538427 compiled the PR head, not the later squash merge; it does not prove installation on a customer machine. Mobile independent release is unverified. Evidence can become stale; check the linked run and actual live marker before operational decisions.

Generate a local report from a checked-out repository:

```sh
python3 ops/finai-master-release-report.py --evidence docs/operations/finai-release-evidence.json --output finai-release-control.html
```

Open the HTML locally. The output must not already exist. Never publish this report as a public application route. No credentials, tenant data, private key material, or privileged commands belong in the snapshot. A future authenticated collector must independently check run provenance and freshness before asserting current state.
