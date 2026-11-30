#!/usr/bin/env python3
"""Read-only comparison of QA inputs. Never authorizes skipping tests."""
import argparse
import importlib.util
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location("fingerprint", ROOT / "finai-qa-fingerprint.py")
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)

def report(base, head, runtime, suites, fingerprint=module.fingerprint):
    rows = []
    for suite in suites:
        name = suite["id"]
        try:
            old = fingerprint(base, name, suite["scopes"], runtime)
            new = fingerprint(head, name, suite["scopes"], runtime)
            status = "UNCHANGED_INPUTS" if old["fingerprint"] == new["fingerprint"] else "CHANGED_INPUTS"
        except (ValueError, OSError, module.subprocess.CalledProcessError):
            status = "UNKNOWN_RUN_REQUIRED"
        rows.append({"suite": name, "status": status, "skip_authorized": False})
    return rows

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", required=True)
    parser.add_argument("--head", default="HEAD")
    parser.add_argument("--runtime", required=True)
    args = parser.parse_args()
    config = json.loads((ROOT / "finai-qa-suites.json").read_text(encoding="utf-8"))
    if config["schema"] != 1:
        raise ValueError("Unsupported registry schema")
    print(json.dumps(report(args.base, args.head, args.runtime, config["suites"]), indent=2))

if __name__ == "__main__":
    main()
