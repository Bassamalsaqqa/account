import json,pathlib,sys
root=pathlib.Path(__file__).parent
local=(root/'trial').is_dir()
docs=['trial','proof','manual','recovery'] if local else ['evidence','manual','recovery','cancel']
merged={}
for doc in docs:
 r=json.loads((root/doc/'results.json').read_text())
 assert r['sha']==(root/'head.txt').read_text().strip()
 for c in r['checks']:
  if local and (doc=='trial' and not c['name'].endswith('grants') or doc=='proof' and c['name'].endswith('grants')): continue
  merged[doc+'-'+c['name']]=c
failures=[]
for lang in ('ar','en'):
 for suffix in ['grants','J14','J15','allocation','preview','posted','same-form','same-form-persisted','lost-reply','recovered']:
  if not any(k.endswith('-'+lang+'-'+suffix) for k in merged): failures.append(lang+' missing '+suffix)
for k,c in merged.items():
 if 'failed' in c: failures.append(k+' runner or workflow failed')
 elif k.endswith('J14') and (not c['dates'] or c['before']!=c['back'] or not c['forward'] or 'status=partial' not in c['before']['url'] or not c['before']['date']):failures.append(k+' date or partial restoration missing')
 elif k.endswith('allocation') and not all(c['rejection'].get(key) for key in ['focused','adjacent','invalid','described']): failures.append(k+' missing field feedback')
 elif k.endswith('preview') and c['fallback']: failures.append(k+' Arabic receipt needed ASCII fallback')
 elif k.endswith('same-form') and c['rejected']: failures.append(k+' Arabic allocation rejected')
 elif k.endswith('lost-reply') and not c['focused']: failures.append(k+' review focus missing')
(root/'summary.json').write_text(json.dumps(dict(sha=r['sha'],viewports=r['viewports'],open=failures,observations=merged),indent=2,ensure_ascii=False)+'\n')
print('\n'.join(failures))
