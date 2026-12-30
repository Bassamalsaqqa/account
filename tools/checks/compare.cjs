// Usage: node compare.cjs expected actual report. A difference in any RGBA channel fails.
const fs=require('node:fs'),path=require('node:path'),{PNG}=require('pngjs');
function compare(a,b){
 if(a.width!==b.width||a.height!==b.height)return {state:'size',expected:[a.width,a.height],actual:[b.width,b.height]};
 const {width:w,height:h}=a;let count=0,minX=w,minY=h,maxX=-1,maxY=-1,maxDelta=0;
 const diff=new PNG({width:w,height:h});
 for(let i=0;i<w*h;i++){
  let j=4*i,d=0;
  for(let k=j;k<j+4;k++)d=Math.max(d,Math.abs(a.data[k]-b.data[k]));
  const shade=Math.round((a.data[j]+a.data[j+1]+a.data[j+2])/12)+170;
  if(d){
   let x=i%w,y=Math.floor(i/w);count++;maxDelta=Math.max(maxDelta,d);
   minX=Math.min(minX,x);minY=Math.min(minY,y);maxX=Math.max(maxX,x);maxY=Math.max(maxY,y);
  }
  diff.data[j]=d?191:shade;diff.data[j+1]=d?12:shade;diff.data[j+2]=d?67:shade;diff.data[j+3]=255;
 }
 return {state:count?'changed':'exact',width:w,height:h,changed:count,total:w*h,maxDelta,bounds:count?[minX,minY,maxX,maxY]:null,diff};
}
function run(expected,actual,report){
 if(!expected||!actual||!report)throw Error('Pass reference, candidate and fresh report directories');
 const real=p=>fs.realpathSync(p);
 if(real(expected)===real(actual))throw Error('Reference and candidate are the same folder.');
 const list=p=>fs.readdirSync(p,{withFileTypes:true}).filter(f=>f.isFile()&&/^[A-Za-z0-9_-]+\.png$/.test(f.name)).map(f=>f.name);
 const a=new Set(list(expected)),b=new Set(list(actual));
 if(!a.size)throw Error('No expected PNG files. Use simple letters, digits, underscores and hyphens.');
 if(fs.existsSync(report))throw Error('Choose a fresh report directory');
 const manifest=path.join(expected,'manifest.json');
 const names=fs.existsSync(manifest)?JSON.parse(fs.readFileSync(manifest)).scenes.map(x=>x+'.png'):[];
 if(names.some(n=>!/^[A-Za-z0-9_-]+\.png$/.test(n)))throw Error('Invalid file name');
 fs.mkdirSync(report,{recursive:true});
 for(let key of ['reference','build','difference'])fs.mkdirSync(path.join(report,key));
 const results=[];
 for(let name of [...new Set([...names,...a,...b])].sort()){
  let row;
  for(let [folder,part,exists] of [[expected,'reference',a.has(name)],[actual,'build',b.has(name)]])
   if(exists)fs.copyFileSync(path.join(folder,name),path.join(report,part,name));
  if(!a.has(name)||!b.has(name))row={state:!a.has(name)?(names.includes(name)?'missing-reference':'extra'):'missing-build'};
  else{
   const read=p=>PNG.sync.read(fs.readFileSync(path.join(p,name)));
   const {diff,...info}=compare(read(expected),read(actual));row=info;
   if(diff&&row.changed)fs.writeFileSync(path.join(report,'difference',name),PNG.sync.write(diff));
  }
  results.push({name,...row});
 }
 const pending=results.filter(x=>x.state!=='exact').length;
 const issues=['issues.json'].flatMap(file=>[expected,actual].filter(p=>fs.existsSync(path.join(p,file))&&JSON.parse(fs.readFileSync(path.join(p,file))).length));
 const data={exact:results.length-pending,review:pending,unresolvedCaptureReports:issues.length,results};
 fs.writeFileSync(path.join(report,'results.json'),JSON.stringify(data,null,2));
 fs.writeFileSync(path.join(report,'index.html'),fs.readFileSync(path.join(__dirname,'review.html'),'utf8').replace('/*ROWS*/[]',JSON.stringify(results)).replace('/*ISSUES*/0',String(issues.length)));
 console.log(data.exact+' exact, '+pending+' other, '+issues.length+' capture reports with issues. Open '+path.join(report,'index.html'));
 return pending||issues.length?1:0;
}
module.exports={compare,run};
if(require.main===module){try{process.exitCode=run(...process.argv.slice(2))}catch(e){console.error(e.message);process.exitCode=2}}
