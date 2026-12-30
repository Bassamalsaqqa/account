"""Check a filled copy of the supplied CSVs. Uses only Python 3 standard library."""
import argparse,csv,sys
from pathlib import Path

def rows(path):
 with path.open(encoding="utf-8-sig",newline="") as file:
  rr=csv.DictReader(file)
  out={}
  for row in rr:
   if None in row or None in row.values():raise ValueError('Malformed row in '+path.name+' at '+str(rr.line_num))
   k=row['id'].strip()
   if not k or k in out:raise ValueError('Blank or duplicate row '+k)
   out[k]=row
  if not out:raise ValueError('Empty inventory')
  return out

def check(platform,copies):
 ref=Path(__file__).resolve().parent.parent/'coverage'
 issues=[];count=0;excluded=0
 for name in [platform.upper()+'.csv','JOURNEYS.csv']:
  root=rows(ref/name);current=rows(copies/name)
  for key in root.keys()-current.keys():issues.append('Missing '+key)
  for k,r in current.items():
   original=root.get(k,r)
   if original.get('scope','Both') not in ('Both',platform) and name=='JOURNEYS.csv':continue
   count+=1
   if set(r)!=set(original):issues.append(k+' missing or changed columns');continue
   review=['status','reviewer','AR_evidence','EN_evidence','checks_and_exceptions']
   if any(r[v]!=original[v] for v in r if v not in review):issues.append(k+' source row changed. Preserve the baseline and add any new row separately.')
   if r['status'] not in ['PASS','EXCLUDED']:issues.append(k+' '+r['status']);continue
   if r['status']=='EXCLUDED':excluded+=1
   for v in review[1:]:
    if r[v].strip().lower() in ('','-','pass','tbd','n/a','none','todo','pending','?'):issues.append(k+' missing '+v)
 print(platform,count,'rows checked,',excluded,'exclusions to inspect,',len(issues),'issues')
 for i in issues[:15]:print(i)
 if len(issues)>15: print('... plus',len(issues)-15)
 return int(bool(issues))

if __name__=='__main__':
 parser=argparse.ArgumentParser()
 parser.add_argument('platform',choices=['Web','Android'])
 parser.add_argument('completed',type=Path)
 args=parser.parse_args()
 try:sys.exit(check(args.platform,args.completed))
 except (OSError,ValueError,KeyError) as e:sys.exit(str(e))
