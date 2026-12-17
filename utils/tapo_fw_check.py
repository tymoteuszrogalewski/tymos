#!/usr/bin/env python3
"""
tapo_fw_check.py - asks Tapo cameras (local API, pytapo) whether new firmware is waiting in the TP-Link cloud.
Read-only: never starts an upgrade. Auto-upgrade on the cameras is OFF on purpose (an update can break
RTSP/ONVIF/local API), updates are done by hand: first Basen, then Parking.

Output: one JSON line per camera on stdout:
  {"cam": "Parking", "ip": "...", "model": "C325WB", "current": "1.4.4 Build ...", "latest": "...",
   "available": false, "auto_upgrade": "off"}
  {"cam": "Basen", "ip": "...", "error": "..."}
Called by actions/tapo_fw_check.php (weekly), which sends the Telegram message.

Login: user "admin" + TP-Link account password (TAPO_CLOUD_PASS in config.inc.php), NOT the RTSP account.
pytapo is not packaged in Debian: vendored outside the repo in TAPO_LIB (see docs/INSTALL.md).
"""

import json
import sys
import types

sys.path.insert(0, '/opt/tymos/daemons')
import config  # noqa: E402

TAPO_LIB = '/opt/tymos-vendor/pytapo-3.4.45'
CAMERAS = [('Parking', 'CAM_PARKING_IP'), ('Basen', 'CAM_BASEN_IP')]


def load_pytapo():
    sys.path.insert(0, TAPO_LIB)
    # Debian ships pycryptodome as "Cryptodome"; pytapo imports "Crypto".
    import Cryptodome, Cryptodome.Cipher, Cryptodome.Cipher.AES, Cryptodome.Util, Cryptodome.Util.Padding  # noqa
    import Cryptodome.Hash, Cryptodome.Random  # noqa
    for k in list(sys.modules):
        if k.startswith('Cryptodome'):
            sys.modules['Crypto' + k[len('Cryptodome'):]] = sys.modules[k]

    # Streaming/KLAP deps (rtp, python-kasa, aiofiles, aiortc, av) are imported at module load,
    # but control calls over HTTPS never use them - stub them instead of installing.
    class _Stub(types.ModuleType):
        def __getattr__(self, n):
            if n.startswith('__'):
                raise AttributeError(n)
            return type(n, (Exception,), {})

    class _Finder:
        STUB = ('rtp', 'kasa', 'aiofiles', 'aiortc', 'av')

        def find_spec(self, name, path=None, target=None):
            if name.split('.')[0] in self.STUB:
                import importlib.machinery as m
                return m.ModuleSpec(name, self, is_package=True)
            return None

        def create_module(self, spec):
            return _Stub(spec.name)

        def exec_module(self, mod):
            mod.__path__ = []

    sys.meta_path.insert(0, _Finder())
    from pytapo import Tapo
    return Tapo


def check(Tapo, name, ip, pw):
    t = Tapo(ip, 'admin', pw, cloudPassword=pw)
    basic = t.getBasicInfo()['device_info']['basic_info']
    current = basic.get('sw_version', '')
    upd = t.isUpdateAvailable()
    info = {}
    for r in upd.get('result', {}).get('responses', []):
        if r.get('method') == 'getCloudConfig':
            info = r.get('result', {}).get('cloud_config', {}).get('upgrade_info', {})
    latest = info.get('last_version') or current
    available = str(info.get('type', '0')) != '0' or latest != current
    auto = t.getFirmwareAutoUpgradeConfig()['auto_upgrade']['common'].get('enabled', '?')
    return {'cam': name, 'ip': ip, 'model': basic.get('device_model', ''), 'current': current,
            'latest': latest, 'available': available, 'auto_upgrade': auto}


def main():
    pw = config.get('TAPO_CLOUD_PASS', '')
    if not pw:
        print(json.dumps({'cam': '-', 'error': 'brak TAPO_CLOUD_PASS w config.inc.php'}))
        return
    try:
        Tapo = load_pytapo()
    except Exception as e:
        print(json.dumps({'cam': '-', 'error': 'pytapo: %s' % str(e)[:150]}))
        return
    for name, key in CAMERAS:
        ip = config.get(key, '')
        if not ip:
            continue
        try:
            res = check(Tapo, name, ip, pw)
        except Exception as e:
            res = {'cam': name, 'ip': ip, 'error': str(e)[:200]}
        print(json.dumps(res, ensure_ascii=False))


if __name__ == '__main__':
    main()
