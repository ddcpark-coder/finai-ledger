"""Fail-closed retention planner; no host writes or deletion."""
import re

RELEASE = re.compile(r"release-([0-9a-f]{40})-([0-9a-f]{12})")
SHA = re.compile(r"[0-9a-f]{64}")

def quota_status(used, limit, required=0):
    if any(type(x) is not int for x in (used, limit, required)) or used < 0 or limit <= 0 or required < 0:
        return "UNKNOWN_BLOCK"
    projected = used + required
    if projected * 100 >= limit * 90:
        return "BLOCK"
    if projected * 100 >= limit * 85:
        return "CRITICAL"
    if projected * 100 >= limit * 70:
        return "WARN"
    return "OK"

def plan(active, releases, approved_reserves, pinned=()):
    """Inventory names and explicit verified rollback approvals, never timestamps.
    Unknown or modified releases must be pinned by the inventory producer.
    Output is advisory; a separate locked executor must revalidate all evidence.
    """
    if not isinstance(active, dict):
        raise ValueError("invalid active pointer")
    commit, digest = active.get("commit"), active.get("archive_sha256")
    if not isinstance(commit, str) or not re.fullmatch(r"[0-9a-f]{40}", commit) or not isinstance(digest, str) or not SHA.fullmatch(digest):
        raise ValueError("invalid active pointer")
    current = "release-" + commit + "-" + digest[:12]
    inventory = list(releases)
    reserves = list(approved_reserves)
    pins = set(pinned)
    if any(not isinstance(n, str) or not RELEASE.fullmatch(n) for n in reserves + list(pins)):
        raise ValueError("invalid protected release identifier")
    if len(set(inventory)) != len(inventory) or any(not isinstance(n,str) or not RELEASE.fullmatch(n) for n in inventory):
        raise ValueError("invalid inventory")
    if len(reserves) != 2 or len(set(reserves)) != 2 or current in reserves:
        raise ValueError("two distinct verified reserves required")
    keep = {current, *reserves} | pins
    if not keep <= set(inventory):
        raise ValueError("protected release missing")
    return {"keep": sorted(keep), "candidates": sorted(set(inventory)-keep), "mode": "report_only"}
