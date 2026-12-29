"""Check full exported DOM field rectangles in place. No resizing, shifts or masks."""
from pathlib import Path
from PIL import Image
import csv, json, collections, sys
root=Path(__file__).resolve().parent.parent
actual=root/'assessed-web/actual'
expected=root/'expected'
def fields(folder,name):
 fields=json.loads((folder/name).with_suffix('.json').read_text())['fields']
 return {key:next(item for item in fields if item['tag']==key) for key in ('INPUT','SELECT','TEXTAREA')}
def region(img,item):
 x,y,w,h=map(round,item['box'])
 if min(x,y)<0 or x+w>img.width or y+h>img.height:return None
 return img.crop((x,y,x+w,y+h)).convert('RGBA')
def audit():
 for candidate in sorted(actual.glob('fields__*.png')):
  name=candidate.name
  a=fields(expected,name)
  b=fields(actual,name)
  with Image.open(expected/name) as p,Image.open(candidate) as q:
   for key in a:
    r=region(p,a[key]);s=region(q,b[key])
    row={'example':name,'control':key,'referenceRect':a[key]['box'],'candidateRect':b[key]['box'],
         'sameRecordedStyle':all(a[key][k]==b[key][k] for k in ('background','color','font','fontSize','radius','focus','invalid')),
         'state':'outside capture' if r is None or s is None else 'size','changed':'','pixels':''}
    if r and s and r.size==s.size:
     pixels=sum(x!=y for x,y in zip(r.getdata(),s.getdata()))
     row.update(state='changed' if pixels else 'exact',changed=pixels,pixels=r.width*r.height)
    yield row
rows=list(audit())
print(len(rows),collections.Counter(r['state'] for r in rows))
with Path(sys.argv[1]).open('x',newline='') as f:
 w=csv.DictWriter(f,fieldnames=rows[0].keys());w.writeheader();w.writerows(rows)
