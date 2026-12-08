#!/usr/bin/env python3
"""Real SDK, file-format, tampering and publication tests, without models or a database."""
from __future__ import annotations

import base64
import hashlib
import io
import importlib.util
import json
import os
from pathlib import Path
import shutil
import struct
import subprocess
import sys
import tempfile
import time
import socket
import urllib.request
import urllib.error
import http.cookiejar
import unittest
import wave
import zipfile
import zlib

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tools'))
import c2pa
from content_origin.documents import mark_docx, verify_docx
from content_origin.identity import identity, fingerprint
from content_origin.media import context, sign_media, verify_media
from content_origin.media import timestamp_url
from cryptography.hazmat.primitives import serialization
from unittest.mock import patch
from content_origin.receipts import mark_markdown, verify_markdown
from content_origin.artifacts import finalizer
from ember_artifacts import collect_outputs


def png(rgb=(50,100,150)):
    def chunk(kind,data):
        return struct.pack('>I',len(data))+kind+data+struct.pack('>I',zlib.crc32(kind+data))
    return b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',64,64,8,2,0,0,0))+chunk(b'IDAT',zlib.compress((b'\0'+bytes(rgb)*64)*64))+chunk(b'IEND',b'')


def docx():
    out=io.BytesIO()
    with zipfile.ZipFile(out,'w') as archive:
        archive.writestr('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>')
        archive.writestr('word/document.xml','<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Audit fixture</w:t></w:r></w:p></w:body></w:document>')
    return out.getvalue()


class OriginTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.operator_env={key:os.environ.pop(key) for key in ('COREUI_ORIGIN_KEY_FILE','COREUI_ORIGIN_CERT_FILE','COREUI_ORIGIN_TIMESTAMP_URL') if key in os.environ}
        cls.work=tempfile.TemporaryDirectory(prefix='coreai-origin-test-')
        cls.tmp=Path(cls.work.name)
        cls.credentials=identity(cls.tmp/'identity')
        cls.version=(ROOT/'VERSION').read_text().strip()

    @classmethod
    def tearDownClass(cls):
        cls.work.cleanup()
        os.environ.update(cls.operator_env)

    def test_real_c2pa_png_and_no_thumbnail(self):
        marked=sign_media(png(),'image/png','generated',self.version,self.credentials)
        with context() as ctx, c2pa.Reader('image/png',io.BytesIO(marked),context=ctx) as reader:
            report=json.loads(reader.json())
        self.assertIn(report['validation_state'],('Valid','Trusted'))
        manifest=report['manifests'][report['active_manifest']]
        self.assertNotIn('thumbnail',manifest)
        self.assertNotIn('PRIVATE_PROMPT',json.dumps(report))
        result=verify_media(marked,'image/png')
        self.assertTrue(result['valid'])
        self.assertEqual(result['publisher_trust'],'unverified')
        self.assertEqual(result['kind'],'generated')

    def test_wav_pcm_is_exact_and_signed(self):
        out=io.BytesIO()
        with wave.open(out,'wb') as audio:
            audio.setnchannels(1);audio.setsampwidth(2);audio.setframerate(24000)
            audio.writeframes(b'\0\0'*2400)
        marked=sign_media(out.getvalue(),'audio/wav','generated',self.version,self.credentials)
        with wave.open(io.BytesIO(marked),'rb') as audio:
            self.assertEqual(audio.readframes(2400),b'\0\0'*2400)
        self.assertTrue(verify_media(marked,'audio/wav')['valid'])
        pos=marked.index(b'data')+8
        tampered=marked[:pos]+bytes([marked[pos]^1])+marked[pos+1:]
        self.assertFalse(verify_media(tampered,'audio/wav')['valid'])

    def test_reference_and_previous_credentials_are_preserved(self):
        first=sign_media(png(),'image/png','generated',self.version,self.credentials)
        for data, sources in [(first,()),(png((80,120,160)),[(first,'image/png')])]:
            marked=sign_media(data,'image/png','modified',self.version,self.credentials,sources)
            with context() as ctx,c2pa.Reader('image/png',io.BytesIO(marked),context=ctx) as reader:
                report=json.loads(reader.json())
            self.assertEqual(len(report['manifests']),2)
            active=report['manifests'][report['active_manifest']]
            self.assertEqual(len(active['ingredients']),1)
            self.assertNotIn('thumbnail',active['ingredients'][0])
            self.assertIn(report['validation_state'],('Valid','Trusted'))

    def test_operator_identity_and_timestamp_configuration(self):
        key,cert,pem=self.credentials
        key_file=self.tmp/'configured-key.pem';cert_file=self.tmp/'configured-cert.pem'
        key_file.write_bytes(key.private_bytes(serialization.Encoding.PEM,serialization.PrivateFormat.PKCS8,serialization.NoEncryption()))
        cert_file.write_bytes(pem)
        key_file.chmod(0o600);cert_file.chmod(0o600)
        with patch.dict(os.environ,{'COREUI_ORIGIN_KEY_FILE':str(key_file),'COREUI_ORIGIN_CERT_FILE':str(cert_file)}):
            configured=identity(self.tmp/'unused')
            self.assertEqual(fingerprint(configured[1]),fingerprint(cert))
            self.assertFalse((self.tmp/'unused').exists())
        with patch.dict(os.environ,{'COREUI_ORIGIN_TIMESTAMP_URL':'http://127.0.0.1/not-allowed'}):
            with self.assertRaises(ValueError):timestamp_url()
        with patch.dict(os.environ,{'COREUI_ORIGIN_TIMESTAMP_URL':''}):
            self.assertIsNone(timestamp_url())

    def test_real_pdf_and_mp4(self):
        objects=[b'<< /Type /Catalog /Pages 2 0 R >>',b'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 150] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            b'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>']
        stream=b'BT /F1 12 Tf 20 80 Td (Synthetic audit fixture) Tj ET'
        objects.append(b'<< /Length '+str(len(stream)).encode()+b' >>\nstream\n'+stream+b'\nendstream')
        pdf=b'%PDF-1.4\n';offsets=[]
        for index,obj in enumerate(objects,1):
            offsets.append(len(pdf));pdf+=str(index).encode()+b' 0 obj\n'+obj+b'\nendobj\n'
        xref=len(pdf);pdf+=b'xref\n0 6\n0000000000 65535 f \n'
        pdf+=b''.join(f'{position:010d} 00000 n \n'.encode() for position in offsets)
        pdf+=b'trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n'+str(xref).encode()+b'\n%%EOF\n'
        signed=sign_media(pdf,'application/pdf','tool_assisted',self.version,self.credentials)
        self.assertTrue(verify_media(signed,'application/pdf')['valid'])
        video=self.tmp/'fixture.mp4'
        subprocess.run(['ffmpeg','-v','error','-f','lavfi','-i','color=c=black:s=128x128:r=10',
            '-t','0.2','-an','-c:v','libx264','-pix_fmt','yuv420p','-y',str(video)],check=True,capture_output=True,timeout=15)
        marked=sign_media(video.read_bytes(),'video/mp4','tool_assisted',self.version,self.credentials)
        self.assertTrue(verify_media(marked,'video/mp4')['valid'])
        result=self.tmp/'signed.mp4';result.write_bytes(marked)
        subprocess.run(['ffprobe','-v','error','-show_entries','stream=codec_name','-of','json',str(result)],check=True,capture_output=True,timeout=10)

    def test_pixel_change_invalidates_c2pa(self):
        marked=sign_media(png(),'image/png','modified',self.version,self.credentials)
        offset=8
        while offset<len(marked):
            length=struct.unpack_from('>I',marked,offset)[0]
            if marked[offset+4:offset+8]==b'IDAT':
                raw=bytearray(zlib.decompress(marked[offset+8:offset+8+length]));raw[1]^=1
                data=zlib.compress(raw)
                chunk=struct.pack('>I',len(data))+b'IDAT'+data+struct.pack('>I',zlib.crc32(b'IDAT'+data))
                tampered=marked[:offset]+chunk+marked[offset+length+12:]
                break
            offset+=length+12
        self.assertFalse(verify_media(tampered,'image/png')['valid'])

    def test_resave_removal_is_unknown_never_human(self):
        self.assertFalse(verify_media(png(),'image/png')['marked'])
        self.assertNotIn('human',verify_media(png(),'image/png'))

    def test_markdown_preserves_body_and_rejects_tampering(self):
        body=b'# Report\n\nOriginal text and code: `a = 1`\n'
        marked=mark_markdown(body,'mixed',self.version,self.credentials)
        self.assertTrue(marked.startswith(body))
        self.assertTrue(verify_markdown(marked)['valid'])
        self.assertFalse(verify_markdown(marked.replace(b'Original',b'Changed!'))['valid'])
        self.assertEqual(verify_markdown(marked)['signer_sha256'],fingerprint(self.credentials[1]))
        with self.assertRaises(ValueError):
            mark_markdown(marked,'mixed',self.version,self.credentials)

    def test_docx_preserves_document_and_detects_tampering(self):
        original=docx()
        marked=mark_docx(original,'tool_assisted',self.version,self.credentials)
        with zipfile.ZipFile(io.BytesIO(original)) as a, zipfile.ZipFile(io.BytesIO(marked)) as b:
            self.assertEqual(a.read('word/document.xml'),b.read('word/document.xml'))
            parts={n:b.read(n) for n in b.namelist()}
        self.assertTrue(verify_docx(marked)['valid'])
        parts['word/document.xml']=parts['word/document.xml'].replace(b'Audit',b'Other')
        out=io.BytesIO()
        with zipfile.ZipFile(out,'w') as archive:
            for name,data in parts.items():archive.writestr(name,data)
        self.assertFalse(verify_docx(out.getvalue())['valid'])

    def test_identity_persistence_permissions_and_symlink(self):
        again=identity(self.tmp/'identity')
        self.assertEqual(fingerprint(again[1]),fingerprint(self.credentials[1]))
        self.assertEqual((self.tmp/'identity/identity.pem').stat().st_mode&0o777,0o600)
        bad=self.tmp/'bad-identity';bad.mkdir(mode=0o700)
        (bad/'identity.pem').symlink_to(self.tmp/'identity/identity.pem')
        with self.assertRaises(OSError):identity(bad)

    @unittest.skipUnless(os.geteuid()==0,'root worker handoff is exercised in the built-image CI job')
    def test_root_worker_identity_handoff(self):
        with tempfile.TemporaryDirectory(prefix='coreai-origin-root-test-') as work:
            parent=Path(work);parent.chmod(0o755)
            directory=parent/'identity';directory.mkdir(mode=0o700);os.chown(directory,33,33)
            first=identity(directory)
            self.assertEqual((directory/'identity.pem').stat().st_uid,33)
            self.assertEqual((directory/'.lock').stat().st_uid,33)
            code='import sys;from pathlib import Path;sys.path.insert(0,sys.argv[1]);from content_origin.identity import identity,fingerprint;print(fingerprint(identity(Path(sys.argv[2]))[1]))'
            def become_php():
                os.setgroups([]);os.setgid(33);os.setuid(33)
            child=subprocess.run([sys.executable,'-I','-c',code,str(ROOT/'tools'),str(directory)],
                preexec_fn=become_php,capture_output=True,check=True,timeout=10)
            self.assertEqual(child.stdout.decode().strip(),fingerprint(first[1]))

    def test_artifact_finalization_hashes_final_bytes_and_skips_originals(self):
        with tempfile.TemporaryDirectory(dir=self.tmp) as work:
            base=Path(work);out=base/'out';out.mkdir()
            (out/'made.png').write_bytes(png())
            (out/'original.docx').write_bytes(docx())
            (out/'exact.py').write_bytes(b'print("unchanged code")\n')
            old=os.environ.copy()
            try:
                os.environ['COREUI_ORIGIN_PYTHON']=sys.executable
                os.environ['COREUI_ORIGIN_IDENTITY_DIR']=str(self.tmp/'identity')
                finish=finalizer(ROOT,[{'sha256':hashlib.sha256(docx()).hexdigest()}])
                manifest=collect_outputs(out,base,1,finalize=finish)
            finally:
                os.environ.clear();os.environ.update(old)
            self.assertEqual(manifest['warnings'],[])
            self.assertEqual(len(manifest['files']),3)
            for entry in manifest['files']:
                data=(base/'artifacts'/entry['storage_key']).read_bytes()
                self.assertEqual(hashlib.sha256(data).hexdigest(),entry['sha256'])
                if entry['name']=='made.png':self.assertTrue(verify_media(data,'image/png')['valid'])
                else:self.assertEqual(data,(out/entry['name']).read_bytes())

    def test_signing_failure_does_not_publish_artifact(self):
        with tempfile.TemporaryDirectory(dir=self.tmp) as work:
            base=Path(work);out=base/'out';out.mkdir();(out/'made.png').write_bytes(png())
            def unavailable(name,data):raise ValueError('origin_marking_failed')
            result=collect_outputs(out,base,2,finalize=unavailable)
            self.assertEqual(result['files'],[])
            self.assertIn('origin_marking_failed',result['warnings'])

    def test_real_php_bridge_and_source_kind(self):
        php=os.environ.get('PHP_BIN','php')
        if not shutil.which(php):self.fail('PHP runtime is required')
        source=self.tmp/'input.png';source.write_bytes(png())
        program='require "api/content_origin.php"; require "api/image_png_metadata.php"; '
        program+='$d=coreui_content_origin_mark(file_get_contents($argv[1]),".png"); '
        program+='echo json_encode([coreui_content_origin_run($d,".png","verify"),coreui_image_output_policy("Ändere die Jacke im hochgeladenen Foto zu Rot.",null,true)]);'
        env=dict(os.environ,COREUI_ORIGIN_PYTHON=sys.executable,COREUI_ORIGIN_IDENTITY_DIR=str(self.tmp/'identity'))
        result=subprocess.run([php,'-r',program,str(source)],cwd=ROOT,env=env,capture_output=True,check=True,timeout=30)
        verified,policy=json.loads(result.stdout)
        self.assertTrue(verified['valid']);self.assertEqual(policy['content_kind'],'modified')

    def test_installed_runtime_readiness_and_persistent_identity(self):
        directory=self.tmp/'runtime-identity';directory.mkdir(mode=0o700)
        env=dict(os.environ,COREUI_ORIGIN_PYTHON=sys.executable,COREUI_ORIGIN_IDENTITY_DIR=str(directory))
        command=[os.environ.get('PHP_BIN','php'),str(ROOT/'scripts/content-origin-runtime-check.php')]
        first=subprocess.run(command,cwd=ROOT,env=env,capture_output=True,timeout=30)
        self.assertEqual(first.returncode,0,first.stderr.decode())
        original=(directory/'identity.pem').read_bytes()
        second=subprocess.run(command,cwd=ROOT,env=env,capture_output=True,timeout=30)
        self.assertEqual(second.returncode,0,second.stderr.decode())
        self.assertEqual((directory/'identity.pem').read_bytes(),original)
        self.assertEqual((directory/'identity.pem').stat().st_mode&0o777,0o600)
        if os.geteuid()!=0:
            directory.chmod(0o500)
            try:
                blocked=subprocess.run(command,cwd=ROOT,env=env,capture_output=True,timeout=30)
                self.assertNotEqual(blocked.returncode,0)
                self.assertIn(b'not writable by PHP',blocked.stderr)
                self.assertNotIn(str(directory).encode(),blocked.stderr)
            finally:directory.chmod(0o700)
            self.assertEqual((directory/'identity.pem').read_bytes(),original)
        env['COREUI_ORIGIN_PYTHON']=str(self.tmp/'missing-python')
        missing=subprocess.run(command,cwd=ROOT,env=env,capture_output=True,timeout=30)
        self.assertNotEqual(missing.returncode,0)
        self.assertIn(b'Python runtime is missing',missing.stderr)
        self.assertNotIn(env['COREUI_ORIGIN_PYTHON'].encode(),missing.stderr)

    def test_installed_dependencies_do_not_bypass_or_pollute_source_checks(self):
        spec=importlib.util.spec_from_file_location('origin_branding_test',ROOT/'scripts/branding-license-selftest.py')
        module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
        with tempfile.TemporaryDirectory(dir=self.tmp) as work:
            root=Path(work);dependency=root/'var/origin-venv/lib';dependency.mkdir(parents=True)
            (dependency/'thirdparty.py').write_text(chr(8212))
            module.check_source_punctuation(root)
            (root/'owned.py').write_text(chr(8212))
            with self.assertRaises(AssertionError):module.check_source_punctuation(root)

    def test_real_http_upload_route_and_guard_contracts(self):
        # Authentication is a stand-in; the unchanged endpoint, multipart handling,
        # session rate counter, signing bridge and SDK execute for real.
        with tempfile.TemporaryDirectory(dir=self.tmp) as work:
            work=Path(work);(work/'sessions').mkdir()
            route=(ROOT/'api/content_origin_check.php').read_text()
            route=route.replace("require_once __DIR__ . '/helpers.php';",'')
            route=route.replace('__DIR__',json.dumps(str(ROOT/'api')))
            (work/'endpoint.php').write_text(route)
            stub='''<?php
session_start();
function stu_json($body,$status=200) { http_response_code($status);header('Content-Type: application/json');echo json_encode($body);exit; }
function stu_require_user_id() { if (($_SERVER['HTTP_X_TEST_USER'] ?? '')!=='7') stu_json(['ok'=>false,'error'=>'unauthorized'],401);return 7; }
function stu_csrf_token() { return 'csrf-fixture'; }
function stu_require_csrf() { if (($_SERVER['HTTP_X_COREUI_CSRF'] ?? '')!=='csrf-fixture') stu_json(['ok'=>false,'error'=>'csrf_failed'],403); }
function stu_pdo() { static $pdo; if (!$pdo) { $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION); }return $pdo; }
require __DIR__.'/endpoint.php';
'''
            (work/'router.php').write_text(stub)
            with socket.socket() as sock:
                sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
            env=dict(os.environ,COREUI_ORIGIN_PYTHON=sys.executable,COREUI_ORIGIN_IDENTITY_DIR=str(self.tmp/'identity'))
            log=open(work/'server.log','wb')
            server=subprocess.Popen([os.environ.get('PHP_BIN','php'),'-d','session.save_path='+str(work/'sessions'),'-S',f'127.0.0.1:{port}',str(work/'router.php')],cwd=ROOT,env=env,stdout=log,stderr=log)
            opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            url=f'http://127.0.0.1:{port}/api/content_origin_check.php'
            def request(method='GET',data=None,headers=None):
                try:
                    with opener.open(urllib.request.Request(url,data=data,headers=headers or {},method=method),timeout=30) as reply:
                        return reply.status,json.loads(reply.read())
                except urllib.error.HTTPError as error:
                    return error.code,json.loads(error.read())
            def upload(name,data,csrf='csrf-fixture'):
                boundary='coreai-origin-fixture-boundary'
                body=(f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()+data+f'\r\n--{boundary}--\r\n'.encode())
                return request('POST',body,{'X-Test-User':'7','X-CoreUI-CSRF':csrf,'Content-Type':'multipart/form-data; boundary='+boundary})
            try:
                for attempt in range(60):
                    try:
                        status,body=request();break
                    except urllib.error.URLError:
                        time.sleep(.05)
                else:self.fail('isolated HTTP server did not start')
                self.assertEqual(status,401)
                self.assertEqual(request(headers={'X-Test-User':'7'})[1]['csrf_token'],'csrf-fixture')
                self.assertEqual(request('DELETE',headers={'X-Test-User':'7'})[0],405)
                self.assertEqual(upload('private.png',png(),'bad-csrf')[0],403)
                self.assertEqual(upload('private.exe',b'unsupported')[0],415)
                signed=sign_media(png(),'image/png','generated',self.version,self.credentials)
                status,body=upload('private-input.png',signed)
                self.assertEqual(status,200);self.assertTrue(body['result']['valid'])
                self.assertNotIn('private-input.png',json.dumps(body))
                status,body=upload('unsigned.png',png())
                self.assertEqual(status,200);self.assertFalse(body['result']['valid'])
                for attempt in range(22):
                    status,body=upload('private.exe',b'unsupported')
                    if status==429:break
                self.assertEqual(status,429)
            finally:
                server.terminate()
                try:server.wait(timeout=3)
                except subprocess.TimeoutExpired:server.kill();server.wait()
                log.close()


if __name__=='__main__':
    unittest.main(verbosity=1)
