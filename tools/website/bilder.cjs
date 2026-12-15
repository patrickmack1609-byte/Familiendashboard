const { chromium } = require('playwright');
const URL='http://127.0.0.1:8080/'; const O='/tmp/s2/'; require('fs').mkdirSync(O,{recursive:true});
const W=+process.env.W||760;
(async()=>{
const b=await chromium.launch();
const mk=async(vp,dsf=2)=>{const c=await b.newContext({viewport:vp,deviceScaleFactor:dsf,locale:'de-DE',timezoneId:'Europe/Berlin',colorScheme:'dark'});await c.request.post(URL+'api/auth/login',{data:{password:'familie-demo'}});return c;};
// Eltern
const c=await mk({width:W,height:1000}); const p=await c.newPage(); p.on('pageerror',e=>console.log('ERR',e.message));
await p.goto(URL); await p.locator('.profile',{hasText:'Elternteil 1'}).click(); await p.waitForTimeout(500);
for (const d of '1234') await p.getByRole('button',{name:d,exact:true}).click(); await p.getByRole('button',{name:'OK',exact:true}).click(); await p.waitForTimeout(1200);
const go=async t=>{await p.evaluate(x=>location.hash=x,t);await p.waitForTimeout(1500);};
const fig=async(t,n)=>{const l=p.locator('figure',{has:p.locator(`figcaption strong:text-is("${t}")`)}).first(); await l.scrollIntoViewIfNeeded(); await p.waitForTimeout(300); await l.screenshot({path:O+n+'.png'});};
const tab=async t=>{await p.locator('button.chip',{hasText:new RegExp('^'+t+'$')}).click(); await p.waitForTimeout(1200);};
await go('planung'); await p.evaluate(()=>scrollTo(0,0)); await p.screenshot({path:O+'bp-monat.png'});
await tab('Analysen');
for (const [t,n] of [['Einnahmen und Ausgaben je Monat','bp-ein-aus'],['Saldo seit Jahresbeginn (aufsummiert)','bp-saldo'],['Entwicklung der Fixkosten','bp-fixtrend'],['Kostenarten im Jahr','bp-kostenarten'],['Restschuld aller Kredite','bp-restschuld']]) await fig(t,n).catch(e=>console.log('miss',t));
await p.evaluate(()=>scrollTo(0,0)); await p.screenshot({path:O+'bp-analysen-top.png'});
await tab('Kredite'); await p.evaluate(()=>scrollTo(0,0)); await p.screenshot({path:O+'bp-kredite.png'});
await tab('Einnahmen'); const v=p.locator('section,div',{has:p.locator('h2:text-is("Verdienstnachweise")')}).last(); await v.scrollIntoViewIfNeeded(); await v.screenshot({path:O+'bp-verdienst.png'}).catch(e=>console.log('verd',e.message));
await p.evaluate(()=>scrollTo(0,0)); await p.screenshot({path:O+'bp-einnahmen.png'});
await tab('Jahr'); await p.evaluate(()=>scrollTo(0,0)); await p.screenshot({path:O+'bp-jahr.png'});
for (const t of ['kalender','budget','wuensche','listen','essen']) { await go(t); await p.evaluate(()=>scrollTo(0,0)); await p.screenshot({path:O+t+'.png'}); }
// Kinder-Tablet
const k=await mk({width:800,height:1000},1.5); const q=await k.newPage(); await q.goto(URL); await q.locator('.profile',{hasText:'Kind 1'}).click(); await q.waitForTimeout(1500); await q.screenshot({path:O+'kind.png'});
console.log('kidbtns',await q.evaluate(()=>[...document.querySelectorAll('button')].filter(b=>b.offsetParent).map(b=>(b.getAttribute('aria-label')||b.textContent).trim()).join(' | ')));
// Küche
const kc=await mk({width:1024,height:600},2); const prof=await (await kc.request.get(URL+'api/profiles')).json();
const r=await kc.request.post(URL+'api/auth/kitchen',{data:{profile_id:prof[0].id,pin:'1234'}}); console.log('kitchen',r.status());
const x=await kc.newPage(); await x.goto(URL); await x.waitForTimeout(2000); await x.screenshot({path:O+'kueche.png'});
console.log('kbtns',await x.evaluate(()=>[...document.querySelectorAll('button')].filter(b=>b.offsetParent).map(b=>(b.getAttribute('aria-label')||b.textContent).trim()).join(' | ')));
await b.close();})();
