// thesunny.in accounts: header key, demo buttons, signup/login/verify/forgot/reset, desk and plans pages.
(function () {
  const $ = (s, r = document) => r.querySelector(s);
  const qs = new URLSearchParams(location.search);
  let csrf = '';
  const api = async (path, data, method) => {
    const opt = { method: method || (data ? 'POST' : 'GET'), headers: {}, credentials: 'same-origin' };
    if (data) { opt.body = new URLSearchParams(data); }
    if (csrf) opt.headers['X-CSRF'] = csrf;
    const r = await fetch(path, opt);
    const j = await r.json().catch(() => ({ ok: false, msg: 'Unexpected reply from server.' }));
    j._status = r.status; return j;
  };
  const say = (txt, kind) => { const s = $('#acct-status'); if (!s) return; s.hidden = false; s.textContent = txt; s.className = 'letter-status ' + kind; };
  const esc = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const date = ts => new Date(ts * 1000).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
  // only go back to our own pages / demo hosts after login
  const safeNext = n => (n && (/^\/[a-z0-9\-\/.]*$/i.test(n) || /^https:\/\/[a-z0-9-]+\.thesunny\.in\//i.test(n))) ? n : '/desk.html';

  // header key + demo buttons when logged in
  const page = (location.pathname.split('/').pop() || 'index').replace('.html', '');
  const mePromise = api('/api/me');
  mePromise.then(me => {
    if (!me.ok) return;
    csrf = me.csrf;
    const key = $('#acct-key'); if (key) { key.textContent = 'My desk'; key.href = '/desk.html'; key.dataset.page = 'desk'; if (page === 'desk') key.classList.add('active'); }
    document.querySelectorAll('[data-demo-host]').forEach(a => {
      const p = me.projects.find(x => x.host === a.dataset.demoHost);
      if (p && p.allowed) { a.href = 'https://' + p.host + '/'; a.textContent = 'Open demo →'; }
      else { a.href = '/plans.html'; a.textContent = 'Choose a plan →'; }
    });
  });

  // captcha (signup)
  const capQ = $('#cap-q');
  const newCap = async () => { const j = await api('/api/captcha', {}); if (capQ) { capQ.textContent = j.q || '?'; $('[name=ctoken]').value = j.token || ''; $('#f-cap').value = ''; } };
  if (capQ) { newCap(); $('#cap-redo').addEventListener('click', newCap); }

  // generic form handler
  const wire = (id, path, extra, done) => {
    const f = $('#' + id); if (!f) return;
    f.addEventListener('submit', async e => {
      e.preventDefault();
      if (!f.checkValidity()) { const bad = f.querySelector(':invalid'); bad && bad.focus(); say('Please fill in every field correctly.', 'err'); return; }
      const btn = f.querySelector('[type=submit]'); btn.disabled = true; say('Working…', 'wait');
      try {
        const j = await api(path, Object.assign(Object.fromEntries(new FormData(f)), extra || {}));
        if (j.ok) done(j, f); else { say(j.msg || 'Something went wrong.', 'err'); if (j.newcap) newCap(); }
      } catch (_) { say('Network problem — please try again.', 'err'); }
      btn.disabled = false;
    });
  };
  wire('signup-form', '/api/signup', null, (j, f) => {
    say('✉ Almost done! We sent a confirmation link to ' + f.email.value + '. Open it to start your 90-day trial.', 'ok');
    f.reset(); newCap();
    window.gtag && window.dataLayer && dataLayer.push({ event: 'sign_up' });
  });
  wire('login-form', '/api/login', null, () => { location.href = safeNext(qs.get('next')); });
  wire('forgot-form', '/api/forgot', null, (j, f) => { say(j.msg, 'ok'); f.reset(); });
  wire('reset-form', '/api/reset', { t: qs.get('t') || '' }, j => { say(j.msg + ' Redirecting…', 'ok'); setTimeout(() => location.href = '/login.html', 1500); });

  // verify page
  if (page === 'verify') {
    api('/api/verify', { t: qs.get('t') || '' }).then(j => {
      say(j.msg || (j.ok ? 'Email confirmed.' : 'This link is not valid.'), j.ok ? 'ok' : 'err');
      const h = $('.page-hero h1'); if (h) h.textContent = j.ok ? 'Your free trial has started' : 'This link did not work';
    });
  }

  // desk page
  if (page === 'desk') {
    mePromise.then(me => {
      if (!me.ok) { location.href = '/login.html?next=/desk.html'; return; }
      $('#desk-name').textContent = ', ' + me.name;
      const st = me.status, label = { trial: 'Free trial', active: 'Plan: ' + (me.plan ? me.plan.name : ''), expired: 'Access ended', blocked: 'Account blocked', unverified: 'Email not confirmed' }[st.state];
      $('#desk-state').textContent = label;
      $('#desk-days').textContent = st.days_left + ' d';
      $('#desk-ends').textContent = st.ends ? (st.days_left ? 'Open until ' : 'Ended on ') + date(st.ends) : '';
      const total = st.state === 'trial' ? 90 : 365;
      $('#desk-needle').style.transform = 'rotate(' + (-135 + Math.min(100, st.days_left / total * 100) * 2.7) + 'deg)';
      $('#desk-projects').innerHTML = me.projects.map(p => p.allowed
        ? `<a class="key desk-key" href="https://${esc(p.host)}/"><span>${esc(p.title)}</span><small>${esc(p.host)}</small></a>`
        : `<span class="key desk-key locked" title="Not in your current access"><span>🔒 ${esc(p.title)}</span><small>${esc(p.host)}</small></span>`).join('');
      if (qs.get('locked')) say('Your access to ' + qs.get('locked') + ' is not active. Choose a plan to continue.', 'err');
      else if (st.state === 'expired') say('Your access has ended. Choose a plan to open the demos again.', 'err');
      else if (st.state === 'trial' && st.days_left <= 7) say('Only ' + st.days_left + ' days left in your trial.', 'wait');
    });
    $('#desk-logout').addEventListener('click', async () => { await api('/api/logout', {}); location.href = '/'; });
  }

  // plans page
  if (page === 'plans') {
    const contactLink = p => `/contact.html?topic=plan&plan=${encodeURIComponent(p.name)}`;
    const loadCheckout = () => window.Razorpay ? Promise.resolve() : new Promise((ok, bad) => {
      const s = document.createElement('script'); s.src = 'https://checkout.razorpay.com/v1/checkout.js'; s.onload = ok; s.onerror = bad; document.head.appendChild(s);
    });
    const pay = async (p, btn) => {
      const me = await mePromise;
      if (!me.ok) { location.href = '/login.html?next=/plans.html'; return; }
      btn.disabled = true; say('Starting secure payment…', 'ok');
      try {
        const o = await api('/api/pay/order', { plan_id: p.id });
        if (!o.ok) { say(o.msg || 'Payment could not start.', 'err'); return; }
        await loadCheckout();
        new window.Razorpay({
          key: o.key_id, order_id: o.order_id, amount: o.amount, currency: o.currency, name: 'thesunny.in', description: o.plan + ' plan',
          prefill: { name: o.name, email: o.email }, theme: { color: '#3a2211' },
          handler: async r => {
            say('Confirming payment…', 'ok');
            const v = await api('/api/pay/verify', r);
            say(v.msg || (v.ok ? 'Payment received.' : 'Payment could not be confirmed.'), v.ok ? 'ok' : 'err');
            if (v.ok) setTimeout(() => { location.href = '/desk.html'; }, 1500);
          },
          modal: { ondismiss: () => say('Payment window closed. Nothing was charged.', 'err') },
        }).open();
      } catch (e) { say('Payment window could not load. Check your connection and try again.', 'err'); }
      finally { btn.disabled = false; }
    };
    api('/api/plans').then(j => {
      const list = j.plans || [];
      const note = $('#plans-note');
      if (note && j.online) note.innerHTML = 'Every new account gets <b>90 days free</b>. After that, pick a plan and pay securely online (UPI, cards, net banking via Razorpay). Prefer bank transfer? <a href="/contact.html?topic=plan">Write to me</a>.';
      $('#plans-list').innerHTML = list.map((p, i) => `<div class="leather reveal in"><span class="eyebrow">${esc(p.days)} days</span>
        <h3 class="embossed" style="font-size:1.6rem;margin:8px 0">${esc(p.name)}</h3>
        <p class="plan-price">₹${esc(p.price_rupees.toLocaleString('en-IN'))}</p>
        <ul class="plan-list">${p.projects.map(t => `<li>${esc(t)}</li>`).join('')}</ul>
        ${j.online ? `<button type="button" class="btn btn-brass brass" data-pay="${i}">Pay ₹${esc(p.price_rupees.toLocaleString('en-IN'))} →</button>`
                   : `<a class="btn btn-brass brass" href="${contactLink(p)}">Choose ${esc(p.name)} →</a>`}</div>`).join('') || '<p>No plans right now.</p>';
      document.querySelectorAll('[data-pay]').forEach(b => b.addEventListener('click', () => pay(list[+b.dataset.pay], b)));
    });
  }

  // contact page: preselect plan topic
  if (page === 'contact' && qs.get('topic') === 'plan') {
    const t = $('#f-topic'); if (t) t.value = 'Plan / subscription';
    const m = $('#f-msg'); if (m && qs.get('plan')) m.value = 'I would like the ' + qs.get('plan') + ' plan for my thesunny.in account.';
  }
})();
