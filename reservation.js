// Charge le calendrier Cal.com uniquement pour la consultation choisie.
// Les liens href restent fonctionnels même si JavaScript ou Cal.com échoue.
(() => {
  const panel = document.getElementById('booking-panel');
  if (!panel) return;

  const choices = [...document.querySelectorAll('.booking-choice')];
  const heading = document.getElementById('booking-title');
  const selection = document.getElementById('booking-selection');
  const status = document.getElementById('booking-status');
  const directLink = document.getElementById('booking-direct-link');
  const calendars = document.getElementById('booking-calendars');
  const mounted = new Map();
  let activeId = null;
  let embedScriptFailed = false;

  function setStatus(id, value) {
    const item = mounted.get(id);
    if (item) item.status = value;
    if (id === activeId) status.textContent = value;
  }

  function installCalLoader() {
    if (window.Cal) return;
    // File d'attente et espaces de noms du code d'intégration officiel Cal.com.
    window.Cal = function () {
      const cal = window.Cal;
      const args = arguments;
      if (!cal.loaded) {
        cal.ns = {};
        cal.q = cal.q || [];
        cal.loaded = true;
        const script = document.createElement('script');
        script.async = true;
        script.src = 'https://app.cal.com/embed/embed.js';
        script.onerror = () => {
          embedScriptFailed = true;
          for (const id of mounted.keys()) {
            setStatus(id, 'Le calendrier intégré est indisponible. Utilisez le lien direct ci-dessous.');
          }
        };
        document.head.appendChild(script);
      }
      if (args[0] === 'init' && typeof args[1] === 'string') {
        const namespace = args[1];
        const api = function () { api.q.push(arguments); };
        api.q = [];
        cal.ns[namespace] = cal.ns[namespace] || api;
        cal.ns[namespace].q.push(args);
        cal.q.push(['initNamespace', namespace]);
        return;
      }
      cal.q.push(args);
    };
  }

  function mountCalendar(id, url) {
    const element = document.createElement('div');
    element.id = 'calendar-' + id;
    element.className = 'booking-calendar';
    calendars.appendChild(element);
    const item = { element, status: 'Chargement des disponibilités…', ready: false };
    mounted.set(id, item);
    status.textContent = item.status;

    try {
      if (embedScriptFailed) throw new Error('Cal.com indisponible');
      installCalLoader();
      window.Cal('init', id, { origin: 'https://app.cal.com' });
      const api = window.Cal.ns[id];
      api('on', { action: 'linkReady', callback: () => {
        item.ready = true;
        setStatus(id, '');
      } });
      api('on', { action: 'linkFailed', callback: () => {
        item.ready = true;
        setStatus(id, 'Le calendrier intégré est indisponible. Utilisez le lien direct ci-dessous.');
      } });
      api('inline', {
        elementOrSelector: '#' + element.id,
        calLink: new URL(url).pathname.replace(/^\/+/, ''),
        config: { layout: 'month_view', theme: 'light', useSlotsViewOnSmallScreen: 'true' }
      });
      api('ui', {
        theme: 'light',
        cssVarsPerTheme: {light: {'cal-brand': '#544263'}, dark: {'cal-brand': '#544263'}},
        hideEventTypeDetails: false,
        layout: 'month_view'
      });
      window.setTimeout(() => {
        if (!item.ready && !embedScriptFailed) {
          setStatus(id, 'Le calendrier met du temps à se charger. Vous pouvez aussi utiliser le lien direct ci-dessous.');
        }
      }, 15000);
    } catch (error) {
      item.ready = true;
      setStatus(id, 'Le calendrier intégré est indisponible. Utilisez le lien direct ci-dessous.');
    }
  }

  for (const choice of choices) {
    choice.addEventListener('click', event => {
      // Préserve l'ouverture dans un nouvel onglet et les autres gestes natifs.
      if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();

      const id = choice.dataset.booking;
      activeId = id;
      panel.hidden = false;
      selection.textContent = choice.dataset.title + ' · 60 min';
      directLink.href = choice.href;

      for (const link of choices) {
        const selected = link === choice;
        link.setAttribute('aria-expanded', String(selected));
        link.closest('.booking-card').classList.toggle('is-selected', selected);
      }

      for (const [key, item] of mounted.entries()) item.element.hidden = key !== id;
      if (!mounted.has(id)) mountCalendar(id, choice.href);
      else {
        const item = mounted.get(id);
        item.element.hidden = false;
        status.textContent = item.status;
      }

      heading.focus({preventScroll: true});
      panel.scrollIntoView({block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
    });
  }
})();
