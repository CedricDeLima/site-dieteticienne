/* Basic consent: no optional analytics scripts are requested before acceptance. */
(() => {
  'use strict';
  const pages = new Set([
    '/', '/index.html', '/reservation.html', '/ateliers-collectifs.html',
    '/articles/alimentation-travail-horaires-decales.html',
    '/articles/legumineuses-bienfaits-conseils-cuisine.html',
    '/articles/perimenopause-menopause-alimentation.html',
    '/mentions-legales.html', '/confidentialite.html'
  ]);
  if (!pages.has(location.pathname)) return;
  const hosts = new Set(['emi-nutrition.fr', 'www.emi-nutrition.fr']);
  const key = 'emi-statistics-consent-v1';
  const duration = 180 * 24 * 60 * 60 * 1000;
  let loaded = false;
  let expiryTimer;
  const denied = {
    analytics_storage: 'denied', ad_storage: 'denied',
    ad_user_data: 'denied', ad_personalization: 'denied'
  };

  function readChoice() {
    try {
      const entry = JSON.parse(localStorage.getItem(key));
      return entry && ['accepted', 'refused'].includes(entry.choice)
        && Number.isFinite(entry.expiresAt) && entry.expiresAt > Date.now()
        ? entry : null;
    } catch { return null; }
  }
  function saveChoice(choice) {
    try {
      localStorage.setItem(key, JSON.stringify({ choice, expiresAt: Date.now() + duration }));
      return readChoice()?.choice === choice;
    } catch { return false; }
  }
  function allowedContext() {
    if (location.protocol !== 'https:' || !hosts.has(location.hostname) || location.search) return false;
    if (location.hash && !/^#[a-zA-Z0-9_-]+$/.test(location.hash)) return false;
    if (document.referrer) {
      try {
        const ref = new URL(document.referrer);
        if (hosts.has(ref.hostname) && (!pages.has(ref.pathname) || ref.search)) return false;
      } catch { return false; }
    }
    return true;
  }
  function gtag() { window.dataLayer.push(arguments); }
  function startStatistics() {
    if (loaded || readChoice()?.choice !== 'accepted' || !allowedContext()) return;
    loaded = true;
    window.dataLayer = window.dataLayer || [];
    gtag('consent', 'default', denied);
    gtag('consent', 'update', { ...denied, analytics_storage: 'granted' });
    window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
    const tag = document.createElement('script');
    tag.async = true;
    tag.src = 'https://www.googletagmanager.com/gtm.js?id=GTM-KCBDCDGD';
    document.head.append(tag);
    const template = document.getElementById('emi-statistics-cloudflare');
    if (template) {
      const source = template.content.querySelector('script');
      if (source) {
        const script = document.createElement('script');
        for (const attr of source.attributes) script.setAttribute(attr.name, attr.value);
        document.head.append(script);
      }
    }
  }
  function clearStatisticsCookies() {
    for (const cookie of document.cookie.split(';')) {
      const name = cookie.split('=')[0].trim();
      if (!/^(_ga(?:_.+)?|_gid|_gat(?:_.+)?|_gac_.+|_gcl_.+|_dc_gtm_.+)$/.test(name)) continue;
      const paths = new Set(['/']);
      const segments = location.pathname.split('/').filter(Boolean);
      let path = '';
      for (const segment of segments) {
        path += '/' + segment;
        paths.add(path);
        paths.add(path + '/');
      }
      for (const p of paths) {
        const removal = name + '=; Max-Age=0; Path=' + p + '; SameSite=Lax; Secure';
        document.cookie = removal;
        if (hosts.has(location.hostname)) document.cookie = removal + '; Domain=emi-nutrition.fr';
      }
    }
  }
  const banner = document.createElement('section');
  banner.className = 'emi-consent';
  banner.hidden = true;
  banner.setAttribute('role', 'region');
  banner.setAttribute('aria-labelledby', 'emi-consent-title');
  banner.innerHTML = `
    <div class="emi-consent__copy">
      <h2 class="emi-consent__title" id="emi-consent-title">Votre choix concernant les cookies</h2>
      <p>Avec votre accord, Google Analytics (via Google Tag Manager) et, sur la page des ateliers, Cloudflare Web Analytics nous aident à mesurer la fréquentation du site. Vous pouvez accepter ou refuser ces statistiques et changer d’avis à tout moment. Votre choix est mémorisé pendant 180 jours. <a href="/confidentialite.html">Politique de confidentialité</a>.</p>
      <p class="emi-consent__status" role="status"></p>
    </div>
    <div class="emi-consent__actions">
      <button type="button" class="emi-consent__button" data-choice="refused">Tout refuser</button>
      <button type="button" class="emi-consent__button" data-choice="accepted">Tout accepter</button>
    </div>`;
  document.body.append(banner);
  const manage = document.createElement('button');
  manage.type = 'button';
  manage.className = 'emi-consent__manage';
  manage.textContent = 'Gérer les cookies';
  manage.setAttribute('aria-controls', 'emi-consent');
  manage.setAttribute('aria-expanded', 'false');
  banner.id = 'emi-consent';
  (document.querySelector('footer') || document.body).append(manage);

  function show(visible, focus = false) {
    banner.hidden = !visible;
    manage.setAttribute('aria-expanded', String(visible));
    if (visible && focus) banner.querySelector('button').focus();
  }
  function sync() {
    clearTimeout(expiryTimer);
    const entry = readChoice();
    if (entry?.choice !== 'accepted') {
      clearStatisticsCookies();
      if (loaded) {
        gtag('consent', 'update', denied);
        location.reload();
        return;
      }
    } else startStatistics();
    if (entry) expiryTimer = setTimeout(sync, Math.min(entry.expiresAt - Date.now() + 1, 2147483647));
    show(!entry);
  }
  manage.addEventListener('click', () => show(true, true));
  banner.querySelectorAll('[data-choice]').forEach(button => {
    button.addEventListener('click', () => {
      const choice = button.dataset.choice;
      if (!saveChoice(choice)) {
        // Fail closed; do not activate any tracking when a preference cannot be stored.
        if (loaded) {
          try { localStorage.removeItem(key); } catch { /* storage unavailable */ }
          gtag('consent', 'update', denied);
          clearStatisticsCookies();
          location.reload();
          return;
        }
        banner.querySelector('.emi-consent__status').textContent =
          'Le navigateur ne permet pas de mémoriser votre choix. Les statistiques restent désactivées.';
        return;
      }
      banner.querySelector('.emi-consent__status').textContent = '';
      sync();
      if (!banner.hidden) return;
      manage.focus({ preventScroll: true });
    });
  });
  window.addEventListener('storage', event => { if (event.key === key || event.key === null) sync(); });
  window.addEventListener('pageshow', event => { if (event.persisted) sync(); });
  sync();
})();
