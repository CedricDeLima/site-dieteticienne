'use strict';

(() => {
  const form = document.getElementById('contact-form');
  if (!form) return;
  const fields = document.getElementById('contact-fields');
  const status = document.getElementById('contact-status');
  const success = document.getElementById('contact-success');
  const ackText = document.getElementById('contact-ack');
  const ack = form.elements.namedItem('ack');
  const send = form.querySelector('button[type="submit"]');
  const allowedOrigins = new Set(['https://www.emi-nutrition.fr', 'https://emi-nutrition.fr']);
  const unavailable = 'Le formulaire est momentanément indisponible. Pour une demande administrative, utilisez l’adresse e-mail indiquée. Ne transmettez pas de données de santé.';
  const preview = 'Le formulaire est désactivé sur cette version de démonstration. Il sera disponible sur emi-nutrition.fr après installation et activation.';
  const endpoint = new URL(form.getAttribute('action'), window.location.href);
  let ready = false;
  let busy = false;

  function showStatus(message, state = 'info') {
    status.hidden = !message;
    status.textContent = message;
    status.dataset.state = state;
  }

  async function request(options, timeout) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeout);
    try {
      const response = await fetch(endpoint.href, { ...options, signal: controller.signal, credentials: 'omit', cache: 'no-store', redirect: 'error' });
      const type = response.headers.get('Content-Type') || '';
      if (!type.includes('application/json')) throw new Error('invalid_response');
      return { status: response.status, ok: response.ok, data: await response.json() };
    } finally {
      clearTimeout(timer);
    }
  }

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!ready || busy || !form.reportValidity()) return;
    const values = new FormData(form);
    const payload = {
      name: String(values.get('name') || '').trim(),
      email: String(values.get('email') || '').trim(),
      phone: String(values.get('phone') || '').trim(),
      topic: String(values.get('topic') || ''),
      message: String(values.get('message') || '').trim(),
      website: String(values.get('website') || ''),
      ack: values.get('ack') === '1'
    };

    busy = true;
    fields.disabled = true;
    form.setAttribute('aria-busy', 'true');
    success.hidden = true;
    showStatus('Envoi de votre demande…');
    try {
      const result = await request({
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(payload)
      }, 45000);

      if (result.ok && result.data.ok === true && result.data.code === 'accepted') {
        form.reset();
        showStatus('');
        success.hidden = false;
        ackText.hidden = !payload.ack;
        ackText.textContent = result.data.ack_sent === true
          ? 'Un accusé de réception a également été accepté pour envoi.'
          : 'Votre demande a bien été acceptée, mais l’accusé de réception n’a pas pu être envoyé.';
        success.focus();
      } else {
        const errors = {
          invalid: 'Vérifiez vos coordonnées, l’objet sélectionné et votre message (1 000 caractères maximum).',
          rate_limited: 'Trop de tentatives. Veuillez attendre avant de réessayer.',
          unavailable,
          send_failed: 'L’envoi n’a pas pu être confirmé. Vérifiez auprès d’Émilie avant de renvoyer votre demande.'
        };
        showStatus(errors[result.data.code] || unavailable, 'error');
        status.tabIndex = -1;
        status.focus();
      }
    } catch {
      showStatus('Impossible de confirmer la réception de votre demande. Ne renvoyez pas immédiatement le formulaire ; contactez Émilie si nécessaire.', 'error');
      status.tabIndex = -1;
      status.focus();
    } finally {
      busy = false;
      fields.disabled = !ready;
      form.removeAttribute('aria-busy');
      send.disabled = !ready;
    }
  });

  async function init() {
    // Jamais d’envoi de données depuis GitHub Pages ou un domaine non prévu.
    if (!allowedOrigins.has(window.location.origin) || endpoint.origin !== window.location.origin) {
      showStatus(preview);
      return;
    }
    try {
      const result = await request({ method: 'GET', headers: { Accept: 'application/json' } }, 8000);
      if (!result.ok || result.data.ok !== true || result.data.available !== true) throw new Error('unavailable');
      ready = true;
      if (result.data.ack_enabled !== true) {
        ack.disabled = true;
        ack.closest('label').hidden = true;
      }
      fields.disabled = false;
      showStatus('');
    } catch {
      showStatus(unavailable, 'error');
    }
  }
  init();
})();
