from pathlib import Path
import shutil,os,sys,re
w,out=map(Path,sys.argv[1:])
src=w
if os.environ['GROUP']=='history':
 src=next((w/'journeys').glob('session.????????'))
 dirs=[src/n for n in ('manual','evidence','recovery','cancel')]
else:dirs=list(w.glob('*-final'))
def emit(p):
 assert p.is_relative_to(src) and p.is_file() and not p.is_symlink()
 rel=p.relative_to(src)
 assert re.fullmatch(r'[A-Za-z0-9_./-]+',rel.as_posix()) and len(rel.parts)<=2
 t=out/rel
 t.parent.mkdir(parents=True,exist_ok=True)
 if p.suffix in ['.json','.jsonl']:
  assert not re.search(r'(?i)(password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40})',p.read_text()),p.name
 shutil.copyfile(p,t)
for d in dirs:
 for f in d.glob('*'):
  if f.suffix in ('.pdf','.png','.json','.jsonl'):emit(f)
if src!=w:
 if (src/'summary.json').is_file():emit(src/'summary.json')
else:
 for f in w.glob('*-final.log'):
  filtered=[]
  for row in f.read_text().splitlines():
   if not re.match(r'^(?:[a-z-]+-final/[a-zA-Z0-9_-]+ \d+ \d+$|(?:PREVIEW|ENTRY-FAIL|ENTRY-REACH|KEYBOARD-PRICE|DATE_SUMMARY|DATE_HINT|TRIAL|SEARCH|WARM|payment-recovery|summary-visible|expanded-cart|GEOMETRY|ABOVE_BAR|WARNING|PERSISTED|KEYS|POSTED|PRINT|SHARE|PDF|REVIEW|DRAFT|SHEET|RETURN|VERIFY|GAP|diagnostic|action|line|currency|quantity|balanced|ar |en |skip )\b)',row):continue
   if re.search(r'(?i)(password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|/home/|/tmp/|https?://)',row):continue
   filtered.append(row)
  (out/f.name).write_text('\n'.join(filtered)+'\n')
print('Synthetic evidence',len(list(out.rglob('*'))),'entries')
