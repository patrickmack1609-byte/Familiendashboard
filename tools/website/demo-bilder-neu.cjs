const { chromium } = require('playwright');
const B='http://127.0.0.1:8099/demo/app/index.html?rolle=';
(async () => {
  const b = await chromium.launch();
  const pin=async(p)=>{ if (await p.locator('.pin-pad').count()) { for (const k of ['1','2','3','4']) await p.locator('.pin-pad button',{hasText:k}).first().click(); await p.locator('.pin-pad button',{hasText:'OK'}).click(); await p.waitForTimeout(900);} };
  const phone=async(item)=>{const p=await b.newPage({viewport:{width:390,height:823},deviceScaleFactor:600/390,timezoneId:'Europe/Berlin'}); p.setDefaultTimeout(4000);
    await p.goto(B+'eltern'); await p.waitForTimeout(1500); await p.click('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'); await p.waitForTimeout(300);
    await p.locator('.menu-item',{hasText:item}).first().evaluate(e=>e.click()); await p.waitForTimeout(800); await pin(p); return p;};
  const top=async(p,loc,off=70)=>{ await loc.first().evaluate((e,o)=>{ window.scrollTo(0, e.getBoundingClientRect().top+window.scrollY-o); },off); await p.waitForTimeout(400); };
  // Steuer
  let p=await phone('Budgetplanung');
  await p.locator('[role=tab], .tabs button, .seg button',{hasText:'Steuererklärung'}).first().click(); await p.waitForTimeout(1000);
  await top(p,p.getByText('Fürs Steuerprogramm'),20);
  await p.screenshot({path:'/tmp/kt/shots/p-steuer.png'});
  await p.locator('[role=tab], .tabs button, .seg button',{hasText:'Gesundheit'}).first().click(); await p.waitForTimeout(1000);
  await top(p,p.getByText('Mögliche Rückerstattung'),20);
  await p.screenshot({path:'/tmp/kt/shots/p-gesundheit.png'});
  await top(p,p.getByText('Rechnungen 2026'),60);
  await p.screenshot({path:'/tmp/kt/shots/p-gesundheit2.png'});
  await p.close();
  // Kontoauszug
  p=await phone('Ausgaben');
  await p.getByText('Kontoauszug (PDF) einlesen').first().click(); await p.waitForTimeout(1200); await p.locator('.statement button',{hasText:/^Nein$/}).first().click(); await p.waitForTimeout(600);
  await top(p,p.locator('.statement'),70);
  await p.screenshot({path:'/tmp/kt/shots/p-kreditkarte.png'});
  console.log((await p.locator('.statement').first().innerText()).slice(0,800));
  await p.close();
  // Einkaufsliste
  p=await phone('Listen'); await p.waitForTimeout(500); await p.getByText('Einkaufsliste').first().click(); await p.waitForTimeout(900);
  await p.screenshot({path:'/tmp/kt/shots/p-laufweg.png'}); await p.close();
  // Küche
  const k=await b.newPage({viewport:{width:1024,height:600},deviceScaleFactor:1200/1024,timezoneId:'Europe/Berlin'}); k.setDefaultTimeout(4000);
  await k.goto(B+'kueche'); await k.waitForTimeout(2500);
  await k.screenshot({path:'/tmp/kt/shots/kueche-timer.png'});
  await k.locator('.timer-stop').first().click(); await k.waitForTimeout(500);
  await k.click('.menu-btn:not(.copilot-btn):not([aria-label="Copilot fragen"])'); await k.waitForTimeout(300);
  console.log(await k.locator('.menu-item').allInnerTexts());
  await k.locator('.menu-item',{hasText:'Wünsche'}).first().click(); await k.waitForTimeout(1200);
  await k.screenshot({path:'/tmp/kt/shots/kueche-wunsch.png'});
  await b.close();
})();
