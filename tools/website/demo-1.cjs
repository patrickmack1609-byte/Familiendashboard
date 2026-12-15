const { request } = require('playwright'); (async()=>{
const B='http://127.0.0.1:8080/api';
const r = await request.newContext({ extraHTTPHeaders: { 'Content-Type':'application/json' }});
const j = async (m, p, body) => { const res = await r.fetch(B+p, { method:m, data: body }); const t = await res.text(); if(!res.ok()) throw new Error(p+' '+t); return t?JSON.parse(t):null; };
await j('POST','/auth/login',{password:'familie-demo'});
const profs = await j('GET','/profiles');
const pid = n => profs.find(p=>p.name===n).id;
await j('POST','/auth/profile',{profile_id:pid('Elternteil 1'),pin:'1234'});
const sum = await j('GET','/budget');
console.log(sum.categories.map(c=>c.name));
const cat = n => sum.categories.find(c=>c.name===n).id;
let seed=7; const rnd=()=>{seed=(seed*9301+49297)%233280;return seed/233280};
const today=new Date(); 
for (let m=0;m<12;m++){
  const ym=`2026-${String(m+1).padStart(2,'0')}-`;
  const maxDay = m===11 ? today.getDate() : 28;
  const ex=[['Lebensmittel','Wocheneinkauf',4,9000],['Lebensmittel','Wocheneinkauf',11,8500],['Lebensmittel','Wocheneinkauf',18,9500],['Lebensmittel','Wochenmarkt',23,3500],['Lebensmittel','Wocheneinkauf',26,8800],['Drogerie','Drogeriemarkt',7,4200],['Freizeit','Ausflug',14,5500],['Kleidung','Kinderkleidung',20,6000]];
  for (const [c,d,day,base] of ex){ if(day>maxDay) continue; const a=Math.round(base*(0.7+rnd()*0.6));
    await j('POST','/budget/expenses',{category_id:cat(c),amount_cents:a,description:d,spent_on:ym+String(day).padStart(2,'0'),tax:false}); }
}
await j('POST','/budget/expenses',{category_id:cat('Freizeit'),amount_cents:4500,description:'Kinderturnen Beitrag',spent_on:'2026-12-01',tax:true});
await j('POST','/budget/expenses',{category_id:cat('Drogerie'),amount_cents:2345,description:'Apotheke',spent_on:'2026-12-05',tax:true});
for (const [t,q] of [['Milch','2'],['Brezen','6'],['Äpfel','1 kg'],['Butter',''],['Kaffee','']]) await j('POST','/shopping',{title:t,quantity:q});
console.log('ok');
})().catch(e=>{console.error(e);process.exit(1)});
