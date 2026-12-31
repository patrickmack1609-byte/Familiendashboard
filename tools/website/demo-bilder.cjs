const { chromium } = require('playwright');
const B='http://127.0.0.1:8099/demo/app/index.html?rolle='; const O=process.env.O||'/tmp/kt/neu/';
const only=process.env.ONLY;
(async () => {
  const b = await chromium.launch();
  const pin=async(p)=>{ if (await p.locator('.pin-pad').count()) { for (const k of ['1','2','3','4']) await p.locator('.pin-pad button',{hasText:k}).first().click(); await p.locator('.pin-pad button',{hasText:'OK'}).click(); await p.waitForTimeout(900);} };
  const phone=async(item)=>{const p=await b.newPage({viewport:{width:390,height:+process.env.H||823},deviceScaleFactor:600/390,timezoneId:'Europe/Berlin',locale:'de-DE'}); p.setDefaultTimeout(4000);
    await p.goto(B+'eltern'); await p.waitForTimeout(1500); if(item){ await p.click('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'); await p.waitForTimeout(300);
    await p.locator('.menu-item',{hasText:item}).first().evaluate(e=>e.click()); await p.waitForTimeout(900); await pin(p);} return p;};
  const top=async(p,loc,off=70)=>{ await loc.first().evaluate((e,o)=>{ window.scrollTo(0, e.getBoundingClientRect().top+window.scrollY-o); },off); await p.waitForTimeout(400); };
  const tab=async(p,t)=>{ await p.locator('[role=tab], .tabs button, .seg button, button.chip',{hasText:new RegExp('^'+t+'$')}).first().click(); await p.waitForTimeout(1100); await p.evaluate(()=>scrollTo(0,0)); await p.waitForTimeout(200); };
  const shot=async(p,n)=>{ await p.screenshot({path:O+n+'.png'}); console.log('ok',n); };
  let p;
  if(!only||only==='phone'){
  p=await phone(); await shot(p,'p-kalender'); await shot(p,'3-kalender');
  await p.click('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'); await p.waitForTimeout(300); await p.locator('.menu-item',{hasText:'Profil wechseln'}).first().evaluate(e=>e.click()); await p.waitForTimeout(1000); await shot(p,'1-profile'); await p.close();
  p=await phone('Wünsche'); await p.evaluate(()=>{for(const e of document.querySelectorAll('p,div')) if(e.children.length<3 && /In der echten App kommen/.test(e.textContent) && e.textContent.length<200){ (e.closest('.card,.notice,.hint')||e).remove(); break;}}); await p.waitForTimeout(200); await top(p,p.locator('.wish-card, .card').filter({hasText:'Schwimmbad'}).first(),80).catch(()=>{}); await shot(p,'p-wuensche'); await p.close();
  p=await phone('Listen'); await shot(p,'p-listen'); await shot(p,'5-listen'); await p.close();
  p=await phone('Essen'); await shot(p,'4-essen'); await p.close();
  p=await phone('Ausgaben'); await shot(p,'p-budget'); await shot(p,'7-budget');
  await p.locator('summary, strong',{hasText:/Freizeit/}).first().click(); await p.waitForTimeout(800); await top(p,p.locator('summary, strong',{hasText:/Freizeit/}).first(),24); await shot(p,'p-ausgaben-steuer'); await p.close();
  p=await phone('Ausgaben'); const bl=p.locator('summary',{hasText:/Belege/}).last(); await bl.click().catch(e=>console.log('bl',e.message)); await p.waitForTimeout(900); await p.locator('button',{hasText:/Steuererklärung/}).first().click().catch(e=>console.log('st',e.message)); await p.waitForTimeout(900); await top(p,bl,24); await shot(p,'p-belege-steuer'); await p.close();
  p=await phone('Budgetplanung'); await p.getByText('Dezember 2026').first().evaluate(e=>e.parentElement.querySelector('button')?.click()); await p.waitForTimeout(900); await shot(p,'p-bp-monat');
  await tab(p,'Schulden'); await shot(p,'p-bp-kredite');
  await tab(p,'Steuererklärung');
  await top(p,p.getByText('Simulation 20').first(),20); await shot(p,'p-steuer-sim');
  await top(p,p.getByText('Arbeitstage').first(),330); await shot(p,'p-steuer-tage');
  await tab(p,'Gesundheit');
  await top(p,p.locator('h3,h4,strong',{hasText:/^Lena$/}).first().or(p.getByText('Noch nicht einreichen').first()),60); await shot(p,'p-gesundheit-rat');
  await top(p,p.getByText('Prüfung für die Steuererklärung').first(),20); await shot(p,'p-gesundheit-steuer');
  await p.close();
  }
  if(!only||only==='charts'){
  p=await b.newPage({viewport:{width:760,height:1000},deviceScaleFactor:2,timezoneId:'Europe/Berlin',locale:'de-DE'}); p.setDefaultTimeout(4000);
  await p.goto(B+'eltern'); await p.waitForTimeout(1500); await p.click('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'); await p.waitForTimeout(300); await p.locator('.menu-item',{hasText:'Budgetplanung'}).first().click(); await p.waitForTimeout(900); await pin(p);
  const fig=async(t,n)=>{const l=p.locator('figure',{has:p.locator('figcaption',{hasText:t})}).first(); await l.scrollIntoViewIfNeeded(); await p.waitForTimeout(300); await l.screenshot({path:O+n+'.png'}); console.log('ok',n);};
  await tab(p,'Analysen');
  console.log(await p.locator('figure figcaption strong, figure figcaption').allInnerTexts());
  for (const [t,n] of [['Einnahmen und Ausgaben je Monat','bp-ein-aus'],['Saldo seit Jahresbeginn','bp-saldo'],['Entwicklung der Fixkosten','bp-fixtrend'],['Kostenarten im Jahr','bp-kostenarten'],['Restschuld aller Kredite','bp-restschuld'],['Wer hat welche Ausgaben','bp-personen'],['Verhältnis zum Einkommen','bp-einkommen'],['Mögliche Werbungskosten und Sonderausgaben','bp-steuer']]) await fig(t,n).catch(e=>console.log('miss',t));
  await tab(p,'Einnahmen'); const v=p.locator('section,div,details',{has:p.locator('h2,h3,summary',{hasText:/^Verdienstnachweise/})}).last(); await v.scrollIntoViewIfNeeded().catch(()=>{}); await v.screenshot({path:O+'bp-verdienst.png'}).catch(e=>console.log('verd',e.message));
  await p.close();
  }
  if(!only||only==='kind'){
  p=await b.newPage({viewport:{width:800,height:1000},deviceScaleFactor:1,timezoneId:'Europe/Berlin',locale:'de-DE'}); p.setDefaultTimeout(4000);
  await p.goto(B+'kind'); await p.waitForTimeout(1800); await shot(p,'9-kind'); await shot(p,'kind-heute');
  await p.getByRole('button',{name:/wünsche/i}).first().click(); await p.waitForTimeout(900);
  await p.locator('button',{hasText:/Einkauf/}).first().click(); await p.waitForTimeout(900); await shot(p,'kind-wunsch'); await p.close();
  }
  if(!only||only==='kueche'){
  const kp=async()=>{const k=await b.newPage({viewport:{width:1024,height:600},deviceScaleFactor:1200/1024,timezoneId:'Europe/Berlin',locale:'de-DE'}); k.setDefaultTimeout(4000); await k.goto(B+'kueche'); await k.waitForTimeout(2200); await k.locator('.timer-stop').first().click().catch(()=>{}); await k.waitForTimeout(600); return k;};
  let k=await kp(); await shot(k,'kueche-woche'); await shot(k,'11-kueche');
  for (const [item,n] of [['Einkauf','kueche-einkauf'],['Essen','kueche-essen'],['KiTa','kueche-kita']]) { await k.click('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'); await k.waitForTimeout(300); await k.locator('.menu-item',{hasText:item}).first().click(); await k.waitForTimeout(1300); await shot(k,n); await k.close(); k=await kp(); }
  await k.close();
  }
  await b.close();
})().catch(e=>{console.error(e);process.exit(1)});
