// thesunny.in admin: 2-step login (super admin), limited project-admin mode, users, plans, payments, projects, support, reports, settings.
(function () {
  const $ = (s, r = document) => r.querySelector(s);
  if (!$('#admin-login')) return;
  let csrf = '', plans = [], demos = [], base = '/api/admin/', padmin = false, trialMode = 'account';
  const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const raw = h => h;                                   // only for HTML pieces already built from esc()'d parts
  const num = n => esc(Number(n) || 0);
  const day = ts => ts ? new Date(ts * 1000).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—';
  const stamp = ts => ts ? new Date(ts * 1000).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';
  const api = async (path, data) => {
    const opt = { method: data ? 'POST' : 'GET', headers: {}, credentials: 'same-origin' };
    if (data instanceof FormData) opt.body = data;
    else if (data) { const b = new URLSearchParams(); for (const [k, v] of Object.entries(data)) (Array.isArray(v) ? v : [v]).forEach(x => b.append(Array.isArray(v) ? k + '[]' : k, x)); opt.body = b; }
    if (csrf) opt.headers['X-CSRF'] = csrf;
    let r;
    try { r = await fetch(path[0] === '/' ? path : base + path, opt); } catch { return { ok: false, msg: 'Network error — please try again.' }; }
    const j = await r.json().catch(() => ({ ok: false, msg: r.status === 413 ? 'File too large (max 3 MB).' : 'Bad reply' }));
    if (r.status === 401) { show(false); }
    return j;
  };
  const msg = (t, kind) => { const m = $('#admin-msg'); m.hidden = !t; m.textContent = t || ''; m.className = 'letter-status ' + (kind || 'ok'); };
  const show = on => { $('#admin-login').hidden = on; $('#admin-app').hidden = !on; };
  const done = (r, okText) => { if (r.msg !== '' || r.ok) msg(r.ok ? okText : r.msg, r.ok ? 'ok' : 'err'); return r.ok; };
  const panel = $('#admin-panel');
  // disable the button while fn runs, so a double click cannot send twice
  const guarded = async (btn, fn) => {
    if (!btn || btn.disabled) return;
    btn.disabled = true;
    try { await fn(); } finally { btn.disabled = false; }
  };
  const submit = (form, fn) => { form.addEventListener('submit', e => { e.preventDefault(); guarded(form.querySelector('[type=submit]') || form.querySelector('button:not([type=button])'), () => fn(form)); }); };
  const click = (btn, fn) => { btn.addEventListener('click', () => guarded(btn, fn)); };
  const table = (heads, rows) => `<div class="admin-table"><table><tr>${heads.map(h => `<th>${esc(h)}</th>`).join('')}</tr>${raw(rows.join(''))}</table></div>`;
  // marketing plan limits: field, label, suggested Starter / Pro / Business numbers (placeholders only)
  const LIMITS = [
    { key: 'mkt_credits_month', label: 'Credits per month', sug: [1000, 3000, 10000] }, { key: 'mkt_max_brands', label: 'Brands', sug: [1, 1, 3] },
    { key: 'mkt_max_websites', label: 'Websites', sug: [1, 2, 5] }, { key: 'mkt_max_social', label: 'Social accounts', sug: [3, 6, 15] },
    { key: 'mkt_video_month', label: 'Videos per month', sug: [10, 30, 100] }, { key: 'mkt_storage_mb', label: 'Storage (MB)', sug: null },
    { key: 'mkt_yt_per_day', label: 'YouTube uploads per day', sug: null }, { key: 'mkt_analytics', label: 'Analytics (1 = on)', sug: [0, 1, 1] },
  ];
  const none = { ok: false, msg: '' };                  // user cancelled a prompt: say nothing

  const lines = a => (a || []).join('\n');
  const projectForm = p => {
    const isNew = !p; p = p || { kind: 'saas', features: [], benefits: [], tech: [], faq: [], screenshots: [], published: 1, trial_eligible: 1, sort: 0 };
    const shots = (p.screenshots || []).map(x => `<figure class="pshot"><img src="/uploads/${esc(x.file)}" alt="" width="120"><button type="button" class="btn btn-ghost" data-del="${esc(x.file)}">Delete</button></figure>`).join('');
    const kind = padmin ? '' : `
        <label>Kind<select name="kind">${['saas', 'demo', 'case', 'soon'].map(k => `<option ${k === p.kind ? 'selected' : ''}>${esc(k)}</option>`).join('')}</select></label>`;
    const hosts = padmin ? '' : `
        <label>App host <small class="hint">Where members log in, e.g. bill.example.com</small><input name="app_host" value="${esc(p.app_host || '')}"></label>
        <label>Demo host <small class="hint">Live demo domain, e.g. demo.example.com</small><input name="host" value="${esc(p.host || '')}"></label>
        <label>Order <small class="hint">Smaller shows first.</small><input name="sort" value="${esc(p.sort || 0)}" size="4"></label>
        <label class="chk"><input type="checkbox" name="published" ${p.published == 0 ? '' : 'checked'}> Published</label>
        <label class="chk"><input type="checkbox" name="trial_eligible" ${p.trial_eligible == 1 ? 'checked' : ''}> Free trial available</label>`;
    const media = isNew ? '<p><small>Save the project first, then add the logo and screenshots.</small></p>' : `
      <h3>Logo</h3>
      <div class="pimg-box">${raw(p.logo ? `<img src="/uploads/${esc(p.logo)}" alt="" width="64"> <button type="button" class="btn btn-ghost" data-del="${esc(p.logo)}">Delete</button>` : '<small>No logo yet.</small>')}
        <div><input type="file" id="logo-file" accept="image/png,image/jpeg,image/webp"> <button type="button" class="btn btn-ghost" id="logo-up">Upload logo</button></div></div>
      <h3>Screenshots <small>(${num((p.screenshots || []).length)} of 8 max)</small></h3>
      <div class="pshots">${raw(shots || '<small>No screenshots yet.</small>')}</div>
      <div><input type="file" id="shot-file" accept="image/png,image/jpeg,image/webp"> <button type="button" class="btn btn-ghost" id="shot-up">Upload screenshot</button></div>
      <p><small>PNG, JPEG or WebP, up to 3 MB each.</small></p>`;
    const view = isNew ? '' : `<a class="btn btn-ghost" href="/p/${esc(p.slug)}" target="_blank" rel="noopener">View page</a>`;
    panel.innerHTML = `<p><button class="btn btn-ghost" id="p-back">&larr; All projects</button></p>
      <form id="proj-form" class="form proj-form">
        <label>Slug <small class="hint">Lowercase letters, digits, dashes. Page address: /p/slug. Cannot change after saving.</small><input name="slug" value="${esc(p.slug || '')}" ${isNew ? '' : 'readonly'} required></label>
        <label>Title<input name="title" value="${esc(p.title || '')}" required></label>${raw(kind)}
        <label>Short description <small class="hint">Shown on the cards. Up to 240 characters.</small><textarea name="blurb" rows="2">${esc(p.blurb || '')}</textarea></label>
        <label>Long description <small class="hint">Overview text on the details page.</small><textarea name="body" rows="6">${esc(p.body || '')}</textarea></label>
        <label>Features <small class="hint">One per line.</small><textarea name="features" rows="5">${esc(lines(p.features))}</textarea></label>
        <label>Benefits <small class="hint">One per line.</small><textarea name="benefits" rows="4">${esc(lines(p.benefits))}</textarea></label>
        <label>Technology <small class="hint">One per line.</small><textarea name="tech" rows="3">${esc(lines(p.tech))}</textarea></label>
        <label>FAQ <small class="hint">One per line: question :: answer</small><textarea name="faq" rows="5">${esc((p.faq || []).map(f => f.q + ' :: ' + f.a).join('\n'))}</textarea></label>
        <label>YouTube video link <small class="hint">Optional. Only YouTube links.</small><input name="video_url" value="${esc(p.video_url || '')}"></label>
        <label>Docs link <small class="hint">Optional. https:// only.</small><input name="docs_url" value="${esc(p.docs_url || '')}"></label>${raw(hosts)}
        <div><button class="btn btn-primary" type="submit">Save project</button> ${raw(view)}</div>
      </form>${raw(media)}`;
    $('#p-back').onclick = () => tabs.projects();
    const again = () => tabs.projects(p.slug);
    submit($('#proj-form'), async f => {
      const d = {};
      for (const n of ['slug', 'title', 'blurb', 'body', 'features', 'benefits', 'tech', 'faq', 'video_url', 'docs_url']) d[n] = f.elements[n].value;
      if (!padmin) {
        for (const n of ['kind', 'app_host', 'host', 'sort']) d[n] = f.elements[n].value;
        d.published = f.elements.published.checked ? 1 : 0; d.trial_eligible = f.elements.trial_eligible.checked ? 1 : 0;
      }
      const r = await api('project-save', d); if (done(r, 'Project saved.')) tabs.projects(r.slug || d.slug);
    });
    if (isNew) return;
    const up = (role, input) => async () => {
      if (!input.files[0]) return msg('Choose an image first.', 'err');
      const fd = new FormData(); fd.append('slug', p.slug); fd.append('role', role); fd.append('image', input.files[0]);
      const r = await api('project-upload', fd); if (done(r, 'Image uploaded.')) again();
    };
    click($('#logo-up'), up('logo', $('#logo-file'))); click($('#shot-up'), up('shot', $('#shot-file')));
    panel.querySelectorAll('[data-del]').forEach(b => click(b, async () => {
      if (!confirm('Delete this image?')) return;
      const r = await api('project-image-delete', { slug: p.slug, file: b.dataset.del }); if (done(r, 'Image deleted.')) again();
    }));
  };

  // ----- user detail (super admin) -----
  const userDetail = async id => {
    const j = await api('user?id=' + encodeURIComponent(id)); if (!j.ok) return msg(j.msg, 'err');
    if (!demos.length) { const pj = await api('plans'); plans = pj.plans || []; demos = pj.demos || []; }
    const u = j.user, again = () => userDetail(id), mine = j.admin_slugs || [];
    const subRows = (j.subs || []).map(s => `<tr><td>${esc(s.project_slug)}</td><td>${esc(s.status)}</td><td>${day(s.starts)}</td><td>${day(s.ends)}</td>
      <td class="acts" data-slug="${esc(s.project_slug)}">${raw(s.status === 'revoked' ? '<button data-a="restore">Restore</button>' : '<button data-a="revoke">Revoke</button>')}
        ${raw(trialMode === 'project' ? '<button data-a="extend">Extend days</button>' : '')}</td></tr>`);
    const subs = (j.subs || []).length ? table(['Project', 'Status', 'Starts', 'Ends', ''], subRows) : '<p><small>No project subscriptions yet.</small></p>';
    const usage = (j.usage || []).length ? table(['Project', 'Days used', 'Opens', 'Last'], j.usage.map(x => `<tr><td>${esc(x.project_slug)}</td><td>${num(x.days)}</td><td>${num(x.hits)}</td><td>${stamp(x.last_at)}</td></tr>`)) : '<p><small>Nothing opened yet.</small></p>';
    const logins = table(['When', 'Result', 'IP', 'Device'], (j.logins || []).map(l => `<tr><td>${stamp(l.at)}</td><td>${esc(l.ok ? 'ok' : 'failed: ' + (l.reason || ''))}</td><td>${esc(l.ip)}</td><td><small>${esc(l.ua)}</small></td></tr>`));
    const planName = (plans.find(p => p.id == u.plan_id) || {}).name || '—';
    const mk = j.mkt || { balance: {}, ledger: [] }, mb = mk.balance || {};
    const mkBox = `<p>Balance: <b>${num(mb.total)}</b> credits (monthly ${num(mb.month)}, purchased ${num(mb.paid)}) &middot; Plan: ${esc(mk.plan || '—')} &middot; Next grant: ${day(mk.next_grant)}</p>
      <form id="mk-form" class="admin-bar"><select name="dir"><option value="add">Add</option><option value="remove">Remove</option></select>
        <label>Credits <input name="n" type="number" min="1" max="1000000" step="1" size="7" required></label>
        <label>Note (shown only to admins) <input name="note" maxlength="200" size="30" placeholder="Why (required)" required></label><button class="btn btn-primary" type="submit">Apply</button></form>
` + table(['When', 'Credits', 'Kind', 'Bucket', 'Usage', 'Real ₹', 'Note'], (mk.ledger || []).map(r => `<tr><td>${stamp(r.at)}</td><td>${num(r.delta)}</td><td>${esc(r.kind)}</td><td>${esc(r.bucket)}</td><td>${esc(r.usage || '—')}</td><td>${num(r.real_inr)}</td><td>${esc(r.note)}</td></tr>`));
    panel.innerHTML = `<p><button class="btn btn-ghost" id="u-back">&larr; All users</button></p>
      <h3>${esc(u.name)} <small>${esc(u.email)}</small></h3>
      <p>Mobile: ${esc(u.mobile || '—')} &middot; Role: <b>${esc(u.role || 'customer')}</b> &middot; Joined ${day(u.created_at)} &middot; ${raw(u.blocked ? '<b>Blocked</b>' : 'Active account')}</p>
      <div class="admin-bar"><span>Account trial ends: <b>${day(u.trial_ends)}</b></span><button class="btn btn-ghost" id="t-extend">Extend trial</button><button class="btn btn-ghost" id="t-revoke">Revoke trial</button>
        <span>Plan: <b>${esc(planName)}</b> ${raw(u.plan_ends ? 'until ' + esc(day(u.plan_ends)) : '')}</span>
        <select id="u-plan"><option value="">set plan…</option>${plans.map(p => `<option value="${esc(p.id)}">${esc(p.name)}</option>`).join('')}</select>
        <button class="btn btn-ghost" id="u-block" data-on="${u.blocked ? 0 : 1}">${raw(u.blocked ? 'Unblock' : 'Block')}</button></div>
      <h3>Project subscriptions</h3>${raw(subs)}
      <h3>Marketing credits</h3><div id="mk-slot"></div>
      <h3>Role</h3>
      <form id="role-form" class="form"><label>Role <select name="role"><option value="customer" ${u.role === 'project_admin' ? '' : 'selected'}>customer</option><option value="project_admin" ${u.role === 'project_admin' ? 'selected' : ''}>project_admin</option></select></label>
        <div class="plan-demos">${demos.map(d => `<label><input type="checkbox" name="projects" value="${esc(d.slug)}" ${mine.includes(d.slug) ? 'checked' : ''}> ${esc(d.title)}</label>`).join('')}</div>
        <p><small>A project admin sees only the ticked projects. Ticks are ignored for a customer.</small></p>
        <button class="btn btn-primary" type="submit">Save role</button></form>
      <h3>Recently opened</h3>${raw(usage)}
      <h3>Last 50 logins</h3>${raw(logins)}`;
    $('#mk-slot').innerHTML = mkBox;
    $('#u-back').onclick = () => tabs.users();
    const act = (btn, fn, okText) => click(btn, async () => { if (done(await fn(), okText)) again(); });
    act($('#t-extend'), async () => { const d = prompt('Add how many days to the account trial?', '30'); return d ? api('user-extend', { id, days: d }) : none; }, 'Trial extended.');
    act($('#t-revoke'), async () => confirm('Revoke the account trial?') ? api('user-revoke-trial', { id }) : none, 'Trial revoked.');
    $('#u-plan').onchange = async e => { if (!e.target.value || !confirm('Give this plan from today?')) return; if (done(await api('user-plan', { id, plan_id: e.target.value }), 'Plan set.')) again(); };
    act($('#u-block'), () => api('user-block', { id, on: $('#u-block').dataset.on }), 'Saved.');
    panel.querySelectorAll('td.acts[data-slug]').forEach(td => {
      const slug = td.dataset.slug, b = n => td.querySelector('[data-a=' + n + ']');
      if (b('revoke')) act(b('revoke'), () => api('sub-revoke', { id, slug }), 'Access revoked.');
      if (b('restore')) act(b('restore'), () => api('sub-restore', { id, slug }), 'Access restored.');
      if (b('extend')) act(b('extend'), async () => { const d = prompt('Add how many days?', '30'); return d ? api('sub-extend', { id, slug, days: d }) : none; }, 'Extended.');
    });
    submit($('#mk-form'), async f => {
      const n = Math.floor(Number(f.n.value)), add = f.dir.value === 'add';
      if (!(n >= 1) || !confirm((add ? 'Add ' : 'Remove ') + n + ' credits ' + (add ? 'to ' : 'from ') + u.email + '?')) return;
      if (done(await api('mkt-credit', { user_id: id, delta: add ? n : -n, note: f.note.value.trim() }), 'Credits updated.')) again();
    });
    submit($('#role-form'), async f => {
      const r = await api('user-role', { id, role: f.role.value, projects: [...f.querySelectorAll('[name=projects]:checked')].map(x => x.value) });
      if (done(r, 'Role saved.')) again();
    });
  };

  // ----- support (shared by super admin and project admin) -----
  const ticketThread = async (id, status) => {
    const j = await api('ticket?id=' + encodeURIComponent(id)); if (!j.ok) return msg(j.msg, 'err');
    const t = j.ticket;
    panel.innerHTML = `<p><button class="btn btn-ghost" id="t-back">&larr; All tickets</button></p>
      <h3>#${num(t.id)} ${esc(t.subject)} <small>${esc(t.status)}</small></h3>
      <p><small>${esc(t.name)} &lt;${esc(t.email)}&gt; &middot; ${esc(t.project_slug || 'general')} &middot; opened ${stamp(t.created)}</small></p>
      <div class="ticket-thread">${t.msgs.map(m => `<div class="tmsg ${esc(m.author === 'Customer' ? 'from-user' : 'from-staff')}"><b>${esc(m.author)}</b> <small>${stamp(m.at)}</small><p>${esc(m.body)}</p></div>`).join('')}</div>
      <form id="t-reply" class="form"><label>Reply <textarea name="body" rows="4" maxlength="4000" required></textarea></label><button class="btn btn-primary" type="submit">Send reply</button></form>
      <div class="admin-bar"><label>Status <select id="t-status">${['open', 'answered', 'closed'].map(s => `<option ${s === t.status ? 'selected' : ''}>${esc(s)}</option>`).join('')}</select></label><button class="btn btn-ghost" id="t-set">Set status</button></div>`;
    $('#t-back').onclick = () => tabs.tickets(status);
    submit($('#t-reply'), async f => { if (done(await api('ticket-reply', { id, body: f.body.value }), 'Reply sent.')) ticketThread(id, status); });
    click($('#t-set'), async () => { if (done(await api('ticket-status', { id, status: $('#t-status').value }), 'Status saved.')) ticketThread(id, status); });
  };

  const tabs = {
    async users(q = '', state = '') {
      if (padmin) {
        const j = await api('users');
        const access = u => Object.entries(u.access || {}).map(([s, a]) => `<small>${esc(s)}: ${esc(a.state)}${raw(a.ends ? ', ends ' + esc(day(a.ends)) : '')}</small>`).join('<br>');
        panel.innerHTML = `<p><small>${num((j.users || []).length)} users of your projects</small></p>` + table(['User', 'Mobile', 'Joined', 'Projects', 'Access'],
          (j.users || []).map(u => `<tr><td><b>${esc(u.name)}</b><br><small>${esc(u.email)}</small></td><td>${esc(u.mobile || '—')}</td><td>${day(u.created_at)}</td><td>${esc((u.projects || []).join(', '))}</td><td>${raw(access(u))}</td></tr>`));
        return;
      }
      const j = await api('users?q=' + encodeURIComponent(q) + '&state=' + encodeURIComponent(state));
      panel.innerHTML = `<div class="admin-bar"><input id="u-q" placeholder="Search name / email" value="${esc(q)}">
        <select id="u-state">${['', 'trial', 'active', 'expired', 'blocked', 'unverified'].map(s => `<option value="${esc(s)}" ${s === state ? 'selected' : ''}>${esc(s || 'all')}</option>`).join('')}</select>
        <button class="btn btn-ghost" id="u-go">Find</button><a class="btn btn-ghost" href="/api/admin/users.csv">Download CSV</a><span>${num((j.users || []).length)} users</span></div>
        <div class="admin-table"><table><tr><th>User</th><th>Mobile</th><th>Role</th><th>State</th><th>Ends</th><th>Last login</th><th>Plan</th><th>Actions</th></tr>
        ${(j.users || []).map(u => `<tr><td><b>${esc(u.name)}</b><br><small>${esc(u.email)}</small><br><small>joined ${day(u.created_at)}</small></td>
          <td>${esc(u.mobile || '—')}</td><td>${esc(u.role || 'customer')}</td>
          <td>${esc(u.status.state)}</td><td>${day(u.status.ends)}<br><small>${num(u.status.days_left)} d left</small></td><td>${stamp(u.last_login)}</td><td>${esc(u.plan_name || '—')}</td>
          <td class="acts" data-id="${esc(u.id)}">
            <button data-a="open">Open</button>
            <button data-a="extend">+ days</button>
            <select data-a="plan"><option value="">set plan…</option>${plans.map(p => `<option value="${esc(p.id)}">${esc(p.name)}</option>`).join('')}</select>
            <button data-a="block" data-on="${u.blocked ? 0 : 1}">${raw(u.blocked ? 'unblock' : 'block')}</button>
            ${raw(u.verified_at ? '' : '<button data-a="resend">resend verify</button>')}</td></tr>`).join('')}</table></div>`;
      const again = () => tabs.users($('#u-q').value, $('#u-state').value);
      click($('#u-go'), again);
      panel.querySelectorAll('.acts').forEach(td => {
        const id = td.dataset.id, b = n => td.querySelector('[data-a=' + n + ']');
        b('open').onclick = () => userDetail(id);
        click(b('extend'), async () => { const d = prompt('Add how many days to the trial?', '30'); if (!d) return; done(await api('user-extend', { id, days: d }), 'Trial extended.'); again(); });
        b('plan').onchange = async e => { if (!e.target.value || !confirm('Give this plan from today?')) return; done(await api('user-plan', { id, plan_id: e.target.value }), 'Plan set.'); again(); };
        click(b('block'), async () => { done(await api('user-block', { id, on: b('block').dataset.on }), 'Saved.'); again(); });
        if (b('resend')) click(b('resend'), async () => { done(await api('user-resend', { id }), 'Verification mail sent.'); });
      });
    },
    async plans() {
      const j = await api('plans'); plans = j.plans || []; demos = j.demos || [];
      const form = p => `<form class="plan-form" data-id="${esc(p.id || '')}">
        <input name="name" placeholder="Plan name" value="${esc(p.name || '')}" required>
        <label>₹ <input name="price_rupees" value="${esc(p.price_rupees ?? '')}" size="7" required></label>
        <label><input name="days" value="${esc(p.days || 30)}" size="4" required> days</label>
        <label>order <input name="sort" value="${esc(p.sort || 0)}" size="2"></label>
        <label><input type="checkbox" name="active" ${p.active == 0 ? '' : 'checked'}> active</label>
        <div class="plan-limits">${LIMITS.map(L => `<label>${esc(L.label)} <input type="number" min="0" max="1000000" step="1" name="${esc(L.key)}" value="${esc(p[L.key] ?? '')}" placeholder="${esc(L.sug ? L.sug[0] : '')}" title="${esc(L.sug ? 'Suggested: Starter ' + L.sug[0] + ', Pro ' + L.sug[1] + ', Business ' + L.sug[2] : '')}"></label>`).join('')}</div>
        <div class="plan-demos">${demos.map(d => `<label><input type="checkbox" name="projects" value="${esc(d.slug)}" ${(p.projects || demos.map(x => x.slug)).includes(d.slug) ? 'checked' : ''}> ${esc(d.title)}</label>`).join('')}</div>
        <button class="btn btn-primary" type="submit">${raw(p.id ? 'Save' : 'Add plan')}</button></form>`;
      panel.innerHTML = plans.map(form).join('') + '<h3 style="margin-top:24px">New plan</h3>' + form({});
      panel.querySelectorAll('.plan-form').forEach(f => submit(f, async () => {
        const fd = new FormData(f);
        const data = { id: f.dataset.id, name: fd.get('name'), price_rupees: fd.get('price_rupees'), days: fd.get('days'), sort: fd.get('sort'), active: fd.get('active') ? 1 : 0, projects: fd.getAll('projects') };
        LIMITS.forEach(L => { const v = String(fd.get(L.key) ?? '').trim(); if (v !== '') data[L.key] = v; }); // a blank box is not sent: the server keeps the stored value
        const r = await api('plan-save', data);
        if (done(r, 'Plan saved.')) tabs.plans();
      }));
    },
    async payments() {
      const j = await api('payments'); if (!plans.length) plans = (await api('plans')).plans || [];
      const users = (await api('users')).users || [];
      panel.innerHTML = `<form id="pay-form" class="admin-bar"><select name="user_id" required><option value="">user…</option>${users.map(u => `<option value="${esc(u.id)}">${esc(u.email)}</option>`).join('')}</select>
        <select name="plan_id" required>${plans.map(p => `<option value="${esc(p.id)}" data-price="${esc(p.price_rupees)}">${esc(p.name)}</option>`).join('')}</select>
        <label>₹ <input name="amount_rupees" size="7" required></label><input name="ref" placeholder="UPI / bank ref"><button class="btn btn-primary" type="submit">Add payment + set plan</button></form>
        <div class="admin-table"><table><tr><th>Date</th><th>User</th><th>Plan</th><th>₹</th><th>Method</th><th>Ref</th></tr>
        ${(j.payments || []).map(p => `<tr><td>${day(p.created_at)}</td><td>${esc(p.email)}</td><td>${esc(p.plan_name)}</td><td>${esc((p.amount_paise / 100).toLocaleString('en-IN'))}</td><td>${esc(p.method)}</td><td>${esc(p.ref)}</td></tr>`).join('')}</table></div>`;
      panel.insertAdjacentHTML('beforeend', '<h3>Credit pack orders</h3>' + table(['Date', 'User', 'Credits', '₹', 'Status', 'Order'], (j.credit_orders || []).map(o => `<tr><td>${day(o.created_at)}</td><td>${esc(o.email)}</td><td>${num(o.credits)}</td><td>${esc((o.amount_paise / 100).toLocaleString('en-IN'))}</td><td>${esc(o.status)}</td><td>${esc(o.ref)}</td></tr>`)));
      const f = $('#pay-form'), sel = f.plan_id; const fill = () => f.amount_rupees.value = sel.selectedOptions[0]?.dataset.price || ''; sel.onchange = fill; fill();
      submit(f, async () => { if (!confirm('Record this payment and switch the plan on?')) return; if (done(await api('payment-add', Object.fromEntries(new FormData(f))), 'Payment recorded, plan active.')) tabs.payments(); });
    },
    async projects(slug) {
      const j = await api('projects'), list = Array.isArray(j) ? j : (j.projects || []);
      if (slug !== undefined) return projectForm(list.find(p => p.slug === slug) || null);
      panel.innerHTML = `<div class="admin-bar">${raw(padmin ? '' : '<button class="btn btn-primary" id="p-add">Add project</button>')}<span>${num(list.length)} projects</span></div>
        <div class="admin-table"><table><tr><th>Order</th><th>Title</th><th>Kind</th><th>Published</th><th>Trial</th><th></th></tr>
        ${list.map(p => `<tr><td>${esc(p.sort)}</td><td><b>${esc(p.title)}</b><br><small>${esc(p.slug)}</small></td><td>${esc(p.kind)}</td><td>${raw(p.published == 1 ? 'yes' : 'no')}</td><td>${raw(p.trial_eligible == 1 ? 'yes' : 'no')}</td>
          <td><button class="btn btn-ghost" data-edit="${esc(p.slug)}">Edit</button></td></tr>`).join('')}</table></div>`;
      if (!padmin) $('#p-add').onclick = () => projectForm(null);
      panel.querySelectorAll('[data-edit]').forEach(b => b.onclick = () => tabs.projects(b.dataset.edit));
    },
    async tickets(status = '') {
      const j = await api('tickets?status=' + encodeURIComponent(status));
      panel.innerHTML = `<div class="admin-bar"><label>Show <select id="tk-status">${['', 'open', 'answered', 'closed'].map(s => `<option value="${esc(s)}" ${s === status ? 'selected' : ''}>${esc(s || 'all')}</option>`).join('')}</select></label><span>${num((j.tickets || []).length)} tickets</span></div>`
        + table(['#', 'Subject', 'Customer', 'Project', 'Status', 'Updated', ''], (j.tickets || []).map(t => `<tr><td>${num(t.id)}</td><td><b>${esc(t.subject)}</b></td><td>${esc(t.name)}<br><small>${esc(t.email)}</small></td><td>${esc(t.project_slug || '—')}</td><td>${esc(t.status)}</td><td>${stamp(t.updated)}</td><td><button class="btn btn-ghost" data-open="${esc(t.id)}">Open</button></td></tr>`));
      $('#tk-status').onchange = e => tabs.tickets(e.target.value);
      panel.querySelectorAll('[data-open]').forEach(b => b.onclick = () => ticketThread(b.dataset.open, status));
    },
    async notify() {
      const users = (await api('users')).users || [];
      panel.innerHTML = `<form id="nt-form" class="form proj-form">
        <label class="chk"><input type="radio" name="to" value="all" checked> Send to all customers</label>
        <label class="chk"><input type="radio" name="to" value="one"> Send to one customer</label>
        <label>Customer email <small class="hint">Only for “one customer”. Pick from the list or type the exact email.</small><input name="email" list="nt-users" autocomplete="off"></label>
        <datalist id="nt-users">${users.map(u => `<option value="${esc(u.email)}">`).join('')}</datalist>
        <label>Message <small class="hint">Up to 200 characters.</small><input name="text" maxlength="200" required></label>
        <label>Link <small class="hint">Optional. A site path like /desk.html or an https://thesunny.in/ address.</small><input name="link"></label>
        <div><button class="btn btn-primary" type="submit">Send notification</button></div></form>`;
      submit($('#nt-form'), async f => {
        let uid = 0;
        if (f.to.value === 'one') {
          const u = users.find(x => String(x.email).toLowerCase() === f.email.value.trim().toLowerCase());
          if (!u) return msg('No customer with that email.', 'err');
          uid = Number(u.id);
        }
        if (done(await api('notify', { user_id: uid, text: f.text.value, link: f.link.value.trim() }), 'Notification sent.')) f.reset();
      });
    },
    async reports() {
      const [m, u, c] = await Promise.all([api('report'), api('usage'), api('mkt-usage')]);
      const rs = n => '₹' + Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
      const cm = c.members || [], kinds = ['text', 'image', 'video', 'voice', 'publishing'];
      panel.innerHTML = '<h3>Last 12 months</h3>' + table(['Month', 'Signups', 'Verified', 'Paid', 'Revenue ₹'], (m.months || []).map(r => `<tr><td>${esc(r.month)}</td><td>${num(r.signups)}</td><td>${num(r.verified)}</td><td>${num(r.paid)}</td><td>${esc(Number(r.revenue_rupees).toLocaleString('en-IN'))}</td></tr>`))
        + '<h3>Usage per project</h3>' + table(['Project', 'Users', 'Opens', 'Active in 7 days'], (u.usage || []).map(r => `<tr><td>${esc(r.slug)}</td><td>${num(r.users)}</td><td>${num(r.hits)}</td><td>${num(r.active_7d)}</td></tr>`))
        + '<h3>Credits: platform cost and sales (IST months)</h3>' + table(['Month', 'Real cost', 'Credits spent', 'Credits sold', 'Sold ₹'], (c.months || []).map(r => `<tr><td>${esc(r.month)}</td><td>${esc(rs(r.real_inr))}</td><td>${num(r.credits_spent)}</td><td>${num(r.credits_sold)}</td><td>${esc(rs(r.inr_sold))}</td></tr>`))
        + '<h3>Credits: members this month</h3>' + table(['Member'].concat(kinds, ['Real cost', 'Balance']), cm.map(r => `<tr><td>${esc(r.email)}</td>${kinds.map(k => `<td>${num((r.credits_spent || {})[k])}</td>`).join('')}<td>${esc(rs(r.real_inr))}</td><td>${num(r.balance)}</td></tr>`));
    },
    async marketing(state = '') {
      const j = await api('mkt-workspaces?state=' + encodeURIComponent(state)), list = j.workspaces || [];
      if (!j.ok) { panel.innerHTML = '<p>' + esc(j.msg || 'Could not load the workspaces.') + '</p>'; return; }
      const pj = await api('mkt-platform'), ps = pj.ok ? (pj.settings || {}) : null, deleted = state === 'deleted';
      if (!ps) msg(pj.msg || 'Could not load the platform settings. They are not shown so a Save cannot overwrite them.', 'err');
      const back = () => tabs.marketing(state);
      const live = list.map(x => `<tr><td>${num(x.w)}</td><td>${esc(x.name)}<br><small>${esc(x.email)}</small></td><td>${esc(x.plan || '—')}</td><td>${num(x.credits)}</td><td>${esc(x.status)}</td>
        <td>${esc(x.storage_mb == null ? '—' : x.storage_mb + ' MB')}</td><td>${esc(x.websites == null ? '—' : x.websites_verified + ' of ' + x.websites + ' verified')}</td>
        <td>${esc(x.meta.connected ? 'Connected' : '—')}${raw(x.meta.last_error ? `<br><small>${esc(x.meta.last_error)}</small>` : '')}</td>
        <td>${esc(x.google.connected ? 'Connected' : '—')}${raw(x.google.last_error ? `<br><small>${esc(x.google.last_error)}</small>` : '')}</td>
        <td>${esc(x.campaigns == null ? '—' : x.campaigns)}</td><td>${esc(x.pending == null ? '—' : x.pending)}</td><td>${esc(x.published == null ? '—' : x.published)}</td><td>${esc('₹' + Number(x.ai_inr_month || 0).toFixed(2))}</td>
        <td><small>${esc(x.stats === false ? x.error : x.last_error)}</small></td>
        <td class="acts"><button class="btn btn-ghost" type="button" data-mk="status" data-w="${num(x.w)}">${esc(x.status === 'suspended' ? 'Reactivate' : 'Suspend')}</button>
          <button class="btn btn-ghost" type="button" data-mk="credits" data-w="${num(x.w)}">Credits</button>
          <button class="btn btn-ghost" type="button" data-mk="errors" data-w="${num(x.w)}">Errors</button>
          <button class="btn btn-ghost" type="button" data-mk="content" data-w="${num(x.w)}">Open content</button>
          <button class="btn btn-ghost" type="button" data-mk="delete" data-w="${num(x.w)}">Delete…</button></td></tr>`);
      const gone = list.map(x => `<tr><td>${num(x.w)}</td><td>${esc(x.name)}<br><small>${esc(x.email)}</small></td><td>${esc(x.plan || '—')}</td><td>${esc(day(x.deleted_at))}</td><td><small>The final copy is kept 30 days, then purged.</small></td></tr>`);
      panel.innerHTML = `<form id="mk-filter" class="admin-bar"><select name="state"><option value="" ${deleted ? '' : 'selected'}>Active and suspended</option><option value="deleted" ${deleted ? 'selected' : ''}>Deleted</option></select>
          <button class="btn btn-ghost" type="submit">Show</button><span>${num(list.length)} workspaces</span></form>`
        + (deleted ? table(['ID', 'Customer', 'Plan', 'Deleted', ''], gone)
          : table(['ID', 'Workspace', 'Plan', 'Credits', 'Status', 'Storage', 'Websites', 'Meta', 'YouTube', 'Campaigns', 'Pending', 'Published', 'AI this month', 'Last error', ''], live)
          + '<p><small>Counts only. Content stays hidden until you open it with a written reason; the member is told.</small></p>')
        + (!ps ? '' : `<h3>Platform (all customers)</h3><p><small>These apply to every customer workspace. Keep the review flags on pending until Meta and Google approve the apps.</small></p>
        <form id="mk-platform" class="form"><label>Meta review <select name="mkt_meta_review">${['pending', 'approved'].map(v => `<option ${ps.mkt_meta_review === v ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
        <label>Google review <select name="mkt_google_review">${['pending', 'approved'].map(v => `<option ${ps.mkt_google_review === v ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
        <label>YouTube daily units (1000 to 1000000) <input name="mkt_yt_units_day" type="number" value="${esc(ps.mkt_yt_units_day)}"></label>
        <label>Uploads a day kept for the owner (0 to 6) <input name="mkt_yt_owner_share" type="number" value="${esc(ps.mkt_yt_owner_share)}"></label>
        <label class="chk"><input type="checkbox" name="mkt_meta_insight_scopes" ${ps.mkt_meta_insight_scopes === '1' ? 'checked' : ''}> Ask for Meta insight permissions (only after Meta approves them)</label>
        <button class="btn btn-primary" type="submit">Save platform settings</button></form>`);
      submit($('#mk-filter'), async f => tabs.marketing(f.state.value));
      if (ps) submit($('#mk-platform'), async f => {
        const r = await api('mkt-platform', { mkt_meta_review: f.mkt_meta_review.value, mkt_google_review: f.mkt_google_review.value, mkt_yt_units_day: f.mkt_yt_units_day.value,
          mkt_yt_owner_share: f.mkt_yt_owner_share.value, mkt_meta_insight_scopes: f.mkt_meta_insight_scopes.checked ? '1' : '0' });
        done(r, 'Platform settings saved.');
      });
      panel.querySelectorAll('[data-mk]').forEach(b => click(b, async () => {
        const ws = list.find(x => String(x.w) === b.dataset.w); if (!ws) return;
        const act = b.dataset.mk;
        if (act === 'status') { if (done(await api('mkt-ws-status', { w: ws.w, status: ws.status === 'suspended' ? 'active' : 'suspended' }), ws.status === 'suspended' ? 'Workspace reactivated.' : 'Workspace suspended.')) back(); }
        else if (act === 'credits') userDetail(ws.user_id);
        else if (act === 'errors') {
          const e = await api('mkt-ws-errors?w=' + encodeURIComponent(ws.w)); if (!e.ok) { msg(e.msg, 'err'); return; }
          panel.innerHTML = '<p><button class="btn btn-ghost" id="mk-back" type="button">&larr; All workspaces</button></p><h3>Errors: ' + esc(ws.name) + ' <small>last 30 days</small></h3>'
            + table(['When', 'Source', 'What', 'Error'], (e.errors || []).map(r => `<tr><td>${stamp(r.at)}</td><td>${esc(r.source)}</td><td>${esc(r.what)}</td><td><small>${esc(r.error)}</small></td></tr>`));
          $('#mk-back').onclick = back;
        } else if (act === 'content') {
          const reason = prompt('Why do you need to see the content of "' + ws.name + '"? (10 to 180 characters. This is logged and the member is told.)');
          if (reason === null) return;
          const why = reason.trim();
          if (why.length < 10 || why.length > 180) { msg('Give a reason of 10 to 180 characters. Nothing was opened.', 'err'); return; }
          const c = await api('mkt-content-open', { w: ws.w, reason: why }); if (!c.ok) { msg(c.msg, 'err'); return; }
          const showList = () => {
            panel.innerHTML = '<p><button class="btn btn-ghost" id="mk-back" type="button">&larr; All workspaces</button></p><h3>Content: ' + esc(ws.name) + '</h3><p><small>Read-only. This view was logged and the member will see it.</small></p>'
              + table(['#', 'Name', 'Status', 'Version', 'Pieces', 'Created', ''], (c.campaigns || []).map(r => `<tr><td>${num(r.id)}</td><td>${esc(r.name)}</td><td>${esc(r.status)}</td><td>${esc('v' + r.current_version)}</td><td>${num(r.pieces)}</td><td>${stamp(r.created_at)}</td><td><button class="btn btn-ghost" type="button" data-c="${num(r.id)}">View</button></td></tr>`));
            $('#mk-back').onclick = back;
            panel.querySelectorAll('[data-c]').forEach(v => click(v, async () => {
              const d = await api('mkt-content-campaign?w=' + encodeURIComponent(ws.w) + '&id=' + encodeURIComponent(v.dataset.c)); if (!d.ok) { msg(d.msg, 'err'); return; }
              const cp = d.campaign || {};
              panel.innerHTML = '<p><button class="btn btn-ghost" id="mk-back2" type="button">&larr; Campaigns</button></p><h3>' + esc(cp.name) + ' <small>#' + num(cp.id) + ' &middot; ' + esc(cp.status) + '</small></h3><p><small>Read-only.</small></p>'
                + (d.versions || []).map(ver => `<h4>Version ${num(ver.n)}: ${esc(ver.status)}</h4><p>${esc(ver.summary || '')}</p>`
                  + table(['Platform', 'Format', 'Hook', 'Caption', 'Hashtags', 'CTA', 'Status'], (ver.pieces || []).map(p => `<tr><td>${esc(p.platform)}</td><td>${esc(p.format)}</td><td>${esc(p.hook)}</td><td>${esc(p.caption)}</td><td>${esc(p.hashtags)}</td><td>${esc(p.cta)}</td><td>${esc(p.status)}</td></tr>`))).join('');
              $('#mk-back2').onclick = showList;
            }));
          };
          showList();
        } else if (act === 'delete') {
          if (!confirm('Delete the marketing workspace "' + ws.name + '" for ' + ws.email + '? A final copy is kept for 30 days. Purchased credits stay on the account.')) return;
          const typed = prompt('Second confirmation. Type the workspace name (' + ws.name + ') to delete it:');
          if (typed === null) return;
          if (typed.trim() !== ws.name) { msg('Name did not match. Nothing was deleted.', 'err'); return; }
          if (done(await api('mkt-ws-delete', { w: ws.w, confirm: typed }), 'Workspace deleted. The final copy is kept 30 days.')) back();
        }
      }));
    },
    async logins(q = '') {
      const j = await api('logins?q=' + encodeURIComponent(q));
      panel.innerHTML = `<form id="lg-form" class="admin-bar"><input name="q" placeholder="Filter by email" value="${esc(q)}"><button class="btn btn-ghost" type="submit">Filter</button><span>${num((j.logins || []).length)} rows</span></form>`
        + table(['When', 'Email', 'Result', 'IP', 'Device'], (j.logins || []).map(l => `<tr><td>${stamp(l.at)}</td><td>${esc(l.email)}</td><td>${esc(l.ok ? 'ok' : 'failed: ' + (l.reason || ''))}</td><td>${esc(l.ip)}</td><td><small>${esc(l.ua)}</small></td></tr>`));
      submit($('#lg-form'), async f => tabs.logins(f.q.value));
    },
    async tenants() {
      const j = await api('tenants'), list = j.tenants || [];
      const canDelete = x => x.db_name && !['deleted', 'delete_requested'].includes(x.status);
      panel.innerHTML = table(['ID', 'Customer', 'Project', 'Database', 'Status', 'Size', 'Last backup', 'Created', ''], list.map(x =>
        `<tr><td>${num(x.id)}</td><td>${esc(x.email)}</td><td>${esc(x.project_slug)}</td><td>${esc(x.db_name)}</td><td>${esc(x.status)}${raw(x.error ? `<br><small>${esc(x.error)}</small>` : '')}</td><td>${esc(x.size_mb == null ? '—' : Number(x.size_mb) + ' MB')}</td><td>${esc(stamp(x.last_backup))}</td><td>${esc(day(x.created_at))}</td><td>${raw(canDelete(x) ? `<button class="btn btn-ghost" type="button" data-del="${esc(x.id)}">Delete…</button>` : '')}</td></tr>`));
      panel.querySelectorAll('[data-del]').forEach(b => click(b, async () => {
        const tn = list.find(x => String(x.id) === b.dataset.del);
        if (!tn || !confirm('Delete customer data for ' + tn.email + '? A final backup is taken first, then the database is dropped.')) return;
        const typed = prompt('Second confirmation. Type the database name (' + tn.db_name + ') to delete it:');
        if (typed === null) return;
        if (typed !== tn.db_name) { msg('Database name did not match. Nothing was deleted.', 'err'); return; }
        if (done(await api('tenant-delete', { id: tn.id, confirm: typed }), 'Deletion requested. The nightly job takes a final backup, then drops it.')) tabs.tenants();
      }));
    },
    async audit() {
      const j = await api('audit');
      panel.innerHTML = table(['When', 'Who', 'Action', 'Target', 'IP'], (j.audit || []).map(a => `<tr><td>${stamp(a.at)}</td><td>${esc(a.actor)}</td><td>${esc(a.action)}</td><td>${esc(a.target)}</td><td>${esc(a.ip)}</td></tr>`));
    },
    async settings() {
      const s = (await api('settings')).settings || {}; trialMode = s.trial_mode || 'account';
      const modes = [['account', 'One trial per account'], ['project', 'Trial per project']].map(([v, t]) => `<option value="${esc(v)}" ${v === trialMode ? 'selected' : ''}>${esc(t)}</option>`).join('');
      panel.innerHTML = `<form id="set-form"><label>Free trial for new accounts (days) <input name="trial_days" value="${esc(s.trial_days)}" size="4"></label>
        <label>Trial mode <select name="trial_mode">${raw(modes)}</select></label>
        <p><small>Switching to per-project trial gives every customer a fresh trial on each project they activate.</small></p>
        <label>WhatsApp number <input name="whatsapp" value="${esc(s.whatsapp || '')}" placeholder="919876543210" size="18" inputmode="tel"></label>
        <p><small>Digits with country code, 10–15 digits. Leave empty to hide the WhatsApp button on the site.</small></p>
        <label><input type="checkbox" name="reminders" ${s.reminders === 'on' ? 'checked' : ''}> Send reminder emails (7 days, 1 day, ended)</label>
        <h3 style="margin-top:24px">Marketing credits</h3>
        <label>₹ per credit <input name="mkt_credit_inr" value="${esc(s.mkt_credit_inr)}" size="6"></label>
        <label>Margin (x cost) <input name="mkt_credit_margin" value="${esc(s.mkt_credit_margin)}" size="6"></label>
        <label>Video price (credits) <input name="mkt_price_video" value="${esc(s.mkt_price_video)}" size="6"></label>
        <label>Image price (credits) <input name="mkt_price_image" value="${esc(s.mkt_price_image)}" size="6"></label>
        <label>Publish price (credits) <input name="mkt_price_publish" value="${esc(s.mkt_price_publish)}" size="6"></label>
        <label>Platform cap (₹ per month) <input name="mkt_platform_cap_inr_month" value="${esc(s.mkt_platform_cap_inr_month)}" size="9"></label>
        <p><small>Credits charged = real cost x margin / ₹ per credit. The cap stops all member jobs for the month once real cost reaches it.</small></p>
        <h4>Credit packs (up to 6)</h4><div id="packs-box"></div><button class="btn btn-ghost" type="button" id="pack-add">Add pack</button>
        <h3 style="margin-top:24px">Online payment (Razorpay)</h3>
        <p><small>From Razorpay Dashboard → Account &amp; Settings → API Keys, and → Webhooks (URL <b>${esc(s.webhook_url)}</b>, events <b>payment.captured</b> and <b>order.paid</b>). Secrets are stored on the server only and are never shown again; leave a secret box empty to keep the saved one.</small></p>
        <label>Key Id <input name="rzp_key_id" value="${esc(s.rzp_key_id || '')}" placeholder="rzp_live_…" size="28" autocomplete="off"></label>
        <label>Key Secret <input name="rzp_key_secret" type="password" placeholder="${esc(s.rzp_secret_set ? 'saved ••••••' : 'not set')}" size="28" autocomplete="new-password"></label>
        <label>Webhook Secret <input name="rzp_webhook_secret" type="password" placeholder="${esc(s.rzp_webhook_set ? 'saved ••••••' : 'not set')}" size="28" autocomplete="new-password"></label>
        <label><input type="checkbox" name="online_pay" ${s.online_pay === 'on' ? 'checked' : ''}> Show "Pay online" on the Plans page</label>
        <p><small>Until this is on, the Plans page sends people to the contact form and you record UPI/bank payments under Payments.</small></p>
        <button class="btn btn-primary" type="submit">Save settings</button></form>`;
      let packs = (s.mkt_credit_packs || []).map(p => ({ credits: p.credits, price_rupees: p.price_rupees }));
      const readPacks = () => [...panel.querySelectorAll('.pack-row')].map(r => ({ credits: r.querySelector('[name=pc]').value.trim(), price_rupees: r.querySelector('[name=pp]').value.trim() }));
      const drawPacks = () => {
        $('#packs-box').innerHTML = packs.map((p, i) => `<div class="pack-row"><label>Credits <input name="pc" type="number" min="1" step="1" value="${esc(p.credits)}" size="7"></label>
          <label>Price ₹ <input name="pp" value="${esc(p.price_rupees)}" size="7"></label><button class="btn btn-ghost" type="button" data-rm="${esc(i)}">Remove</button></div>`).join('');
        panel.querySelectorAll('[data-rm]').forEach(b => b.onclick = () => { packs = readPacks(); packs.splice(Number(b.dataset.rm), 1); drawPacks(); });
      };
      drawPacks();
      $('#pack-add').onclick = () => { packs = readPacks(); if (packs.length >= 6) return msg('At most 6 packs.', 'err'); packs.push({ credits: '', price_rupees: '' }); drawPacks(); };
      submit($('#set-form'), async f => {
        const filled = readPacks().filter(p => p.credits !== '' || p.price_rupees !== '');
        const r = await api('settings', { mkt_credit_inr: f.mkt_credit_inr.value.trim(), mkt_credit_margin: f.mkt_credit_margin.value.trim(), mkt_price_video: f.mkt_price_video.value.trim(), mkt_price_image: f.mkt_price_image.value.trim(),
          mkt_price_publish: f.mkt_price_publish.value.trim(), mkt_platform_cap_inr_month: f.mkt_platform_cap_inr_month.value.trim(), mkt_credit_packs: JSON.stringify(filled), trial_days: f.trial_days.value, trial_mode: f.trial_mode.value, whatsapp: f.whatsapp.value.trim(), reminders: f.reminders.checked ? 'on' : 'off', rzp_key_id: f.rzp_key_id.value.trim(),
          rzp_key_secret: f.rzp_key_secret.value.trim(), rzp_webhook_secret: f.rzp_webhook_secret.value.trim(), online_pay: f.online_pay.checked ? 'on' : 'off' });
        if (done(r, 'Settings saved.')) tabs.settings();
      });
    },
  };
  const open = async name => {
    document.querySelectorAll('.admin-tabs [data-tab]').forEach(b => b.classList.toggle('active', b.dataset.tab === name));
    msg('');
    if (!padmin) {
      if (!plans.length && name === 'users') plans = (await api('plans')).plans || [];
      if (name === 'users') trialMode = ((await api('settings')).settings || {}).trial_mode || 'account';
    }
    tabs[name]();
  };
  // super admin sees every tab; a project admin only My projects, Users and Tickets
  const enter = async mode => {
    padmin = mode === 'padmin'; base = padmin ? '/api/padmin/' : '/api/admin/';
    const allow = padmin ? ['projects', 'users', 'tickets'] : null;
    document.querySelectorAll('.admin-tabs [data-tab]').forEach(b => { b.hidden = !!allow && !allow.includes(b.dataset.tab); b.style.order = allow ? allow.indexOf(b.dataset.tab) : ''; });
    $('[data-tab=projects]').textContent = padmin ? 'My projects' : 'Projects';
    const who = $('#admin-who'); who.hidden = !padmin; who.textContent = '';
    show(true);
    if (padmin) {
      const pj = await api('projects'); who.textContent = 'Project admin: ' + (pj.projects || []).map(p => p.title).join(', ');
      open('projects');
    } else open('users');
  };
  document.querySelectorAll('.admin-tabs [data-tab]').forEach(b => b.onclick = () => open(b.dataset.tab));
  click($('#admin-logout'), async () => {
    if (padmin) await api('/api/logout', {}); else await api('logout', {});
    csrf = ''; padmin = false; base = '/api/admin/'; show(false);
  });

  submit($('#admin-login'), async f => {
    const st = $('#acct-status');
    const j = await api('login', Object.fromEntries(new FormData(f)));
    if (j.ok) { csrf = j.csrf; f.reset(); enter('admin'); }
    else { st.hidden = false; st.className = 'letter-status err'; st.textContent = j.msg || 'Login failed.'; }
  });
  (async () => {
    let j = await api('me');
    if (j.ok) { csrf = j.csrf; return enter('admin'); }
    base = '/api/padmin/'; j = await api('me');
    if (j.ok) { csrf = j.csrf; return enter('padmin'); }
    base = '/api/admin/';
  })();
})();
