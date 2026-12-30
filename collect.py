"""Copy only enumerated synthetic screenshots and sanitized probe metrics."""
from pathlib import Path
import json
import re
import shutil
import sys

work, out = map(Path, sys.argv[1:])
source = work / 'assistant-final'
if source.is_symlink() or not source.is_dir() or out.is_symlink():
    sys.exit('Invalid output directory')
report = source / 'results.json'
if report.is_symlink() or not report.is_file():
    sys.exit('Missing observations')
raw = report.read_text()
if re.search(r'(?i)(password|cookie|authorization:|CSRF_TOKEN|APP_KEY|5550000000|@example\.test|dev_ui_tester_|eyJ[A-Za-z0-9_-]{40}|bearer |session_token|request_key|review_digest|review_ref|operation_ref|client_event_id)', raw):
    sys.exit('Private data in observations')
data = json.loads(raw)
if data['candidate'] != '4f550095d7bd9cb6822cc404e5e16374ba081a33':
    sys.exit('Wrong candidate')
scenes = set('input filled initial return-edit review review-effect approval saved receipt cash-empty cash-filled cash-prepare cash-revise cash-cancel cancelled stopped'.split())
files = []
for run in data['runs']:
    size = (run['width'], run['height'])
    if run['lang'] not in ('en', 'ar') or size not in ((390, 844), (320, 740)):
        sys.exit('Invalid session')
    for capture in run['captures']:
        name = capture['file']
        scene = name.split('__')[0]
        if scene not in scenes or name != f"{scene}__{run['lang']}__{size[0]}x{size[1]}.png":
            sys.exit('Unexpected capture')
        p = source / name
        if p.is_symlink() or not p.is_file():
            sys.exit('Missing image')
        with p.open('rb') as image:
            header = image.read(24)
        if header[:8] != b'\x89PNG\r\n\x1a\n' or tuple(int.from_bytes(header[i:i+4], 'big') for i in (16, 20)) != size:
            sys.exit('Invalid image')
        files.append(p)
dest = out / source.name
dest.mkdir()
for p in [report, *files]:
    shutil.copyfile(p, dest / p.name)
