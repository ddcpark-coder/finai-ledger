import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'ops'))
import finai_storage_guard as guard


class GuardTest(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='finai-storage-test-')
        self.addCleanup(self.temp.cleanup)
        self.root=Path(self.temp.name).resolve()
        self.manifest=self.fixture(self.root)
        self.web=self.root/'finai-deploy'
        self.api=self.root/'finai-laravel-private'

    def fixture(self,home):
        web=home/'finai-deploy'
        api=home/'finai-laravel-private'
        for folder in (api/'incoming',web/'archives',web/'releases',web/'public-releases'):
            folder.mkdir(mode=0o700,parents=True)
        (web/'.finai-gate.lock').touch(mode=0o600)
        manifest={'account':'einteg86','laravel':[],'web':[],'required_bytes':1024}
        for index in range(1,7):
            content=f'synthetic release {index}'.encode()
            sha=hashlib.sha256(content).hexdigest()
            commit=hashlib.sha1(content).hexdigest()
            name='release-'+commit+'-'+sha[:12]
            for folder in (api/name,web/'releases'/sha,web/'public-releases'/sha):
                folder.mkdir(mode=0o700)
                (folder/'index.html').write_bytes(content)
                (folder/'index.html').chmod(0o600)
            (web/'archives'/(sha+'.tar.gz')).write_bytes(content)
            (api/'incoming'/('finai-api-'+commit[:12]+'-package.tar.gz')).write_bytes(content)
            receipt=dict(archive_sha256=sha,restore_archive_sha256=sha,sequence=index,
                         promoted=index!=1,protected=index==2)
            manifest['laravel'].append(dict(receipt,name=name,tree_sha256=guard.tree_hash(api/name)))
            manifest['web'].append(dict(receipt,name=sha,tree_sha256=guard.tree_hash(web/'releases'/sha),
                                        mirror_sha256=guard.tree_hash(web/'public-releases'/sha)))
        (api/'active-release.json').write_text(json.dumps({'commit':commit,'archive_sha256':sha}))
        (web/'current').symlink_to(web/'public-releases'/sha,target_is_directory=True)
        (api/'recovery-point').write_bytes(b'do not change')
        manifest.update(web_incoming_sha256=sha,laravel_incoming_sha256=sha)
        return manifest

    def inspect(self,used=68):
        return guard.preflight(self.root,self.manifest,(used*1024,100*1024))

    def test_quota_command_guards(self):
        sample=('Disk quotas for user einteg86 (uid 1256):\n'
                ' Filesystem blocks quota limit grace files quota limit grace\n'
                '/dev/test 870 1000 1200 0 34 80 100 0\n')
        self.assertEqual(guard.parse_quota(sample),(870*1024,1000*1024))
        for bad in (sample.replace('1256','1'),sample.replace('1000 1200','0 0'),
                    sample.replace('34 80','90 80'),sample+'another device',sample.replace('870','1G')):
            with self.assertRaises(guard.Blocked):
                guard.parse_quota(bad)
        for used,status in [(68,'OK'),(69,'WARN'),(84,'CRITICAL'),(89,'BLOCK')]:
            report=self.inspect(used)
            self.assertEqual(report['quota'],status)
            self.assertEqual(report['deployment_blocked'],used>=89)

    def test_automatic_selection_protected_and_unique_archives(self):
        report=self.inspect()
        for kind in ('laravel','web'):
            names=[row['name'] for row in self.manifest[kind]]
            self.assertEqual(report[kind]['active'],names[5])
            self.assertEqual(report[kind]['reserves'],[names[4],names[3]])
            self.assertEqual(report[kind]['candidates'],[names[2]])
            self.assertEqual(report[kind]['protected_count'],2)
            self.assertEqual(report[kind]['incoming'],'reuse')
        self.assertFalse(report['delete_enabled'])
        self.assertEqual(report['archives_removed'],0)
        self.assertEqual(guard.archive_action(self.web/'archives','f'*64),'stage_once')

    def test_unexpected_content_and_links_are_never_selected(self):
        old=self.api/self.manifest['laravel'][2]['name']
        (old/'unexpected').write_text('unknown')
        self.assertEqual(self.inspect()['laravel']['candidates'],[])
        mirror=self.web/'public-releases'/self.manifest['web'][2]['name']
        (mirror/'linked').symlink_to(self.api/'recovery-point')
        self.assertEqual(self.inspect()['web']['candidates'],[])
        (self.api/'release-unknown').mkdir()
        self.assertIn('release-unknown',self.inspect()['laravel']['keep'])
        (self.web/'archives'/'unexpected').touch()
        with self.assertRaises(guard.Blocked):
            self.inspect()

    def test_active_pin_rollback_and_chain_fail_closed(self):
        a=self.manifest['laravel'][-1]
        a['archive_sha256']=a['archive_sha256'][:12]+'0'*52
        with self.assertRaises(guard.Blocked):
            self.inspect()
        a['archive_sha256']=a['restore_archive_sha256']
        for item in self.manifest['web'][2:4]:
            item['restore_archive_sha256']='bad'
        with self.assertRaises(guard.Blocked):
            self.inspect()

    def test_laravel_restore_archive_must_exist_and_match(self):
        def archive(index):
            name=self.manifest['laravel'][index]['name']
            return self.api/'incoming'/('finai-api-'+name.split('-')[1][:12]+'-package.tar.gz')
        path=archive(4)
        backup=self.api/path.name
        path.rename(backup)
        self.assertIn(self.manifest['laravel'][4]['name'],self.inspect()['laravel']['reserves'])
        self.manifest['laravel_incoming_sha256']=self.manifest['laravel'][4]['archive_sha256']
        self.assertEqual(self.inspect()['laravel']['incoming'],'reuse')
        backup.unlink()
        self.assertEqual(self.inspect()['laravel']['incoming'],'stage_once')
        self.assertNotIn(self.manifest['laravel'][4]['name'],self.inspect()['laravel']['reserves'])
        archive(3).write_bytes(b'wrong archive')
        with self.assertRaises(guard.Blocked):
            self.inspect()

    def test_shared_nonblocking_installation_lock(self):
        with guard.installation_lock(self.web):
            with self.assertRaises(BlockingIOError):
                with guard.installation_lock(self.web):
                    self.fail('second writer acquired lock')
        with guard.installation_lock(self.web):
            self.assertEqual(self.inspect()['mode'],'dry-run')

    def test_dry_run_and_reversible_rotation(self):
        def restored(home,report):
            for folder in ('releases','public-releases'):
                for name in [report['web']['active'],*report['web']['reserves']]:
                    data=(home/'finai-deploy'/folder/name/'index.html').read_bytes()
                    self.assertEqual(hashlib.sha256(data).hexdigest(),name)
            for name in [report['laravel']['active'],*report['laravel']['reserves']]:
                data=(home/'finai-laravel-private'/name/'index.html').read_bytes()
                self.assertTrue(name.endswith(hashlib.sha256(data).hexdigest()[:12]))
            self.assertEqual((home/'finai-laravel-private'/'recovery-point').read_bytes(),b'do not change')
            self.assertEqual(len(list((home/'finai-deploy'/'archives').iterdir())),6)
            return True
        result=guard.rehearse_rotation(self.manifest,(10,10000),self.fixture,restored)
        self.assertEqual(result,{'mode':'rehearsal','rolled_back':3,'live_delete':False})
        with self.assertRaises(guard.Blocked):
            guard.rehearse_rotation(self.manifest,(8000,10000),self.fixture,restored)
        with self.assertRaises(guard.Blocked):
            guard.rehearse_rotation(self.manifest,(10,10000),self.fixture,lambda *_:False)

    def test_invalid_archive_hash_and_untrusted_pointer(self):
        sha=self.manifest['web'][-1]['name']
        path=self.web/'archives'/(sha+'.tar.gz')
        path.write_bytes(b'changed')
        with self.assertRaises(guard.Blocked):
            self.inspect()
        (self.web/'current').unlink()
        (self.web/'current').symlink_to(self.api)
        with self.assertRaises(guard.Blocked):
            self.inspect()
