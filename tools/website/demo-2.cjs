const { request } = require('playwright'); (async()=>{
const B='http://127.0.0.1:8080/api';
const mk=async()=>{const r=await request.newContext({extraHTTPHeaders:{'Content-Type':'application/json'}});await r.post(B+'/auth/login',{data:{password:'familie-demo'}});return r;};
const j = async (r,m, p, body) => { const res = await r.fetch(B+p, { method:m, data: body }); const t = await res.text(); if(!res.ok()) throw new Error(p+' '+t); return t?JSON.parse(t):null; };
const k=await mk(); const profs=await j(k,'GET','/profiles'); const pid=n=>profs.find(p=>p.name===n).id;
await j(k,'POST','/auth/profile',{profile_id:pid('Kind 1')});
const iso = x => { const z=new Date(); z.setDate(z.getDate()+x); return z.toISOString().slice(0,10); };
await j(k,'POST','/wishes',{kind:'event',title:'Schwimmbad',image:'🏊',when:'wochenende'});
await j(k,'POST','/wishes',{kind:'shopping',title:'Erdbeeren',image:'🍓'});
await j(k,'POST','/wishes',{kind:'meal',title:'Pfannkuchen',image:'🥞',when:'morgen'});
const e=await mk(); await j(e,'POST','/auth/profile',{profile_id:pid('Elternteil 1'),pin:'1234'});
const mon = new Date(); mon.setDate(mon.getDate()-((mon.getDay()+6)%7));
const md = i => { const z=new Date(mon); z.setDate(z.getDate()+i); return z.toISOString().slice(0,10); };
const meals = [[0,'abend','Spaghetti Bolognese','🍝'],[1,'abend','Gemüsesuppe','🥣'],[2,'mittag','Maultaschen','🥟'],[3,'abend','Fischstäbchen','🐟'],[4,'abend','Pizza','🍕'],[5,'mittag','Schnitzel mit Salat','🥩'],[6,'mittag','Knödel mit Soße','🧆'],[1,'mittag','Nudelauflauf','🧀']];
for (const [i,s,t,img] of meals) await j(e,'POST','/meals',{day:md(i),slot:s,title:t,image:img}).catch(x=>console.log(x.message));
console.log('ok');
})().catch(e=>{console.error(e);process.exit(1)});
