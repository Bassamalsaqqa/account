"""Describe geometric differences in unmodified reference and observed DOM audits."""
from pathlib import Path
import csv,json,collections
root=Path(__file__).resolve().parent.parent
target=root/'assessed-web'
read=lambda f:json.loads(f.read_text())
fields=['frame','state','width','height','changed_pixels','total_pixels','max_channel_delta','difference_box','part','reference_count','observed_count','first_reference_box','first_observed_box','first_bounds_delta','first_style_differences','reference_controls','observed_controls','observed_field_issues','observed_page_overflow']
def box(e):
 return ' '.join(map(str,e['box'])) if e else ''
def counts(o):
 return ' '.join(f'{k}={v}' for k,v in sorted(collections.Counter(f['tag'] for f in o.get('fields',[])).items()))
with (target/'layout.csv').open('w',newline='') as file:
 out=csv.DictWriter(file,fieldnames=fields)
 out.writeheader()
 for result in read(target/'comparison/results.json')['results']:
  name=Path(result['name']).with_suffix('.json')
  r=read(root/'expected'/name)
  c=read(target/'actual'/name) if (target/'actual'/name).exists() else {}
  for key in sorted(set(r['parts'])|set(c.get('parts',{}))):
   a=r['parts'].get(key,[])
   b=c.get('parts',{}).get(key,[])
   if not (a or b):continue
   both=bool(a and b)
   left,right=a[0] if a else None,b[0] if b else None
   diff=' '.join(str(round(y-x,3)) for x,y in zip(left['box'],right['box'])) if both else ''
   styles=' '.join(k for k in sorted(set(left)|set(right)) if k!='box' and left.get(k)!=right.get(k)) if both else ''
   out.writerow(dict(frame=result['name'],state=result['state'],width=result.get('width'),height=result.get('height'),changed_pixels=result.get('changed'),total_pixels=result.get('total'),max_channel_delta=result.get('maxDelta'),difference_box=result.get('bounds'),part=key,reference_count=len(a),observed_count=len(b) if c else None,first_reference_box=box(left),first_observed_box=box(right),first_bounds_delta=diff,first_style_differences=styles,reference_controls=counts(r),observed_controls=counts(c),observed_field_issues=sum(bool(x['problems']) for x in c['fields']) if c else None,observed_page_overflow=c.get('overflow')))
