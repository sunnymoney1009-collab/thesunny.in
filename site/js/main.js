// thesunny.in — small interactions for the skeuomorphic desk
(function () {
  const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];

  // active nav key (LED on)
  const here = (location.pathname.split('/').pop() || 'index.html').replace(/\.html$/, '') || 'index';
  $$('.nav .key').forEach(k => { if ((k.dataset.page || '') === here) k.classList.add('active'); });

  // mobile drawer
  const drawer = $('.drawer-btn'), nav = $('.nav');
  if (drawer && nav) drawer.addEventListener('click', () => {
    const open = nav.classList.toggle('open'); drawer.setAttribute('aria-expanded', open);
  });

  // desk-lamp wall switch (remembered)
  const sw = $('.switch');
  const setLamp = on => { document.body.classList.toggle('lamp-off', !on); if (sw) sw.setAttribute('aria-pressed', on); };
  setLamp(localStorage.getItem('lamp') !== 'off');
  if (sw) sw.addEventListener('click', () => {
    const on = document.body.classList.contains('lamp-off');
    setLamp(on); localStorage.setItem('lamp', on ? 'on' : 'off');
  });

  // reveal + gauge needles when visible
  const io = new IntersectionObserver(es => es.forEach(e => {
    if (!e.isIntersecting) return;
    e.target.classList.add('in');
    $$('.needle', e.target).forEach(n => { const v = +n.dataset.value || 0; n.style.transform = `rotate(${-135 + v * 2.7}deg)`; });
    io.unobserve(e.target);
  }), { threshold: .2 });
  $$('.reveal, .gauge').forEach(el => io.observe(el));

  // CRT typewriter
  const crt = $('[data-type]');
  if (crt) {
    const lines = JSON.parse(crt.dataset.type); let li = 0, ci = 0; crt.textContent = '';
    const cur = document.createElement('span'); cur.className = 'cursor';
    const tick = () => {
      if (li >= lines.length) { crt.appendChild(cur); return; }
      if (ci === 0 && li > 0) crt.appendChild(document.createElement('br'));
      crt.insertAdjacentText('beforeend', lines[li][ci] || ''); ci++;
      if (ci > lines[li].length) { li++; ci = 0; setTimeout(tick, 380); } else setTimeout(tick, 22 + Math.random() * 30);
    };
    const start = new IntersectionObserver(es => { if (es[0].isIntersecting) { tick(); start.disconnect(); } }, { threshold: .4 });
    start.observe(crt);
  }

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

  // year
  $$('[data-year]').forEach(y => y.textContent = new Date().getFullYear());
})();
