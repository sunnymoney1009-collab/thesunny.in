// thesunny.in — small interactions for the site
(function () {
  const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];

  // active nav key (LED on)
  const here = location.pathname.replace(/^\//, '').replace(/\.html$/, '') || 'index';
  const hereKey = document.body.dataset.page || (here.startsWith('blog/') ? 'blog/' : here); // blog posts light up BLOG
  $$('.nav .key').forEach(k => { if ((k.dataset.page || '') === hereKey) k.classList.add('active'); });

  // mobile drawer
  const drawer = $('.drawer-btn'), nav = $('.nav');
  if (drawer && nav) {
    const header = nav.closest('.site-header');
    const setOpen = (open) => {
      nav.classList.toggle('open', open); drawer.setAttribute('aria-expanded', open);
      if (header) header.classList.toggle('menu-open', open);
    };
    drawer.addEventListener('click', () => setOpen(!nav.classList.contains('open')));
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape' && nav.classList.contains('open')) { setOpen(false); drawer.focus(); }
    });
    document.addEventListener('click', e => {
      if (nav.classList.contains('open') && !nav.contains(e.target) && !drawer.contains(e.target)) setOpen(false);
    });
  }

  // dark / light theme toggle (theme.js picks the theme before first paint)
  const tt = $('.theme-toggle');
  if (tt && window.tsTheme) {
    const sync = () => tt.setAttribute('aria-pressed', window.tsTheme.get() === 'light');
    sync();
    tt.addEventListener('click', () => { window.tsTheme.toggle(); sync(); });
  }

  // reveal on scroll (no IntersectionObserver: show everything)
  if ('IntersectionObserver' in window) {
    const io = new IntersectionObserver(es => es.forEach(e => {
      if (!e.isIntersecting) return;
      e.target.classList.add('in'); io.unobserve(e.target);
    }), { threshold: .12 });
    $$('.reveal').forEach(el => io.observe(el));
  } else $$('.reveal').forEach(el => el.classList.add('in'));

  // ---------- cookie consent + Google Tag Manager / GA4 (consent mode v2, default denied) ----------
  // GTM (data-gtm) or a direct GA4 id (data-ga) loads ONLY after the visitor accepts analytics.
  const GTM = document.documentElement.dataset.gtm || '', GA = document.documentElement.dataset.ga || '';
  window.dataLayer = window.dataLayer || [];
  window.gtag = window.gtag || function () { dataLayer.push(arguments); };
  gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' });
  let gaLoaded = false;
  const addScript = (src, done) => { const sc = document.createElement('script'); sc.async = true; sc.src = src; if (done) sc.onload = sc.onerror = done; document.head.appendChild(sc); };
  const loadGA = () => {
    if (gaLoaded || (!GTM && !GA)) return; gaLoaded = true;
    gtag('js', new Date());
    // GA4 (gtag.js) must start BEFORE GTM, otherwise GTM swallows the config command and GA4 never fires
    const startGTM = () => { if (!GTM) return; dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' }); addScript('https://www.googletagmanager.com/gtm.js?id=' + GTM); };
    if (GA) { gtag('config', GA); addScript('https://www.googletagmanager.com/gtag/js?id=' + GA, startGTM); } else startGTM();
  };
  // events go to the dataLayer (GTM "Custom Event" triggers) and to gtag when GA4 is direct
  const track = (name, params = {}) => {
    if (!gaLoaded) return;
    if (GTM) dataLayer.push(Object.assign({ event: name }, params));
    if (GA) gtag('event', name, params);
  };
  const banner = $('#cookie');
  const applyConsent = c => {
    gtag('consent', 'update', { analytics_storage: c });
    if (c === 'granted') loadGA();
  };
  const saved = localStorage.getItem('consent');
  if (saved) applyConsent(saved); else if (banner) banner.hidden = false;
  $$('[data-consent]').forEach(b => b.addEventListener('click', () => {
    const c = b.dataset.consent; localStorage.setItem('consent', c); applyConsent(c); banner.hidden = true;
    if (c === 'denied' && gaLoaded) location.reload(); // stop GA that was already running
  }));
  $$('[data-cookie-settings]').forEach(b => b.addEventListener('click', () => { banner.hidden = false; }));
  // keep the WhatsApp button above the cookie banner at any width
  if (banner) {
    const syncCookieH = () => document.documentElement.style.setProperty('--cookie-h', (banner.hidden ? 0 : banner.offsetHeight) + 'px');
    syncCookieH();
    if (window.ResizeObserver) new ResizeObserver(syncCookieH).observe(banner);
    window.addEventListener('resize', syncCookieH);
    new MutationObserver(syncCookieH).observe(banner, { attributes: true, attributeFilter: ['hidden'] });
  }

  // event tracking: email / phone clicks, CTA buttons, outbound links
  document.addEventListener('click', e => {
    const a = e.target.closest('a'); if (!a) return;
    const h = a.getAttribute('href') || '';
    if (h.startsWith('mailto:')) track('email_click', { link_url: h });
    else if (h.startsWith('tel:')) track('phone_click', { link_url: h });
    else if (a.classList.contains('btn')) track('cta_click', { cta_text: a.textContent.trim().slice(0, 60), link_url: h });
    else if (a.host && a.host !== location.host) track('outbound_click', { link_url: a.href });
  });

  // contact letter -> posted to /send.php -> delivered to info@thesunny.in
  const form = $('#letter-form');
  if (form) {
    const ts = form.querySelector('[name="ts"]'); if (ts) ts.value = Date.now();
    // maths captcha: question + signed token from the server (secret stays on the server)
    const capQ = $('#cap-q'), capTok = form.querySelector('[name="ctoken"]'), capIn = $('#f-cap');
    const newCaptcha = async () => {
      try {
        const r = await fetch('/send.php', { method: 'POST', body: new URLSearchParams({ action: 'captcha' }) });
        const j = await r.json(); capQ.textContent = j.q; capTok.value = j.token; capIn.value = '';
      } catch (_) { capQ.textContent = '?'; }
    };
    newCaptcha(); const redo = $('#cap-redo'); if (redo) redo.addEventListener('click', newCaptcha);
    let started = false;
    form.addEventListener('input', () => { if (!started) { started = true; track('form_start', { form_id: 'letter' }); } });
    const status = $('#letter-status'), btn = form.querySelector('[type="submit"]');
    const say = (txt, kind) => { status.hidden = false; status.textContent = txt; status.className = 'letter-status ' + kind; };
    form.addEventListener('submit', async e => {
      e.preventDefault();
      if (!form.checkValidity()) {
        const bad = form.querySelector(':invalid'); bad && bad.focus();
        say(bad && bad.name === 'email' ? 'Please give a valid email so I can reply.' : bad && bad.name === 'captcha' ? 'Please answer the quick sum.' : 'Please fill in your name, email and a short message (10+ characters).', 'err');
        return;
      }
      btn.disabled = true; const label = btn.innerHTML; btn.innerHTML = 'Sealing&hellip;'; say('Posting your letter…', 'wait');
      try {
        const res = await fetch('/send.php', { method: 'POST', body: new URLSearchParams(new FormData(form)) });
        const j = await res.json().catch(() => ({ ok: false, msg: 'Unexpected reply from server.' }));
        if (j.ok) {
          say('✉ Letter posted! It has reached info@thesunny.in — I will reply to your email soon.', 'ok');
          track('generate_lead', { form_id: 'letter', topic: form.topic.value });
          form.classList.add('sent'); form.reset(); if (ts) ts.value = Date.now(); newCaptcha();
        } else { say(j.msg || 'Could not post the letter. Please email info@thesunny.in.', 'err'); if (j.newcap) newCaptcha(); }
      } catch (_) { say('Network problem — please try again, or email info@thesunny.in.', 'err'); }
      btn.disabled = false; btn.innerHTML = label;
    });
  }

  // whatsapp start
  (async () => {
    try {
      const r = await fetch('/api/site', { credentials: 'same-origin' });
      const j = await r.json();
      const num = String(j && j.whatsapp || '').replace(/\D/g, '');
      if (!j || !j.ok || num.length < 10 || num.length > 15) return;
      const NS = 'http://www.w3.org/2000/svg';
      const a = document.createElement('a');
      a.className = 'wa-float'; a.href = 'https://wa.me/' + num; a.target = '_blank'; a.rel = 'noopener';
      a.setAttribute('aria-label', 'Chat on WhatsApp');
      const svg = document.createElementNS(NS, 'svg');
      svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('width', '28'); svg.setAttribute('height', '28'); svg.setAttribute('aria-hidden', 'true');
      const path = document.createElementNS(NS, 'path');
      path.setAttribute('fill', 'currentColor');
      path.setAttribute('d', 'M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38a9.9 9.9 0 0 0 4.74 1.21c5.46 0 9.91-4.45 9.91-9.91S17.5 2 12.04 2zm0 18.15a8.2 8.2 0 0 1-4.19-1.15l-.3-.18-3.12.82.83-3.04-.2-.31a8.2 8.2 0 1 1 6.98 3.86zm4.5-6.14c-.25-.12-1.46-.72-1.69-.8-.23-.08-.39-.12-.56.12-.16.25-.64.8-.78.97-.14.16-.29.18-.54.06-.25-.12-1.04-.38-1.98-1.22-.73-.65-1.23-1.46-1.37-1.7-.14-.25-.02-.38.11-.5.11-.11.25-.29.37-.43.12-.14.16-.25.25-.41.08-.17.04-.31-.02-.43-.06-.12-.56-1.34-.76-1.84-.2-.48-.4-.42-.56-.42h-.48c-.17 0-.43.06-.66.31-.23.25-.87.85-.87 2.07s.89 2.4 1.01 2.56c.12.17 1.75 2.67 4.23 3.74.59.26 1.05.41 1.41.52.59.19 1.13.16 1.56.1.48-.07 1.46-.6 1.67-1.18.2-.58.2-1.07.14-1.18-.06-.1-.23-.17-.48-.29z');
      svg.appendChild(path); a.appendChild(svg);
      document.body.appendChild(a);
    } catch (_) { /* no button if the API is unreachable */ }
  })();
  // whatsapp end

  // year
  $$('[data-year]').forEach(y => y.textContent = new Date().getFullYear());
})();
