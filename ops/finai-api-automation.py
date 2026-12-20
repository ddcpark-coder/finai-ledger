#!/usr/bin/env python3
"""Dedicated FinAI API transport. No shell, migrations or auth changes."""
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tarfile
import tempfile

# Installed together with the previously reviewed NEXT44/45 modules.
sys.dont_write_bytecode = True
import importlib.util

def load(filename):
    path = Path(__file__).with_name(filename)
    spec = importlib.util.spec_from_file_location(filename, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module

COMMIT = re.compile(r"[0-9a-f]{40}")
SHA = re.compile(r"[0-9a-f]{64}")
LIMIT = 15_000_000

class Denied(Exception):
    pass

def parse(command):
    parts = command.split(":")
    if parts == ["finai", "api", "status", "v1"]:
        return ("status", ())
    if len(parts) == 7 and parts[:4] == ["finai", "api", "stage", "v1"]:
        values = parts[4:]
        if COMMIT.fullmatch(values[0]) and all(SHA.fullmatch(x) for x in values[1:]):
            return ("stage", tuple(values))
    if len(parts) == 9 and parts[:4] == ["finai", "api", "promote", "v1"]:
        values = parts[4:]
        if COMMIT.fullmatch(values[0]) and SHA.fullmatch(values[1]) and COMMIT.fullmatch(values[2]) and all(SHA.fullmatch(x) for x in values[3:]) and values[0] != values[2]:
            return ("promote", tuple(values))
    raise Denied("unknown API operation")

def digest(data):
    return hashlib.sha256(data).hexdigest()

def read_frame(stream, archive_sha, manifest_sha):
    header = stream.read(8)
    if len(header) != 8:
        raise Denied("missing manifest length")
    size = int.from_bytes(header, "big")
    if not 0 < size <= LIMIT:
        raise Denied("manifest exceeds limit")
    manifest = stream.read(size)
    archive = stream.read(LIMIT + 1)
    if len(manifest) != size or not 0 < len(archive) <= LIMIT:
        raise Denied("invalid artifact length")
    if digest(archive) != archive_sha or digest(manifest) != manifest_sha:
        raise Denied("artifact digest mismatch")
    return archive, manifest

def migration_rows(manifest):
    return {r["path"]: r["sha256"] for r in manifest["files"]
            if r["path"].startswith("database/migrations/")}

def same_schema(old, new):
    if not migration_rows(old) or migration_rows(old) != migration_rows(new):
        raise Denied("migration changes require a separate reviewed release")

def bounded_archive(path):
    count = total = 0
    with tarfile.open(path, "r:gz") as tar:
        for item in tar:
            count += 1
            total += item.size
            if count > 25000 or total > 300_000_000 or item.size > LIMIT:
                raise Denied("expanded artifact exceeds limits")

def pointer(a, fd):
    data, mode = a.checked_file(fd, "active-release.json", a.UID, 4096, private=True)
    p = json.loads(data)
    if mode != 0o600 or set(p) != {"commit", "archive_sha256"} or not COMMIT.fullmatch(p["commit"]) or not SHA.fullmatch(p["archive_sha256"]):
        raise Denied("invalid active pointer")
    return p

def existing_or_create(a, fd, name, data):
    try:
        a.create_new(fd, name, data, 0o600)
    except FileExistsError:
        existing, mode = a.checked_file(fd, name, a.UID, LIMIT, private=True, digest=digest(data))
        if mode != 0o600 or existing != data:
            raise Denied("different staged artifact")

def verified_manifest(a, packaging, fd, old, old_sha):
    prefix = "finai-api-" + old[:12]
    old_manifest, _ = a.checked_file(fd, prefix + "-manifest.json", a.UID, LIMIT, private=True)
    a.checked_file(fd, prefix + "-package.tar.gz", a.UID, LIMIT, private=True, digest=old_sha)
    packaging.verify(a.PRIVATE / (prefix + "-package.tar.gz"), json.loads(old_manifest), expected_commit=old)
    return old_manifest

def verify_active(a, packaging, fd, opened, old, old_sha, old_manifest):
    a.COMMIT, a.ARCHIVE_SHA = old, old_sha
    a.RELEASE = a.PRIVATE / ("release-" + old + "-" + old_sha[:12])
    opened.append(a.directory(a.RELEASE, a.UID, private=True))
    a.verify_release(a.RELEASE, a.UID, json.loads(old_manifest))
    shared = a.directory(a.SHARED, a.UID, private=True)
    opened.append(shared)
    a.checked_file(shared, ".env", a.UID, 50000, private=True)
    recovery = a.directory(a.RECOVERY, a.UID, private=True)
    opened.append(recovery)
    doc = a.directory(a.DOCROOT, a.UID)
    opened.append(doc)
    switch = load("finai-next45-api-switch.py")
    backups = [n for n in os.listdir(recovery) if re.fullmatch(r"api-htaccess-\d{8}T\d{6}Z-[0-9a-f]{12}\.bak", n)]
    if len(backups) != 1:
        raise Denied("ambiguous routing recovery point")
    switch.active_public_boundary(doc, recovery, backups[0])
    a.database_check()
    if pointer(a, fd) != {"commit": old, "archive_sha256": old_sha}:
        raise Denied("active release changed during checks")
    return recovery, backups

def main():
    operation, args = parse(os.environ.get("SSH_ORIGINAL_COMMAND", ""))
    a = load("finai-next44-activate-api.py")
    packaging = load("finai-laravel-release.py")
    a.identity()
    os.umask(0o077)
    fd = a.directory(a.PRIVATE, a.UID, private=True)
    opened = [fd]
    try:
        p = pointer(a, fd)
        if operation == "status":
            print("FINAI_API_GATE=v1")
            print("FINAI_API_STAGE_GUARD=db-recovery-v1")
            print("active_commit=" + p["commit"])
            print("active_archive=" + p["archive_sha256"])
            return
        incoming = a.PRIVATE / "incoming"
        incoming_fd = a.directory(incoming, a.UID, private=True)
        opened.append(incoming_fd)
        if operation == "stage":
            commit, archive_sha, manifest_sha = args
            archive, manifest = read_frame(sys.stdin.buffer, archive_sha, manifest_sha)
            old, old_sha = p["commit"], p["archive_sha256"]
            previous = verified_manifest(a, packaging, fd, old, old_sha)
            same_schema(json.loads(previous), json.loads(manifest))
            verify_active(a, packaging, fd, opened, old, old_sha, previous)
            with tempfile.TemporaryDirectory(prefix=".api-verify-", dir=incoming) as tmp:
                path = Path(tmp) / "package.tar.gz"
                path.write_bytes(archive)
                bounded_archive(path)
                packaging.verify(path, json.loads(manifest), expected_commit=commit)
            prefix = "finai-api-" + commit[:12]
            existing_or_create(a, incoming_fd, prefix + "-package.tar.gz", archive)
            existing_or_create(a, incoming_fd, prefix + "-manifest.json", manifest)
            print("FINAI_API_STAGE=PASS")
            return
        old, old_sha, new, new_sha, new_manifest_sha = args
        if p != {"commit": old, "archive_sha256": old_sha}:
            raise Denied("active release changed")
        marker, mode = a.checked_file(fd, "ALLOW_API_AUTOMATION", a.UID, 4096, private=True)
        if mode != 0o600 or marker != b"FINAI_API_AUTOMATION_APPROVED=v1\n":
            raise Denied("API promotion disabled")
        old_manifest = verified_manifest(a, packaging, fd, old, old_sha)
        prefix_new = "finai-api-" + new[:12]
        candidate, _ = a.checked_file(incoming_fd, prefix_new + "-manifest.json", a.UID, LIMIT, private=True, digest=new_manifest_sha)
        a.checked_file(incoming_fd, prefix_new + "-package.tar.gz", a.UID, LIMIT, private=True, digest=new_sha)
        candidate_manifest = json.loads(candidate)
        packaging.verify(incoming / (prefix_new + "-package.tar.gz"), candidate_manifest, expected_commit=new)
        same_schema(json.loads(old_manifest), candidate_manifest)
        recovery, backups = verify_active(a, packaging, fd, opened, old, old_sha, old_manifest)
        a.smoke()
        snapshot = load("finai-next44-db-snapshot.py")
        snapshot.COMMIT, snapshot.ARCHIVE_SHA, snapshot.RELEASE = old, old_sha, a.RELEASE
        data = snapshot.load_database_metadata()
        name, snap_sha, _ = snapshot.export_snapshot(recovery, a.UID, data["password"], data["tables"])
        del data
        subprocess.run([sys.executable, "-B", str(Path(__file__).with_name("finai-next45-api-switch.py")),
            "--previous-commit", old, "--previous-archive-sha256", old_sha,
            "--previous-manifest-sha256", digest(old_manifest),
            "--commit", new, "--archive-sha256", new_sha, "--manifest-sha256", new_manifest_sha,
            "--snapshot-name", name, "--snapshot-sha256", snap_sha,
            "--htaccess-backup", backups[0]], check=True, timeout=240)
        print("FINAI_API_PROMOTE=PASS")
    finally:
        for item in reversed(opened):
            os.close(item)

if __name__ == "__main__":
    try:
        main()
    except Exception:
        print("FINAI_API_GATE=DENIED", file=sys.stderr)
        sys.exit(64)
