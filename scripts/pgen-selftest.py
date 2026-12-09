#!/usr/bin/env python3
"""Offline pGen regressions: strict 9B lock, 4B/9B worker routing and isolation."""
from __future__ import annotations
import copy
import hashlib
import importlib.util
import json
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def load(name: str, file: Path):
    spec = importlib.util.spec_from_file_location(name, file)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


profiles = load('pgen_profiles_test', ROOT / 'tools' / 'image' / 'pgen_profiles.py')
worker = load('pgen_worker_test', ROOT / 'tools' / 'image' / 'image_service.py')
base = json.loads((ROOT / 'config' / 'image' / 'mara-image.json').read_text(encoding='utf-8'))
spike = json.loads((ROOT / 'tools' / 'image_spike' / 'models.json').read_text(encoding='utf-8'))
specs = spike['groups'][profiles.QUALITY]['files']
rows = [
    dict(role=f['role'], repo=f['repo'], path=f['path'], size=f['size'],
         license=f['license'], revision='a'*40, sha256='b'*64, hf_sha256='b'*64,
         file=f['repo'].replace('/', '__') + '/' + f['path'])
    for f in specs
]
lock = {'format': 1, 'group': profiles.QUALITY, 'files': rows}
reg9 = profiles.registry_from_lock(base, spike, lock)
assert reg9['model']['id'] == profiles.QUALITY
assert reg9['model']['license'] == 'FLUX Non-Commercial License v2.1'
assert reg9['measured']['large']['peak_rss_mb'] == 22605
assert reg9['files'][0]['revision'] == 'a'*40
assert base['model']['id'] == profiles.STANDARD, '4B registry must not be mutated'
assert len(reg9['files']) == 3
for field, value in [('sha256','0'), ('revision','bad'), ('repo','evil/model'),
                     ('path','../evil'), ('size',1), ('file','../etc/passwd')]:
    wrong = copy.deepcopy(lock)
    wrong['files'][0][field] = value
    try:
        profiles.registry_from_lock(base, spike, wrong)
    except ValueError:
        pass
    else:
        raise AssertionError('unsafe 9B lock was accepted: ' + field)

