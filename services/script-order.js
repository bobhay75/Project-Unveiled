(() => {
  const form = document.querySelector('[data-script-access]');
  if (!form) return;
  const code = window.location.hash.slice(1);
  if (!/^[a-f0-9]{32}\.[0-9]{1,12}\.[a-f0-9]{64}$/.test(code)) return;
  history.replaceState(null, '', window.location.pathname);
  form.elements.namedItem('token').value = code;
})();
