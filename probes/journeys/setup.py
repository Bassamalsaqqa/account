import sys,json,subprocess,pathlib,os,shutil
q=pathlib.Path(__file__).resolve().parent
w=q.parent.parent
source=pathlib.Path.cwd()
assert not (q/'app').exists()
sha=subprocess.check_output(['git','rev-parse',sys.argv[1]+'^{commit}'],text=True).strip()
assert any(p['name']=='livewire/livewire' and p['version'].lstrip('v')=='4.4.14' for p in json.load(open('composer.lock'))['packages'])
(q/'head.txt').write_text(sha+'\n')
app=q/'app'
app.mkdir()
with subprocess.Popen(['git','archive',sha],stdout=subprocess.PIPE)as git:
 subprocess.run(['tar','-x','-C',str(app)],stdin=git.stdout,check=True)
 assert git.wait()==0
for folder in ['vendor','public/build']:
 shutil.copytree(source/folder,app/folder,symlinks=True)
assert not (app/'.env').exists()
os.symlink(w/'checks',q/'checks')
p=app/'tests/Support/ReleaseUi/ReleaseUiFixtures.php'
s=p.read_text()
key='        // 15. Customer Payment against invoice (for standalone reversal test)'
assert s.count(key)==1
additional=(q/'seed.inc').read_text().replace('FIXTURE_PATH',str(q/'fixture.json'))
p.write_text(s.replace(key,additional+'\n'+key))
p=app/'tests/Support/ReleaseUi/serve.php'
p.write_text(p.read_text().replace('3342','3393').replace('8088','8096').replace('8099','8096').replace('setTimeout(60)','setTimeout(240)'))
