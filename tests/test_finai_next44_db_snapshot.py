#!/usr/bin/env python3
"""Synthetic tests for private, non-destructive FinAI table snapshots."""
import importlib.util
import io
import json
import os
from pathlib import Path
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[1] / 'ops' / 'finai-next44-db-snapshot.py'
spec = importlib.util.spec_from_file_location('finai_snapshot', SCRIPT)
snapshot = importlib.util.module_from_spec(spec)
spec.loader.exec_module(snapshot)

PASSWORD = 'Synth"\\$# test 12345'
TABLES = ['companies', 'migrations']


class SnapshotTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.private = self.root / 'private'
        self.private.mkdir(mode=0o700)
        self.directory = snapshot.private_dir(self.private, os.getuid())
        self.fake = self.root / 'dump'
        self.addCleanup(self.tmp.cleanup)
        self.addCleanup(os.close, self.directory)

    def make_dump(self, output, exit_code=0):
        source = """#!/usr/bin/env python3
import os, sys
args = sys.argv[1:]
path = args[0].split('=', 1)[1]
option = open(path, encoding='ascii').read()
expected = %r
if option != expected or %r in ' '.join(args) or %r in repr(dict(os.environ)):
    raise SystemExit(33)
sys.stdout.write(%r)
sys.stderr.write('synthetic-private-message')
raise SystemExit(%d)
""" % (snapshot.client_options('test_user', PASSWORD).decode('ascii'), PASSWORD,
        PASSWORD, output, exit_code)
        self.fake.write_text(source, encoding='utf-8')
        self.fake.chmod(0o700)

    def export(self):
        return snapshot.export_snapshot(self.directory, os.getuid(), PASSWORD, TABLES,
                                        binary=str(self.fake), host='127.0.0.1',
                                        user='test_user', database='test_database')

    def test_export_uses_memory_only_credentials_and_verifies_actual_sql(self):
        self.make_dump('CREATE TABLE `companies` (\n id int\n);\n'
                       'INSERT INTO `companies` VALUES (1);\n'
                       'CREATE TABLE `migrations` (\n id int\n);\n')
        name, digest, length = self.export()
        file = self.private / name
        meta = json.loads((self.private / (name + '.json')).read_text())
        self.assertEqual(file.stat().st_mode & 0o777, 0o600)
        self.assertEqual((self.private / (name + '.json')).stat().st_mode & 0o777, 0o600)
        self.assertEqual(meta['sha256'], digest)
        self.assertEqual(meta['table_count'], 2)
        self.assertEqual(meta['bytes'], length)
        self.assertEqual(meta['tables'], TABLES)
        self.assertNotIn(PASSWORD, json.dumps(meta))
        self.assertFalse(any(path.name.endswith('.tmp') for path in self.private.iterdir()))

    def test_failed_export_and_missing_table_leave_no_snapshot_or_secret(self):
        for output, code in (('', 9), ('CREATE TABLE `companies` (\n);\n', 0)):
            with self.subTest(code=code, output=output):
                self.make_dump(output, code)
                with self.assertRaises(snapshot.Denied) as caught:
                    self.export()
                self.assertNotIn(PASSWORD, str(caught.exception))
                self.assertNotIn('synthetic-private-message', str(caught.exception))
                self.assertEqual(list(self.private.iterdir()), [])

    def test_duplicate_extra_or_missing_table_schemas_are_rejected(self):
        for content in (
            b'CREATE TABLE `companies` (\n);\n',
            b'CREATE TABLE `companies` (\n);\nCREATE TABLE `companies` (\n);\n',
            b'CREATE TABLE `companies` (\n);\nCREATE TABLE `other` (\n);\n',
            b'USE another_database;\nCREATE TABLE `companies` (\n);\nCREATE TABLE `migrations` (\n);\n',
        ):
            with self.subTest(content=content), self.assertRaises(snapshot.Denied):
                snapshot.verify_dump(io.BytesIO(content), TABLES)

    def test_private_directory_rejects_redirects_and_broad_permissions(self):
        link = self.root / 'link'
        link.symlink_to(self.private, target_is_directory=True)
        with self.assertRaises(snapshot.Denied):
            snapshot.private_dir(link, os.getuid())
        self.private.chmod(0o755)
        with self.assertRaises(snapshot.Denied):
            snapshot.private_dir(self.private, os.getuid())

    def test_release_artifact_refuses_tampering_and_symlinks(self):
        target = self.private / 'artifact'
        target.write_bytes(b'synthetic artifact')
        target.chmod(0o600)
        import hashlib
        digest = hashlib.sha256(b'synthetic artifact').hexdigest()
        snapshot.verify_artifact(self.directory, os.getuid(), 'artifact', digest)
        with self.assertRaises(snapshot.Denied):
            snapshot.verify_artifact(self.directory, os.getuid(), 'artifact', '0' * 64)
        (self.private / 'redirect').symlink_to(target)
        with self.assertRaises(OSError):
            snapshot.verify_artifact(self.directory, os.getuid(), 'redirect', digest)

    def test_password_option_is_escaped_and_never_logged(self):
        self.assertEqual(snapshot.client_options('test_user', PASSWORD),
                         b'[client]\nuser="test_user"\npassword="Synth\\"\\\\$# test 12345"\n')
        for invalid in ('contains\nnewline', 'unicode-č'):
            with self.subTest(value=invalid), self.assertRaises(snapshot.Denied):
                snapshot.client_options('test_user', invalid)


if __name__ == '__main__':
    unittest.main()
