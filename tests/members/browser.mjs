import {readFileSync,writeFileSync,mkdtempSync,rmSync} from 'node:fs';
import {spawnSync,execFileSync} from 'node:child_process';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
const root=resolve(import.meta.dirname,'../..'),dir=mkdtempSync(join(tmpdir(),'pu-circle-'));
let chrome;
for(const name of [process.env.CHROME_BIN,'google-chrome-stable','google-chrome','chromium'].filter(Boolean)){try{chrome=execFileSync('which',[name],{encoding:'utf8'}).trim();break;}catch{}}
if(!chrome)throw Error('Chrome not available');
const fixture=`<script>
window.mockState={name:null,tier:null,has_subscription:false,cancelled:false,pending_start:false,ai_enabled:true};
window.mockClosed=true;window.mockActions=[];
window.fetch=async (url,options={})=>{
 if(url!=='/members/api.php')throw Error('unexpected external request');
 if(window.mockClosed)return {ok:false,json:async()=>({ok:false,message:'Closed'})};
 if(options.method!=='POST')return {ok:true,json:async()=>({ok:true,available:true,csrf:'fixture',...window.mockState})};
 if(options.headers['X-CSRF-Token']!=='fixture')throw Error('missing CSRF');
 const d=JSON.parse(options.body),a=d.action;mockActions.push(a);let r={ok:true};
 if(a==='register'){mockState.name='reader';r.recovery='fixture-code';}
 if(a==='subscribe')r.approval='https://evil.example/forged';
 if(a==='room'){r.posts=[{id:1,name:'reader',body:'<img src=x onerror=alert(1)>',created:0}];r.pending=[];}
 if(a==='ask'){r.answer='<script>bad()<'+ '/script> Study answer';r.source='/book/read/chapter-01.html#start-reading';r.works='/book/read/appendix-e.html';}
 if(a==='cancel')mockState.cancelled=true;
 if(a==='logout')mockState.name=null;
 return {ok:true,json:async()=>r};
};
window.confirm=()=>true;
</script>`;
const exercise=`<script>
addEventListener('load',async()=>{
 const checks=[],errors=[];window.addEventListener('error',e=>errors.push(e.message));
 const wait=()=>new Promise(r=>setTimeout(r,30));
 const el=id=>document.getElementById(id);
 const check=(condition,label)=>{if(!condition)throw Error(label);checks.push(label);};
 try{
  await wait();check(el('status').textContent.includes('not open')&&document.querySelector('[data-tier]').disabled,'closed checkout');
  check(document.documentElement.scrollWidth<=innerWidth,'no horizontal overflow');
  mockClosed=false;await refresh();el('auth').elements.name.value='reader';el('auth').elements.password.value='fixture-long-password';
  el('auth').requestSubmit(el('auth').querySelector('[value=register]'));await wait();
  check(!el('recovery').hidden&&el('recovery').textContent.includes('fixture-code'),'recovery code displayed');
  document.querySelector('[data-tier]').click();await wait();check(el('status').textContent.includes('redirect rejected'),'forged redirect blocked');
  Object.assign(mockState,{tier:'reader',has_subscription:true,pending_start:true});await refresh();
  el('refresh').click();await wait();check(!el('room').hidden&&!el('posts').querySelector('img')&&el('posts').textContent.includes('<img'),'discussion text inert');
  el('ask').elements.question.value='What is supported?';el('ask').elements.consent.checked=true;el('ask').requestSubmit();await wait();
  check(!el('answer').hidden&&el('answer-text').textContent.includes('Study answer')&&el('source').getAttribute('href').endsWith('#start-reading'),'AI answer and source');
  el('post').elements.body.value='A test reflection for moderation.';el('post').elements.consent.checked=true;el('post').requestSubmit();await wait();check(mockActions.includes('post')&&el('status').textContent.includes('moderation'),'post moderation flow');
  el('cancel').click();await wait();check(el('room').hidden&&el('status').textContent.includes('Cancellation confirmed'),'cancel hides room');
  el('logout').click();await wait();check(!el('auth').hidden&&errors.length===0,'sign out and no runtime errors');
 }catch(e){errors.push(e.message);}
 parent.postMessage({kind:'pu-members-fixture',checks,errors},'*');
});
</script>`;
try{
let page=readFileSync(join(root,'members/index.html'),'utf8');
page=page.replace('<link rel="stylesheet" href="/members/style.css">','<style>'+readFileSync(join(root,'members/style.css'),'utf8')+'</style>');
page=page.replace('<script src="/members/app.js" defer></script>','');
page=page.replace('</body>',fixture+'<script>'+readFileSync(join(root,'members/app.js'),'utf8')+'</script>'+exercise+'</body>');
writeFileSync(join(dir,'inner.html'),page);
for(const width of [390,1280]){
const wrapper=join(dir,'outer-'+width+'.html');
writeFileSync(wrapper,`<!doctype html><html><body style="margin:0"><iframe src="inner.html" style="width:${width}px;height:2200px;border:0"></iframe><script>addEventListener('message',e=>{if(e.data?.kind==='pu-members-fixture'){let p=document.createElement('pre');p.id='fixture-result';p.textContent=btoa(JSON.stringify(e.data));document.body.append(p)}})</script></body></html>`);
const r=spawnSync(chrome,['--headless=new','--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--allow-file-access-from-files','--virtual-time-budget=3000','--dump-dom',pathToFileURL(wrapper).href],{encoding:'utf8',timeout:30000,maxBuffer:2*1024*1024});
const m=r.stdout?.match(/<pre id="fixture-result">([^<]+)<\/pre>/);if(!m)throw Error('No browser evidence: '+r.stderr?.slice(-800));
const out=JSON.parse(Buffer.from(m[1],'base64').toString());
if(out.errors.length||out.checks.length!==9)throw Error(JSON.stringify({width,...out}));
console.log(width+'px: '+out.checks.join('; '));
}
}finally{rmSync(dir,{recursive:true,force:true});}
