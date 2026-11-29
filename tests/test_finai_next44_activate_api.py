#!/usr/bin/env python3
"""Focused synthetic tests for reversible FinAI API activation."""
import contextlib
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest import mock

SCRIPT = Path(__file__).resolve().parents[1] / 'ops' / 'finai-next44-activate-api.py'
spec = importlib.util.spec_from_file_location('finai_activate', SCRIPT)
activation = importlib.util.module_from_spec(spec)
spec.loader.exec_module(activation)


class ApiActivationTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.private = self.root / 'private'
        self.doc = self.root / 'public'
        self.backup = self.root / 'recovery'
        for directory in (self.private, self.doc, self.backup):
            directory.mkdir(mode=0o700)
        self.old = b'# Existing cPanel settings\n<IfModule php_module>\nphp_flag display_errors Off\n</IfModule>\n'
        (self.doc / '.htaccess').write_bytes(self.old)
        (self.doc / '.htaccess').chmod(0o644)
        self.php = activation.wrapper(self.private)
        self.pointer = b'{"commit":"synthetic"}\n'
        self.fds = [os.open(path, os.O_RDONLY | os.O_DIRECTORY) for path in (self.doc, self.private, self.backup)]
        self.uid_patch = mock.patch.object(activation, 'UID', os.getuid())
        self.uid_patch.start()
        self.addCleanup(self.uid_patch.stop)
        self.addCleanup(self.tmp.cleanup)
        for fd in self.fds:
            self.addCleanup(os.close, fd)

    def activate(self, callback):
        return activation.activate(*self.fds, self.old, 0o644, self.php, self.pointer, run_smoke=callback)

    def test_success_preserves_existing_config_and_keeps_verified_rollback(self):
        def smoke():
            self.assertTrue((self.doc / '.htaccess').read_bytes().startswith(self.old))
            self.assertIn(b'RewriteRule ^ index.php', (self.doc / '.htaccess').read_bytes())
            self.assertEqual((self.doc / 'index.php').read_bytes(), self.php)
            self.assertEqual((self.private / 'active-release.json').read_bytes(), self.pointer)
        previous = os.umask(0o077)
        try:
            backup = self.activate(smoke)
        finally:
            os.umask(previous)
        self.assertEqual((self.backup / backup).read_bytes(), self.old)
        self.assertEqual((self.backup / backup).stat().st_mode & 0o777, 0o600)
        self.assertEqual((self.doc / 'index.php').stat().st_mode & 0o777, 0o644)
        self.assertEqual((self.doc / '.htaccess').stat().st_mode & 0o777, 0o644)
        self.assertEqual((self.private / 'active-release.json').stat().st_mode & 0o777, 0o600)

    def test_failed_live_check_restores_exact_previous_public_state(self):
        def fail():
            raise activation.Denied('synthetic health failure')
        result = io.StringIO()
        with contextlib.redirect_stdout(result), self.assertRaises(activation.Denied):
            self.activate(fail)
        self.assertIn('FINAI_API_ROLLBACK=PASS', result.getvalue())
        self.assertEqual((self.doc / '.htaccess').read_bytes(), self.old)
        self.assertFalse((self.doc / 'index.php').exists())
        self.assertFalse((self.private / 'active-release.json').exists())
        backups = list(self.backup.iterdir())
        self.assertEqual(len(backups), 1)
        self.assertEqual(backups[0].read_bytes(), self.old)

    def test_preexisting_index_is_never_overwritten_or_deleted(self):
        (self.doc / 'index.php').write_bytes(b'existing')
        with contextlib.redirect_stdout(io.StringIO()), self.assertRaises(FileExistsError):
            self.activate(lambda: self.fail('unexpected live check'))
        self.assertEqual((self.doc / 'index.php').read_bytes(), b'existing')
        self.assertEqual((self.doc / '.htaccess').read_bytes(), self.old)
        self.assertFalse((self.private / 'active-release.json').exists())

    def test_concurrent_htaccess_change_is_never_overwritten_during_rollback(self):
        def fail_after_change():
            (self.doc / '.htaccess').write_bytes(b'independently modified')
            raise activation.Denied('synthetic failure')
        result = io.StringIO()
        with contextlib.redirect_stdout(result), self.assertRaises(activation.Denied):
            self.activate(fail_after_change)
        self.assertIn('FINAI_API_ROLLBACK=NO_GO', result.getvalue())
        self.assertEqual((self.doc / '.htaccess').read_bytes(), b'independently modified')

    def test_conflicting_existing_rewrite_is_rejected(self):
        with self.assertRaises(activation.Denied):
            activation.safe_htaccess(b'RewriteEngine On\nRewriteRule ^ elsewhere [L]\n')

    def test_public_root_rejects_unexpected_or_linked_files(self):
        (self.doc / '.user.ini').write_text('')
        (self.doc / 'php.ini').write_text('')
        (self.doc / '.well-known').mkdir()
        activation.public_boundary(self.fds[0], os.getuid())
        (self.doc / '.env').write_text('synthetic')
        with self.assertRaises(activation.Denied):
            activation.public_boundary(self.fds[0], os.getuid())
        (self.doc / '.env').unlink()
        (self.doc / 'php.ini').unlink()
        (self.doc / 'php.ini').symlink_to(self.doc / '.user.ini')
        with self.assertRaises(activation.Denied):
            activation.public_boundary(self.fds[0], os.getuid())

    def test_synthetic_database_is_restricted_to_disposable_ci(self):
        with mock.patch.dict(os.environ, {'CI': 'false', 'GITHUB_ACTIONS': 'false'}):
            with self.assertRaises(activation.Denied):
                activation.wrapper(self.private, ci_synthetic=True)
        with mock.patch.dict(os.environ, {'CI': 'true', 'GITHUB_ACTIONS': 'true'}):
            with self.assertRaises(activation.Denied):
                activation.wrapper('/home/einteg86/private', ci_synthetic=True)
            self.assertIn(b"'DB_DATABASE'=>'finai_ci_disposable'", activation.wrapper(self.private, ci_synthetic=True))
        self.assertIn(b"'DB_DATABASE'=>'einteg86_finai_dev'", self.php)

    def test_release_manifest_detects_tampering_extra_files_and_symlinks(self):
        release = self.root / 'release'
        files = {'vendor/autoload.php': b'autoload', 'bootstrap/app.php': b'app',
                 'public/finai-api-build.json': b'marker'}
        rows = []
        for name, data in files.items():
            path = release / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
            rows.append({'path': name, 'size': len(data), 'sha256': hashlib.sha256(data).hexdigest()})
        manifest = {'application': 'finai-laravel-private', 'commit': activation.COMMIT,
                    'archive_sha256': activation.ARCHIVE_SHA, 'files': rows}
        self.assertEqual(activation.verify_release(release, os.getuid(), manifest), 3)
        cache = release / 'bootstrap/cache'
        cache.mkdir()
        (cache / 'packages.php').write_bytes(b'ignored runtime cache')
        self.assertEqual(activation.verify_release(release, os.getuid(), manifest), 3)
        (release / 'vendor/autoload.php').write_bytes(b'tampered')
        with self.assertRaises(activation.Denied):
            activation.verify_release(release, os.getuid(), manifest)
        (release / 'vendor/autoload.php').write_bytes(b'autoload')
        (release / 'unreviewed').write_text('unexpected')
        with self.assertRaises(activation.Denied):
            activation.verify_release(release, os.getuid(), manifest)
        (release / 'unreviewed').unlink()
        (release / 'vendor/autoload.php').unlink()
        (release / 'vendor/autoload.php').symlink_to(release / 'bootstrap/app.php')
        with self.assertRaises(OSError):
            activation.verify_release(release, os.getuid(), manifest)

    def test_smoke_checks_exact_marker_database_denial_and_all_private_paths(self):
        calls = []
        def fetch(url, body=True):
            calls.append((url, body))
            if url.endswith('/up') and url.startswith('http:'):
                return 301, b'', 'https://api.e-integrator.si/up'
            if url.endswith('/up'):
                return 200, b'ok', None
            if url.endswith('/finai-api-build.json'):
                return 200, json.dumps({'application': 'finai-ledger-api', 'commit': activation.COMMIT}).encode(), None
            if url.endswith('/api/readiness'):
                return 200, b'{"status":"database-reachable"}', None
            if url.endswith('/api/me'):
                return 401, b'', None
            return 404, b'', None
        activation.smoke(fetch)
        self.assertEqual(sum(url.endswith(path) for path in activation.PRIVATE_PATHS for url, _ in calls), len(activation.PRIVATE_PATHS))
        self.assertTrue(all(not body for url, body in calls if any(url.endswith(p) for p in activation.PRIVATE_PATHS)))

        def leaking(url, body=True):
            if url.endswith('/.env'):
                return 200, b'never print this', None
            return fetch(url, body)
        with self.assertRaises(activation.Denied) as error:
            activation.smoke(leaking)
        self.assertNotIn('never print this', str(error.exception))


if __name__ == '__main__':
    unittest.main()
