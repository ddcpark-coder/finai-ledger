#!/usr/bin/env python3
"""Read-only QA evidence fingerprint; never grants deployment authorization."""
import argparse
import hashlib
import json
import subprocess

SCHEMA = 1

def git(*args):
    return subprocess.check_output(["git", *args])

def fingerprint(revision, suite, scopes, runtime):
    commit = git("rev-parse", "--verify", "--end-of-options", revision + "^{commit}").decode().strip()
    paths = sorted(set(scopes))
    if not paths or not suite or not runtime:
        raise ValueError("suite, dependency paths and runtime required")
    entries = {}
    for path in paths:
        if path.startswith(("/", "-", ":")) or ".." in path.split("/") or not path:
            raise ValueError("unsafe dependency path")
        # Literal tracked pathspec; no checkout, filesystem write or untracked input.
        tree = git("--literal-pathspecs", "ls-tree", "-r", "-z", commit, "--", path)
        if not tree:
            raise ValueError("missing dependency: " + path)
        entries[path] = hashlib.sha256(tree).hexdigest()
    inputs = {"schema": SCHEMA, "suite": suite, "runtime": runtime, "dependencies": entries}
    digest = hashlib.sha256(json.dumps(inputs, sort_keys=True, separators=(",", ":")).encode()).hexdigest()
    return {"commit": commit, "fingerprint": digest, **inputs}

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--revision", default="HEAD")
    parser.add_argument("--suite", required=True)
    parser.add_argument("--runtime", required=True, help="Exact runtime/configuration identity, not secrets")
    parser.add_argument("--scope", action="append", required=True)
    args = parser.parse_args()
    print(json.dumps(fingerprint(args.revision, args.suite, args.scope, args.runtime), sort_keys=True))

if __name__ == "__main__":
    main()
