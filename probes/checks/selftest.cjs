const assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {PNG}=require('pngjs'),{compare,run}=require('./compare.cjs'),{cases}=require('./capture.cjs');
const root=fs.mkdtempSync(path.join(os.tmpdir(),'ink-jade-'));
try{
 let items=cases(false);
 assert.equal(items.length,556);assert.equal(cases(true).length,20);
 assert.equal(new Set(items.map(x=>x.key)).size,items.length);
 let A=new PNG({width:8,height:6}),B=new PNG({width:8,height:6});
 A.data.fill(255);B.data.fill(255);
 assert.equal(compare(A,B).state,'exact');B.data[(3*8+5)*4+1]=254;
 const c=compare(A,B);assert.deepEqual(c.bounds,[5,3,5,3]);assert.equal(c.changed,1);assert.equal(c.maxDelta,1);
 assert.equal(compare(A,new PNG({width:1,height:1})).state,'size');
 for(let key of ['a','b'])fs.mkdirSync(path.join(root,key));
 const file=(dir,n)=>path.join(root,dir,n);
 for(let d of ['a','b'])fs.writeFileSync(file(d,'same.png'),PNG.sync.write(A));
 const check=k=>run(path.join(root,'a'),path.join(root,'b'),path.join(root,k));
 assert.equal(check('same'),0);fs.writeFileSync(file('a','one.png'),PNG.sync.write(A));
 assert.equal(check('missing'),1);fs.writeFileSync(file('b','one.png'),PNG.sync.write(B));
 assert.equal(check('different'),1);assert.throws(()=>check('same'));
 fs.writeFileSync(file('b','extra.png'),PNG.sync.write(A));assert.equal(check('extra'),1);
 fs.writeFileSync(file('a','manifest.json'),JSON.stringify({scenes:['same','one','not-captured']}));
 assert.equal(check('failed-reference'),1);
 const html=fs.readFileSync(file('failed-reference','index.html'),'utf8');
 assert.ok(html.includes('missing-reference'));assert.ok(!html.includes('/*ROWS*/'));
 new Function(html.split('<script>')[1].split('</script>')[0]);
 console.log('PASS • exact, one channel, bounds, sizes, missing, extra, overwrite guard, report and scene list');
}finally{fs.rmSync(root,{recursive:true,force:true})}
