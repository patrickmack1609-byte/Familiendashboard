const { request } = require('playwright'); const fs=require('fs'); (async()=>{
const B='http://127.0.0.1:8080/api';
const r=await request.newContext(); await r.post(B+'/auth/login',{data:{password:'familie-demo'}});
const profs=await (await r.get(B+'/profiles')).json();
await r.post(B+'/auth/profile',{data:{profile_id:profs[0].id,pin:'1234'}});
const res=await r.get(B+'/budget/expenses?month=2026-12'); const t=await res.text(); console.log(res.status(), t.slice(0,300));
let ex=JSON.parse(t); ex=ex.expenses||ex;
for (const e of ex.filter(x=>Number(x.tax))) { const f=e.description.includes('Apotheke')?'apotheke':'turnen';
  const u=await r.post(B+`/budget/expenses/${e.id}/receipt`,{data:fs.readFileSync(`/tmp/beleg-${f}.pdf`),headers:{'Content-Type':'application/pdf'}}); console.log(u.status(), await u.text()); }
})();