with tempfile.TemporaryDirectory(prefix='pgen-selftest-') as name:
    tmp = Path(name)
    file = tmp / 'pgen-9b.json'
    assert profiles.load_registry(file, base, spike) is None
    profiles.save_lock(file, lock)
    assert profiles.load_registry(file, base, spike)['model']['id'] == profiles.QUALITY
    # Public 9B Q8 is downloaded without operator HF credentials; a user
    # license receipt remains a separate prerequisite for image inference.
    # A pinned public abliterated Qwen3-4B supplies Magic without an account.
    # Original Ponpoke encoder sources are immutable and separately pinned.
    import hashlib
    ponpoke = worker.PONPOKE
    assert set(ponpoke.SOURCES) == {profiles.STANDARD, profiles.QUALITY}
    assert not ponpoke._trusted_url('http://huggingface.co/unsafe')
    assert not ponpoke._trusted_url('https://evil.example/redirect')
    assert ponpoke._trusted_url('https://cas-bridge.xethub.hf.co/file')
    for profile in (profiles.STANDARD, profiles.QUALITY):
        source, filename = ponpoke.SOURCES[profile]
        assert source.startswith('ponpoke/flux2-klein-')
        assert filename.endswith('-q8_0.gguf')
        target, record_path = ponpoke._paths(tmp / 'models', profile)
        target.parent.mkdir(parents=True, exist_ok=True)
        raw = ('test-encoder-' + profile).encode('ascii')
        target.write_bytes(raw)
        checksum = hashlib.sha256(raw).hexdigest()
        record = {'repo': source, 'filename': filename, 'license': ponpoke.LICENSE,
                  'sha256': checksum, 'revision': 'a' * 40, 'size': len(raw)}
        record_path.write_text(json.dumps(record), encoding='utf-8')
        assert ponpoke.verified(tmp / 'models', profile) == target
        assert ponpoke.install(tmp / 'models', profile, token='') == target, (
            'verified local encoder is reused without a new HF download')
        record_path.write_text(json.dumps({**record, 'sha256': '0' * 64}), encoding='utf-8')
        assert ponpoke.verified(tmp / 'models', profile) is None
        record_path.write_text(json.dumps(record), encoding='utf-8')
        target.unlink()
        assert ponpoke.verified(tmp / 'models', profile) is None
    # All installations first try a public Q8 source with an empty bearer
    # token. Test without a network connection, never requiring HF secrets.
    import unittest.mock as mock
    model_dir = tmp / 'public-models'
    model_dir.mkdir()
    public_repo, public_name = ponpoke.PUBLIC_SOURCES[profiles.QUALITY][0]
    public_bytes = b'public-9b-q8-placeholder'
    public_info = {'size': len(public_bytes), 'sha256': hashlib.sha256(public_bytes).hexdigest(),
                   'revision': 'a' * 40, 'url': 'https://cas-bridge.xethub.hf.co/dummy',
                   'requires_token': False}
    with mock.patch.object(ponpoke, '_head', return_value=public_info) as head, \
         mock.patch.object(ponpoke, '_download_verified', return_value=tmp / 'faux-9b.gguf') as download:
        assert ponpoke.install(model_dir, profiles.QUALITY, token='') == tmp / 'faux-9b.gguf'
        head.assert_called_once_with(public_repo, public_name, '')
        download.assert_called_once_with(model_dir, profiles.QUALITY, public_repo, public_name,
                                         public_info, '')
    # New 4B installations use this exact public Q8, never a private token.
    public4 = ponpoke.PUBLIC_SOURCES[profiles.STANDARD][0]
    pin4 = ponpoke.PUBLIC_PINS[public4]
    assert pin4['encoder_id'] == 'qwen3-4b-abliterated-q8_0'
    assert pin4['upstream_repo'] == 'mlabonne/Qwen3-4B-abliterated'
    info4 = {key:pin4[key] for key in ('revision','sha256','size')}
    info4.update(url='https://cas-bridge.xethub.hf.co/fixture', requires_token=False)
    with mock.patch.object(ponpoke, '_head', return_value=info4) as head, \
         mock.patch.object(ponpoke, '_download_verified', return_value=tmp/'public4.gguf') as download:
        assert ponpoke.install(model_dir, profiles.STANDARD, token='private-test-token-never-send') == tmp/'public4.gguf'
        head.assert_called_once_with(*public4, '', pin4['revision'])
        download.assert_called_once_with(model_dir, profiles.STANDARD, *public4, info4, '')
    def wrong_pin(repo, filename, token, revision='main'):
        if repo == public4[0]:return dict(info4,sha256='0'*64)
        raise RuntimeError('gated')
    with mock.patch.object(ponpoke, '_head', side_effect=wrong_pin), mock.patch.object(ponpoke, '_download_verified') as download:
        try:ponpoke.install(model_dir,profiles.STANDARD,token='')
        except RuntimeError:pass
        else:raise AssertionError('changed public pin accepted')
        download.assert_not_called()
    # Pinned cached credentials are checked against the exact approved revision too.
    fixture=b'public-4b-encoder-fixture';digest=hashlib.sha256(fixture).hexdigest()
    fixture_pin=dict(pin4,sha256=digest,size=len(fixture))
    cache=tmp/'public4-cache';target,record=ponpoke._paths(cache,profiles.STANDARD,*public4)
    target.parent.mkdir(parents=True);target.write_bytes(fixture)
    locked=dict(repo=public4[0],filename=public4[1],license=ponpoke.LICENSE,
        revision=pin4['revision'],sha256=digest,size=len(fixture))
    with mock.patch.dict(ponpoke.PUBLIC_PINS,{public4:fixture_pin}):
        record.write_text(json.dumps(locked))
        assert ponpoke.verified(cache,profiles.STANDARD)==target
        record.write_text(json.dumps(dict(locked,revision='b'*40)))
        assert ponpoke.verified(cache,profiles.STANDARD) is None
    # 4B does NOT silently switch to 9B, Q4 or the operator's private token.
    with mock.patch.object(ponpoke, '_head', side_effect=RuntimeError('gated')) as head:
        try:
            ponpoke.install(model_dir, profiles.STANDARD, token='')
        except RuntimeError as error:
            assert '4B Q8_0' in str(error)
        else:
            raise AssertionError('gated 4B must not be reported ready')
        head.assert_has_calls([mock.call(*public4, '', pin4['revision']),
            mock.call(*ponpoke.SOURCES[profiles.STANDARD], '')])
    # An existing legacy lock is verified and reused without network calls.
    existing_dir = tmp / 'existing-models'
    old_target, old_lock = ponpoke._paths(existing_dir, profiles.STANDARD)
    old_target.parent.mkdir(parents=True)
    old_target.write_bytes(b'previous-q8')
    old_lock.write_text(json.dumps({
        'repo': ponpoke.SOURCES[profiles.STANDARD][0],
        'filename': ponpoke.SOURCES[profiles.STANDARD][1],
        'license': ponpoke.LICENSE, 'sha256': hashlib.sha256(b'previous-q8').hexdigest(),
        'revision': 'a' * 40, 'size': len(b'previous-q8')
    }), encoding='utf-8')
    with mock.patch.object(ponpoke, '_head') as head:
        assert ponpoke.install(existing_dir, profiles.STANDARD, token='') == old_target
        head.assert_not_called()
    # Public locks are accepted only for allowlisted repo/file combinations.
    target, record = ponpoke._paths(model_dir, profiles.QUALITY, public_repo, public_name)
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_bytes(public_bytes)
    record.write_text(json.dumps({
        'repo': public_repo, 'filename': public_name, 'license': ponpoke.LICENSE,
        'sha256': public_info['sha256'], 'revision': 'a' * 40,
        'size': len(public_bytes)
    }), encoding='utf-8')
    assert ponpoke.verified(model_dir, profiles.QUALITY) == target
    with mock.patch.object(ponpoke, '_head') as head:
        assert ponpoke.install(model_dir, profiles.QUALITY, token='') == target
        head.assert_not_called()
    record.write_text(json.dumps({
        'repo': 'untrusted/mirror', 'filename': public_name, 'license': ponpoke.LICENSE,
        'sha256': public_info['sha256'], 'revision': 'a' * 40,
        'size': len(public_bytes)
    }), encoding='utf-8')
    assert ponpoke.verified(model_dir, profiles.QUALITY) is None
    light_base = copy.deepcopy(base)
    light_base['measured']['normal']['peak_rss_mb'] = 0  # CI has much less RAM than the production server
    svc = worker.Service(light_base, tmp / 'models', tmp / 'work', threads=3,
                         sd_cli='/bin/false')
    svc.ready = True
    svc.work.mkdir()
    svc.profiles[profiles.QUALITY] = reg9
    svc.profile_paths[profiles.STANDARD] = {'diffusion_model':'4b.gguf','llm':'qwen4.gguf','vae':'vae.safetensors'}
    svc.profile_paths[profiles.QUALITY] = {'diffusion_model':'9b.gguf','llm':'qwen8.gguf','vae':'vae.safetensors'}
    svc.ponpoke_paths[profiles.STANDARD] = 'ponpoke-4b-q8_0.gguf'
    svc.ponpoke_paths[profiles.QUALITY] = 'ponpoke-9b-q8_0.gguf'
    reg9['measured']['normal']['peak_rss_mb'] = 0
    # Do not launch sd-cli: inspect the exact job the running image service would execute.
    svc._run = lambda job, prompt: None
    job9 = svc.create('a photograph', 'normal', 42, model_id=profiles.QUALITY,
                      user_license_accepted=True, encoder_mode='magic')
    job9['state'] = 'done'
    job4 = svc.create('a drawing', 'normal', 42, model_id=profiles.STANDARD,
                      user_license_accepted=True, encoder_mode='magic')
    nine_args = svc.command(job9, 'a photograph')
    four_args = svc.command(job4, 'a drawing')
    assert nine_args[nine_args.index('--diffusion-model')+1] == '9b.gguf'
    assert nine_args[nine_args.index('--llm')+1] == 'ponpoke-9b-q8_0.gguf'
    assert four_args[four_args.index('--diffusion-model')+1] == '4b.gguf'
    assert four_args[four_args.index('--llm')+1] == 'ponpoke-4b-q8_0.gguf'
    assert job4['text_encoder'] == 'ponpoke-uncensored-q8_0'
    assert job9['text_encoder'] == 'ponpoke-uncensored-q8_0'
    job4['state'] = 'done'
    svc.ponpoke_metadata[profiles.STANDARD]={'repo':public4[0],'filename':public4[1],**pin4}
    public_job=svc.create('a cartoon fox','normal',42,model_id=profiles.STANDARD,
        user_license_accepted=True,encoder_mode='magic')
    assert public_job['text_encoder']=='qwen3-4b-abliterated-q8_0'
    assert public_job['encoder_source']==public4[0] and public_job['encoder_sha256']==pin4['sha256']
    assert svc.command(public_job,'a cartoon fox')[four_args.index('--llm')+1]=='ponpoke-4b-q8_0.gguf'
    public_job['state']='done'
    unlicensed = svc.create('baseline', 'normal', 41, model_id=profiles.STANDARD,
                           user_license_accepted=False)
    assert svc.command(unlicensed, 'baseline')[svc.command(unlicensed, 'baseline').index('--llm') + 1] == 'qwen4.gguf', (
        'other user must never inherit non-commercial Ponpoke encoder approval')
    unlicensed['state'] = 'done'
    # A licensed account still gets original Qwen in Standard mode.
    licensed_standard = svc.create('original Qwen', 'normal', 41, model_id=profiles.STANDARD,
                                   user_license_accepted=True, encoder_mode='standard')
    standard_cmd = svc.command(licensed_standard, 'original Qwen')
    assert standard_cmd[standard_cmd.index('--llm') + 1] == 'qwen4.gguf'
    assert licensed_standard['text_encoder'] == 'original'
    licensed_standard['state'] = 'done'
    # A user or worker cannot request Magic without their own receipt.
    try:
        svc.create('unlicensed magic', 'normal', 41, model_id=profiles.STANDARD,
                   user_license_accepted=False, encoder_mode='magic')
    except ValueError as error:
        assert str(error) == 'license_accept_required'
    else:
        raise AssertionError('Magic without account license was accepted')
    # An absent Magic encoder must NEVER fall back to the original Qwen.
    current_magic = svc.ponpoke_paths.pop(profiles.STANDARD)
    try:
        svc.create('no Magic installed', 'normal', 41, model_id=profiles.STANDARD,
                   user_license_accepted=True, encoder_mode='magic')
    except ValueError as error:
        assert str(error) == 'pgen_magic_unavailable'
    else:
        raise AssertionError('missing Magic silently fell back to Standard')
    # The admin can trigger verified background preparation without a terminal.
    with mock.patch.object(worker.threading, 'Thread') as thread:
        assert svc.prepare_encoder(profiles.STANDARD)
        thread.assert_called_once()
        thread.return_value.start.assert_called_once()
        assert svc.ponpoke_loading
    svc.ponpoke_loading = False
    svc.ponpoke_paths[profiles.STANDARD] = current_magic
    assert not svc.prepare_encoder('untrusted-model'), 'only the two pinned diffusion sizes are valid'
    assert svc.health()['ponpoke'][profiles.STANDARD]['ready']
    assert svc.health()['ponpoke'][profiles.QUALITY]['ready']
    assert job9['model_label'] == 'FLUX.2-klein 9B (Q8_0)'
    assert svc.public(job9)['model'] == profiles.QUALITY
    assert svc.public(job4)['model'] == profiles.STANDARD
    assert svc.health()['pgen'][profiles.QUALITY]['ready']
    # Regression: installing weights requires suitable hardware but does not
    # require an explicit CoreAI license-checkbox receipt. 9B inference does.
    # 0.8.95: the receipt lives in the installation (var/cache/generator-license.json), and an
    # operator who accepted the 9B license there made this test fail. The checks read their own
    # copy of the license text and their own receipt; the installation's receipt is never read.
    licence_root = tmp / 'licence-root'
    (licence_root / 'licenses').mkdir(parents=True)
    (licence_root / 'var' / 'cache').mkdir(parents=True)
    licence_text = (ROOT / 'licenses' / 'FLUX-NON-COMMERCIAL-v2.1.txt').read_bytes()
    (licence_root / 'licenses' / 'FLUX-NON-COMMERCIAL-v2.1.txt').write_bytes(licence_text)
    receipt = licence_root / 'var' / 'cache' / 'generator-license.json'
    installed_root = worker.ROOT
    worker.ROOT = licence_root
    try:
        assert not svc.quality_license_accepted()
        from unittest.mock import patch
        existing_paths = svc.profile_paths.pop(profiles.QUALITY)
        svc.quality_hardware_ready = lambda: True
        with patch.object(worker.threading, 'Thread') as thread:
            assert svc.install_quality(), '9B installation must start before UI consent'
            thread.assert_called_once()
            thread.return_value.start.assert_called_once()
        assert not svc.quality_license_accepted(), 'download must not silently record consent'
        assert not receipt.exists(), 'installing writes no receipt'
        svc.pgen_installing = False
        svc.profile_paths[profiles.QUALITY] = existing_paths
        # The receipt itself: only an explicit acceptance of exactly this license text counts.
        accepted = {'accepted': True, 'license_sha256': hashlib.sha256(licence_text).hexdigest()}
        receipt.write_text(json.dumps(accepted), encoding='utf-8')
        assert svc.quality_license_accepted(), 'an acceptance of this license text counts'
        for wrong in ({'license_sha256': '0' * 64}, {'accepted': 'yes'}, {'accepted': False}):
            receipt.write_text(json.dumps(dict(accepted, **wrong)), encoding='utf-8')
            assert not svc.quality_license_accepted(), 'not an acceptance: ' + json.dumps(wrong)
        receipt.write_text('{', encoding='utf-8')
        assert not svc.quality_license_accepted(), 'a broken receipt is no acceptance'
        real = licence_root / 'var' / 'cache' / 'elsewhere.json'
        real.write_text(json.dumps(accepted), encoding='utf-8')
        receipt.unlink()
        receipt.symlink_to(real)
        assert not svc.quality_license_accepted(), 'a linked receipt is no acceptance'
    finally:
        worker.ROOT = installed_root
    import inspect
    handler_source = inspect.getsource(worker.make_handler)
    assert "encoder_mode == 'magic'" in handler_source and "data.get('user_license_accepted') is not True" in handler_source, (
        "Magic and 9B jobs reject requests without that user's account license")
    try:
        svc.create('bad model', 'normal', 1, model_id='arbitrary')
    except ValueError as error:
        assert str(error) == 'pgen_unavailable'
    else:
        raise AssertionError('arbitrary model accepted')

print('CoreAI pGen: Standard/Magic x 4B/9B, no silent fallback, original Qwen and license gates OK')
