#!/usr/bin/env python3
"""Generate a local release evidence report; no network, credentials or tenant data."""
import argparse
import html
import json
import re
from pathlib import Path

PLATFORMS = ("web", "api", "windows", "mobile")
STATES = {"verified", "staged", "built", "unknown", "failed"}
SHA = re.compile(r"[0-9a-f]{40}")
RUN = re.compile(r"[1-9][0-9]{0,19}")

def normalize(records):
    if not isinstance(records, dict) or set(records) - set(PLATFORMS):
        raise ValueError("Invalid platform records")
    rows = []
    for platform in PLATFORMS:
        item = records.get(platform, {})
        if not isinstance(item, dict) or set(item) - {"state", "commit", "run_id"}:
            raise ValueError("Invalid release evidence")
        state = item.get("state", "unknown")
        commit = item.get("commit", "")
        run_id = item.get("run_id", "")
        if state not in STATES or not isinstance(commit, str) or not isinstance(run_id, str):
            raise ValueError("Invalid evidence fields")
        if commit and not SHA.fullmatch(commit):
            raise ValueError("Invalid commit")
        if run_id and not RUN.fullmatch(run_id):
            raise ValueError("Invalid CI run")
        if state != "unknown" and (not commit or not run_id):
            raise ValueError("Missing evidence reference")
        rows.append((platform, state, commit, run_id))
    return rows

def render(records):
    rows = normalize(records)
    cards = []
    for platform, state, commit, run_id in rows:
        link = ('<a href="https://github.com/ddcpark-coder/finai-ledger/actions/runs/'
                + run_id + '">CI evidence</a>') if run_id else "No evidence"
        cards.append(f'<section><h2>{platform.upper()}</h2><p>{html.escape(state)}</p>'
                     f'<code>{html.escape(commit or "Unverified")}</code><p>{link}</p></section>')
    return ('<!doctype html><html lang="sl"><meta charset="utf-8">'
            '<meta name="viewport" content="width=device-width,initial-scale=1">'
            '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'">'
            '<title>FinAI Release Control</title><style>'
            'body{background:#101827;color:#e5edf8;font:16px system-ui;margin:32px}'
            'main{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px}'
            'section{background:#1e293b;border:1px solid #475569;padding:20px;border-radius:12px}'
            'code{overflow-wrap:anywhere}a{color:#93c5fd}</style>'
            '<h1>FinAI Master · Release Control</h1>'
            '<p>Lokalni pregled predloženih dokazov, ne neodvisna potrditev delovanja. '
            'Brez dostopa do poslovnih podatkov in brez upravljanja strežnika.</p><main>'
            + "".join(cards) + "</main></html>")

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--evidence", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    args = parser.parse_args()
    data = json.loads(args.evidence.read_text(encoding="utf-8"))
    with args.output.open("x", encoding="utf-8") as file:
        file.write(render(data))

if __name__ == "__main__":
    main()
