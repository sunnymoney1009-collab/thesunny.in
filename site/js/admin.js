// thesunny.in owner admin: 2-step login, users, plans, payments, settings.
(function () {
  const $ = (s, r = document) => r.querySelector(s);
  if (!$('#admin-login')) return;
  let csrf = '', plans = [], demos = [];
  const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const day = ts => ts ? new Date(ts * 1000).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—';
  const api = async (path, data) => {
    const opt = { method: data ? 'POST' : 'GET', headers: {}, credentials: 'same-origin' };
    if (data) { const b = new URLSearchParams(); for (const [k, v] of Object.entries(data)) (Array.isArray(v) ? v : [v]).forEach(x => b.append(Array.isArray(v) ? k + '[]' : k, x)); opt.body = b; }
    if (csrf) opt.headers['X-CSRF'] = csrf;
    const r = await fetch('/api/admin/' + path, opt);
    const j = await r.json().catch(() => ({ ok: false, msg: 'Bad reply' }));
    if (r.status === 401) { show(false); }
    return j;
  };
  const msg = (t, kind) => { const m = $('#admin-msg'); m.hidden = !t; m.textContent = t || ''; m.className = 'letter-status ' + (kind || 'ok'); };
  const show = on => { $('#admin-login').hidden = on; $('#admin-app').hidden = !on; };
  const panel = $('#admin-panel');

  const tabs = {
    async users(q = '', state = '') {
      const j = await api('users?q=' + encodeURIComponent(q) + '&state=' + state);
      panel.innerHTML = `<div class="admin-bar"><input id="u-q" placeholder="Search name / email" value="${esc(q)}">
        <select id="u-state">${['', 'trial', 'active', 'expired', 'blocked', 'unverified'].map(s => `<option value="${s}" ${s === state ? 'selected' : ''}>${s || 'all'}</option>`).join('')}</select>
        <button class="btn btn-leather" id="u-go">Find</button><span>${(j.users || []).length} users</span></div>
        <div class="admin-table"><table><tr><th>User</th><th>State</th><th>Ends</th><th>Plan</th><th>Actions</th></tr>
        ${(j.users || []).map(u => `<tr><td><b>${esc(u.name)}</b><br><small>${esc(u.email)}</small><br><small>joined ${day(u.created_at)}</small></td>
          <td>${esc(u.status.state)}</td><td>${day(u.status.ends)}<br><small>${u.status.days_left} d left</small></td><td>${esc(u.plan_name || '—')}</td>
          <td class="acts" data-id="${u.id}">
            <button data-a="extend">+ days</button>
            <select data-a="plan"><option value="">set plan…</option>${plans.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}</select>
            <button data-a="block" data-on="${u.blocked ? 0 : 1}">${u.blocked ? 'unblock' : 'block'}</button>
            ${u.verified_at ? '' : '<button data-a="resend">resend verify</button>'}</td></tr>`).join('')}</table></div>`;
      $('#u-go').onclick = () => tabs.users($('#u-q').value, $('#u-state').value);
      panel.querySelectorAll('.acts').forEach(td => {
        const id = td.dataset.id, again = () => tabs.users($('#u-q').value, $('#u-state').value);
        td.querySelector('[data-a=extend]').onclick = async () => { const d = prompt('Add how many days to the trial?', '30'); if (!d) return; const r = await api('user-extend', { id, days: d }); msg(r.ok ? 'Trial extended.' : r.msg, r.ok ? 'ok' : 'err'); again(); };
        td.querySelector('[data-a=plan]').onchange = async e => { if (!e.target.value || !confirm('Give this plan from today?')) return; const r = await api('user-plan', { id, plan_id: e.target.value }); msg(r.ok ? 'Plan set.' : r.msg, r.ok ? 'ok' : 'err'); again(); };
        td.querySelector('[data-a=block]').onclick = async e => { const r = await api('user-block', { id, on: e.target.dataset.on }); msg(r.ok ? 'Saved.' : r.msg, r.ok ? 'ok' : 'err'); again(); };
        const rs = td.querySelector('[data-a=resend]'); if (rs) rs.onclick = async () => { const r = await api('user-resend', { id }); msg(r.ok ? 'Verification mail sent.' : r.msg, r.ok ? 'ok' : 'err'); };
      });
    },
    async plans() {
      const j = await api('plans'); plans = j.plans || []; demos = j.demos || [];
      const form = p => `<form class="plan-form" data-id="${p.id || ''}">
        <input name="name" placeholder="Plan name" value="${esc(p.name || '')}" required>
        <label>₹ <input name="price_rupees" value="${esc(p.price_rupees ?? '')}" size="7" required></label>
        <label><input name="days" value="${esc(p.days || 30)}" size="4" required> days</label>
        <label>order <input name="sort" value="${esc(p.sort || 0)}" size="2"></label>
        <label><input type="checkbox" name="active" ${p.active == 0 ? '' : 'checked'}> active</label>
        <div class="plan-demos">${demos.map(d => `<label><input type="checkbox" name="projects" value="${d.slug}" ${(p.projects || demos.map(x => x.slug)).includes(d.slug) ? 'checked' : ''}> ${esc(d.title)}</label>`).join('')}</div>
        <button class="btn btn-brass brass">${p.id ? 'Save' : 'Add plan'}</button></form>`;
      panel.innerHTML = plans.map(form).join('') + '<h3 style="margin-top:24px">New plan</h3>' + form({});
      panel.querySelectorAll('.plan-form').forEach(f => f.onsubmit = async e => {
        e.preventDefault(); const fd = new FormData(f);
        const r = await api('plan-save', { id: f.dataset.id, name: fd.get('name'), price_rupees: fd.get('price_rupees'), days: fd.get('days'), sort: fd.get('sort'), active: fd.get('active') ? 1 : 0, projects: fd.getAll('projects') });
        msg(r.ok ? 'Plan saved.' : r.msg, r.ok ? 'ok' : 'err'); if (r.ok) tabs.plans();
      });
    },
    async payments() {
      const j = await api('payments'); if (!plans.length) plans = (await api('plans')).plans || [];
      const users = (await api('users')).users || [];
      panel.innerHTML = `<form id="pay-form" class="admin-bar"><select name="user_id" required><option value="">user…</option>${users.map(u => `<option value="${u.id}">${esc(u.email)}</option>`).join('')}</select>
        <select name="plan_id" required>${plans.map(p => `<option value="${p.id}" data-price="${p.price_rupees}">${esc(p.name)}</option>`).join('')}</select>
        <label>₹ <input name="amount_rupees" size="7" required></label><input name="ref" placeholder="UPI / bank ref"><button class="btn btn-brass brass">Add payment + set plan</button></form>
        <div class="admin-table"><table><tr><th>Date</th><th>User</th><th>Plan</th><th>₹</th><th>Method</th><th>Ref</th></tr>
        ${(j.payments || []).map(p => `<tr><td>${day(p.created_at)}</td><td>${esc(p.email)}</td><td>${esc(p.plan_name)}</td><td>${(p.amount_paise / 100).toLocaleString('en-IN')}</td><td>${esc(p.method)}</td><td>${esc(p.ref)}</td></tr>`).join('')}</table></div>`;
      const f = $('#pay-form'), sel = f.plan_id; const fill = () => f.amount_rupees.value = sel.selectedOptions[0]?.dataset.price || ''; sel.onchange = fill; fill();
      f.onsubmit = async e => { e.preventDefault(); if (!confirm('Record this payment and switch the plan on?')) return; const r = await api('payment-add', Object.fromEntries(new FormData(f))); msg(r.ok ? 'Payment recorded, plan active.' : r.msg, r.ok ? 'ok' : 'err'); if (r.ok) tabs.payments(); };
    },
    async settings() {
      const s = (await api('settings')).settings || {};
      panel.innerHTML = `<form id="set-form"><label>Free trial for new accounts (days) <input name="trial_days" value="${esc(s.trial_days)}" size="4"></label>
        <label><input type="checkbox" name="reminders" ${s.reminders === 'on' ? 'checked' : ''}> Send reminder emails (7 days, 1 day, ended)</label>
        <h3 style="margin-top:24px">Online payment (Razorpay)</h3>
        <p><small>From Razorpay Dashboard → Account &amp; Settings → API Keys, and → Webhooks (URL <b>${esc(s.webhook_url)}</b>, events <b>payment.captured</b> and <b>order.paid</b>). Secrets are stored on the server only and are never shown again; leave a secret box empty to keep the saved one.</small></p>
        <label>Key Id <input name="rzp_key_id" value="${esc(s.rzp_key_id || '')}" placeholder="rzp_live_…" size="28" autocomplete="off"></label>
        <label>Key Secret <input name="rzp_key_secret" type="password" placeholder="${s.rzp_secret_set ? 'saved ••••••' : 'not set'}" size="28" autocomplete="new-password"></label>
        <label>Webhook Secret <input name="rzp_webhook_secret" type="password" placeholder="${s.rzp_webhook_set ? 'saved ••••••' : 'not set'}" size="28" autocomplete="new-password"></label>
        <label><input type="checkbox" name="online_pay" ${s.online_pay === 'on' ? 'checked' : ''}> Show "Pay online" on the Plans page</label>
        <p><small>Until this is on, the Plans page sends people to the contact form and you record UPI/bank payments under Payments.</small></p>
        <button class="btn btn-brass brass">Save settings</button></form>`;
      $('#set-form').onsubmit = async e => {
        e.preventDefault(); const f = e.target;
        const r = await api('settings', { trial_days: f.trial_days.value, reminders: f.reminders.checked ? 'on' : 'off', rzp_key_id: f.rzp_key_id.value.trim(),
          rzp_key_secret: f.rzp_key_secret.value.trim(), rzp_webhook_secret: f.rzp_webhook_secret.value.trim(), online_pay: f.online_pay.checked ? 'on' : 'off' });
        msg(r.ok ? 'Settings saved.' : r.msg, r.ok ? 'ok' : 'err'); if (r.ok) tabs.settings();
      };
    },
  };
  const open = async name => {
    document.querySelectorAll('.admin-tabs [data-tab]').forEach(b => b.classList.toggle('active', b.dataset.tab === name));
    msg(''); if (!plans.length && name === 'users') plans = (await api('plans')).plans || [];
    tabs[name]();
  };
  document.querySelectorAll('.admin-tabs [data-tab]').forEach(b => b.onclick = () => open(b.dataset.tab));
  $('#admin-logout').onclick = async () => { await api('logout', {}); csrf = ''; show(false); };

  $('#admin-login').onsubmit = async e => {
    e.preventDefault(); const f = e.target, st = $('#acct-status');
    const j = await api('login', Object.fromEntries(new FormData(f)));
    if (j.ok) { csrf = j.csrf; f.reset(); show(true); open('users'); }
    else { st.hidden = false; st.className = 'letter-status err'; st.textContent = j.msg || 'Login failed.'; }
  };
  api('me').then(j => { if (j.ok) { csrf = j.csrf; show(true); open('users'); } });
})();
