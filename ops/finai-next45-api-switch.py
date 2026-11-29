#!/usr/bin/env python3
"""Install a reviewed private Laravel artifact and atomically switch its pointer.

The operator supplies CI-verified digests; this script does not grant SSH access,
run migrations, change credentials, alter the web root, or enable login.
"""
import argparse
import datetime
import fcntl
import importlib.util
import json
import os
from pathlib import Path
import re
import secrets
import socket
import stat
import subprocess
import tarfile
import urllib.error


def load(name, filename):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(filename))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


activation = load('finai_activation', 'finai-next44-activate-api.py')
packaging = load('finai_packaging', 'finai-laravel-release.py')
Denied = activation.Denied
COMMIT = re.compile(r'^[0-9a-f]{40}$')
SHA = re.compile(r'^[0-9a-f]{64}$')


def checked_pointer(data, commit, digest):
    try:
        value = json.loads(data)
    except (ValueError, UnicodeError):
        raise Denied('invalid active release pointer') from None
    if value != {'commit': commit, 'archive_sha256': digest}:
        raise Denied('active release changed')


def active_public_boundary(docfd, recoveryfd, backup_name):
    if not re.fullmatch(r'api-htaccess-\d{8}T\d{6}Z-[0-9a-f]{12}\.bak', backup_name):
        raise Denied('invalid public configuration backup')
    if set(os.listdir(docfd)) != {'.htaccess', '.user.ini', 'php.ini', '.well-known', 'index.php'}:
        raise Denied('unexpected public API files')
    for name in ('.user.ini', 'php.ini', '.well-known'):
        info = os.stat(name, dir_fd=docfd, follow_symlinks=False)
        valid = stat.S_ISDIR(info.st_mode) if name == '.well-known' else stat.S_ISREG(info.st_mode)
        if not valid or info.st_uid != activation.UID or info.st_mode & 0o022:
            raise Denied('unsafe public configuration')
    entry, entry_mode = activation.checked_file(docfd, 'index.php', activation.UID, 65536)
    if entry != activation.wrapper(activation.PRIVATE) or entry_mode != 0o644:
        raise Denied('public API entry point changed')
    original, _ = activation.checked_file(recoveryfd, backup_name, activation.UID, 65536, private=True)
    live, _ = activation.checked_file(docfd, '.htaccess', activation.UID, 65536)
    if live != activation.safe_htaccess(original):
        raise Denied('public API routing changed')


def extract_verified(archive, destination):
    """Extract only previously verified regular files into a new private tree."""
    destination.mkdir(mode=0o700)
    with tarfile.open(archive, 'r:gz') as tar:
        for member in tar:
            name = member.name.rstrip('/')
            parts = activation.safe_rel(name)
            path = destination.joinpath(*parts)
            if member.isdir():
                path.mkdir(mode=0o755, parents=True, exist_ok=True)
                continue
            if not member.isfile():
                raise Denied('non-regular archive member')
            path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
            fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o644)
            source = tar.extractfile(member)
            if source is None:
                os.close(fd)
                raise Denied('unreadable archive member')
            with os.fdopen(fd, 'wb') as output, source:
                remaining = member.size
                while remaining:
                    chunk = source.read(min(1024 * 1024, remaining))
                    if not chunk:
                        raise Denied('truncated archive member')
                    output.write(chunk)
                    remaining -= len(chunk)


def switch_pointer(privatefd, recoveryfd, old, new, check_new, check_old):
    """Compare-and-swap the private pointer and restore it if live checks fail."""
    name = 'api-pointer-' + datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '-' + secrets.token_hex(6) + '.json'
    activation.create_new(recoveryfd, name, old, 0o600)
    saved, mode = activation.checked_file(recoveryfd, name, activation.UID, 4096, private=True)
    if saved != old or mode != 0o600:
        raise Denied('pointer backup verification failed')
    try:
        activation.replace_verified(privatefd, 'active-release.json', old, new, 0o600)
        check_new()
    except BaseException:
        try:
            current, mode = activation.checked_file(privatefd, 'active-release.json', activation.UID, 4096, private=True)
            if current == new and mode == 0o600:
                activation.replace_verified(privatefd, 'active-release.json', new, old, 0o600)
            elif current != old or mode != 0o600:
                raise Denied('active pointer changed independently')
            check_old()
            print('FINAI_API_UPDATE_ROLLBACK=PASS')
        except BaseException:
            print('FINAI_API_UPDATE_ROLLBACK=NO_GO')
            raise
        raise
    return name


