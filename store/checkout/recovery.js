(() => {
  const grant = window.location.hash.slice(1);
  if (!grant) return;
  window.history.replaceState(null, '', window.location.pathname);
  if (!/^[a-f0-9]{32}\.[a-f0-9]{64}$/.test(grant)) return;

  const form = document.getElementById('receipt-link');
  form.elements.grant.value = grant;
  form.hidden = false;
})();
