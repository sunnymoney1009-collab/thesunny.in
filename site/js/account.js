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
  const safeNext = n => (n && (/^\/[a-z0-9\-\/.]*$/i.test(n) || /^\/desk\.html\?go=[a-z0-9-]+$/.test(n) ||/^https:\/\/[a-z0-9-]+\.thesunny\.in\//i.test(n))) ? n : '/desk.html';

  // header key + demo buttons when logged in
  const page = (location.pathname.split('/').pop() || 'index').replace('.html', '');
  const mePromise = api('/api/me');
  mePromise.then(me => {
    if (!me.ok) return;
    csrf = me.csrf;
    const key = $('#acct-key');
    if (key) {
      key.textContent = 'LOG OUT'; key.href = '#'; key.removeAttribute('data-page');
      key.addEventListener('click', async e => { e.preventDefault(); try { await api('/api/logout', {}); } catch (_) { /* fall through to home */ } location.href = '/'; });
    }
    if (page === 'desk') document.querySelectorAll('.nav .key[data-page="desk"]').forEach(k => k.classList.add('active'));
    document.querySelectorAll('[data-demo-slug],[data-demo-host]').forEach(a => {
      const p = me.projects.find(x => x.slug === a.dataset.demoSlug) || me.projects.find(x => a.dataset.demoHost && x.host === a.dataset.demoHost);
      // open_url: a project served by the site itself (marketing agent dashboard); otherwise its demo host
      if (p && p.allowed) { a.href = p.open_url || 'https://' + p.host + '/'; a.textContent = p.open_url ? 'Open →' : 'Open demo →'; }
      else { a.href = '/plans.html'; a.textContent = 'Choose a plan →'; }
    });
  });

  // captcha (signup)
  const capQ = $('#cap-q');
  const newCap = async () => { const j = await api('/api/captcha', {}); if (capQ) { capQ.textContent = j.q || '?'; $('[name=ctoken]').value = j.token || ''; $('#f-cap').value = ''; } };
  if (capQ) { newCap(); $('#cap-redo').addEventListener('click', newCap); }

  // generic form handler
  const goVerify = email => { location.href = '/verify.html?email=' + encodeURIComponent(email); };
  const wire = (id, path, extra, done, pre) => {
    const f = $('#' + id); if (!f) return;
    f.addEventListener('submit', async e => {
      e.preventDefault();
      if (!f.checkValidity()) { const bad = f.querySelector(':invalid'); bad && bad.focus(); say('Please fill in every field correctly.', 'err'); return; }
      if (pre) { const m = pre(f); if (m) { say(m, 'err'); return; } }
      const btn = f.querySelector('[type=submit]'); btn.disabled = true; say('Working…', 'wait');
      try {
        const j = await api(path, Object.assign(Object.fromEntries(new FormData(f)), extra || {}));
        if (j.ok) done(j, f); else if (j.otp) goVerify(f.email.value); else { say(j.msg || 'Something went wrong.', 'err'); if (j.newcap) newCap(); }
      } catch (_) { say('Network problem — please try again.', 'err'); }
      btn.disabled = false;
    });
  };
  wire('signup-form', '/api/signup', null, (j, f) => {
    window.gtag && window.dataLayer && dataLayer.push({ event: 'sign_up' });
    goVerify(j.email || f.email.value);
  }, f => f.password.value !== f.password2.value ? 'Passwords do not match.' : '');
  wire('login-form', '/api/login', null, () => { location.href = safeNext(qs.get('next')); });
  wire('forgot-form', '/api/forgot', null, (j, f) => { say(j.msg, 'ok'); f.reset(); });
  wire('reset-form', '/api/reset', { t: qs.get('t') || '' }, j => { say(j.msg + ' Redirecting…', 'ok'); setTimeout(() => location.href = '/login.html', 1500); });

  // verify page: old ?t= link flow, or the 6-digit code form
  if (page === 'verify') {
    if (qs.get('t')) {
      const otp = $('#otp-form'); if (otp) otp.remove();
      const box = $('#verify-link'); box.hidden = false; $('#link-status').id = 'acct-status';
      const h = $('.page-hero h1'); if (h) h.textContent = 'Confirming your email…';
      api('/api/verify', { t: qs.get('t') || '' }).then(j => {
        say(j.msg || (j.ok ? 'Email confirmed.' : 'This link is not valid.'), j.ok ? 'ok' : 'err');
        if (h) h.textContent = j.ok ? 'Your free trial has started' : 'This link did not work';
      });
    } else {
      const lk = $('#verify-link'); if (lk) lk.remove();
      const f = $('#otp-form'), rb = $('#otp-resend'), em = qs.get('email') || '';
      if (em) { f.email.value = em; f.email.readOnly = true; }
      let left = 0, timer = 0;
      const tick = () => {
        rb.disabled = left > 0;
        rb.textContent = left > 0 ? 'Resend code in ' + left + 's' : 'Resend code';
        if (left > 0) { left -= 1; timer = setTimeout(tick, 1000); }
      };
      const cool = n => { clearTimeout(timer); left = n; tick(); };
      cool(60);
      rb.addEventListener('click', async () => {
        if (!f.email.checkValidity() || !f.email.value) { f.email.focus(); say('Please enter your email first.', 'err'); return; }
        rb.disabled = true;
        try {
          const j = await api('/api/otp/resend', { email: f.email.value });
          if (j.ok) { say(j.msg || 'We sent you a new code.', 'ok'); cool(60); }
          else { say(j.msg || 'Could not send a new code.', 'err'); cool(Math.max(0, parseInt(j.wait, 10) || 0)); }
        } catch (_) { say('Network problem — please try again.', 'err'); cool(0); }
      });
      wire('otp-form', '/api/otp/verify', null, j => {
        if (j.csrf) csrf = j.csrf;
        say((j.msg || 'Email confirmed.') + ' Opening your dashboard…', 'ok');
        setTimeout(() => { location.href = '/desk.html'; }, 600);
      });
    }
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
          prefill: { name: o.name, email: o.email }, theme: { color: '#1E6BFF' },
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
      $('#plans-list').innerHTML = list.map((p, i) => `<div class="card-3d plan"><span class="eyebrow">${esc(p.days)} days</span>
        <h3>${esc(p.name)}</h3>
        <p class="plan-price">₹${esc(p.price_rupees.toLocaleString('en-IN'))}</p>
        <ul class="check">${p.projects.map(t => `<li>${esc(t)}</li>`).join('')}</ul>
        ${j.online ? `<button type="button" class="btn btn-primary" data-pay="${i}">Pay ₹${esc(p.price_rupees.toLocaleString('en-IN'))} →</button>`
                   : `<a class="btn btn-primary" href="${contactLink(p)}">Choose ${esc(p.name)} →</a>`}</div>`).join('') || '<p>No plans right now.</p>';
      document.querySelectorAll('[data-pay]').forEach(b => b.addEventListener('click', () => pay(list[+b.dataset.pay], b)));
    });
  }

  // contact page: preselect plan topic
  if (page === 'contact' && qs.get('topic') === 'plan') {
    const t = $('#f-topic'); if (t) t.value = 'Plan / subscription';
    const m = $('#f-msg'); if (m && qs.get('plan')) m.value = 'I would like the ' + qs.get('plan') + ' plan for my thesunny.in account.';
  }
})();
