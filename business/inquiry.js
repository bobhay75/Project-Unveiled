(() => {
  'use strict';
  const get = (id) => document.getElementById(id);
  const nav = get('nav');
  const toggle = get('navbutton');
  const service = get('service');
  const brief = get('brief');
  const email = 'thebobsomest1@gmail.com';
  const tips = {
    walk: 'Include the town, bedroom count and a gap between bookings.',
    review: 'Tell me the type of repair and page count. Keep the records private until we agree on scope.',
    monthly: 'Include the number of properties, locations and when you last had a walkthrough.',
    systems: 'Describe the task, where it gets stuck and what you’d like to happen instead.',
    other: 'Describe the job, general location and any timing constraints.'
  };
  const initial = get('status').textContent;
  function menu(open) {
    nav.classList.toggle('open',open);
    toggle.setAttribute('aria-expanded',String(open));
    toggle.setAttribute('aria-label',open ? 'Close navigation':'Open navigation');
  }
  toggle.hidden=false;
  toggle.addEventListener('click', () => {
    const opening = !nav.classList.contains('open');
    menu(opening);
    if (opening) nav.querySelector('a').focus();
  });
  document.addEventListener('keydown',e=>{
    if(e.key==='Escape' && nav.classList.contains('open')) {menu(false);toggle.focus();}
  });
  document.querySelectorAll('header a').forEach(a=>a.addEventListener('click',()=>menu(false)));
  document.querySelector('header').classList.add('ready');
  function refresh() {
    const subject = service.selectedOptions[0].textContent;
    const note = brief.value.trim();
    const body = 'Hi Bob,\r\n\r\nI’d like a quote for ' + subject[0].toLowerCase() + subject.slice(1) + '.' +
     (note?'\r\n\r\n'+note:'')+'\r\n\r\nPlease let me know what you need to confirm pricing and availability.';
    const encode = text => encodeURIComponent(text.toWellFormed ? text.toWellFormed() : text);
    get('draft').href='mailto:'+email+'?subject='+encode('Quote request — '+subject)+'&body='+encode(body);
    get('requestText').value='To: '+email+'\nSubject: Quote request — '+subject+'\n\n'+body;
    get('hint').textContent=tips[service.value];
    get('status').textContent=initial;
    get('manual').hidden=true;
  }
  service.addEventListener('change',refresh);
  brief.addEventListener('input',refresh);
  document.querySelectorAll('[data-service]').forEach(a=>a.addEventListener('click',()=>{
    service.value=a.dataset.service;
    refresh();
  }));
  get('copy').hidden=false;
  get('copy').addEventListener('click', async()=>{
    try {
      await navigator.clipboard.writeText(get('requestText').value);
      get('status').textContent='Copied. Paste the request into your email app to send it.';
    } catch {
      get('manual').hidden=false;
      get('requestText').focus();
      get('requestText').select();
      get('status').textContent='Copy the selected text below and paste it into your email app.';
    }
  });
  refresh();
})();
