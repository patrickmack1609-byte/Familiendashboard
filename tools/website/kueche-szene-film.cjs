const {chromium}=require('playwright');const fs=require('fs');(async()=>{const b=await chromium.launch();const p=await b.newPage({viewport:{width:1536,height:900}});
await p.goto('file:///tmp/scene/kitchen.html');await p.waitForTimeout(400);
const D='/tmp/scene/f';fs.rmSync(D,{recursive:true,force:true});fs.mkdirSync(D);let n=0;
const shot=async()=>p.screenshot({path:`${D}/${String(n++).padStart(5,'0')}.jpg`,type:'jpeg',quality:85});
await p.evaluate(()=>setT(0));await p.screenshot({path:'/tmp/scene/still.png'});
for(let i=0;i<30;i++)await shot();
const N=80;for(let i=1;i<=N;i++){const t=i/N;await p.evaluate(([t,b])=>setT(t,b),[t,Math.sin(t*Math.PI*7)*6]);await shot();}
const src='/tmp/v/kueche';for(const f of fs.readdirSync(src).sort()){fs.copyFileSync(`${src}/${f}`,`${D}/${String(n++).padStart(5,'0')}.jpg`)}
console.log(n);await b.close()})();
