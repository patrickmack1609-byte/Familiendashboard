const { chromium } = require('playwright'); const fs=require('fs'); const {execSync}=require('child_process');
const URL='http://127.0.0.1:8080/';
const TAP=`addEventListener('DOMContentLoaded',()=>{const s=document.createElement('style');s.textContent='.vtap{position:fixed;z-index:2147483646;width:46px;height:46px;margin:-23px 0 0 -23px;border-radius:50%;background:rgba(120,140,255,.35);border:3px solid rgba(150,170,255,.95);pointer-events:none}';document.head.append(s);});
window.__tap=(x,y)=>{const d=document.createElement('div');d.className='vtap';d.style.left=x+'px';d.style.top=y+'px';document.body.append(d);setTimeout(()=>d.remove(),450)};`;
(async()=>{
const b=await chromium.launch();
async function film(name,vp,dsf,script){
  const dir='/tmp/v/'+name; fs.rmSync(dir,{recursive:true,force:true}); fs.mkdirSync(dir,{recursive:true});
  const c=await b.newContext({viewport:vp,deviceScaleFactor:dsf,locale:'de-DE',timezoneId:'Europe/Berlin',colorScheme:'dark'});
  await c.addInitScript(TAP);
  await c.request.post(URL+'api/auth/login',{data:{password:'familie-demo'}});
  const p=await c.newPage(); p.on('pageerror',e=>console.log('ERR',name,e.message));
  let n=0; let last=null;
  const snap=async()=>{const f=`${dir}/${String(n++).padStart(5,'0')}.jpg`; await p.screenshot({path:f,type:'jpeg',quality:82}); last=f;};
  const hold=async fr=>{ if(!last) await snap(); for(let i=0;i<fr;i++){const f=`${dir}/${String(n++).padStart(5,'0')}.jpg`; fs.copyFileSync(last,f);} };
  const scroll=async(dy,fr,sel)=>{ for(let i=0;i<fr;i++){ const t=(i+1)/fr, e=t<.5?2*t*t:1-((-2*t+2)**2)/2, tp=i/fr, ep=tp<.5?2*tp*tp:1-((-2*tp+2)**2)/2;
      await p.evaluate(([d,s])=>{const el=s?document.querySelector(s):null; (el||window).scrollBy(0,d)},[dy*(e-ep),sel]); await snap(); } };
  const tap=async(loc,after=12)=>{ await loc.scrollIntoViewIfNeeded(); const bb=await loc.boundingBox(); await p.evaluate(([x,y])=>window.__tap(x,y),[bb.x+bb.width/2,bb.y+bb.height/2]); await snap(); await hold(3); await loc.click(); await p.waitForTimeout(700); await snap(); await hold(after); };
  await script(p,{snap,hold,scroll,tap,c});
  await c.close();
  execSync(`ffmpeg -y -loglevel error -framerate 25 -i ${dir}/%05d.jpg -vf "scale=trunc(iw/2)*2:trunc(ih/2)*2" -c:v libx264 -preset slow -crf 27 -pix_fmt yuv420p -movflags +faststart /tmp/v/${name}.mp4`);
  fs.copyFileSync(`${dir}/00010.jpg`,`/tmp/v/${name}-poster.jpg`);
  console.log(name,n,'frames', fs.statSync(`/tmp/v/${name}.mp4`).size);
}
const pin=async(p,tap)=>{ for (const d of '1234') await tap(p.getByRole('button',{name:d,exact:true}),1); await tap(p.getByRole('button',{name:'OK',exact:true}),10); };
const menu=async(p,tap,label)=>{ await tap(p.locator('button.menu-btn').first(),8); await tap(p.getByRole('menuitem',{name:new RegExp(label)}).first().or(p.locator('[role=menu] button',{hasText:label}).first()),14); };

if(!process.env.ONLY||process.env.ONLY==='eltern') await film('eltern',{width:390,height:780},1.5,async(p,{snap,hold,scroll,tap})=>{
  await p.goto(URL); await p.locator('.profile').first().waitFor(); await p.waitForTimeout(500); await hold(20);
  await tap(p.locator('.profile',{hasText:'Elternteil 1'}),8); await pin(p,tap);
  await p.locator('.passkey-offer button, button:has-text("Später")').first().click({timeout:800}).catch(()=>{});
  await hold(15); await scroll(900,75); await hold(10); await scroll(-900,40);
  await menu(p,tap,'Wünsche'); await scroll(350,30); await hold(20); 
  await menu(p,tap,'Listen'); await hold(15);
  await menu(p,tap,'Essen'); await scroll(500,40); await hold(10);
  await menu(p,tap,'Ausgaben'); await tap(p.locator('strong',{hasText:/Freizeit$/}).first(),15); await scroll(400,35); await hold(15);
  await menu(p,tap,'Budgetplanung'); await hold(10); await scroll(500,40); await hold(10);
  await p.evaluate(()=>scrollTo(0,0)); await tap(p.locator('button.chip',{hasText:/^Analysen$/}),12);
  await scroll(3200,220); await hold(25);
});
if(!process.env.ONLY||process.env.ONLY==='kinder') await film('kinder',{width:800,height:1000},1,async(p,{snap,hold,scroll,tap})=>{
  await p.goto(URL); await p.locator('.profile').first().waitFor(); await p.waitForTimeout(500); await hold(20);
  await tap(p.locator('.profile',{hasText:'Kind 1'}),25);
  await scroll(800,70); await hold(15); await scroll(-800,40); await hold(5);
  await tap(p.getByRole('button',{name:'Ich wünsche mir etwas'}),25);
  await tap(p.locator('button').filter({hasText:/Einkaufen/}).first().or(p.locator('.wish-tile').first()),30);
});
if(!process.env.ONLY||process.env.ONLY==='kueche') await film('kueche',{width:1024,height:600},1.5,async(p,{snap,hold,scroll,tap,c})=>{
  const prof=await (await c.request.get(URL+'api/profiles')).json();
  await c.request.post(URL+'api/auth/kitchen',{data:{profile_id:prof[0].id,pin:'1234'}});
  await p.goto(URL); await p.waitForTimeout(2000); await hold(40);
  await tap(p.getByRole('button',{name:'Tag',exact:true}),35);
  await tap(p.getByRole('button',{name:'Monat',exact:true}),35);
  await tap(p.getByRole('button',{name:'Woche',exact:true}),20);
  await tap(p.getByRole('button',{name:'Menü'}),15);
  await tap(p.locator('[role=menu] button, [role=menuitem]').filter({hasText:'Einkauf'}).first(),35);
  await tap(p.getByRole('button',{name:'Schließen'}).first(),8);
  await tap(p.getByRole('button',{name:'Menü'}),12);
  await tap(p.locator('[role=menu] button, [role=menuitem]').filter({hasText:'Essensplan'}).first(),40);
});
await b.close();})().catch(e=>{console.error(e);process.exit(1)});
