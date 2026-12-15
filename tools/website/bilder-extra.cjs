const { chromium } = require('playwright');
const URL='http://127.0.0.1:8080/'; const O='/tmp/s3/';
(async()=>{
const b=await chromium.launch();
const c=await b.newContext({viewport:{width:430,height:900},deviceScaleFactor:2,locale:'de-DE',timezoneId:'Europe/Berlin',colorScheme:'dark'});
await c.request.post(URL+'api/auth/login',{data:{password:'familie-demo'}});
const p=await c.newPage(); p.on('pageerror',e=>console.log('ERR',e.message));
await p.goto(URL); await p.locator('.profile',{hasText:'Elternteil 1'}).click(); await p.waitForTimeout(500);
for (const d of '1234') await p.getByRole('button',{name:d,exact:true}).click(); await p.getByRole('button',{name:'OK',exact:true}).click(); await p.waitForTimeout(1200);
const go=async t=>{await p.evaluate(x=>location.hash=x,t);await p.waitForTimeout(1500);};
await go('budget'); await p.locator('strong',{hasText:/Freizeit$/}).first().click(); await p.waitForTimeout(800);
await p.locator('strong',{hasText:/Freizeit$/}).first().scrollIntoViewIfNeeded(); await p.evaluate(()=>scrollBy(0,-120)); await p.screenshot({path:O+'ausgaben-steuer.png'});
await p.getByText('Belege-Familiendashboard').first().click(); await p.waitForTimeout(800);
await p.getByRole('button',{name:/Steuererklärung/}).first().click().catch(e=>console.log('st',e.message)); await p.waitForTimeout(1000);
await p.getByText('Belege-Familiendashboard').first().scrollIntoViewIfNeeded(); await p.evaluate(()=>scrollBy(0,-60)); await p.screenshot({path:O+'belege-steuer.png'});
await go('listen'); await p.getByText('Einkaufsliste').first().click(); await p.waitForTimeout(1200); await p.evaluate(()=>scrollTo(0,0)); await p.screenshot({path:O+'einkauf.png'});
await b.close();})();
