#!/usr/bin/env python3
"""Actual temporary Ed25519 keys and source files; no production key, network or deployment writes."""
import base64
import copy
import hashlib
import json
import os
from pathlib import Path
import socket
import shlex
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
from release_verification.crypto import VerificationError, openssl, sign
from release_verification.manifest import (build, canonical, inspect_file, load_json, RELEASE_DOMAIN, EXCEPTION_DOMAIN)
from release_verification.verify import inspect, exit_code


class ReleaseTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.keys = tempfile.TemporaryDirectory(prefix='coreai-release-test-keys-')
        cls.key = Path(cls.keys.name) / 'key.pem'
        cls.public = Path(cls.keys.name) / 'public.pem'
        cls.other = Path(cls.keys.name) / 'other.pem'
        for private, public in ((cls.key, cls.public), (Path(cls.keys.name)/'other-private.pem', cls.other)):
            openssl(['genpkey', '-algorithm', 'ED25519', '-out', str(private)])
            private.chmod(0o600)
            openssl(['pkey', '-in', str(private), '-pubout', '-out', str(public)])

    @classmethod
    def tearDownClass(cls):
        cls.keys.cleanup()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix='coreai-release-test-source-')
        self.root = Path(self.tmp.name) / 'source'
        self.root.mkdir()
        for name, body in {'VERSION':'0.9.5\n', 'NOTICE.md':'CoreAI by Studio\n', 'index.html':'CoreAI by Studio <main>hello</main>', 'module.py':'print(1)\n'}.items():
            (self.root/name).write_text(body)
        (self.root/'third_party').mkdir();(self.root/'third_party/LICENSE').write_text('Third-party terms fixture')
        self.rules = {'NOTICE.md':{'mode':'exact','markers':['CoreAI','Studio']}, 'index.html':{'mode':'markers','markers':['CoreAI','Studio']}}
        self.manifest = build(self.root, '0.9.5', 'a'*40, ['VERSION','NOTICE.md','index.html','module.py','third_party/LICENSE'], self.rules)
        self.envelope = self.seal(self.manifest)

    def tearDown(self):
        self.tmp.cleanup()

    def seal(self, payload, domain=RELEASE_DOMAIN):
        return {'payload':copy.deepcopy(payload), 'signature':sign(canonical(payload), domain, self.key)}

    def inspect(self, envelope=None, keys=None, receipts=()):
        return inspect(self.root, self.envelope if envelope is None else envelope, [self.public] if keys is None else keys, receipts, now=100)

    def test_authentic_declared_snapshot(self):
        report=self.inspect()
        self.assertEqual((report['signature'],report['snapshot'],report['legal_status'],exit_code(report)),('verified','unchanged','not_determined',0))
        self.assertEqual(report['scope'],'signed_declared_source_files')
        self.assertEqual(report['unlisted_files'],'not_assessed')
        self.assertFalse(report['review_required'])

    def test_tampered_signature_no_source_reads(self):
        envelope=copy.deepcopy(self.envelope)
        envelope['signature']['value']=base64.b64encode(b'0'*64).decode()
        with patch('release_verification.verify.inspect_file',side_effect=AssertionError('unverified metadata must not read source')):
            report=self.inspect(envelope)
        self.assertEqual(report['signature'],'unverified')
        self.assertEqual(exit_code(report),3)

    def test_changed_signed_payload_rejected(self):
        envelope=copy.deepcopy(self.envelope);envelope['payload']['version']='0.9.6'
        self.assertEqual(self.inspect(envelope)['signature'],'unverified')

    def test_unknown_anchor_and_artifact_embedded_key(self):
        self.assertEqual(self.inspect(keys=[self.other])['signature'],'unverified')
        self.assertEqual(self.inspect(keys=[])['signature'],'unverified')
        envelope=copy.deepcopy(self.envelope);envelope['public_key']=self.public.read_text()
        self.assertEqual(self.inspect(envelope)['signature'],'unverified')

    def test_allowed_source_and_operator_changes(self):
        (self.root/'module.py').write_text('print(2)\n')
        (self.root/'api').mkdir();(self.root/'api/config.local.php').write_text('private fixture not assessed')
        report=self.inspect()
        self.assertEqual(report['snapshot'],'modified')
        self.assertFalse(report['review_required'])
        self.assertEqual(exit_code(report),2)
        self.assertTrue(all(f['path']=='module.py' for f in report['findings']))

    def test_third_party_change_is_integrity_not_a_license_verdict(self):
        (self.root/'third_party/LICENSE').write_text('Updated third-party terms fixture')
        report=self.inspect()
        self.assertFalse(report['review_required'])
        self.assertEqual(report['legal_status'],'not_determined')
        self.assertEqual([f['code'] for f in report['findings']],['official_artifact_changed'])

    def test_legitimate_ui_modification_keeps_markers(self):
        (self.root/'index.html').write_text('CoreAI by Studio <main>translated and modified</main>')
        report=self.inspect()
        self.assertFalse(report['review_required'])
        self.assertEqual([f['code'] for f in report['findings']],['official_artifact_changed'])

    def test_protected_text_change_and_missing_markers(self):
        (self.root/'NOTICE.md').write_text('CoreAI by Studio changed terms')
        (self.root/'index.html').write_text('<main>removed attribution</main>')
        report=self.inspect();codes={f['code'] for f in report['findings']}
        self.assertTrue(report['review_required'])
        self.assertTrue({'protected_content_changed','protected_marker_missing'}<=codes)
        self.assertEqual(exit_code(report),4)

    def test_missing_protected_file(self):
        (self.root/'NOTICE.md').unlink()
        self.assertIn('protected_file_missing',[f['code'] for f in self.inspect()['findings']])

    def receipt(self, digest, **patches):
        data={'schema':'coreai.release-exception.v1','release_id':hashlib.sha256(canonical(self.manifest)).hexdigest(),
              'expires_at':1000,'reference':'temporary-fixture-permission','grants':[{'path':'NOTICE.md','finding':'protected_content_changed','digest':digest}]}
        data.update(patches)
        return self.seal(data,EXCEPTION_DOMAIN)

    def test_signed_exception_exact_release_and_content(self):
        (self.root/'NOTICE.md').write_text('CoreAI by Studio authorized variant')
        digest=inspect_file(self.root,'NOTICE.md')[0]
        report=self.inspect(receipts=[self.receipt(digest)])
        self.assertFalse(report['review_required'])
        self.assertIn('exception_approved',[f['code'] for f in report['findings']])
        self.assertEqual(report['snapshot'],'modified','permission never relabels a modified snapshot as original')
        for receipt in (self.receipt('0'*64),self.receipt(digest,expires_at=100),self.receipt(digest,release_id='b'*64),{'grants':[]}):
            self.assertTrue(self.inspect(receipts=[receipt])['review_required'])

    def test_exception_domain_cannot_authenticate_release(self):
        self.assertEqual(self.inspect(self.seal(self.manifest,EXCEPTION_DOMAIN))['signature'],'unverified')

    def test_malformed_and_private_paths_before_io(self):
        for path in ('../outside','/absolute','api/config.local.php','var/knowledge/private','x\\y','.git/config'):
            payload=copy.deepcopy(self.manifest);payload['files'][path]='0'*64
            with patch('release_verification.verify.inspect_file',side_effect=AssertionError('unsafe payload must not read source')):
                report=self.inspect(self.seal(payload))
            self.assertEqual(report['snapshot'],'not_checked')

    def test_links_and_special_files_are_not_followed(self):
        outside=Path(self.tmp.name)/'outside';outside.write_text('private sentinel')
        for method in ('symlink','hardlink'):
            target=self.root/'NOTICE.md';target.unlink()
            if method=='symlink':target.symlink_to(outside)
            else:os.link(outside,target)
            report=self.inspect()
            self.assertTrue(report['review_required'])
            self.assertEqual(outside.read_text(),'private sentinel')
        (self.root/'NOTICE.md').unlink();os.mkfifo(self.root/'NOTICE.md')
        self.assertTrue(self.inspect()['review_required'])

    def test_duplicate_json_keys(self):
        file=Path(self.tmp.name)/'invalid.json';file.write_text('{"payload":{},"payload":{}}')
        with self.assertRaises(VerificationError):load_json(file)
        file.write_text('{"number":NaN}')
        with self.assertRaises(VerificationError):load_json(file)

    def test_private_key_permissions_and_wrong_algorithm(self):
        unsafe=Path(self.tmp.name)/'private.pem';unsafe.write_bytes(self.key.read_bytes());unsafe.chmod(0o644)
        with self.assertRaises(VerificationError):sign(b'fixture',RELEASE_DOMAIN,unsafe)
        wrong=Path(self.tmp.name)/'ec.pem'
        openssl(['genpkey','-algorithm','EC','-pkeyopt','ec_paramgen_curve:prime256v1','-out',str(wrong)])
        wrong.chmod(0o600)
        with self.assertRaises(VerificationError):sign(b'fixture',RELEASE_DOMAIN,wrong)

    def test_no_network_and_fixed_local_crypto_commands(self):
        original=subprocess.run
        calls=[]
        def local_only(command,**kwargs):
            self.assertEqual(Path(command[0]).name,'openssl')
            self.assertIn(command[1],('pkey','pkeyutl'))
            self.assertFalse(any('://' in arg for arg in command))
            calls.append(command[1])
            return original(command,**kwargs)
        with patch('socket.socket',side_effect=AssertionError('network forbidden')),patch('subprocess.run',side_effect=local_only):
            self.assertEqual(self.inspect()['signature'],'verified')
        self.assertEqual(calls,['pkey','pkeyutl'])

    def test_verifier_cli_exit_and_no_trust_default(self):
        manifest=Path(self.tmp.name)/'manifest.json';manifest.write_text(json.dumps(self.envelope))
        command=[sys.executable,str(ROOT/'tools/coreai_release_verify.py'),'--root',str(self.root),'--manifest',str(manifest)]
        no_key=subprocess.run(command,capture_output=True,text=True)
        self.assertEqual(no_key.returncode,3)
        valid=subprocess.run(command+['--trusted-key',str(self.public)],capture_output=True,text=True)
        self.assertEqual(valid.returncode,0,valid.stderr)
        self.assertEqual(json.loads(valid.stdout)['signature'],'verified')

    def test_signing_cli_uses_committed_blobs_and_refuses_dirty_source(self):
        for command in (['git','init','-q',str(self.root)],['git','-C',str(self.root),'add','.'],
            ['git','-C',str(self.root),'-c','user.name=Fixture','-c','user.email=fixture@coreui.invalid','commit','-qm','fixture']):
            subprocess.run(command,check=True,capture_output=True)
        rules=Path(self.tmp.name)/'rules.json';rules.write_text(json.dumps(self.rules))
        output=Path(self.tmp.name)/'signed.json'
        command=[sys.executable,str(ROOT/'tools/coreai_release_sign.py'),'release','--root',str(self.root),
                 '--rules',str(rules),'--key',str(self.key),'--output',str(output)]
        done=subprocess.run(command,capture_output=True,text=True)
        self.assertEqual(done.returncode,0,done.stderr)
        self.assertEqual(self.inspect(load_json(output))['snapshot'],'unchanged')
        self.assertEqual(subprocess.run(command,capture_output=True).returncode,1,'never overwrite a historical signed artifact')
        (self.root/'module.py').write_text('dirty')
        command[-1]=str(Path(self.tmp.name)/'dirty.json')
        self.assertEqual(subprocess.run(command,capture_output=True).returncode,1)
        self.assertFalse(Path(command[-1]).exists())

    def test_anchor_rotation_and_exact_missing_file_permission(self):
        self.assertEqual(self.inspect(keys=[self.other,self.public])['signature'],'verified')
        (self.root/'NOTICE.md').unlink()
        receipt=self.receipt('absent')
        data=receipt['payload'];data['grants'][0]['finding']='protected_file_missing'
        receipt=self.seal(data,EXCEPTION_DOMAIN)
        report=self.inspect(receipts=[receipt])
        self.assertFalse(report['review_required'])
        self.assertEqual(exit_code(report),2)

    def test_ancestor_symlink_does_not_read_external_file(self):
        outside=Path(self.tmp.name)/'external';outside.mkdir();(outside/'entry').write_text('private')
        (self.root/'linked').symlink_to(outside,target_is_directory=True)
        payload=copy.deepcopy(self.manifest);payload['files']['linked/entry']='0'*64
        report=self.inspect(self.seal(payload))
        self.assertTrue(report['review_required'])
        self.assertEqual((outside/'entry').read_text(),'private')

    def test_shipping_profile_matches_actual_installer_exclusions(self):
        from release_verification.manifest import PRIVATE_PREFIXES, INSTALL_EXCLUDES
        setup=(ROOT/'setup.sh').read_text()
        start=setup.index('\nrsync -a \\\n')+1
        end=setup.index('"$SOURCE_DIR/" "$TARGET_DIR/"',start)+len('"$SOURCE_DIR/" "$TARGET_DIR/"')
        args=shlex.split(setup[start:end].replace('\\\n',' '))
        actual={arg.split('=',1)[1].rstrip('/') for arg in args if arg.startswith('--exclude=')}
        expected={p.rstrip('/') for p in PRIVATE_PREFIXES+INSTALL_EXCLUDES}|{'api/config.local.php'}
        self.assertEqual(actual,expected,'review the signed profile whenever installer exclusions change')

    def test_default_protection_rules_cover_actual_source(self):
        rules=load_json(ROOT/'config/release-protection.json')
        for path,rule in rules.items():
            self.assertFalse(inspect_file(ROOT,path,rule['markers'])[1],path)
        self.assertTrue({'LICENSE.de.md','NOTICE.md','COPYRIGHT.md','TRADEMARKS.md','admin/index.html'}<=set(rules))


if __name__=='__main__':
    unittest.main(verbosity=2)
