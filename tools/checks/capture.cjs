// Render only the unmodified local reference, with a fresh page for every state.
const path=require('node:path'),fs=require('node:fs'),{pathToFileURL}=require('node:url');
const audit=require('./audit.cjs'),config=require('./scenes.json');
function cases(smoke){
 const rows=[];
 for(let [width,height] of config.viewports)for(let lang of config.languages)for(let entry of config.scenes){
  if(entry.only==='phone'&&width>720)continue;
  if(smoke&&(![390,1363].includes(width)||!['home','sale','sale-focus','payment-invalid','fields'].includes(entry.name)))continue;
  rows.push({...entry,width,height,lang,key:[entry.name,lang,width+'x'+height].join('__')});
 }
 return rows;
}
module.exports={cases};
async function run(){
 let todo=cases(process.argv.includes('--smoke'));
 if(process.argv.includes('--list')){console.log(todo.map(t=>t.key).join('\n'));return}
 const {chromium}=require('playwright');
 const folder=fs.existsSync(path.join(__dirname,'../reference/index.html'))?'../reference':'../..';
 const base=path.resolve(__dirname,folder,'index.html');
 if(!fs.existsSync(base))throw Error('Missing reference index');
 let dest=path.resolve(process.env.OUT||'expected');
 if(fs.existsSync(dest))throw Error('Use a fresh OUT directory. Existing evidence is never replaced.');
 fs.mkdirSync(dest,{recursive:true});
 const browser=await chromium.launch({headless:true,chromiumSandbox:true,executablePath:process.env.CHROME});
 const info={browser:browser.version(),playwright:require('playwright/package.json').version,os:process.platform,arch:process.arch,dpr:1,scenes:todo.map(x=>x.key)};
 fs.writeFileSync(path.join(dest,'manifest.json'),JSON.stringify(info,null,2));
 let failures=[];
 try{
  for(let t of todo){
   let errors=[];
   const page=await browser.newPage({viewport:{width:t.width,height:t.height},deviceScaleFactor:1,locale:t.lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'});
   try{
    page.setDefaultTimeout(6000);
    page.on('pageerror',e=>errors.push(e.message));
    await page.route(/^https?:/,route=>route.abort());
    await page.goto(pathToFileURL(base).href+'#'+t.lang+'/'+t.fragment);
    await page.locator('main h1').waitFor({state:'visible'});
    await page.mouse.move(1,1);
    if(t.action==='focus')await page.locator('#tender').focus();
    else if(t.action)await page.locator('[data-act="'+t.action+'"]:visible').first().click();
    await page.locator(t.ready).first().waitFor({state:'visible'});
    await page.evaluate(async()=>{
     for(let w of [400,500,600,700]){
      const faces=await document.fonts.load(w+' 16px "IBM Plex Sans Arabic"','إجمالي 170.00');
      if(!faces.length||faces.some(f=>f.status!=='loaded'))throw Error('Plex font unavailable');
     }
     await document.fonts.ready;
     await new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done)));
    });
    let result=await page.evaluate(audit);
    if(result.dir!==(t.lang==='ar'?'rtl':'ltr')||result.lang!==t.lang)errors.push('Direction or language');
    if(result.overflow>0)errors.push('Horizontal overflow '+result.overflow);
    if(result.fields.some(f=>f.problems.length))errors.push('Field edge or shadow. Review JSON');
    if(t.name==='sale-focus'&&!result.fields.some(f=>f.focus&&f.background==='rgb(21, 63, 112)'))errors.push('Missing focus fill');
    if(t.name==='payment-invalid'&&!result.fields.some(f=>f.invalid))errors.push('Missing invalid state');
    await page.screenshot({path:path.join(dest,t.key+'.png'),animations:'disabled',caret:'hide',fullPage:false,scale:'css'});
    fs.writeFileSync(path.join(dest,t.key+'.json'),JSON.stringify({key:t.key,...result,errors},null,2));
   }catch(e){errors.push(e.message)}finally{await page.close()}
   if(errors.length)failures.push([t.key,errors]);
  }
 }finally{await browser.close()}
 fs.writeFileSync(path.join(dest,'issues.json'),JSON.stringify(failures,null,2));
 console.log(todo.length+' checks. '+failures.length+' need review. '+dest);
 if(failures.length)process.exitCode=1;
}
if(require.main===module)run().catch(e=>{console.error(e);process.exitCode=2});