def main():
    parser = argparse.ArgumentParser()
    for name in ('previous-commit', 'previous-archive-sha256', 'previous-manifest-sha256',
                 'commit', 'archive-sha256', 'manifest-sha256', 'snapshot-name',
                 'snapshot-sha256', 'htaccess-backup'):
        parser.add_argument('--' + name, required=True)
    args = parser.parse_args()
    if (not COMMIT.fullmatch(args.previous_commit) or not COMMIT.fullmatch(args.commit)
            or args.previous_commit == args.commit or any(not SHA.fullmatch(value) for value in (
                args.previous_archive_sha256, args.previous_manifest_sha256, args.archive_sha256,
                args.manifest_sha256, args.snapshot_sha256))):
        raise Denied('invalid pinned release identifiers')
    os.umask(0o077)
    opened = []
    try:
        activation.identity()
        privatefd = activation.directory(activation.PRIVATE, activation.UID, private=True); opened.append(privatefd)
        sharedfd = activation.directory(activation.SHARED, activation.UID, private=True); opened.append(sharedfd)
        recoveryfd = activation.directory(activation.RECOVERY, activation.UID, private=True); opened.append(recoveryfd)
        docfd = activation.directory(activation.DOCROOT, activation.UID); opened.append(docfd)
        incoming = activation.PRIVATE / 'incoming'
        incomingfd = activation.directory(incoming, activation.UID, private=True); opened.append(incomingfd)
        lock = os.open('next45-api-switch.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600, dir_fd=privatefd)
        opened.append(lock)
        info = os.fstat(lock)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != activation.UID or stat.S_IMODE(info.st_mode) != 0o600:
            raise Denied('unsafe release lock')
        fcntl.flock(lock, fcntl.LOCK_EX)
        activation.checked_file(sharedfd, '.env', activation.UID, 50000, private=True)
        active_public_boundary(docfd, recoveryfd, args.htaccess_backup)
        old, mode = activation.checked_file(privatefd, 'active-release.json', activation.UID, 4096, private=True)
        if mode != 0o600:
            raise Denied('unsafe active pointer')
        checked_pointer(old, args.previous_commit, args.previous_archive_sha256)
        activation.COMMIT, activation.ARCHIVE_SHA = args.previous_commit, args.previous_archive_sha256
        activation.RELEASE = activation.PRIVATE / ('release-' + args.previous_commit + '-' + args.previous_archive_sha256[:12])
        old_release_fd = activation.directory(activation.RELEASE, activation.UID, private=True); opened.append(old_release_fd)
        prefix = 'finai-api-' + args.previous_commit[:12]
        activation.checked_file(privatefd, prefix + '-package.tar.gz', activation.UID, activation.MAX_ARTIFACT, digest=args.previous_archive_sha256)
        manifest_bytes, _ = activation.checked_file(privatefd, prefix + '-manifest.json', activation.UID, activation.MAX_ARTIFACT, digest=args.previous_manifest_sha256)
        activation.verify_release(activation.RELEASE, activation.UID, json.loads(manifest_bytes))
        activation.verify_snapshot(recoveryfd, activation.UID, args.snapshot_name, args.snapshot_sha256)
        activation.database_check()
        addresses = {row[4][0] for row in socket.getaddrinfo('api.e-integrator.si', 443, family=socket.AF_INET, type=socket.SOCK_STREAM)}
        if addresses != {activation.EXPECTED_IP}:
            raise Denied('unexpected API DNS target')
        activation.smoke()

        prefix = 'finai-api-' + args.commit[:12]
        archive_name, manifest_name = prefix + '-package.tar.gz', prefix + '-manifest.json'
        archive_bytes, _ = activation.checked_file(incomingfd, archive_name, activation.UID, activation.MAX_ARTIFACT, digest=args.archive_sha256)
        manifest_bytes, _ = activation.checked_file(incomingfd, manifest_name, activation.UID, activation.MAX_ARTIFACT, digest=args.manifest_sha256)
        activation.create_new(privatefd, archive_name, archive_bytes, 0o600)
        activation.create_new(privatefd, manifest_name, manifest_bytes, 0o600)
        archive = activation.PRIVATE / archive_name
        manifest = json.loads(manifest_bytes)
        packaging.verify(archive, manifest, expected_commit=args.commit)
        release = activation.PRIVATE / ('release-' + args.commit + '-' + args.archive_sha256[:12])
        extract_verified(archive, release)
        activation.COMMIT, activation.ARCHIVE_SHA, activation.RELEASE = args.commit, args.archive_sha256, release
        count = activation.verify_release(release, activation.UID, manifest)
        activation.runtime_setup(privatefd, sharedfd)
        activation.identity()
        new = (json.dumps({'archive_sha256': args.archive_sha256, 'commit': args.commit}, sort_keys=True) + '\n').encode('ascii')

        def old_smoke():
            activation.COMMIT = args.previous_commit
            try:
                activation.smoke()
            finally:
                activation.COMMIT = args.commit

        backup = switch_pointer(privatefd, recoveryfd, old, new, activation.smoke, old_smoke)
        print('FINAI_API_RELEASE_FILES_VERIFIED=' + str(count))
        print('FINAI_API_PREVIOUS_POINTER_BACKUP=' + str(activation.RECOVERY / backup))
        print('FINAI_API_RELEASE=' + args.commit)
        print('FINAI_API_HEALTH_AND_BOUNDARY=PASS')
        print('FINAI_API_AUTH_RELEASE=DISABLED')
        print('FINAI_API_SECURITY_UPDATE=PASS')
    finally:
        for fd in reversed(opened):
            os.close(fd)


if __name__ == '__main__':
    try:
        main()
    except (Denied, packaging.Denied, OSError, ValueError, KeyError, TypeError, tarfile.TarError,
            subprocess.SubprocessError, urllib.error.URLError):
        raise SystemExit('FINAI_API_SECURITY_UPDATE=NO_GO; inspect private staged files before retry') from None
