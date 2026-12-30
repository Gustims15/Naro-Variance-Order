import fs from 'node:fs';
export const out='storage/performance/Nora_ppc_perf_20261228/http';
export const pause=ms=>new Promise(r=>setTimeout(r,ms));
export class CDP{
 constructor(url){this.socket=new WebSocket(url);this.seq=0;this.pending=new Map();this.events=[];
  this.ready=new Promise((resolve,reject)=>{this.socket.onopen=resolve;this.socket.onerror=reject;});
  this.socket.onmessage=e=>{const m=JSON.parse(e.data);if(m.id){const p=this.pending.get(m.id);if(!p)return;this.pending.delete(m.id);clearTimeout(p.timer);m.error?p.reject(new Error(JSON.stringify(m.error))):p.resolve(m.result);}else this.events.push(m);};
 }
 async call(method,params={}){await this.ready;return new Promise((resolve,reject)=>{const id=++this.seq;const timer=setTimeout(()=>{this.pending.delete(id);reject(new Error('CDP timeout: '+method));},60000);this.pending.set(id,{resolve,reject,timer});this.socket.send(JSON.stringify({id,method,params}));});}
 async evaluate(expression){const r=await this.call('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw new Error(r.exceptionDetails.text+': '+r.exceptionDetails.exception?.description);return r.result.value;}
 close(){this.socket.close();}
}
export async function page(){const saved=JSON.parse(fs.readFileSync(out+'/page.json'));const targets=await(await fetch('http://127.0.0.1:18790/json')).json();const t=targets.find(t=>t.id===saved.id);if(!t)throw new Error('Audit tab missing');return new CDP(t.webSocketDebuggerUrl);}
export async function until(c,expression,seconds=45){const start=Date.now();while(Date.now()-start<seconds*1000){if(await c.evaluate(expression))return;await pause(250);}throw new Error('Browser condition timed out: '+expression);}
