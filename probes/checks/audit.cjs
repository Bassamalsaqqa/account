// Standalone function for page.evaluate(). No content or typed values leave the page.
module.exports = function audit() {
 const isVisible = e => !!(e && e.getClientRects().length && getComputedStyle(e).visibility!=='hidden');
 const active = document.activeElement;
 const forced = matchMedia('(forced-colors:active)').matches;
 const nodes = [...document.querySelectorAll('input, textarea, select, [role="combobox"], [data-ij-field], .dateEntry, .entry, .field, header .search')]
   .filter(e=>isVisible(e)&&!(e.tagName==='INPUT'&&['hidden','radio','checkbox','button','color','image','file','range','submit','reset'].includes(e.type)));
 for(const e of nodes.slice()){
  if(!e.matches('input,select,textarea,[role="combobox"]'))continue;
  let wrap=e.parentElement;
  if(wrap&&wrap.tagName!=='BODY'&&!nodes.includes(wrap)){
   let a=e.getBoundingClientRect(),b=wrap.getBoundingClientRect();
   if(b.height<=a.height+24&&b.width<=a.width+96&&wrap.querySelectorAll('input,select,textarea').length===1)nodes.push(wrap);
  }
 }
 const box=e=>{let r=e.getBoundingClientRect();return [r.x,r.y,r.width,r.height].map(x=>+x.toFixed(3))};
 const describe=(e,index)=>{
  const c=getComputedStyle(e), problems=[];
  const edge=(s,label)=>{
   if(['Top','Left','Right','Bottom'].some(k=>parseFloat(s['border'+k+'Width'])>0))problems.push(label+'border');
   if(parseFloat(s.outlineWidth)>0&&s.outlineStyle!=='none')problems.push(label+'outline');
   if(s.boxShadow!=='none')problems.push(label+'shadow');
   if(s.textDecorationLine.includes('underline'))problems.push(label+'underline');
  };
  if(!forced){
   edge(c,'');
   for(let pseudo of ['::after','::before']){
    let ps=getComputedStyle(e,pseudo);
    if(ps.content!=='none'&&ps.display!=='none'){edge(ps,pseudo+' ');if(parseFloat(ps.height)<=2&&parseFloat(ps.width)>18&&ps.backgroundColor!=='rgba(0, 0, 0, 0)')problems.push(pseudo+' possible underline')}
   }
  }
  return {index,tag:e.tagName,box:box(e),focus:e.contains(active),invalid:e.getAttribute('aria-invalid')==='true',background:c.backgroundColor,color:c.color,font:c.fontFamily,fontSize:c.fontSize,radius:c.borderRadius,problems};
 };
 const fields=nodes.map(describe);
 const parts={};
 for(let selector of ['aside','header','main','h1','.nav.current','.stats','.hero','.blue','.sand','.panel','.tr','.chip','.editor','.identity','.line','.stepper','.summary .total','.balanceLine','.stickyPay','.dock','dialog[open]','dialog[open] .foot','[data-ij-part]']){
  parts[selector]=[...document.querySelectorAll(selector)].filter(isVisible).slice(0,6).map(e=>{
   let s=getComputedStyle(e);return {box:box(e),fill:s.backgroundColor,ink:s.color,radius:s.borderRadius,type:[s.fontSize,s.fontWeight,s.lineHeight],padding:s.padding,gap:s.gap};
  });
 }
 return {lang:document.documentElement.lang,dir:getComputedStyle(document.documentElement).direction,forced,overflow:Math.max(0,document.documentElement.scrollWidth-innerWidth),fields,parts};
};
