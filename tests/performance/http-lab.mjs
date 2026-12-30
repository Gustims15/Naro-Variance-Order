import http from 'node:http';
import {spawn} from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
const root=process.cwd(), out=path.join(root,'storage/performance/Nora_ppc_perf_20261228/http');
fs.mkdirSync(path.join(out,'results'),{recursive:true});
const children=new Set(), ports=[18781,18782,18783,18784];let stopping=false,next=0;
const log=(name,data)=>fs.appendFileSync(path.join(out,'results',name+'.jsonl'),JSON.stringify(data)+'\n');
const state=()=>fs.writeFileSync(path.join(out,'processes.json'),JSON.stringify({supervisor:process.pid,pids:[...children].map(p=>p.pid)}));
function launch(args,name){
 const p=spawn('php',args,{cwd:root,windowsHide:true,stdio:['ignore','pipe','pipe']});children.add(p);state();
 const stream=fs.createWriteStream(path.join(out,'results',name+'-'+p.pid+'.log'));
 p.stdout.pipe(stream);p.stderr.pipe(stream);p.on('exit',()=>{children.delete(p);state();});return p;
}
for(const port of ports)launch(['-d','memory_limit=512M','-d','max_execution_time=30','-d','opcache.enable_cli=1','-S',`127.0.0.1:${port}`,'tests/performance/http-router.php'],'server');
function worker(slot){
 if(stopping)return;
 const started=Date.now(),p=launch(['-d','memory_limit=512M','-d','opcache.enable_cli=1','tests/performance/http-worker.php'],'worker');
 const timer=setTimeout(()=>{log('worker-deadlines',{pid:p.pid,status:'FAIL',reason:'300s deadline'});p.kill();},300000);
 p.on('exit',code=>{clearTimeout(timer);if(Date.now()-started>2000||code!==0)log('workers',{pid:p.pid,slot,code,ms:Date.now()-started});setTimeout(()=>worker(slot),2000);});
}
worker(0);worker(1);
const server=http.createServer((req,res)=>{
 const started=Date.now(),port=ports[next++%ports.length];let timedOut=false;
 const upstream=http.request({host:'127.0.0.1',port,path:req.url,method:req.method,headers:{...req.headers,'x-forwarded-for':'127.0.0.1','x-forwarded-proto':'http'}},reply=>{
  res.writeHead(reply.statusCode,reply.headers);reply.pipe(res);
 });
 upstream.setTimeout(30000,()=>{timedOut=true;upstream.destroy(new Error('proxy idle timeout'));});
 upstream.on('error',()=>{if(!res.headersSent)res.writeHead(timedOut?504:502);res.end();});
 req.pipe(upstream);res.on('finish',()=>log('proxy',{method:req.method,path:req.url.split('?')[0],status:res.statusCode,ms:Date.now()-started,upstream:port,timedOut}));
});
server.listen(18780,'127.0.0.1',()=>console.log('Isolated HTTP proxy ready on 127.0.0.1:18780; idle timeout 30s'));
function stop(){if(stopping)return;stopping=true;server.close();for(const p of children)p.kill();setTimeout(()=>process.exit(0),500);}
process.on('SIGTERM',stop);process.on('SIGINT',stop);
setInterval(()=>{if(fs.existsSync(path.join(out,'stop')))stop();},500);
