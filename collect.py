from pathlib import Path
import shutil,sys,re
w,out=map(Path,sys.argv[1:])
src=w
def emit(p):
 assert p.is_relative_to(src) and p.is_file() and not p.is_symlink()
 rel=p.relative_to(src)
 assert re.fullmatch(r'[A-Za-z0-9_./-]+',rel.as_posix()) and len(rel.parts)<=2
 t=out/rel
 t.parent.mkdir(parents=True,exist_ok=True)
 if p.suffix in ['.json','.jsonl']:
  assert not re.search(r'(?i)(password|cookie|authorization:|CSRF_TOKEN|APP_KEY|5550000000|@example\.test|eyJ[A-Za-z0-9_-]{40})',p.read_text()),p.name
 shutil.copyfile(p,t)
d=w/'assistant-final'
assert d.is_dir() and not d.is_symlink()
emit(d/'results.json')
for f in d.glob('*.png'):
 assert re.fullmatch(r'[a-z-]+__(ar|en)__(390x844|320x740)\.png',f.name)
 emit(f)
