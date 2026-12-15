import sys
import unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/"ops"))
from finai_storage_policy import plan, quota_status

class StoragePolicyTest(unittest.TestCase):
    def test_quota_boundaries(self):
        for used,status in [(69,"OK"),(70,"WARN"),(85,"CRITICAL"),(90,"BLOCK")]:
            self.assertEqual(quota_status(used,100),status)
        self.assertEqual(quota_status(80,100,10),"BLOCK")
        self.assertEqual(quota_status(1,0),"UNKNOWN_BLOCK")
        self.assertEqual(quota_status(True,100),"UNKNOWN_BLOCK")
    def test_retention(self):
        names=["release-"+c*40+"-"+c*12 for c in "abcde"]
        active={"commit":"a"*40,"archive_sha256":"a"*64}
        result=plan(active,names,names[1:3],names[3:4])
        self.assertEqual(result["candidates"],names[4:])
        self.assertEqual(result["mode"],"report_only")
        with self.assertRaises(ValueError):
            plan(active,names,names[1:2])
        with self.assertRaises(ValueError):
            plan(active,names[1:],names[1:3])
        with self.assertRaises(ValueError):
            plan(active,names+["../other"],names[1:3])
    def test_projected_quota_and_pins(self):
        self.assertEqual(quota_status(69,100,1),"WARN")
        self.assertEqual(quota_status(84,100,1),"CRITICAL")
        self.assertEqual(quota_status(-1,100),"UNKNOWN_BLOCK")
        self.assertEqual(quota_status(1,100,-1),"UNKNOWN_BLOCK")
        names=["release-"+c*40+"-"+c*12 for c in "abcd"]
        active={"commit":"a"*40,"archive_sha256":"a"*64}
        with self.assertRaises(ValueError):
            plan(active,names,names[1:3],["../other"])
        with self.assertRaises(ValueError):
            plan(active,names,[names[1],names[1]])
