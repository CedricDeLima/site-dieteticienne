'use strict';

(() => {
  const form = document.getElementById('questionnaire-form');
  const fields = document.getElementById('questionnaire-fields');
  const send = document.getElementById('questionnaire-send');
  const status = document.getElementById('questionnaire-status');
  const availability = document.getElementById('questionnaire-availability');
  const privacyExtra = document.getElementById('questionnaire-privacy-extra');
  const progress = document.getElementById('questionnaire-progress');
  const progressText = document.getElementById('questionnaire-progress-text');
  const sections = [...form.querySelectorAll('.questionnaire-section:not(.questionnaire-thanks)')];
  // Only the two local questionnaire endpoints are supported.
  const endpoint = form.dataset?.endpoint === 'api/questionnaire-sante-femme.php'
    ? 'api/questionnaire-sante-femme.php' : 'api/questionnaire.php';
  let ready = false;
  let sending = false;
  let completed = false;

  function setStatus(message) {
    status.textContent = message;
  }

  function progressUpdate() {
    const started = sections.filter(section =>
      [...section.querySelectorAll('input, textarea')].some(control =>
        ['checkbox', 'radio'].includes(control.type) ? control.checked : control.value.trim() !== ''
      )
    ).length;
    progress.value = started;
    progressText.textContent = started + ' / ' + sections.length + ' rubriques entamées';
  }

  async function checkReadiness() {
    try {
      const response = await fetch(endpoint, {cache: 'no-store', credentials: 'same-origin', redirect: 'error'});
      const result = await response.json();
      if (!response.ok || result.available !== true ||
          typeof result.privacy_notice !== 'string' || !result.privacy_notice.trim()) throw new Error();
      privacyExtra.textContent = result.privacy_notice;
      privacyExtra.hidden = false;
      availability.textContent = 'Le questionnaire est disponible.';
      ready = true;
      fields.disabled = false;
      send.disabled = false;
      progress.parentElement.hidden = false;
    } catch {
      availability.textContent = 'Le questionnaire en ligne n’est pas encore disponible. Vous pourrez répondre aux questions lors de votre consultation. Aucune réponse ne sera envoyée.';
      fields.disabled = true;
      send.disabled = true;
    }
  }

  form.addEventListener('input', event => {
    const changed = event?.target;
    if (changed?.type === 'checkbox' && changed.checked) {
      for (const control of form.elements) {
        if (control !== changed && control.type === 'checkbox' && control.name === changed.name &&
            (changed.dataset?.exclusive === 'true' || control.dataset?.exclusive === 'true')) {
          control.checked = false;
        }
      }
    }
    progressUpdate();
  });
  form.addEventListener('click', event => {
    const button = event.target.closest('button[data-clear]');
    if (!button || sending || completed) return;
    for (const control of form.elements) {
      if (control.type === 'radio' && control.name === button.dataset.clear) control.checked = false;
    }
    progressUpdate();
  });

  // Prevent a native (including URL-encoded) submission in all circumstances.
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!ready || sending || completed || !form.reportValidity()) return;
    const answers = Object.create(null);
    const controls = [...form.querySelectorAll('input[name], textarea[name]')];
    for (const field of controls) {
      if (field.name === 'privacy_read') continue;
      if (field.type === 'checkbox') {
        if (!Object.hasOwn(answers, field.name)) answers[field.name] = [];
        if (field.checked) answers[field.name].push(field.value);
      } else if (field.type === 'radio') {
        if (!Object.hasOwn(answers, field.name)) answers[field.name] = '';
        if (field.checked) answers[field.name] = field.value;
      } else {
        answers[field.name] = field.value.trim();
      }
    }
    const payload = JSON.stringify({version: 1, privacy_read: form.elements.privacy_read.checked, answers});
    sending = true;
    fields.disabled = true;
    setStatus('Envoi sécurisé en cours…');
    try {
      const response = await fetch(endpoint, {
        method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
        headers: {'Content-Type': 'application/json'}, body: payload
      });
      const result = await response.json();
      if (response.ok && result.code === 'accepted') {
        completed = true;
        form.reset();
        progressUpdate();
        setStatus('Merci ! Votre questionnaire a été accepté par le serveur de messagerie. La réception finale dans la boîte du cabinet n’est pas confirmée.');
      } else {
        const messages = {
          invalid: 'Certaines réponses sont invalides ou trop longues. Vérifiez les champs obligatoires et la date de naissance.',
          rate_limited: 'Trop de tentatives. Veuillez patienter avant de réessayer.',
          unavailable: 'Le formulaire est momentanément indisponible. Vos réponses n’ont pas été effacées.',
          send_failed: 'L’envoi n’a pas pu être confirmé. Avant de réessayer, contactez le cabinet sans données de santé pour vérifier la réception.'
        };
        setStatus(messages[result.code] || messages.send_failed);
      }
    } catch {
      setStatus('L’envoi n’a pas pu être confirmé. Vos réponses n’ont pas été effacées. Avant de réessayer, contactez le cabinet sans données de santé pour vérifier la réception.');
    } finally {
      sending = false;
      fields.disabled = completed || !ready;
      send.disabled = completed || !ready;
      status.focus();
    }
  });
  const now = new Date();
  const localToday = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  document.getElementById('date_naissance').max = localToday;
  checkReadiness();
})();
