#!/usr/bin/env python3
import contextlib
import importlib.util
import io
import os
from pathlib import Path
import tarfile
import tempfile
import unittest
from unittest import mock

SCRIPT = Path(__file__).resolve().parents[1] / 'ops/finai-next45-api-switch.py'
spec = importlib.util.spec_from_file_location('next45_switch', SCRIPT)
switch = importlib.util.module_from_spec(spec)
spec.loader.exec_module(switch)


class ApiReleaseSwitchTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.private, self.recovery = self.root / 'private', self.root / 'recovery'
        self.private.mkdir(mode=0o700)
        self.recovery.mkdir(mode=0o700)
        self.old = b'{"archive_sha256":"old", "commit":"old"}\n'
        self.new = b'{"archive_sha256":"new", "commit":"new"}\n'
        (self.private / 'active-release.json').write_bytes(self.old)
        (self.private / 'active-release.json').chmod(0o600)
        self.privatefd = os.open(self.private, os.O_RDONLY | os.O_DIRECTORY)
        self.recoveryfd = os.open(self.recovery, os.O_RDONLY | os.O_DIRECTORY)
        self.uid_patch = mock.patch.object(switch.activation, 'UID', os.getuid())
        self.uid_patch.start()
        self.addCleanup(self.uid_patch.stop)
        self.addCleanup(self.temp.cleanup)
        self.addCleanup(os.close, self.privatefd)
        self.addCleanup(os.close, self.recoveryfd)

    def current(self):
        return (self.private / 'active-release.json').read_bytes()

    def test_success_creates_private_recovery_copy_and_switches_pointer(self):
        def check():
            self.assertEqual(self.current(), self.new)
        name = switch.switch_pointer(self.privatefd, self.recoveryfd, self.old, self.new, check,
                                     lambda: self.fail('unexpected rollback'))
        self.assertEqual(self.current(), self.new)
        self.assertEqual((self.recovery / name).read_bytes(), self.old)
        self.assertEqual((self.recovery / name).stat().st_mode & 0o777, 0o600)

    def test_failed_health_check_restores_and_verifies_previous_release(self):
        calls = []
        def fail():
            self.assertEqual(self.current(), self.new)
            raise switch.Denied('synthetic health failure')
        def check_old():
            self.assertEqual(self.current(), self.old)
            calls.append('restored')
        out = io.StringIO()
        with contextlib.redirect_stdout(out), self.assertRaises(switch.Denied):
            switch.switch_pointer(self.privatefd, self.recoveryfd, self.old, self.new, fail, check_old)
        self.assertEqual(self.current(), self.old)
        self.assertEqual(calls, ['restored'])
        self.assertIn('FINAI_API_UPDATE_ROLLBACK=PASS', out.getvalue())

    def test_concurrent_pointer_change_is_not_overwritten(self):
        unexpected = b'independent change'
        def fail():
            (self.private / 'active-release.json').write_bytes(unexpected)
            raise switch.Denied('synthetic health failure')
        out = io.StringIO()
        with contextlib.redirect_stdout(out), self.assertRaises(switch.Denied):
            switch.switch_pointer(self.privatefd, self.recoveryfd, self.old, self.new, fail, lambda: None)
        self.assertEqual(self.current(), unexpected)
        self.assertIn('FINAI_API_UPDATE_ROLLBACK=NO_GO', out.getvalue())

    def archive(self, name, data=b'content', kind=tarfile.REGTYPE):
        path = self.root / 'candidate.tar.gz'
        with tarfile.open(path, 'w:gz') as archive:
            info = tarfile.TarInfo(name)
            info.type = kind
            info.size = len(data) if kind == tarfile.REGTYPE else 0
            archive.addfile(info, io.BytesIO(data) if info.size else None)
        return path

    def test_verified_regular_members_are_extracted_only_to_new_tree(self):
        archive = self.archive('app/hello.php')
        dest = self.root / 'release'
        switch.extract_verified(archive, dest)
        self.assertEqual((dest / 'app/hello.php').read_bytes(), b'content')
        self.assertEqual(dest.stat().st_mode & 0o777, 0o700)
        with self.assertRaises(FileExistsError):
            switch.extract_verified(archive, dest)

    def test_traversal_and_symlink_entries_are_rejected(self):
        for name, kind in [('../escape', tarfile.REGTYPE), ('app/link', tarfile.SYMTYPE)]:
            archive = self.archive(name, kind=kind)
            with self.assertRaises(switch.Denied):
                switch.extract_verified(archive, self.root / ('bad-' + str(len(list(self.root.iterdir())))))
        self.assertFalse((self.root.parent / 'escape').exists())


if __name__ == '__main__':
    unittest.main()
