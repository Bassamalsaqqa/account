"""Independent audit of the supplied verification.zip format. Python 3, Pillow and NumPy.
Read only. The review is human. This script never marks a design as accepted.
"""
import argparse, csv, io, json, hashlib
from pathlib import Path
from zipfile import ZipFile
from collections import Counter
import numpy as np
from PIL import Image

parser=argparse.ArgumentParser(description=__doc__)
parser.add_argument("archive",type=Path)
parser.add_argument("output",type=Path,help="Fresh directory for CSVs")
parser.add_argument("--require-complete",action="store_true",help="Also return exit code 1 for missing evidence or open rows")
args=parser.parse_args()
root=args.output
root.mkdir(parents=True,exist_ok=False)
z=ZipFile(args.archive)
files=set(z.namelist())
if len(files)!=len(z.namelist()) or z.testzip() is not None: raise ValueError("Duplicate members or CRC error")
print('SHA256',hashlib.sha256(args.archive.read_bytes()).hexdigest())
print('Images',sum(s.endswith('.png') for s in files))
def read(f):return json.loads(z.read(f+'.json'))
def png(f):
    with Image.open(io.BytesIO(z.read(f))) as im:
        return np.asarray(im.convert("RGBA")).astype(np.int16)
def save(name,rows):
    with (root/name).open('w',newline='',encoding='utf-8') as h:
        csv.writer(h).writerows(rows)
problems=[]
missing=[]
idx=read("assessed-web/actual/index")
targets=Path(__file__).with_name("v2-scenes.txt").read_text().splitlines()
native=read("recheck/frames")
frames=native["frames"]
print('Native revision',native["commit"],'Web qualification revision',read('web152/qualification')['commit'])
print('Web indexed candidate paths present',sum(p in files for p in idx.values()),'/',len(idx))
hashes=[]
for name,record in frames.items():
    key="recheck/frames/"+name
    if key not in files:
        missing.append(key)
        continue
    if hashlib.sha256(z.read(key)).hexdigest()!=record["sha256"] or list(png(key).shape[1::-1])!=record["px"]:
        problems.append(key)
    else:hashes.append(key)
print('Verified native hashes and dimensions',len(hashes),'/',len(frames))
pairs=[['set','frame','reported_state','reported_pixels_different','reported_pixels_total','reference_in_archive','candidate_in_archive','independent_pixel_recount']]
for family,target,candidate in [('assessed-web','expected/',''),('recheck','baseline-shell/frames/','recheck/frames/'),('web152','web152/comparison/reference/','web152/comparison/build/')]:
    rows=read(family+'/comparison/results')['results']
    names=[r["name"][:-4] for r in rows]
    if len(names)!=len(set(names)):problems.append(family+' duplicate')
    if family=="assessed-web":
        if sorted(names)!=sorted(targets):problems.append('Scene plan drift')
        if set(idx)!={r['name'][:-4] for r in rows if r['state']!='missing-build'}:problems.append('Web index drift')
    if family=="recheck" and set(frames)!={r['name'] for r in rows}:problems.append('Native index drift')
    ok=0
    for row in rows:
        name=row["name"]
        src=target+name
        dst=candidate+name if candidate else idx.get(name[:-4],"")
        status="NO PAIR"
        if src in files and dst in files:
            a,b=png(src),png(dst)
            if a.shape==b.shape:
                d=np.abs(a-b).max(2)
                y,x=np.nonzero(d)
                box=[int(x.min()),int(y.min()),int(x.max()),int(y.max())] if len(x) else None
                test=dict(changed=len(x),total=d.size,maxDelta=int(d.max()),bounds=box,width=d.shape[1],height=d.shape[0],state='changed' if len(x) else 'exact')
            else:
                test=dict(state="size",expected=list(a.shape[1::-1]),actual=list(b.shape[1::-1]))
            if all(row.get(k)==v for k,v in test.items()):
                ok+=1
                status="MATCHED"
            else:
                status="MISMATCH"
                problems.append(family+'/'+name)
        else:
            missing.append(family+'/'+name)
        pairs.append([family,name,row['state'],row.get('changed',''),row.get('total',''),src if src in files else '',dst if dst in files else '',status])
    print(family,dict(Counter(r['state'] for r in rows)),ok,'pairs reproduced')
save('comparison-index.csv',pairs)
matrix=[['platform','id','type','subject','expected','status','AR_paths_present','AR_paths_listed','EN_paths_present','EN_paths_listed','reviewer','suggested_next_check']]
for scope,directory in [('Web','assessed-web'),('Android','recheck')]:
    for table in (scope.upper(),'JOURNEYS'):
        data=csv.DictReader(io.StringIO(z.read(directory+'/coverage/'+table+'.csv').decode('utf-8-sig')))
        count=both=listed=complete=0
        for r in data:
            if table=='JOURNEYS' and r['scope'] not in ('Both',scope):continue
            count+=1
            paths=[]
            for lng in ('AR','EN'):
                refs=[x.strip() for x in r[lng+'_evidence'].split('|') if x.strip()]
                found=sum((('recheck/' if scope=='Android' else '')+ref) in files for ref in refs)
                paths.extend([found,len(refs)])
            a,b,c,d=paths
            listed+=int(b>0 and d>0)
            both+=int(a>0 and c>0)
            complete+=int(0<a==b and 0<c==d)
            note='Inspect evidence, scope, reviewer and actual outcome'
            if not (b and d):note='Capture missing language or document supported exclusion'
            elif not (a==b and c==d):note='Supply omitted evidence and verify it matches the row'
            if r['status'] not in ('PASS','EXCLUDED') or not r['reviewer'].strip() or not (0<a==b and 0<c==d):
                missing.append(scope+'/'+r['id'])
            if r['id']=='A015':note='Map previous name to SelectAllNumericField and NumericEditor'
            if r['id']=='J14':note='Prove customer and status filters, exact invoice, restored list state and focus'
            if r['id']=='J16':note='Test excess on 480.00 then Arabic 100.50 yielding 379.50'
            if r['id']=='J40':note='Show real keyboard, enlarged type and last visible action'
            subject=r.get('action') or r.get('symbol') or r.get('name') or r.get('pattern')
            matrix.append([scope,r['id'],table,subject,r.get('expected') or r.get('acceptance') or r.get('scope'),r['status'],*paths,r['reviewer'],note])
        print(scope, table, count, 'bilingual listed',listed,'both present at least once',both,'all listed files present in both languages',complete)
save('coverage-index.csv',matrix)
print('Inconsistencies',len(problems),problems[:10])
print('Missing or open checks include unpaired images and repeat across inventories. No automatic design verdict.')
if problems:raise SystemExit(2)
if args.require_complete and missing:raise SystemExit(1)
