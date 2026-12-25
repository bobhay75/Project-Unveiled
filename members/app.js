'use strict';
const $=id=>document.getElementById(id);
let csrf='', state={}, busy=false;
function status(s){$('status').textContent=s;}
async function api(data){
 const r=await fetch('/members/api.php',data?{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(data)}:{credentials:'same-origin',cache:'no-store'});
 const v=await r.json();if(!r.ok||!v.ok)throw Error(v.message||'Membership service unavailable.');return v;
}
function run(fn){return async e=>{e?.preventDefault();if(busy)return;busy=true;try{await fn(e);}catch(err){status(err.message||'Please try again.');}finally{busy=false;}};}
async function refresh(){
 state=await api();csrf=state.csrf;$('account').hidden=!!state.name;$('member').hidden=!state.name;$('room').hidden=true;$('answer').hidden=true;
 $('member-info').textContent=state.name?(state.cancelled?'Cancelled — renewal stopped.':state.has_subscription?'PayPal subscription recorded; access requires verified payment.':'Signed in. Choose a contribution above.'):'';$('cancel').hidden=!state.has_subscription||state.cancelled;
 document.querySelectorAll('[data-tier]').forEach(b=>b.disabled=!state.name||state.cancelled||(state.pending_start&&b.dataset.tier!==state.tier));
 status(state.name?'Signed in as '+state.name+'.':'Create an account or sign in to choose a membership.');
}
function showPosts(container,posts){container.replaceChildren();if(!posts.length){container.textContent='No posts yet.';return;}for(const p of posts){const article=document.createElement('article'),name=document.createElement('strong'),body=document.createElement('p');name.textContent=p.name||'Awaiting moderation';body.textContent=p.body;article.append(name,body);if(!p.name||p.name===state.name){const b=document.createElement('button');b.textContent='Remove my post';b.onclick=run(async()=>{await api({action:'remove_post',id:Number(p.id)});await room();});article.append(b);}container.append(article);}}
async function room(){const r=await api({action:'room'});$('room').hidden=false;$('ask').hidden=!state.ai_enabled;showPosts($('posts'),r.posts);showPosts($('pending'),r.pending);status('Payment verified. Welcome to the study circle.');}
for(let n=1;n<=13;n++){const o=document.createElement('option');o.value=String(n).padStart(2,'0');o.textContent='Chapter '+n;$('chapters').append(o);}
$('auth').onsubmit=run(async e=>{const form=e.currentTarget;const f=new FormData(form);const action=e.submitter?.value||'login';const r=await api({action,name:f.get('name'),password:f.get('password'),recovery:f.get('recovery')});form.reset();await refresh();if(r.recovery){$('recovery').hidden=false;$('account').hidden=false;$('auth').hidden=true;$('recovery').textContent='Save this recovery code now: '+r.recovery;status('Store your recovery code privately before leaving this page.');}});
document.querySelectorAll('[data-tier]').forEach(b=>b.onclick=run(async()=>{const r=await api({action:'subscribe',tier:b.dataset.tier});const u=new URL(r.approval);if(u.protocol!=='https:'||!['www.paypal.com','www.sandbox.paypal.com'].includes(u.hostname)||u.username||u.password||u.port)throw Error('Payment redirect rejected.');location.assign(u.href);}));
$('refresh').onclick=run(room);
$('logout').onclick=run(async()=>{await api({action:'logout'});$('auth').hidden=false;$('recovery').hidden=true;$('recovery').textContent='';$('posts').replaceChildren();$('pending').replaceChildren();$('answer-text').textContent='';await refresh();});
$('cancel').onclick=run(async()=>{if(!confirm('Cancel future PayPal renewals and end current pilot access immediately?'))return;await api({action:'cancel'});await refresh();status('Cancellation confirmed.');});
$('post').onsubmit=run(async e=>{const form=e.currentTarget;const f=new FormData(form);await api({action:'post',body:f.get('body'),consent:f.get('consent')==='on'});form.reset();await room();status('Submitted for moderation.');});
$('ask').onsubmit=run(async e=>{const f=new FormData(e.currentTarget);$('answer').hidden=true;status('Preparing a study response…');const r=await api({action:'ask',question:f.get('question'),chapter:f.get('chapter'),consent:f.get('consent')==='on'});$('answer-text').textContent=r.answer;for(const [id,url] of [['source',r.source],['works',r.works]]){if(!/^\/book\/read\/(?:chapter-(?:0[1-9]|1[0-3])\.html#start-reading|appendix-e\.html)$/.test(url))throw Error('Source link invalid.');$(id).href=url;}$('answer').hidden=false;status('Study response complete. Check the source directly.');});
refresh().catch(()=>status('Memberships are not open yet. The free public reader remains available.'));
