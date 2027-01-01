const { chromium } = require('playwright'); const fs=require('fs'); const {execSync}=require('child_process');
const B='http://127.0.0.1:8099/demo/app/index.html?rolle=';
const TAP=`addEventListener('DOMContentLoaded',()=>{const s=document.createElement('style');s.textContent='.vtap{position:fixed;z-index:2147483646;width:46px;height:46px;margin:-23px 0 0 -23px;border-radius:50%;background:rgba(120,140,255,.35);border:3px solid rgba(150,170,255,.95);pointer-events:none}';document.head.append(s);});
window.__tap=(x,y)=>{const d=document.createElement('div');d.className='vtap';d.style.left=x+'px';d.style.top=y+'px';document.body.append(d);setTimeout(()=>d.remove(),450)};`;
(async()=>{
const b=await chromium.launch();
async function film(name,url,vp,dsf,script){
  const dir='/tmp/v/'+name; fs.rmSync(dir,{recursive:true,force:true}); fs.mkdirSync(dir,{recursive:true});
  const c=await b.newContext({viewport:vp,deviceScaleFactor:dsf,locale:'de-DE',timezoneId:'Europe/Berlin',colorScheme:'dark'});
  await c.addInitScript(TAP); await c.addInitScript(NOSHEET);
  const p=await c.newPage(); p.setDefaultTimeout(5000); p.on('pageerror',e=>console.log('ERR',name,e.message));
  let n=0; let last=null;
  const snap=async()=>{const f=`${dir}/${String(n++).padStart(5,'0')}.jpg`; await p.screenshot({path:f,type:'jpeg',quality:82}); last=f;};
  const hold=async fr=>{ if(!last) await snap(); for(let i=0;i<fr;i++){const f=`${dir}/${String(n++).padStart(5,'0')}.jpg`; fs.copyFileSync(last,f);} };
  const live=async fr=>{ for(let i=0;i<fr;i++){ await snap(); await p.waitForTimeout(30);} };
  const scroll=async(dy,fr)=>{ for(let i=0;i<fr;i++){ const t=(i+1)/fr, e=t<.5?2*t*t:1-((-2*t+2)**2)/2, tp=i/fr, ep=tp<.5?2*tp*tp:1-((-2*tp+2)**2)/2;
      await p.evaluate(d=>window.scrollBy(0,d),dy*(e-ep)); await snap(); } };
  const typeIn=async(loc,t)=>{ await loc.first().fill(''); for(let i=2;i<=t.length+1;i+=2){ await loc.first().fill(t.slice(0,i)); await snap(); } await hold(6); };
  const tap=async(loc,after=12)=>{ loc=loc.first(); await loc.scrollIntoViewIfNeeded(); const bb=await loc.boundingBox(); await p.evaluate(([x,y])=>window.__tap(x,y),[bb.x+bb.width/2,bb.y+bb.height/2]); await snap(); await hold(3); await loc.click(); await p.waitForTimeout(700); await snap(); await hold(after); };
  await p.goto(url); await p.waitForTimeout(1800);
  await script(p,{snap,hold,scroll,tap,live,typeIn});
  await c.close();
  execSync(`ffmpeg -y -loglevel error -framerate 25 -i ${dir}/%05d.jpg -vf "scale=trunc(iw/2)*2:trunc(ih/2)*2" -c:v libx264 -preset slow -crf 27 -pix_fmt yuv420p -movflags +faststart /tmp/v/${name}.mp4`);
  fs.copyFileSync(`${dir}/00010.jpg`,`/tmp/v/${name}-poster.jpg`);
  console.log(name,n,'frames', fs.statSync(`/tmp/v/${name}.mp4`).size);
}
const pin=async(p,tap)=>{ if(await p.locator('.pin-pad').count()){ for (const d of '1234') await tap(p.locator('.pin-pad button',{hasText:d}),1); await tap(p.locator('.pin-pad button',{hasText:'OK'}),10);} };
const menu=async(p,tap,label)=>{ await tap(p.locator('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'),8); await tap(p.locator('.menu-item',{hasText:label}),14); await pin(p,tap); };
const chip=(p,t)=>p.locator('[role=tab], .tabs button, .seg button, button.chip',{hasText:new RegExp('^'+t+'$')});
const only=process.env.ONLY;
// Copilot: fragen, Antwort abwarten (die Demo antwortet nach gut zwei Sekunden)
const copAsk=async(p,{tap,live,hold})=>{ await tap(p.locator('.copilot-send'),2); await live(70); await p.evaluate(()=>scrollTo(0,0)); await hold(6); };
const NOSHEET=`addEventListener('DOMContentLoaded',()=>{const s=document.createElement('style');s.textContent='.demo-speak{opacity:0!important;pointer-events:none}';document.head.append(s);}); if(window.speechSynthesis) speechSynthesis.speak=()=>{};`;
const say=async(p,t)=>p.locator('.demo-speak button',{hasText:t}).first().evaluate(e=>e.click());
if(!only||only==='eltern') await film('eltern',B+'eltern',{width:390,height:780},1.5,async(p,{hold,scroll,tap,live})=>{
  await hold(25); await scroll(700,60); await hold(10); await scroll(-700,35);
  await menu(p,tap,'Wünsche'); await hold(20);
  await tap(p.locator('button[aria-label="Copilot fragen"]'),10);
  await tap(p.locator('.copilot-examples .chip').first(),6); await copAsk(p,{tap,live,hold}); await hold(40);
  await menu(p,tap,'Listen'); await tap(p.getByText('Einkaufsliste'),10); await scroll(500,40); await hold(15);
  await menu(p,tap,'Ausgaben'); await tap(p.locator('summary, strong',{hasText:/Freizeit/}),15); await scroll(350,30); await hold(10);
  await menu(p,tap,'Budgetplanung'); await hold(15); await scroll(450,40); await hold(10);
  await p.evaluate(()=>scrollTo(0,0)); await tap(chip(p,'Steuererklärung'),15); await scroll(900,70); await hold(15);
  await p.evaluate(()=>scrollTo(0,0)); await tap(chip(p,'Gesundheit'),15); await scroll(1300,100); await hold(15);
  await p.evaluate(()=>scrollTo(0,0)); await tap(chip(p,'Analysen'),12); await scroll(2400,170); await hold(25);
});
if(!only||only==='kinder') await film('kinder',B+'kind',{width:800,height:1000},1,async(p,{hold,scroll,tap,live})=>{
  await hold(25); await scroll(700,60); await hold(10); await scroll(-700,35); await hold(5);
  await tap(p.locator('.wish-big.talk'),18); await say(p,'Schwimmkurs'); await live(60); await hold(30);
  await tap(p.locator('.kc-mic'),18); await say(p,'Pferd'); await live(60); await hold(20);
  await tap(p.locator('.kc-choice .yes'),35); await tap(p.locator('.wish-back'),15);
  await tap(p.getByRole('button',{name:/wünsche/i}),20);
  await tap(p.locator('button',{hasText:/Einkauf/}),25);
  await tap(p.locator('button',{hasText:/Erdbeeren/}),30);
});
if(!only||only==='copilot') await film('copilot',B+'eltern',{width:390,height:780},1.5,async(p,{hold,tap,live,typeIn})=>{
  await hold(15); await tap(p.locator('button[aria-label="Copilot fragen"]'),20);
  await tap(p.locator('.copilot-examples .chip').first(),6); await copAsk(p,{tap,live,hold}); await hold(45);
  await tap(p.locator('.copilot-tool',{hasText:'Foto'}),20); await copAsk(p,{tap,live,hold});
  await p.evaluate(()=>document.querySelector('.copilot-card.offen')?.scrollIntoView({block:'start'})); await hold(35); await tap(p.locator('.copilot-card.offen .btn:not(.secondary)'),25);
  await typeIn(p.locator('.copilot-form textarea'),'Setz Milch, Bananen und Windeln auf die Einkaufsliste'); await copAsk(p,{tap,live,hold});
  await p.evaluate(()=>document.querySelector('.copilot-card.offen')?.scrollIntoView({block:'start'})); await hold(30); await tap(p.locator('.copilot-card.offen .btn:not(.secondary)'),40);
});
if(!only||only==='kueche') await film('kueche',B+'kueche',{width:1024,height:600},1.5,async(p,{hold,tap,live})=>{
  await live(60);
  await tap(p.locator('.cal-view-btn'),12); await tap(p.locator('.cal-menu-item',{hasText:/^Monat$/}),35);
  await tap(p.locator('.cal-view-btn'),12); await tap(p.locator('.cal-menu-item',{hasText:/^Woche mit Stunden$/}),15);
  await tap(p.locator('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'),10); await tap(p.locator('.menu-item',{hasText:'Wünsche'}),40);
  await tap(p.locator('.k-panel-head button, button[aria-label*="chließen"]').first(),8);
  await tap(p.locator('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'),10); await tap(p.locator('.menu-item',{hasText:'Einkauf'}),40);
  await tap(p.locator('.k-panel-head button, button[aria-label*="chließen"]').first(),8);
  await tap(p.locator('.timer-stop'),25);
});
await b.close();})().catch(e=>{console.error(e);process.exit(1)});
