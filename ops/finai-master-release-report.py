#!/usr/bin/env python3
"""Generate a local release evidence report; no network, credentials or tenant data."""
import argparse
import html
import hashlib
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
        if not isinstance(item, dict) or set(item) - {"state", "commit", "run_id", "artifact_id", "zip_sha256"}:
            raise ValueError("Invalid release evidence")
        state = item.get("state", "unknown")
        commit = item.get("commit", "")
        run_id = item.get("run_id", "")
        if not isinstance(state, str) or state not in STATES or not isinstance(commit, str) or not isinstance(run_id, str):
            raise ValueError("Invalid evidence fields")
        if commit and not SHA.fullmatch(commit):
            raise ValueError("Invalid commit")
        if run_id and not RUN.fullmatch(run_id):
            raise ValueError("Invalid CI run")
        if state != "unknown" and (not commit or not run_id):
            raise ValueError("Missing evidence reference")
        if "artifact_id" in item or "zip_sha256" in item:
            aid, digest = item.get("artifact_id"), item.get("zip_sha256")
            if (state not in {"built", "staged", "verified"} or not isinstance(aid, str)
                    or not RUN.fullmatch(aid) or not isinstance(digest, str)
                    or not re.fullmatch(r"[a-f0-9]{64}", digest)):
                raise ValueError("Invalid artifact reference")
        rows.append((platform, state, commit, run_id))
    return rows

def verify_archives(records, directory):
    """Check all four original CI downloads without extracting or running them."""
    normalize(records)
    ids = set()
    for platform in PLATFORMS:
        item = records.get(platform, {})
        aid = item.get("artifact_id")
        if not aid or aid in ids:
            raise ValueError("Missing or repeated artifact for " + platform)
        ids.add(aid)
        path = directory / (platform + ".zip")
        if path.is_symlink() or not path.is_file():
            raise ValueError("Missing regular archive for " + platform)
        with path.open("rb") as source:
            digest = hashlib.file_digest(source, "sha256").hexdigest()
        if digest != item["zip_sha256"]:
            raise ValueError("SHA256 mismatch for " + platform)


def render(records, directory=None):
    if directory is not None:
        verify_archives(records, directory)
    rows = normalize(records)
    cards = []
    for platform, state, commit, run_id in rows:
        link = ('<a href="https://github.com/ddcpark-coder/finai-ledger/actions/runs/'
                + run_id + '">CI evidence</a>') if run_id else "No evidence"
        item = records.get(platform, {})
        if "artifact_id" in item:
            url = ("https://github.com/ddcpark-coder/finai-ledger/actions/runs/"
                   + run_id + "/artifacts/" + item["artifact_id"])
            status = "SHA256 potrjen lokalno" if directory is not None else "Lokalna datoteka ni preverjena"
            link += (f' · <a href="{url}">Prenesi ZIP</a></p><code>{item["zip_sha256"]}</code>'
                     f'<p>{status}')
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
    parser.add_argument("--archives", type=Path, help="Folder with web.zip, api.zip, windows.zip, mobile.zip")
    args = parser.parse_args()
    data = json.loads(args.evidence.read_text(encoding="utf-8"))
    page = render(data, args.archives)
    with args.output.open("x", encoding="utf-8") as file:
        file.write(page)

if __name__ == "__main__":
    main()
