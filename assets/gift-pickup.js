(() => {
  const prompts = {
    issue: 'Has the physical card been handed to the customer?',
    ready: 'Is this card prepared, labeled and stored for pickup?',
    release: 'Cancel only if no card was loaded or made. Have you verified this?'
  };
  document.addEventListener('click', async event => {
    const button = event.target.closest('[data-gift]');
    if (!button || button.disabled) return;
    const panel = button.closest('.roxy-gift-panel');
    const {gift:op, claim, code} = button.dataset;
    if (prompts[op] && !window.confirm(prompts[op])) return;
    panel.querySelectorAll('button').forEach(b => b.disabled = true);
    try {
      const res = await fetch(RoxyGift.url, {method:'POST', credentials:'same-origin',
        body:new URLSearchParams({action:'roxy_gift_action', nonce:RoxyGift.nonce, code, op, claim})});
      const json = await res.json();
      if (!json.success) throw new Error();
      panel.outerHTML = json.data;
      if (new URLSearchParams(location.search).get('tab') === 'card-work') location.reload();
    } catch {
      panel.textContent = 'Status could not be confirmed. Refresh or rescan and check existing cards before continuing.';
    }
  });
})();
