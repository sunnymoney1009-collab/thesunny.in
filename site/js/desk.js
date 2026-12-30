// thesunny.in My Dashboard v2: software cards, notifications, tickets, profile, sessions.
// Every API value goes through esc() or textContent. No inline handlers: events are delegated.
(function () {
  const $ = (s, r = document) => r.querySelector(s);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const days = n => Math.max(0, Math.floor(Number(n) || 0));
  const date = (ts, withTime) => {
    const d = new Date((Number(ts) || 0) * 1000);
    const o = { day: 'numeric', month: 'short', year: 'numeric' };
    if (withTime) { o.hour = '2-digit'; o.minute = '2-digit'; }
    return d.toLocaleString('en-IN', o);
  };
  let csrf = '';
  let me = null;
  const api = async (path, data) => {
    const opt = { method: data ? 'POST' : 'GET', headers: {}, credentials: 'same-origin' };
    if (data) opt.body = new URLSearchParams(data);
    if (csrf) opt.headers['X-CSRF'] = csrf;
    const r = await fetch(path, opt);
    const j = await r.json().catch(() => ({ ok: false, msg: 'Unexpected reply from server.' }));
    j._status = r.status;
    if (r.status === 401) { location.href = '/login.html?next=' + encodeURIComponent(location.pathname + location.search); }
    return j;
  };
  const say = (txt, kind) => { const s = $('#acct-status'); if (!s) return; s.hidden = false; s.textContent = txt; s.className = 'letter-status ' + kind; };
  const safeLink = l => (typeof l === 'string' && ((l[0] === '/' && l[1] !== '/') || l.indexOf('https://') === 0)) ? l : '';
  const empty = t => '<p class="form-note">' + esc(t) + '</p>';

  // ---------- welcome + software ----------
  const renderWelcome = () => {
    $('#desk-name').textContent = ', ' + me.name;
    const st = me.status;
    const perProject = me.trial_mode === 'project'; // each software card shows its own trial; the account trial is not used
    const stat = document.querySelector('.desk-stat'), meter = document.querySelector('.meter');
    if (stat) stat.hidden = perProject;
    if (meter) meter.hidden = perProject;
    const label = { trial: 'Free trial', active: 'Plan: ' + (me.plan ? me.plan.name : ''), expired: 'Access ended', blocked: 'Account blocked', unverified: 'Email not confirmed' }[st.state] || '';
    $('#desk-state').textContent = label;
    $('#desk-days').textContent = days(st.days_left) + ' d';
    let ends = !perProject && st.ends ? (st.days_left ? 'Open until ' : 'Ended on ') + date(st.ends) : '';
    if (me.plan && me.plan.ends) ends += (ends ? ' · ' : '') + 'Plan ' + me.plan.name + ' until ' + date(me.plan.ends);
    $('#desk-ends').textContent = ends;
    const total = st.state === 'trial' ? (me.trial_days || 90) : 365;
    $('#desk-needle').style.width = Math.max(0, Math.min(100, days(st.days_left) / total * 100)) + '%';
    const q = new URLSearchParams(location.search).get('locked');
    if (q) say('Your access to ' + q + ' is not active. Choose a plan to continue.', 'err');
    else if (perProject) return;
    else if (st.state === 'expired') say('Your access has ended. Choose a plan to open the demos again.', 'err');
    else if (st.state === 'trial' && st.days_left <= 7) say('Only ' + days(st.days_left) + ' days left in your trial.', 'wait');
  };

  const accState = p => String((p.access || {}).state || 'none').replace(/[^a-z]/g, '');
  const stateLabel = a => {
    if (a.state === 'trial') return 'Free trial · ' + days(a.days_left) + ' days left';
    if (a.state === 'active') return 'Active plan · until ' + (a.ends ? date(a.ends) : 'further notice');
    if (a.state === 'expired') return 'Trial ended';
    if (a.state === 'revoked') return 'Access revoked';
    if (a.state === 'locked') return 'Not in your plan';
    return 'Not started';
  };
  // real app (SSO): Open my app + Export my data, plus the demo link. Falls back to the demo-only card when access is not trial/active/expired.
  const ssoAction = (p, a) => {
    const ro = a.state === 'expired';
    const note = p.tenant_status === 'pending' ? 'Preparing your private database… (first time only)'
      : p.tenant_status === 'failed' ? 'Setup failed — we have been told. Please try again later or raise a ticket.' : '';
    return `<button class="btn btn-primary" type="button" data-open="${esc(p.slug)}">${esc(ro ? 'Open (read-only)' : 'Open my app')}</button>`
      + `<button class="btn btn-ghost" type="button" data-open="${esc(p.slug)}" data-next="export">Export my data</button>`
      + (p.host ? `<a class="btn btn-ghost" href="https://${esc(p.host)}/">Live demo</a>` : '')
      + (ro ? '<a class="btn btn-ghost" href="/plans.html">Upgrade →</a>' : '')
      + (note ? `<p class="form-note" data-open-note="${esc(p.slug)}">${esc(note)}</p>` : '');
  };
  // marketing-agent opens its own dashboard page; other projects open their demo host
  const openHref = p => p.open_url || 'https://' + p.host + '/';
  const cardAction = p => {
    const a = p.access || { state: 'none' };
    if (p.sso && ['trial', 'active', 'expired'].includes(a.state)) return ssoAction(p, a);
    if (a.state === 'trial' || a.state === 'active') return `<a class="btn btn-primary" href="${esc(openHref(p))}">Open →</a>`;
    if (a.state === 'none' && a.can_activate) return `<button class="btn btn-primary" type="button" data-activate="${esc(p.slug)}">Start 90-day trial</button>`;
    if (a.state === 'revoked') return '<a class="btn btn-ghost" href="#tickets">Contact support</a>';
    if (a.state === 'expired' && p.open_url) return `<a class="btn btn-ghost" href="${esc(p.open_url)}">Open (read-only) →</a>`; // read-only view and download (spec 6.2); plans are linked from the dashboard
    return '<a class="btn btn-ghost" href="/plans.html">Upgrade →</a>';
  };
  const renderSoftware = () => {
    $('#desk-projects').innerHTML = me.projects.length ? me.projects.map(p =>
      `<div class="card desk-card"><h3>${esc(p.title)}</h3><p>${esc(p.blurb)}</p><span class="badge desk-state-${esc(accState(p))}">${esc(stateLabel(p.access || { state: 'none' }))}</span><div class="btn-row">` + cardAction(p) + '</div></div>').join('') : empty('No software available yet.');
    const rec = (me.recent || []).map(s => me.projects.find(p => p.slug === s)).filter(Boolean);
    // SSO projects open the real app through /api/open (like "Open my app"), never the demo host
    const recentKey = p => p.sso
      ? `<button class="desk-key" type="button" data-open="${esc(p.slug)}"><span>${esc(p.title)}</span><small>${esc(p.app_host)}</small></button>`
      : `<a class="desk-key" href="${esc(openHref(p))}"><span>${esc(p.title)}</span><small>${esc(p.host)}</small></a>`;
    $('#desk-recent').innerHTML = rec.length ? rec.map(recentKey).join('') : empty('Nothing opened yet.');
    const sel = $('#t-project');
    sel.innerHTML = '<option value="">General</option>' + me.projects.map(p => `<option value="${esc(p.slug)}">${esc(p.title)}</option>`).join('');
  };

  // ---------- notifications ----------
  const setBadge = n => { const b = $('#desk-badge'); b.textContent = String(days(n)); b.hidden = !days(n); };
  const loadNotes = async () => {
    const j = await api('/api/notifications');
    if (!j.ok) { $('#desk-notes').innerHTML = empty(j.msg || 'Could not load notifications.'); return; }
    setBadge(j.unread);
    $('#desk-notes').innerHTML = j.items.length ? j.items.map(n => {
      const l = safeLink(n.link);
      return `<div class="desk-note ${esc(n.read ? 'read' : 'unread')}"><span>${esc(n.text)}</span><small>${esc(date(n.created, true))}</small>` + (l ? `<a href="${esc(l)}">Open →</a>` : '') + '</div>';
    }).join('') : empty('No notifications.');
  };

  // ---------- tickets ----------
  const projTitle = slug => { const p = me.projects.find(x => x.slug === slug); return p ? p.title : 'General'; };
  const loadTickets = async () => {
    const j = await api('/api/tickets');
    $('#desk-ticket-list').innerHTML = j.ok && j.tickets.length ? j.tickets.map(t =>
      `<button type="button" class="desk-ticket" data-ticket="${esc(t.id)}"><b>${esc(t.subject)}</b><small>${esc(projTitle(t.project_slug))} · ${esc(t.status)} · ${esc(date(t.updated, true))}</small></button>`).join('') : empty(j.ok ? 'No tickets yet.' : (j.msg || 'Could not load tickets.'));
  };
  const openTicket = async id => {
    const j = await api('/api/ticket?id=' + encodeURIComponent(id));
    const box = $('#desk-thread');
    if (!j.ok) { say(j.msg || 'Ticket not found.', 'err'); return; }
    const t = j.ticket;
    box.hidden = false;
    box.innerHTML = `<h3>${esc(t.subject)} <small>(${esc(t.status)})</small></h3>` + t.msgs.map(m =>
      `<div class="desk-msg ${esc(m.author === 'You' ? 'mine' : 'theirs')}"><b>${esc(m.author)}</b> <small>${esc(date(m.at, true))}</small><p>${esc(m.body)}</p></div>`).join('') +
      (t.status === 'closed' ? '' : `<form class="form" id="reply-form" data-id="${esc(t.id)}" novalidate><label for="r-body">Reply<textarea id="r-body" name="body" rows="3" required maxlength="4000"></textarea></label><button class="btn btn-primary" type="submit">Send reply</button> <button class="btn btn-ghost" type="button" data-close="${esc(t.id)}">Close ticket</button></form>`);
    box.scrollIntoView({ block: 'nearest' });
  };

  // ---------- sessions + logins ----------
  const loadSessions = async () => {
    const j = await api('/api/sessions');
    $('#desk-sessions').innerHTML = j.ok && j.sessions.length ? j.sessions.map(s =>
      `<div class="desk-row"><span><b>${esc(s.device)}</b>` + (s.current ? ' <span class="badge">This device</span>' : '') + `<small>${esc(s.ip)} · last seen ${esc(date(s.last_seen, true))}</small></span>` + (s.current ? '' : `<button class="btn btn-ghost" type="button" data-end="${esc(s.id)}">End</button>`) + '</div>').join('') : empty(j.ok ? 'No active sessions.' : (j.msg || 'Could not load sessions.'));
  };
  const loadLogins = async () => {
    const j = await api('/api/logins');
    $('#desk-logins').innerHTML = j.ok && j.logins.length ? j.logins.slice(0, 20).map(l =>
      `<div class="desk-row"><span><b>${esc(l.ok ? 'OK' : 'Failed')}</b> ${esc(date(l.at, true))}<small>${esc(l.device)} · ${esc(l.ip)}${esc(l.ok ? '' : ' · ' + l.reason)}</small></span></div>`).join('') : empty('No logins recorded.');
  };

  const guarded = async (form, fn) => {
    const b = form.matches('button') ? form : form.querySelector('[type=submit]');
    if (b.disabled) return;
    b.disabled = true;
    try { await fn(); } finally { b.disabled = false; }
  };
  const wireForms = () => {
    const post = async (path, data, okMsg, after) => {
      const j = await api(path, data);
      say(j.msg || (j.ok ? okMsg : 'Something went wrong.'), j.ok ? 'ok' : 'err');
      if (j.ok && after) await after(j);
      return j;
    };
    document.addEventListener('click', async e => {
      const t = e.target.closest('[data-activate],[data-ticket],[data-close],[data-end],[data-open]');
      if (!t) return;
      if (t.dataset.open) {
        await guarded(t, async () => {
          const j = await api('/api/open', { slug: t.dataset.open, next: t.dataset.next || '' });
          if (j.ok && j.url) { location.href = j.url; return; }
          say(j.msg || 'Could not open the app. Please try again.', 'err');
        });
      } else if (t.dataset.activate) {
        t.disabled = true;
        const j = await api('/api/activate', { slug: t.dataset.activate });
        if (j.ok) { location.reload(); return; }
        t.disabled = false; say(j.msg || 'Could not start the trial.', 'err');
      } else if (t.dataset.ticket) openTicket(t.dataset.ticket);
      else if (t.dataset.close) post('/api/ticket-close', { id: t.dataset.close }, 'Ticket closed.', async () => { $('#desk-thread').hidden = true; await loadTickets(); });
      else if (t.dataset.end) post('/api/session-end', { id: t.dataset.end }, 'Device logged out.', loadSessions);
    });
    $('#desk-bell').addEventListener('click', () => { $('#notifications').scrollIntoView(); });
    $('#desk-notes-read').addEventListener('click', () => post('/api/notifications-read', {}, 'All marked read.', loadNotes));
    $('#desk-end-others').addEventListener('click', () => post('/api/sessions-end-others', {}, 'Other devices logged out.', loadSessions));
    $('#desk-logout').addEventListener('click', async () => { await api('/api/logout', {}); location.href = '/'; });
    $('#desk-ticket-open').addEventListener('click', () => { const f = $('#ticket-form'); f.hidden = !f.hidden; });
    $('#ticket-form').addEventListener('submit', async e => {
      e.preventDefault();
      const f = e.target;
      await guarded(f, () => post('/api/ticket-new', { subject: f.subject.value, project: f.project.value, body: f.body.value }, 'Ticket sent.', async () => { f.reset(); f.hidden = true; await loadTickets(); }));
    });
    document.addEventListener('submit', async e => {
      if (e.target.id !== 'reply-form') return;
      e.preventDefault();
      const f = e.target, id = f.dataset.id;
      await guarded(f, () => post('/api/ticket-reply', { id, body: f.body.value }, 'Reply sent.', () => openTicket(id)));
      loadTickets();
    });
    $('#profile-form').addEventListener('submit', async e => {
      e.preventDefault();
      const f = e.target;
      await guarded(f, () => post('/api/profile', { name: f.name.value, mobile: f.mobile.value }, 'Profile saved.', () => { $('#desk-name').textContent = ', ' + f.name.value.trim(); }));
    });
    $('#password-form').addEventListener('submit', async e => {
      e.preventDefault();
      const f = e.target;
      await guarded(f, () => post('/api/password', { current: f.current.value, password: f.password.value, password2: f.password2.value }, 'Password changed.', () => { f.reset(); loadSessions(); }));
    });
  };

  const start = async () => {
    me = await api('/api/me');
    if (!me.ok) { location.href = '/login.html?next=' + encodeURIComponent(location.pathname + location.search); return; }
    csrf = me.csrf;
    renderWelcome(); renderSoftware(); setBadge(me.unread);
    $('#profile-form').name.value = me.name || '';
    $('#profile-form').mobile.value = me.mobile || '';
    $('#profile-form').email.value = me.email || '';
    wireForms();
    // ?go=<slug> (the Apps switcher in every app): open that software in one click, as its "Open my app" button would
    const go = new URLSearchParams(location.search).get('go');
    const gp = go && (me.projects || []).find(p => p.slug === go);
    if (gp) {
      history.replaceState(null, '', '/desk.html');
      if (gp.sso && ['trial', 'active', 'expired'].includes(accState(gp))) {
        say('Opening ' + gp.title + '…', 'wait');
        const j = await api('/api/open', { slug: go, next: '' });
        if (j.ok && j.url) { location.href = j.url; return; }
        say(j.msg || 'Could not open the app. Please try again.', 'err');
      } else if (!gp.sso && gp.host && ['trial', 'active'].includes(accState(gp))) { location.href = 'https://' + gp.host + '/'; return; }
      else say(gp.title + ' is not active on your account yet. Start it below or choose a plan.', 'err');
    }
    api('/api/site').then(s => {
      const d = s && s.ok ? String(s.whatsapp || '').replace(/\D/g, '') : '';
      if (d) $('#desk-wa').innerHTML = ` · <a href="https://wa.me/${esc(d)}">WhatsApp</a>`;
    });
    await Promise.all([loadNotes(), loadTickets(), loadSessions(), loadLogins()]);
    const target = location.hash.length > 1 ? document.getElementById(location.hash.slice(1)) : null;
    if (target) target.scrollIntoView();
  };
  start();
})();
