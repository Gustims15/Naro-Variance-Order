import fs from 'node:fs';
import {CDP,out,until} from './cdp.mjs';
const tab=await(await fetch('http://127.0.0.1:18790/json/new?about:blank',{method:'PUT'})).json();fs.writeFileSync(out+'/page.json',JSON.stringify({id:tab.id}));
const c=new CDP(tab.webSocketDebuggerUrl);
try{
 await c.call('Page.enable');await c.call('Network.enable');await c.call('Runtime.enable');
 await c.call('Page.navigate',{url:'http://127.0.0.1:18780/login'});
 await until(c,`!!document.querySelector('#loginForm')`);
 const credentials=JSON.parse(fs.readFileSync(out+'/credentials.json'));
 await c.evaluate(`(()=>{const credentials=${JSON.stringify(credentials)};document.querySelector('[name=nik]').value=credentials.nik;document.querySelector('[name=password]').value=credentials.password;document.querySelector('#loginForm').requestSubmit();return true;})()`);
 await until(c,`location.pathname==='/dashboard'&&!!document.querySelector('#dashboardPage')`);
 const details=await c.evaluate(`({title:document.title,url:location.href,filters:[...document.querySelectorAll('#dashboardFilterForm select,#dashboardFilterForm input')].map(e=>({id:e.id,name:e.name,value:e.value,type:e.type,options:e.options?[...e.options].map(o=>({value:o.value,text:o.text})):undefined})),status:document.querySelector('#dashboardStatus')?.textContent})`);
 fs.writeFileSync(out+'/results/browser-login.json',JSON.stringify({status:'PASS',details},null,2));
 console.log(JSON.stringify(details));
}finally{c.close();}
