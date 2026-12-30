// thesunny.in marketing agent dashboard (owner mode, and member mode on /marketing-agent/dashboard/). All data is rendered with textContent / DOM building, never HTML strings.
(function () {
  const app = document.getElementById('mkt-app');
  if (!app) return;
  const panel = document.getElementById('mkt-panel'), tabsEl = document.getElementById('mkt-tabs'), flash = document.getElementById('mkt-flash');
  let csrf = '';
  const member = app.dataset.mode === 'member';
  const BASE = member ? '/api/mkt/my/' : '/api/mkt/';
  const CATEGORIES = ['Retail', 'Manufacturing', 'Healthcare', 'Education', 'Software & IT', 'Food & Restaurant', 'Real Estate', 'Services', 'NGO', 'Other'];

  const h = (tag, attrs, ...kids) => {
    const e = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v === false || v == null) continue;
      if (k === 'class') e.className = v; else if (k === 'on') for (const [ev, fn] of Object.entries(v)) e.addEventListener(ev, fn);
      else if (k in e && k !== 'list') e[k] = v; else e.setAttribute(k, v);
    }
    for (const c of kids.flat()) if (c != null && c !== false) e.append(c.nodeType ? c : String(c));
    return e;
  };
  const clear = el => { while (el.firstChild) el.removeChild(el.firstChild); return el; };
  const fmt = ts => ts ? new Date(ts * 1000).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Kolkata' }) : '—';
  const say = (t, ok) => { flash.hidden = !t; flash.textContent = t || ''; flash.className = 'letter-status ' + (ok === false ? 'err' : 'ok'); };
  // local date-time input value in IST from a unix timestamp, and back
  const istInput = ts => ts ? new Date((ts + 19800) * 1000).toISOString().slice(0, 16) : '';
  const fromIst = v => v ? v.replace('T', ' ') : '';

  let signedOut = false; // a 401 from any call: only the login note shows
  const api = async (path, data) => {
    const opt = { method: data ? 'POST' : 'GET', headers: {}, credentials: 'same-origin' };
    if (csrf) opt.headers['X-CSRF'] = csrf;
    if (data instanceof FormData) opt.body = data;
    else if (data) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(data); }
    let r;
    try { r = await fetch(BASE + path, opt); } catch { return { ok: false, msg: 'Network error. Please try again.' }; }
    const j = await r.json().catch(() => ({ ok: false, msg: r.status === 413 ? 'File too large.' : 'Bad reply from the server.' }));
    if (r.status === 401) { signedOut = true; app.hidden = true; document.getElementById('mkt-login').hidden = false; }
    return j;
  };
  const guarded = async (btn, fn) => { if (btn.disabled) return; btn.disabled = true; try { await fn(); } finally { btn.disabled = false; } };
  const button = (label, fn, cls) => { const b = h('button', { type: 'button', class: cls || 'btn btn-ghost' }, label); b.addEventListener('click', () => guarded(b, () => fn(b))); return b; };
  const table = (heads, rows) => h('div', { style: 'overflow-x:auto' }, h('table', { class: 'mkt-table', style: 'width:100%;border-collapse:collapse' },
    h('thead', {}, h('tr', {}, heads.map(x => h('th', { style: 'text-align:left;padding:6px' }, x)))),
    h('tbody', {}, rows.length ? rows.map(r => h('tr', {}, r.map(c => h('td', { style: 'padding:6px;vertical-align:top;border-top:1px solid var(--border-strong)' }, c)))) : h('tr', {}, h('td', { colspan: heads.length, style: 'padding:6px' }, 'Nothing here yet.')))));
  const field = (label, input) => h('label', { style: 'display:block;margin:8px 0' }, label, h('br'), input);

  // ---------- campaign detail ----------
  const decide = async (vid, action, noteEl, after) => {
    const note = noteEl ? noteEl.value : '';
    const word = { approve: 'APPROVE', changes: 'request changes to', reject: 'REJECT' }[action];
    if (!confirm('Really ' + word + ' this version? This cannot be undone.')) return;
    const r = await api('decide', { version_id: vid, action, note });
    say(r.ok ? (r.message || 'Done.') : (r.msg || r.message || 'Failed.'), r.ok);
    if (r.ok) after();
  };

  // ---------- posting status (per piece) ----------
  const TARGET_LABELS = { ig_image: 'Instagram post', ig_carousel: 'Instagram carousel', ig_reel: 'Instagram reel', ig_story: 'Instagram story', fb_photo: 'Facebook post',
    fb_reel: 'Facebook reel', fb_story: 'Facebook story', yt_upload: 'YouTube upload' };
  const STATUS_LABELS = { queued: 'Waiting to post', posting: 'Posting now', posted: 'Posted', failed: 'Failed', skipped: 'Skipped', cancelled: 'Cancelled', by_hand: 'Post by hand' };
  const STATUS_COLORS = { posted: '#22c55e', failed: '#ef4444', posting: '#3b82f6', queued: '#a78bfa', by_hand: '#f59e0b', skipped: '#94a3b8', cancelled: '#94a3b8' };
  const PUBLISH_LABELS = { posting: 'Posting', posted: 'Posted', 'partly posted': 'Partly posted' };
  const PUBLISH_COLORS = { posting: '#3b82f6', posted: '#22c55e', 'partly posted': '#f59e0b' };
  const publishChip = ps => ps ? h('span', { class: 'chip', style: 'margin-left:8px;border-color:' + (PUBLISH_COLORS[ps] || '#94a3b8') }, PUBLISH_LABELS[ps] || ps) : null;
  const SRC_LABELS = { site: 'website', social: 'old posts (style)', manual: 'my data' };
  const safeLink = u => /^https?:\/\//i.test(u || '') ? u : '';
  const noteBox = (text, color, bg) => h('p', { style: 'margin:6px 0;padding:6px 10px;border-radius:8px;border:1px solid ' + color + ';background:' + bg + ';box-shadow:inset 0 2px 4px rgba(0,0,0,.18)' }, text);
  const copyText = async text => {
    try { if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(text); return true; } } catch { /* fall through to the textarea */ }
    const ta = h('textarea', { style: 'position:fixed;left:-9999px;top:0', readOnly: true }); ta.value = text; document.body.append(ta); ta.select();
    let ok = false; try { ok = document.execCommand('copy'); } catch { ok = false; } ta.remove(); return ok;
  };
  const pubLine = (p, b, reload) => {
    const row = h('div', { class: 'glass panel', style: 'margin:8px 0;padding:10px' });
    const dot = h('span', { class: 'chip', style: 'margin-right:8px;border-color:' + (STATUS_COLORS[b.status] || '#94a3b8') }, STATUS_LABELS[b.status] || b.status);
    const link = safeLink(b.permalink);
    row.append(h('div', {}, h('strong', {}, 'Posting: '), TARGET_LABELS[b.target] || b.target, ' ', dot,
      b.posted_at ? h('small', {}, fmt(b.posted_at) + ' ') : null, link ? h('a', { href: link, target: '_blank', rel: 'noopener noreferrer' }, 'Open post') : null));
    if (b.saved_fail) row.append(noteBox('Posted (status not saved): do not Retry' + (link ? '. Saved link is above.' : '.'), '#f59e0b', 'rgba(245,158,11,.18)'));
    else if (b.note && b.yt_private) row.append(noteBox(h('strong', {}, b.note), '#f59e0b', 'rgba(245,158,11,.28)'));
    else if (b.note) row.append(noteBox(b.note, b.status === 'failed' ? '#ef4444' : '#f59e0b', b.status === 'failed' ? 'rgba(239,68,68,.14)' : 'rgba(245,158,11,.18)'));
    if (b.status === 'failed' && b.error && !b.saved_fail) row.append(h('small', {}, 'Error: ' + b.error));
    const nums = [['Likes', b.likes], ['Comments', b.comments], ['Views', b.views], ['Reach', b.reach]].filter(([, v]) => v != null);
    if (b.status === 'posted' && nums.length) row.append(h('div', {}, nums.map(([l, v]) => h('span', { class: 'chip', style: 'margin-right:8px' }, l + ': ' + v))));
    const acts = h('div', { class: 'btn-row' });
    if (b.status === 'skipped' && b.not_connected) row.append(h('small', {}, member ? 'Connect the account in the Connections tab first' : 'Connect the account in Settings first'));
    const abtn = member ? wbtn : button;
    if ((b.status === 'failed' && !b.saved_fail) || (b.status === 'skipped' && b.not_connected)) acts.append(abtn('Retry', async () => {
      if ((b.maybe || /^May have posted/.test(b.note || '')) && !confirm('This may already be posted. Check your Page/channel first. Post again?')) return;
      const r = await api('pub-retry', { id: b.id }); say(r.ok ? 'Queued again.' : r.msg, r.ok); if (r.ok) reload();
    }));
    if (b.status === 'queued') acts.append(abtn('Cancel', async () => {
      if (!confirm('Cancel this post? It will not be posted.')) return;
      const r = await api('pub-cancel', { id: b.id }); say(r.ok ? 'Cancelled.' : r.msg, r.ok); if (r.ok) reload();
    }));
    if (b.status === 'by_hand') {
      const m = p.media || {}, urls = [m.video, m.image, ...(m.slides || []), m.yt_thumb].filter(Boolean);
      urls.forEach((u, i) => acts.append(h('a', { href: u, download: '', class: 'btn btn-ghost' }, urls.length > 1 ? 'Download ' + (i + 1) : 'Download')));
      acts.append(button('Copy caption', async () => {
        const ok = await copyText([p.caption, p.hashtags].filter(Boolean).join('\n\n')); say(ok ? 'Caption copied.' : 'Could not copy. Select the caption and copy it by hand.', ok);
      }));
    }
    if (acts.children.length) row.append(acts);
    return row;
  };
  const pieceCard = (p, v, reload) => {
    const m = p.media || {};
    const media = h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;margin:8px 0' });
    if (m.video) media.append(h('video', { src: m.video, controls: true, preload: 'metadata', poster: m.thumb || m.image || false, style: 'max-height:320px;max-width:100%' }));
    else if (m.image) media.append(h('img', { src: m.image, alt: p.format + ' preview', loading: 'lazy', style: 'max-height:320px;max-width:100%' }));
    for (const s of m.slides || []) media.append(h('img', { src: s, alt: 'slide', loading: 'lazy', style: 'max-height:200px' }));
    if (m.yt_thumb) media.append(h('img', { src: m.yt_thumb, alt: 'YouTube thumbnail', loading: 'lazy', style: 'max-height:120px' }));
    const box = h('div', { class: 'glass panel', style: 'margin:10px 0' }, h('h3', {}, '#' + p.index + ' ' + p.format + ' (' + p.platform + ')'), media);
    if ((p.flags || []).length) box.append(noteBox('Check this: ' + p.flags.join(', ') + ' (not found in your website or My Data)', '#f59e0b', 'rgba(250,204,21,.22)'));
    if (!v.editable || member) { // members decide on whole versions; piece editing stays owner-only
      put(box, h('p', { style: 'white-space:pre-wrap' }, p.caption), h('p', {}, p.hashtags), p.slot_at ? h('p', {}, 'Suggested time: ' + fmt(p.slot_at) + ' IST') : null);
      for (const b of p.pub_rows || []) box.append(pubLine(p, b, reload));
      return box;
    }
    const cap = h('textarea', { rows: 5, maxLength: 2200, style: 'width:100%' }); cap.value = p.caption;
    const tags = h('input', { type: 'text', style: 'width:100%' }); tags.value = p.hashtags;
    const slot = h('input', { type: 'datetime-local' }); slot.value = istInput(p.slot_at);
    const note = h('input', { type: 'text', maxLength: 500, placeholder: 'What should change in this piece?', style: 'width:100%' });
    box.append(field('Caption', cap), field('Hashtags (max 30)', tags), field('Suggested time (IST)', slot),
      h('div', { class: 'btn-row' },
        button('Save', async () => {
          const r = await api('piece-save', { piece_id: p.id, caption: cap.value, hashtags: tags.value, slot_at: fromIst(slot.value) });
          say(r.ok ? 'Saved.' : r.msg, r.ok);
        }, 'btn btn-primary')),
      field('Ask the agent to redo only this piece', note),
      button('Regenerate this piece…', async () => {
        if (!confirm('Send a change request for this piece only? A new version will be made and mailed.')) return;
        const r = await api('piece-regenerate', { piece_id: p.id, note: note.value });
        say(r.ok ? 'Change requested. A new version will follow by mail.' : r.msg, r.ok);
        if (r.ok) reload();
      }));
    return box;
  };

  // Worker status box: running or stopped, the job it is on, the queue. Refreshes every 10 s while it is on the page.
  const ago = (ts, now) => { if (!ts) return 'never'; const d = Math.max(0, now - ts); return d < 60 ? d + ' s ago' : d < 3600 ? Math.round(d / 60) + ' min ago' : fmt(ts); };
  const workerBox = () => {
    const box = h('div', { class: 'glass panel', style: 'margin-top:16px' }, h('p', {}, 'Loading worker status…'));
    const load = async () => {
      let s; try { s = await api('status'); } catch (e) { return; }
      if (!s || !s.ok) return;
      const w = s.worker, now = s.now;
      const dot = h('span', { style: 'display:inline-block;width:12px;height:12px;border-radius:50%;margin-right:8px;background:' + (w.alive ? '#22c55e' : '#ef4444') });
      const cur = w.current;
      clear(box).append(
        h('h3', { style: 'margin-top:0' }, 'Worker status'),
        h('p', {}, dot, h('strong', {}, w.alive ? 'Running' : 'Stopped'), ' · mailbox checked ' + ago(w.last_poll, now) + ' · last heartbeat ' + ago(w.heartbeat, now)),
        h('p', {}, h('strong', {}, 'Now: '), cur ? cur.label + (cur.detail ? ' — ' + cur.detail : '') + (cur.campaign_id ? ' · campaign #' + cur.campaign_id : '') + ' (' + ago(cur.since, now).replace(' ago', '') + ')' : (w.alive ? 'Waiting for work' : '—')),
        s.jobs.length ? table(['#', 'Job', 'Detail', 'Campaign', 'Status', 'Tries', 'Runs'], s.jobs.map(j => [String(j.id), j.label, j.detail || '', j.campaign_id ? '#' + j.campaign_id : '', j.status, String(j.tries),
          j.status === 'running' ? 'now' : j.run_at <= now ? 'next' : 'in ' + Math.ceil((j.run_at - now) / 60) + ' min'])) : h('p', {}, 'Queue is empty.'),
        h('small', {}, 'Updates every 10 seconds.'));
    };
    load();
    const t = setInterval(() => { if (!document.body.contains(box)) { clearInterval(t); return; } load(); }, 10000);
    return box;
  };
  const showCampaign = async (id, back) => {
    const j = await api('campaign?id=' + encodeURIComponent(id));
    clear(panel);
    if (!j.ok) { panel.append(h('p', {}, j.msg || 'Could not load the campaign.')); return; }
    const c = j.campaign;
    put(panel, button('← Back', back), h('h2', {}, c.name + ' (#' + c.id + ')'),
      h('p', {}, 'Status: ' + c.status, publishChip(c.publish_status), ' · language: ' + c.language + ' · platforms: ' + (c.platforms || '—') + (member ? '' : ' · AI spend: $' + Number(c.budget_used).toFixed(2))),
      c.objective ? h('p', {}, 'Objective: ' + c.objective) : null);
    const reload = () => showCampaign(id, back);
    for (const v of j.versions) {
      const sec = h('div', { style: 'margin:16px 0' }, h('h3', {}, 'Version ' + v.n + ' — ' + v.status),
        v.summary ? h('p', {}, v.summary) : null, v.note ? h('p', {}, 'Note: ' + v.note) : null,
        (v.sources || []).length ? h('p', {}, 'Sources: ' + v.sources.map(s => SRC_LABELS[s] || s).join(', ')) : null,
        h('p', {}, 'Sent: ' + fmt(v.sent_at) + (v.decided_at ? ' · decided: ' + fmt(v.decided_at) : '')),
        h('p', {}, h('a', { href: BASE + 'pack?version=' + encodeURIComponent(v.id), class: 'btn btn-ghost' }, 'Download pack (zip)')));
      if (v.editable) {
        const dbtn = member ? wbtn : button;
        const note = h('input', { type: 'text', maxLength: 2000, placeholder: 'Note (required for changes)', style: 'width:100%' });
        sec.append(field('Decision note', note), h('div', { class: 'btn-row' },
          dbtn('Approve…', () => decide(v.id, 'approve', note, reload), 'btn btn-primary'),
          dbtn('Request changes…', () => decide(v.id, 'changes', note, reload)),
          dbtn('Reject…', () => decide(v.id, 'reject', note, reload))));
      }
      for (const p of v.pieces) sec.append(pieceCard(p, v, reload));
      panel.append(sec);
    }
    if (member && (j.stopped || []).length) panel.append(h('div', { class: 'glass panel', style: 'margin:10px 0' }, h('h3', {}, 'Stopped work'), j.stopped.map(x => h('div', { style: 'margin:6px 0' },
      h('p', {}, x.error || 'This step stopped.'), retryButtons(x.job_id, x.out_of_credits, reload)))));
  };

  const campaignTable = (rows, back) => table(['#', 'Name', 'Status', 'Version', 'Pieces', 'Created', ''], (rows || []).map(r =>
    [String(r.id), r.name, h('span', {}, r.status, publishChip(r.publish_status)), 'v' + r.current_version + ' (' + (r.version_status || '—') + ')', String(r.pieces), fmt(r.created_at), button('Open', () => showCampaign(r.id, back))]));
  const campaignList = (status) => async () => {
    const j = await api('campaigns' + (status ? '?status=' + status : ''));
    clear(panel);
    panel.append(campaignTable(j.campaigns, campaignList(status)));
  };
  // member: a failed job offers Buy credits (when out of credits) and Retry
  const retryButtons = (jobId, outOfCredits, reload) => h('div', { class: 'btn-row' },
    outOfCredits ? button('Buy credits', async () => { select('credits'); }) : null,
    jobId ? wbtn('Retry', async () => {
      const r = await api('job-retry', { id: jobId }); say(r.ok ? 'Queued again.' : (r.msg || 'Could not retry.'), r.ok); if (r.ok) reload();
    }) : null);

  // ---------- connections (Settings) ----------
  const CONNECT_ERRORS = { bad_state: 'The connect link expired or was already used. Please try again.', no_credentials: 'Save the App ID / Client ID and secret first, then connect.',
    exchange_failed: 'The provider did not accept the login. Check the App ID and secret, then try again.', no_pages: 'No Facebook Page was found on that account.',
    no_refresh_token: "Google did not give a refresh token. Remove this app's access in your Google account and connect again.", no_channel: 'No YouTube channel was found on that Google account.',
    denied: 'You cancelled the connection, or the provider refused it.', login: 'Please sign in to the dashboard first, then connect again.' };
  const MEMBER_CONNECT_ERRORS = { ...CONNECT_ERRORS, no_credentials: 'This connection is not set up yet. Please try again later.',
    exchange_failed: 'The provider did not accept the login. Please try again.', read_only: 'Your plan is read-only right now, so accounts cannot be connected.',
    limit: 'Your plan has reached its number of connected accounts. Disconnect one, or upgrade your plan, then try again.' };
  const REDIRECTS = ['https://thesunny.in/api/mkt/oauth/meta/callback', 'https://thesunny.in/api/mkt/oauth/google/callback'];
  const connectionsCard = (c, reload) => {
    const noEnter = i => { i.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); }); return i; };
    const idIn = (ph) => noEnter(h('input', { type: 'text', autocomplete: 'off', placeholder: ph, style: 'width:100%' }));
    const secIn = (set) => noEnter(h('input', { type: 'password', autocomplete: 'off', placeholder: set ? 'Saved — type a new secret to replace it' : 'Not set', style: 'width:100%' }));
    const metaId = idIn('Meta App ID'), metaSecret = secIn(c.app_set.meta), gId = idIn('Google client ID'), gSecret = secIn(c.app_set.google);
    metaId.value = c.meta_app_id || ''; gId.value = c.google_client_id || '';
    const collect = p => { const d = {}; if (p === 'meta') { if (metaId.value) d.meta_app_id = metaId.value; if (metaSecret.value) d.meta_app_secret = metaSecret.value; } else { if (gId.value) d.google_client_id = gId.value; if (gSecret.value) d.google_client_secret = gSecret.value; } return d; };
    const connect = async p => { // save anything typed first, then leave for the provider
      const d = collect(p);
      if (Object.keys(d).length) { const r = await api('connection-save', d); if (!r.ok) { say(r.msg, false); return; } }
      location.href = p === 'meta' ? '/api/mkt/oauth/meta/start' : '/api/mkt/oauth/google/start';
    };
    const status = (p, text) => {
      const x = c[p];
      return h('div', { style: 'margin:8px 0' }, h('span', { class: 'chip', style: 'margin-right:8px;border-color:' + (x.connected ? '#22c55e' : '#94a3b8') }, x.connected ? 'Connected' : 'Not connected'),
        x.connected ? text : null,
        x.connected && x.last_ok ? h('div', {}, h('small', {}, 'Last post ok ' + fmt(x.last_ok))) : null,
        x.last_error ? h('div', { style: 'color:#ef4444' }, h('small', {}, 'Last error: ' + x.last_error)) : null,
        x.connected && picture(x) ? h('img', { src: picture(x), alt: '', loading: 'lazy', style: 'width:32px;height:32px;border-radius:50%;margin-top:4px' }) : null,
        x.connected && x.ids && x.ids.expires_at > 0 ? h('div', {}, h('small', {}, 'Login renews by ' + fmt(x.ids.expires_at))) : null,
        x.connected && x.ids && Array.isArray(x.ids.granted) && x.ids.granted.length ? h('div', {}, h('small', {}, 'Permissions: ' + x.ids.granted.join(', '))) : null);
    };
    const picture = x => safeLink((x.ids || {}).picture);
    const save = async data => { const r = await api('connection-save', data); say(r.ok ? 'Saved.' : r.msg, r.ok); if (r.ok) reload(); };
    const disconnect = p => button('Disconnect…', async () => {
      if (!confirm('Disconnect ' + (p === 'meta' ? 'Facebook / Instagram' : 'YouTube') + '? Nothing more will be posted there until you connect again.')) return;
      const r = await api('disconnect', { p }); say(r.ok ? 'Disconnected.' : r.msg, r.ok); if (r.ok) reload();
    });
    const mi = c.meta.ids || {}, pages = Array.isArray(mi.pages) ? mi.pages : [];
    let pageSel = null;
    if (pages.length > 1) {
      pageSel = h('select', { name: 'meta_page_choice' }, pages.map(pg => h('option', { value: pg.id }, pg.name || pg.id)));
      pageSel.value = mi.page_id || '';
    }
    const copyUrl = u => h('div', { style: 'display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:4px 0' },
      h('code', { style: 'word-break:break-all;padding:4px 8px;border-radius:6px;box-shadow:inset 0 2px 4px rgba(0,0,0,.25)' }, u),
      button('Copy', async () => { const ok = await copyText(u); say(ok ? 'URL copied.' : 'Could not copy. Select the URL and copy it by hand.', ok); }));
    return h('div', { class: 'glass panel', style: 'margin:16px 0' }, h('h3', { style: 'margin-top:0' }, 'Connections'),
      h('p', {}, h('small', {}, 'Add these redirect URLs in your Meta and Google apps:')), REDIRECTS.map(copyUrl),
      h('h4', {}, 'Facebook / Instagram'), field('Meta App ID', metaId), field('App Secret (write-only)', metaSecret),
      h('div', { class: 'btn-row' }, button('Save', () => save(collect('meta'))),
        button('Connect Facebook / Instagram', () => connect('meta'), 'btn btn-primary'), c.meta.connected ? disconnect('meta') : null),
      status('meta', ' Page ' + (mi.page_name || '—') + (mi.ig_username ? ' · @' + mi.ig_username : ' · no Instagram account linked')),
      pageSel ? h('div', {}, field('Page to post to', pageSel), button('Use this Page', () => save({ meta_page_choice: pageSel.value }))) : null,
      h('h4', {}, 'YouTube'), field('Google client ID', gId), field('Client secret (write-only)', gSecret),
      h('div', { class: 'btn-row' }, button('Save', () => save(collect('google'))),
        button('Connect YouTube', () => connect('google'), 'btn btn-primary'), c.google.connected ? disconnect('google') : null),
      status('google', ' Channel ' + ((c.google.ids || {}).channel_title || c.google.label || '—')),
      h('p', {}, h('small', {}, "YouTube: set the OAuth consent screen to 'In production', otherwise the connection stops after 7 days.")));
  };

  // ---------- member connections ----------
  const PLATFORMS = [['meta', 'Facebook & Instagram'], ['google', 'YouTube']];
  const SCOPE_LABELS = { pages_show_list: 'See your Pages', pages_read_engagement: 'Read Page engagement', pages_manage_posts: 'Post to your Page', instagram_basic: 'Read your Instagram account',
    instagram_content_publish: 'Post to Instagram', business_management: 'Business access', read_insights: 'Read Page insights', instagram_manage_insights: 'Read Instagram insights' };
  const scopeName = x => SCOPE_LABELS[x] || String(x).split('/').pop();
  const memberConnCard = (p, label, x, reload) => {
    const pending = x.review === 'pending', reconnect = x.connected;
    const picture = safeLink(x.picture);
    const start = async () => {
      const r = await api('oauth-start', { p });
      if (r.ok && r.url) { location.href = r.url; return; }
      say(r.msg || 'Could not start the connection.', false);
    };
    const expiry = x.connected ? (x.expires_at > 0 ? 'Login renews by ' + fmt(x.expires_at) : 'Does not expire') : null;
    const perms = !x.connected ? [] : [...(x.granted || []).map(g => '✓ ' + scopeName(g)), ...(x.missing || []).map(g => '✗ ' + scopeName(g))];
    const pages = Array.isArray(x.pages) ? x.pages : [];
    let pageSel = null;
    if (p === 'meta' && pages.length > 1) { pageSel = h('select', { name: 'page_id', disabled: readOnly }, pages.map(pg => h('option', { value: pg.id }, pg.name || pg.id))); pageSel.value = x.page_id || ''; }
    const connectBtn = wbtn(reconnect ? 'Reconnect' : 'Connect', start, 'btn btn-primary');
    if (pending) connectBtn.disabled = true;
    const card = h('div', { class: 'glass panel', style: 'margin:16px 0' }, h('h3', { style: 'margin-top:0' }, label),
      h('div', { style: 'display:flex;align-items:center;gap:10px;flex-wrap:wrap' },
        picture ? h('img', { src: picture, alt: '', loading: 'lazy', style: 'width:48px;height:48px;border-radius:50%' }) : null,
        h('span', { class: 'chip', style: 'border-color:' + (x.connected ? '#22c55e' : '#94a3b8') }, x.connected ? 'Connected' : 'Not connected'),
        x.connected && x.label ? h('strong', {}, x.label) : null),
      expiry ? h('p', {}, h('small', {}, expiry)) : null,
      x.last_error ? h('p', { style: 'color:#ef4444' }, h('small', {}, 'Last error: ' + x.last_error)) : null,
      perms.length ? h('ul', { style: 'list-style:none;padding:0' }, perms.map(t => h('li', { style: 'color:' + (t.startsWith('✓') ? '#22c55e' : '#ef4444') }, t))) : null,
      pending ? noteBox(MKT_REVIEW_PENDING_TEXT[p], '#f59e0b', 'rgba(245,158,11,.18)') : null,
      !x.app_ready && !pending ? h('p', {}, h('small', {}, 'This connection is not set up yet. Please try again later.')) : null,
      pageSel ? h('div', {}, field('Page to post to', pageSel), wbtn('Use this Page', async () => {
        const r = await api('meta-page', { page_id: pageSel.value }); say(r.ok ? 'Page saved.' : (r.msg || 'Failed.'), r.ok); if (r.ok) reload();
      })) : null,
      h('div', { class: 'btn-row' },
        connectBtn,
        x.connected ? wbtn('Disconnect…', async () => {
          if (!confirm('Disconnect ' + label + '? Nothing more will be posted there until you connect again.')) return;
          const r = await api('disconnect', { p }); say(r.ok ? 'Disconnected.' : (r.msg || 'Failed.'), r.ok); if (r.ok) reload();
        }) : null));
    return card;
  };
  const MKT_REVIEW_PENDING_TEXT = {
    meta: 'Posting to your own Facebook and Instagram opens after Meta approves thesunny.in. Until then, approved pieces are ready to post by hand.',
    google: 'Posting to your own YouTube opens after Google approves thesunny.in. Until then, approved pieces are ready to post by hand.' };

  // ---------- tabs ----------
  const tabs = {
    overview: ['Overview', async () => {
      const o = await api('overview'); clear(panel);
      const items = [['Campaigns', o.campaigns], ['Pieces', o.pieces], ['Videos', o.videos], ['Pending approval', o.pending], ['Approved', o.approved], ['Posted this month', o.posted_month], ['Failed jobs', o.failed_jobs],
        ['AI spend this month (USD)', Number(o.spend_usd_month).toFixed(2)], ['Budget left (USD)', Number(o.budget_left_usd).toFixed(2)]];
      panel.append(h('p', {}, 'Approved content is posted automatically to your connected accounts.'),
        h('div', { style: 'display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px' },
          items.map(([k, v]) => h('div', { class: 'glass panel' }, h('div', { style: 'font-size:1.6rem;font-weight:700' }, String(v ?? 0)), h('small', {}, k)))),
        workerBox());
    }],
    commands: ['Email Commands', async () => {
      const j = await api('mails'); clear(panel);
      panel.append(h('p', {}, 'Send a command to marketing-agent@thesunny.in from an owner address. Each mail becomes its own campaign.'),
        table(['When', 'From', 'Subject', 'Kind', 'Status', 'Campaign', 'Reason', 'Sender check'], (j.mails || []).map(m =>
          [fmt(m.received), m.from_addr, m.subject, m.kind || '', m.status,
            m.campaign_id ? h('a', { href: '#', on: { click: e => { e.preventDefault(); showCampaign(m.campaign_id, tabs.commands[1]); } } }, '#' + m.campaign_id) : '',
            (m.reason || '') + (m.attachments_ignored ? ' (attachments ignored)' : ''), h('small', { style: 'word-break:break-all' }, m.auth_result || '—')])));
    }],
    campaigns: ['Campaigns', campaignList('')],
    pending: ['Pending', campaignList('pending')],
    approved: ['Approved', campaignList('approved')],
    calendar: ['Calendar', async () => {
      const mi = h('input', { type: 'month' }); mi.value = new Date(Date.now() + 19800000).toISOString().slice(0, 7);
      const out = h('div');
      const load = async () => {
        const j = await api('calendar?month=' + encodeURIComponent(mi.value)); clear(out);
        if (!j.ok) { out.append(h('p', {}, j.msg)); return; }
        out.append(table(['When (IST)', 'Campaign', 'Format', 'Caption', 'Version'], j.items.map(i => [fmt(i.slot_at), h('a', { href: '#', on: { click: e => { e.preventDefault(); showCampaign(i.campaign_id, tabs.calendar[1]); } } }, i.name), i.format, i.caption, i.version_status])));
      };
      mi.addEventListener('change', load);
      clear(panel); panel.append(field('Month', mi), out); await load();
    }],
    kb: ['Website Data', async () => {
      const j = await api('kb'); clear(panel);
      panel.append(h('p', {}, 'What the agent knows about thesunny.in. Last daily refresh: ' + (j.refreshed || 'never') + '.'),
        button('Refresh now', async () => { const r = await api('kb-refresh', {}); say(r.msg || (r.ok ? 'Queued.' : 'Failed.'), r.ok); }, 'btn btn-primary'),
        table(['Page', 'Title', 'Source', 'Text', 'Images', 'Fetched'], (j.pages || []).map(p => [p.url, p.title, p.source, p.chars + ' chars', String(p.images), fmt(p.fetched_at)])));
    }],
    mydata: ['My Data', async () => {
      const j = await api('mydata'); clear(panel);
      if (!j.ok) { panel.append(h('p', {}, j.msg || 'Could not load My Data.')); return; }
      const reload = () => tabs.mydata[1]();
      const title = h('input', { type: 'text', maxLength: 120, style: 'width:100%' }), body = h('textarea', { rows: 5, maxLength: 4000, style: 'width:100%' });
      const until = h('input', { type: 'date' }), active = h('input', { type: 'checkbox', checked: true });
      let editId = 0;
      const formTitle = h('h3', {}, 'Add a note');
      const fill = n => { editId = n ? n.id : 0; title.value = n ? n.title : ''; body.value = n ? n.body : ''; until.value = n && n.valid_until ? n.valid_until : ''; active.checked = n ? n.active : true; formTitle.textContent = n ? 'Edit note #' + n.id : 'Add a note'; title.focus(); };
      const f = h('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,application/pdf' });
      panel.append(h('p', {}, 'Your own facts and pictures. Notes and PDF text are used as facts. Images are private and copied into a campaign only when a piece uses one.'),
        h('h3', {}, 'Notes'),
        table(['Title', 'Valid until', 'Active', ''], (j.notes || []).map(n => [n.title, n.valid_until ? n.valid_until + (n.expired ? ' (expired)' : '') : 'No end date', n.active ? 'Yes' : 'No',
          h('div', { class: 'btn-row' }, button('Edit', () => fill(n)),
            button('Delete…', async () => { if (!confirm('Delete the note "' + n.title + '"?')) return; const r = await api('mydata-note-delete', { id: n.id }); say(r.ok ? 'Deleted.' : r.msg, r.ok); reload(); }))])),
        h('div', { class: 'glass panel', style: 'margin:12px 0' }, formTitle, field('Title', title), field('Note (max 4000 characters)', body), field('Valid until (optional, IST)', until),
          h('label', { style: 'display:block;margin:8px 0' }, active, ' Active (usable as a fact)'),
          h('div', { class: 'btn-row' }, button('Save note', async () => {
            const r = await api('mydata-note', { id: editId, title: title.value, body: body.value, valid_until: until.value, active: active.checked });
            say(r.ok ? 'Note saved.' : r.msg, r.ok); if (r.ok) reload();
          }, 'btn btn-primary'), button('Clear form', () => fill(null)))),
        h('h3', {}, 'Files'),
        table(['Name', 'Kind', 'Text', ''], (j.files || []).map(x => [x.name, x.kind, x.kind === 'pdf' ? x.text_status : '—',
          button('Delete…', async () => { if (!confirm('Delete "' + x.name + '"?')) return; const r = await api('mydata-file-delete', { id: x.id }); say(r.ok ? 'Deleted.' : r.msg, r.ok); reload(); })])),
        h('div', { class: 'glass panel', style: 'margin:12px 0' }, field('Image (JPG, PNG, WebP) or PDF, up to 10 MB', f),
          button('Upload', async () => {
            if (!f.files[0]) { say('Choose a file first.', false); return; }
            const fd = new FormData(); fd.append('file', f.files[0]);
            const r = await api('mydata-upload', fd); say(r.ok ? 'Uploaded.' : r.msg, r.ok); if (r.ok) reload();
          }, 'btn btn-primary')));
    }],
    music: ['Music', async () => {
      const j = await api('assets'); clear(panel);
      const f = h('input', { type: 'file', accept: '.mp3,.m4a,audio/mpeg,audio/mp4' });
      panel.append(h('p', {}, 'Background music for videos (MP3 or M4A, up to 15 MB). The first track in the list is used.'), field('Music file', f),
        button('Upload', async () => {
          if (!f.files[0]) { say('Choose a file first.', false); return; }
          const fd = new FormData(); fd.append('file', f.files[0]);
          const r = await api('music-upload', fd); say(r.ok ? 'Uploaded.' : r.msg, r.ok); if (r.ok) tabs.music[1]();
        }, 'btn btn-primary'),
        table(['#', 'Kind', 'Name', 'File', 'Added', ''], (j.assets || []).map(a => [String(a.id), a.kind, a.name, a.path, fmt(a.created_at),
          button('Delete…', async () => { if (!confirm('Delete "' + a.name + '"?')) return; const r = await api('asset-delete', { id: a.id }); say(r.ok ? 'Deleted.' : r.msg, r.ok); tabs.music[1](); })])));
    }],
    settings: ['Settings', async () => {
      const [sj, cj] = await Promise.all([api('settings'), api('connections')]); const s = sj.settings || {}; clear(panel);
      const inputs = {};
      const text = (k, label, type) => { const i = h('input', { type: type || 'text', name: k, style: 'width:100%' }); i.value = s[k] ?? ''; inputs[k] = i; return field(label, i); };
      const sel = (k, label, opts) => { const e = h('select', { name: k }, opts.map(o => h('option', { value: o }, o))); e.value = s[k]; inputs[k] = e; return field(label, e); };
      const check = (k, label) => { const i = h('input', { type: 'checkbox', name: k, checked: s[k] !== '0' }); inputs[k] = i; return h('label', { style: 'display:block;margin:6px 0' }, i, ' ' + label); };
      const secret = (k, label) => { const i = h('input', { type: 'password', name: k, autocomplete: 'off', placeholder: s[k + '_set'] ? 'Saved — type a new key to replace it' : 'Not set', style: 'width:100%' }); inputs[k] = i; return field(label, i); };
      const form = h('form', { novalidate: true },
        text('owner_emails', 'Owner email addresses (comma separated, 1 to 5)'),
        text('budget_inr_month', 'Monthly AI budget (INR, 100 to 100000)', 'number'), text('usd_inr', 'USD to INR rate (50 to 150)', 'number'),
        sel('text_provider', 'Text provider', ['claude', 'gemini']), sel('claude_model', 'Claude model', ['claude-opus-5-5', 'claude-sonnet-5-5']), text('gemini_model', 'Gemini text model'),
        sel('image_provider', 'Image provider', ['openai', 'gemini']), text('openai_image_model', 'OpenAI image model'), text('gemini_image_model', 'Gemini image model'),
        sel('voice_provider', 'Voice provider', ['openai', 'gemini']), text('openai_tts_model', 'OpenAI voice model'), text('gemini_tts_model', 'Gemini voice model'),
        sel('default_lang', 'Default language', ['en', 'hi', 'hinglish']), text('brand_line', 'Brand line'), text('contact_line', 'Contact line'),
        h('h3', {}, 'Content sources'), h('p', {}, h('small', {}, 'What the agent may read when it plans a campaign. A command mail can narrow this for one campaign.')),
        check('src_site', 'Website'), check('src_social', 'Old posts (style only)'), check('src_manual', 'My Data'),
        cj.ok ? connectionsCard(cj, () => tabs.settings[1]()) : h('p', {}, cj.msg || 'Could not load connections.'),
        h('p', {}, h('small', {}, 'Platform settings for all customers are in Admin → Marketing.')),
        h('h3', {}, 'API keys (write-only)'), secret('anthropic_key', 'Anthropic key'), secret('openai_key', 'OpenAI key'), secret('gemini_key', 'Gemini key'),
        h('button', { type: 'submit', class: 'btn btn-primary' }, 'Save settings'));
      form.addEventListener('submit', async e => {
        e.preventDefault();
        const data = {}; for (const [k, i] of Object.entries(inputs)) if (i.type === 'checkbox') data[k] = i.checked ? '1' : '0'; else if (!(k.endsWith('_key') && i.value === '')) data[k] = i.value;
        const r = await api('settings', data); say(r.ok ? 'Settings saved.' : r.msg, r.ok); if (r.ok) tabs.settings[1]();
      });
      panel.append(form);
    }],
    activity: ['Activity', async () => {
      const [ev, jobs] = await Promise.all([api('events'), api('jobs?status=failed')]); clear(panel);
      const calls = h('div');
      const loadCalls = async page => {
        const j = await api('ai-calls?page=' + page); clear(calls);
        if (!j.ok) { calls.append(h('p', {}, j.msg || 'Could not load the AI calls.')); return; }
        const pages = Math.max(1, Math.ceil(j.total / j.per_page));
        calls.append(table(['When', 'Task', 'Provider', 'Model', 'Cost (USD)', 'Result'], j.calls.map(c =>
          [fmt(c.at), c.task, c.provider || '—', c.model || '—', Number(c.cost).toFixed(4), Number(c.ok) ? 'ok' : 'error: ' + (c.error || '')])),
          h('div', { class: 'btn-row' }, j.page > 1 ? button('← Newer', () => loadCalls(j.page - 1)) : null,
            h('small', {}, 'Page ' + j.page + ' of ' + pages + ' (' + j.total + ' calls)'), j.page < pages ? button('Older →', () => loadCalls(j.page + 1)) : null));
      };
      panel.append(h('h3', {}, 'Failed jobs'), table(['#', 'Kind', 'Tries', 'Error', 'When', ''], (jobs.jobs || []).map(j =>
        [String(j.id), j.kind, String(j.tries), j.error || '', fmt(j.updated_at), button('Retry', async () => { const r = await api('job-retry', { id: j.id }); say(r.ok ? 'Queued again.' : r.msg, r.ok); tabs.activity[1](); })])),
        h('h3', {}, 'AI calls'), calls,
        h('h3', {}, 'Recent activity'), table(['When', 'Kind', 'Campaign', 'What happened'], (ev.events || []).map(e => [fmt(e.at), e.kind, e.campaign_id ? '#' + e.campaign_id : '', e.text])));
      await loadCalls(1);
    }],
  };

  // ---------- member mode ----------
  const tile = (label, value, note) => h('div', { class: 'glass panel', style: 'padding:12px' }, h('small', {}, label), h('div', { style: 'font-size:1.3em;margin-top:4px' }, value), note ? h('small', {}, note) : null);
  const planText = a => {
    if (!a) return '—';
    const st = { trial: 'Free trial', active: 'Active', expired: 'Expired', none: 'No plan', revoked: 'Revoked' }[a.state] || String(a.state || '—');
    return a.days_left != null && (a.state === 'trial' || a.state === 'active') ? st + ', ' + a.days_left + ' days left' : st;
  };
  const lastMonths = () => { const d = new Date(Date.now() + 19800000), o = []; for (let i = 0; i < 6; i++) { const t = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() - i, 1)); o.push(t.getUTCFullYear() + '-' + String(t.getUTCMonth() + 1).padStart(2, '0')); } return o; };
  const monthName = ym => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+ym.slice(5) - 1] + ' ' + ym.slice(0, 4);
  const drawReport = async (box, month) => {
    const r = await api('report' + (month ? '?month=' + encodeURIComponent(month) : '')); clear(box);
    const months = lastMonths(), shown = r.ok && /^\d{4}-\d{2}$/.test(r.month || '') ? r.month : months[0];
    box.append(h('h3', { style: 'margin-top:0' }, shown === months[0] ? 'Results this month' : 'Results for ' + monthName(shown)));
    if (r.ok) {
      const t = r.totals || {};
      if (!months.includes(shown)) months.push(shown);
      const sel = h('select', { name: 'month' }, months.map(m => h('option', { value: m }, m))); sel.value = shown;
      sel.addEventListener('change', () => drawReport(box, sel.value));
      put(box, field('Month', sel), h('div', { style: 'display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px' },
        [['Posted', t.posted], ['Likes', t.likes], ['Comments', t.comments], ['Views', t.views], ['Reach', t.reach]].map(([l, v]) => tile(l + ': ' + (v ?? 0), ''))));
    } else if (r.need === 'plan') put(box, h('p', {}, 'Monthly reports come with the Pro and Business plans.'), h('a', { href: '/plans.html', class: 'btn btn-ghost' }, 'See plans'));
    else put(box, h('p', {}, r.msg || 'Could not load the report.'));
  };
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const istDay = ts => { const d = new Date((Number(ts) + 19800) * 1000); return d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()] + ' ' + d.getUTCFullYear(); };
  // member: delete the whole workspace (typed name). The final copy is kept 30 days; purchased credits are per account and stay.
  const deleteBlock = name => {
    const typed = h('input', { type: 'text', maxLength: 120, placeholder: name, style: 'width:100%' });
    return h('div', { class: 'glass panel', style: 'margin:16px 0' }, h('h3', {}, 'Delete this workspace'),
      h('p', {}, 'This removes your brand, websites, campaigns, media and My Data. A final copy is kept 30 days, then erased. Purchased credits stay on your account.'),
      field('Type the workspace name (' + name + ') to confirm', typed),
      h('div', { class: 'btn-row' }, button('Delete this workspace', async () => {
        if (typed.value.trim() !== name) { say('The name did not match. Nothing was deleted.', false); return; }
        if (!confirm('Delete the workspace "' + name + '"? This cannot be undone.')) return;
        const r = await api('workspace-delete', { confirm: typed.value });
        if (r.ok) location.reload(); else say(r.msg || 'Could not delete the workspace.', false);
      })));
  };
  const memberTabs = {
    overview: ['Overview', async () => {
      const j = await api('overview'); clear(panel);
      if (!j.ok) { panel.append(h('p', {}, j.msg || 'Could not load your dashboard.')); return; }
      const b = j.business || {}, c = j.connections || {};
      const site = safeLink(b.website);
      const conn = [c.meta ? 'Facebook / Instagram' : null, c.google ? 'YouTube' : null].filter(Boolean);
      readOnly = !!j.read_only;
      if (j.read_only) panel.append(noteBox('Your plan is read-only right now. You can look around, but nothing new can be created.', '#f59e0b', 'rgba(245,158,11,.18)'));
      if (j.admin_viewed_at) panel.append(noteBox('Admin viewed your workspace on ' + istDay(j.admin_viewed_at), '#3b82f6', 'rgba(59,130,246,.15)'));
      panel.append(h('h3', {}, (j.ws && j.ws.name) || b.name || 'Your workspace'),
        h('div', { style: 'display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px' },
          tile('Business', b.name || '—', [b.category, b.country].filter(Boolean).join(' · ')),
          tile('Website', site ? h('a', { href: site, target: '_blank', rel: 'noopener noreferrer' }, site) : '—', b.website_verified ? 'Verified' : 'Not verified yet'),
          tile('Connected accounts', conn.length ? conn.join(', ') : 'None yet'),
          tile('Campaigns', String(j.campaigns ?? 0)), tile('Posts', String(j.posts ?? 0)), tile('Videos', String(j.videos ?? 0)),
          tile('Pending approval', String(j.pending ?? 0)), tile('Posted this month', String(j.posted_month ?? 0)),
          tile('Credits', String(j.credits), j.credits < 0 ? 'Buy credits to continue.' : null), tile('Plan', planText(j.access))));
      const rep = h('div', { class: 'glass panel', style: 'margin:16px 0' }); panel.append(rep);
      await drawReport(rep, '');
      panel.append(deleteBlock((j.ws && j.ws.name) || b.name || ''));
    }],
    campaigns: ['Campaigns', async () => {
      const j = await api('campaigns'); clear(panel);
      if (!j.ok) { put(panel, h('p', {}, j.msg || 'Could not load your campaigns.')); return; }
      const reload = () => memberTabs.campaigns[1]();
      const ta = h('textarea', { rows: 4, maxLength: 4000, disabled: readOnly, style: 'width:100%', placeholder: 'What should the campaign be about? For example: 3 Instagram posts and 1 reel for our Diwali offer, in Hindi and English.' });
      const stateLabel = { working: 'Being made', done: 'Ready', failed: 'Stopped', refused: 'Not accepted', clarify: 'Needs a detail' };
      const stateColor = { working: '#3b82f6', done: '#22c55e', failed: '#ef4444', refused: '#f59e0b', clarify: '#f59e0b' };
      const reqRow = r => [fmt(r.received), h('span', {}, r.subject || '(no subject)', h('br'), h('small', {}, r.source === 'mail' ? 'By mail' : 'From the dashboard')),
        h('span', { class: 'chip', style: 'border-color:' + (stateColor[r.state] || '#94a3b8') }, stateLabel[r.state] || String(r.state)),
        h('span', {}, r.message ? h('div', {}, r.message) : null,
          r.campaign_id ? h('a', { href: '#', on: { click: e => { e.preventDefault(); showCampaign(r.campaign_id, reload); } } }, 'Open campaign #' + r.campaign_id) : null,
          r.state === 'failed' ? retryButtons(r.job_id, r.out_of_credits, reload) : null)];
      put(panel, roNote(), h('h3', {}, 'New campaign'), ta,
        h('div', { class: 'btn-row' }, wbtn('Start campaign', async () => {
          const r = await api('campaign-new', { text: ta.value });
          if (!r.ok) { say(r.msg || 'Could not start the campaign.', false); return; }
          say('Started. You will get the approval mail in a few minutes.', true); await reload();
        }, 'btn btn-primary')),
        h('h3', {}, 'Your requests'), table(['When (IST)', 'Request', 'Status', 'Details'], (j.requests || []).map(reqRow)),
        h('h3', {}, 'Campaigns'), campaignTable(j.campaigns, reload));
    }],
  };
  // ---------- member mode: Brand, Websites, My Data ----------
  let readOnly = false;
  // native append() turns null and arrays into text, so every member panel is filled through put()
  const put = (el, ...kids) => { for (const c of kids.flat(Infinity)) if (c != null && c !== false) el.append(c.nodeType ? c : String(c)); return el; };
  const roNote = () => readOnly ? noteBox('Your plan is read-only right now. You can look around, but nothing new can be created.', '#f59e0b', 'rgba(245,158,11,.18)') : null;
  const wbtn = (label, fn, cls) => { const b = button(label, fn, cls); if (readOnly) b.disabled = true; return b; };
  const fileUrl = (type, id, dl) => BASE + FILE_ROUTE + '?type=' + encodeURIComponent(type) + '&id=' + encodeURIComponent(id) + '&dl=' + (dl ? 1 : 0);
  const FILE_ROUTE = 'mydata-file';
  const mb = n => (n / 1048576).toFixed(1) + ' MB';
  const copyBox = (label, text) => h('div', { style: 'margin:6px 0' }, h('small', {}, label), h('div', { class: 'btn-row' },
    h('code', { style: 'word-break:break-all;user-select:all' }, text),
    button('Copy', async () => { const ok = await copyText(text); say(ok ? 'Copied.' : 'Could not copy. Select the text and copy it by hand.', ok); })));
  const BRAND_TEXT = [['brand_name', 'Brand name (2 to 80)', 80], ['audience', 'Audience (up to 200)', 200], ['tone', 'Tone (up to 80)', 80], ['cta_text', 'Call-to-action text (2 to 80)', 80],
    ['contact_email', 'Contact email', 120], ['whatsapp', 'WhatsApp number', 20]];
  const memberTabs2 = {
    brand: ['Brand', async () => {
      const [j, d] = await Promise.all([api('brand'), api('mydata')]); clear(panel);
      if (!j.ok) { panel.append(h('p', {}, j.msg || 'Could not load your brand.')); return; }
      const b = j.brand || {}, imgs = ((d && d.files) || []).filter(x => x.kind === 'image');
      const inputs = {};
      for (const [k, , max] of BRAND_TEXT) inputs[k] = h('input', { type: 'text', maxLength: max, value: b[k] || '', style: 'width:100%' });
      inputs.brand_desc = h('textarea', { rows: 4, maxLength: 600, style: 'width:100%' }); inputs.brand_desc.value = b.brand_desc || '';
      const def = (c, d2) => /^#[0-9A-Fa-f]{6}$/.test(c || '') ? c : d2;
      const rc = (j.resolved && j.resolved.colors) || []; // this workspace's resolved brand colours
      inputs.brand_color1 = h('input', { type: 'color', value: def(b.brand_color1, def(rc[0], '#000000')) });
      inputs.brand_color2 = h('input', { type: 'color', value: def(b.brand_color2, def(rc[1], '#000000')) });
      inputs.default_lang = h('select', {}, [['en', 'English'], ['hi', 'Hindi'], ['hinglish', 'Hinglish']].map(([v, t]) => h('option', { value: v, selected: (b.default_lang || 'en') === v }, t)));
      inputs.brand_logo = h('select', {}, h('option', { value: '' }, 'No logo'), imgs.map(x => h('option', { value: String(x.id), selected: String(b.brand_logo || '') === String(x.id) }, x.name)));
      const prev = h('div', { class: 'glass panel', style: 'margin:12px 0;display:flex;align-items:center;gap:12px;padding:12px' });
      const drawPreview = () => {
        const c1 = inputs.brand_color1.value, c2 = inputs.brand_color2.value, name = inputs.brand_name.value.trim() || 'Your brand', lid = inputs.brand_logo.value;
        const ini = name.split(/\s+/).slice(0, 2).map(w => w[0] || '').join('').toUpperCase();
        const badge = h('div', { style: 'width:56px;height:56px;border-radius:12px;display:flex;align-items:center;justify-content:center;overflow:hidden;color:#fff;font-weight:700;background:' + c1 + ';border:2px solid ' + c2 },
          lid ? h('img', { src: fileUrl('file', lid, false), alt: '', style: 'max-width:100%;max-height:100%' }) : ini);
        clear(prev).append(badge, h('div', {}, h('strong', {}, name), h('br'), h('span', { style: 'display:inline-block;margin-top:4px;padding:2px 10px;border-radius:999px;color:#fff;background:' + c2 }, inputs.cta_text.value.trim() || 'Your call to action')));
      };
      for (const e of Object.values(inputs)) { e.addEventListener('input', drawPreview); e.addEventListener('change', drawPreview); }
      drawPreview();
      put(panel, roNote(), h('p', {}, 'How your posts and prompts describe your business. Everything here is saved together.'),
        BRAND_TEXT.slice(0, 1).map(([k, l]) => field(l, inputs[k])), field('Description (up to 600)', inputs.brand_desc), BRAND_TEXT.slice(1).map(([k, l]) => field(l, inputs[k])),
        field('Colour 1', inputs.brand_color1), field('Colour 2', inputs.brand_color2), field('Default language', inputs.default_lang),
        field('Logo (pick from your My Data images)', inputs.brand_logo), prev,
        wbtn('Save brand', async () => {
          const data = {}; for (const k of Object.keys(inputs)) data[k] = inputs[k].value;
          const r = await api('brand', data); say(r.ok ? 'Brand saved.' : (r.msg || 'Failed.'), r.ok);
        }, 'btn btn-primary'));
    }],
    websites: ['Websites', async () => {
      const [j, k] = await Promise.all([api('websites'), api('kb')]); clear(panel);
      if (!j.ok) { panel.append(h('p', {}, j.msg || 'Could not load your websites.')); return; }
      const reload = () => memberTabs2.websites[1]();
      put(panel, roNote(), h('p', {}, 'The agent only learns from websites you have proved are yours. Add the meta tag to your home page, or a DNS TXT record, then press Verify.'));
      for (const s of j.sites || []) {
        const st = s.verified_at ? 'Verified via ' + (s.method === 'dns' ? 'DNS' : 'meta tag') : 'Not verified';
        panel.append(h('div', { class: 'glass panel', style: 'margin:8px 0;padding:10px' },
          h('strong', {}, s.origin), ' ', h('span', { class: 'chip' }, s.kind === 'primary' ? 'Primary' : 'Extra'), ' ', h('span', { class: 'chip' }, st),
          s.last_error ? h('p', { class: 'letter-status err' }, s.last_error) : null,
          s.verified_at ? null : [copyBox('Option 1: add this thesunny-verify tag inside the <head> of your home page', s.verify_meta), copyBox('Option 2: add this DNS TXT record', s.verify_txt)],
          h('div', { class: 'btn-row' },
            s.verified_at ? null : wbtn('Verify', async () => { const r = await api('website-verify', { id: s.id }); say(r.ok ? 'Website verified.' : (r.msg || 'Could not verify.'), r.ok); reload(); }, 'btn btn-primary'),
            wbtn('Remove', async () => { if (!confirm('Remove ' + s.origin + '?')) return; const r = await api('website-delete', { id: s.id }); say(r.ok ? 'Removed.' : (r.msg || 'Failed.'), r.ok); reload(); }))));
      }
      if (!(j.sites || []).length) panel.append(h('p', {}, 'No websites yet.'));
      const url = h('input', { type: 'text', maxLength: 200, placeholder: 'https://example.com', style: 'width:100%' });
      const sm = h('input', { type: 'text', maxLength: 300, placeholder: 'https://example.com/sitemap.xml', style: 'width:100%' });
      const urls = h('textarea', { rows: 4, style: 'width:100%', placeholder: 'One product or service link per line' });
      panel.append(h('div', { class: 'glass panel', style: 'margin:12px 0' }, h('h3', {}, 'Add a website'), field('Website address', url), field('Sitemap (optional)', sm), field('Product or service links (optional, one per line)', urls),
        wbtn('Add website', async () => {
          const r = await api('website-add', { url: url.value, sitemap_url: sm.value, urls: urls.value }); say(r.ok ? 'Website added. Now verify it.' : (r.msg || 'Failed.'), r.ok); if (r.ok) reload();
        }, 'btn btn-primary')));
      panel.append(h('h3', {}, 'Knowledge base'), h('p', {}, 'Pages the agent has read from your verified websites.'),
        wbtn('Refresh now', async () => { const r = await api('kb-refresh', {}); say(r.msg || (r.ok ? 'Queued.' : 'Failed.'), r.ok); }, 'btn btn-primary'),
        table(['Page', 'Title', 'Type', 'Fetched'], ((k && k.pages) || []).map(p => [p.url, p.title, p.page_type, fmt(p.fetched_at)])));
    }],
    mydata: ['My Data', async () => {
      const qEl = h('input', { type: 'search', placeholder: 'Search notes and files', style: 'width:100%' });
      const out = h('div');
      const draw = async () => {
        const q = qEl.value.trim(); const j = await api('mydata' + (q ? '?q=' + encodeURIComponent(q) : '')); clear(out);
        if (!j.ok) { out.append(h('p', {}, j.msg || 'Could not load My Data.')); return; }
        const cats = j.categories || ['business'];
        const title = h('input', { type: 'text', maxLength: 120, style: 'width:100%' }), body = h('textarea', { rows: 5, maxLength: 4000, style: 'width:100%' });
        const cat = h('select', {}, cats.map(c => h('option', { value: c }, c)));
        const until = h('input', { type: 'date' }), act = h('input', { type: 'checkbox', checked: true });
        let editId = 0;
        const formTitle = h('h3', {}, 'Add a note');
        const fill = n => { editId = n ? n.id : 0; title.value = n ? n.title : ''; body.value = n ? n.body : ''; if (n && n.category) cat.value = n.category; until.value = n && n.valid_until ? n.valid_until : ''; act.checked = n ? n.active : true; formTitle.textContent = n ? 'Edit note #' + n.id : 'Add a note'; title.focus(); };
        const f = h('input', { type: 'file', accept: '.jpg,.jpeg,.png,.webp,.pdf,.txt,.docx,.mp4,.mov' });
        const del = (type, x) => wbtn('Delete…', async () => { if (!confirm('Delete "' + x.name + '"?')) return; const r = await api('mydata-file-delete', { type, id: x.id }); say(r.ok ? 'Deleted.' : (r.msg || 'Failed.'), r.ok); draw(); });
        const link = (t, href, dl) => h('a', { href, target: dl ? null : '_blank', rel: dl ? null : 'noopener', class: 'btn btn-ghost' }, t);
        const used = j.usage != null && j.cap ? h('p', {}, 'Storage used: ' + mb(j.usage) + ' of ' + mb(j.cap) + '.') : null;
        put(out, used, h('h3', {}, 'Notes'),
          table(['Title', 'Category', 'Valid until', 'Active', ''], (j.notes || []).map(n => [n.title, n.category || '—', n.valid_until ? n.valid_until + (n.expired ? ' (expired)' : '') : 'No end date', n.active ? 'Yes' : 'No',
            h('div', { class: 'btn-row' }, wbtn('Edit', () => fill(n)),
              wbtn('Delete…', async () => { if (!confirm('Delete the note "' + n.title + '"?')) return; const r = await api('mydata-note-delete', { id: n.id }); say(r.ok ? 'Deleted.' : (r.msg || 'Failed.'), r.ok); draw(); }))])),
          h('div', { class: 'glass panel', style: 'margin:12px 0' }, formTitle, field('Title', title), field('Category', cat), field('Note (max 4000 characters)', body), field('Valid until (optional, IST)', until),
            h('label', { style: 'display:block;margin:8px 0' }, act, ' Active (usable as a fact)'),
            h('div', { class: 'btn-row' }, wbtn('Save note', async () => {
              const r = await api('mydata-note', { id: editId, title: title.value, body: body.value, category: cat.value, valid_until: until.value, active: act.checked });
              say(r.ok ? 'Note saved.' : (r.msg || 'Failed.'), r.ok); if (r.ok) draw();
            }, 'btn btn-primary'), button('Clear form', () => fill(null)))),
          h('h3', {}, 'Files'),
          table(['Preview', 'Name', 'Type', 'Text', ''], (j.files || []).map(x => {
            const dt = x.kind === 'image' ? 'image' : (x.doc_type || 'pdf');
            // PDF and DOCX open blank under the file route's CSP sandbox: Download only. TXT opens inline.
            const pv = x.kind === 'image' ? h('img', { src: fileUrl('file', x.id, false), alt: x.name, loading: 'lazy', style: 'max-width:90px;max-height:90px' }) : dt === 'txt' ? link('Open', fileUrl('file', x.id, false), false) : '—';
            return [pv, x.name, dt.toUpperCase(), x.kind === 'image' ? '—' : (x.text_status || '—'), h('div', { class: 'btn-row' }, link('Download', fileUrl('file', x.id, true), true), del('file', x))];
          })),
          h('h3', {}, 'Videos'),
          table(['Preview', 'Name', 'Size', ''], (j.videos || []).map(x => [h('video', { controls: true, preload: 'none', src: fileUrl('video', x.id, false), style: 'max-width:200px' }), x.name, mb(x.bytes),
            h('div', { class: 'btn-row' }, link('Download', fileUrl('video', x.id, true), true), del('video', x))])),
          h('div', { class: 'glass panel', style: 'margin:12px 0' }, field('Upload an image, PDF, TXT, DOCX (up to 10 MB) or video MP4/MOV (up to 50 MB)', f),
            wbtn('Upload', async () => {
              if (!f.files[0]) { say('Choose a file first.', false); return; }
              const fd = new FormData(); fd.append('file', f.files[0]);
              const r = await api('mydata-upload', fd); say(r.ok ? 'Uploaded.' : (r.msg || 'Failed.'), r.ok); if (r.ok) draw();
            }, 'btn btn-primary')));
      };
      clear(panel); let t = 0;
      qEl.addEventListener('input', () => { clearTimeout(t); t = setTimeout(draw, 300); });
      put(panel, roNote(), h('p', {}, 'Your own facts, pictures, documents and videos. Notes and document text are used as facts.'), field('Search', qEl), out);
      await draw();
    }],
  };
  // ---------- member mode: Credits ----------
  const istDate = ts => new Date(ts * 1000).toLocaleDateString('en-GB', { timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', year: 'numeric' });
  const loadCheckout = () => window.Razorpay ? Promise.resolve() : new Promise((ok, bad) => {
    const sc = document.createElement('script'); sc.src = 'https://checkout.razorpay.com/v1/checkout.js'; sc.onload = ok; sc.onerror = bad; document.head.appendChild(sc);
  });
  const buyPack = async (i, reload) => {
    say('Starting secure payment…', true);
    try {
      const o = await api('credits-order', { pack: i });
      if (!o.ok) { say(o.msg || 'Payment could not start.', false); return; }
      await loadCheckout();
      new window.Razorpay({
        key: o.key_id, order_id: o.order_id, amount: o.amount, currency: o.currency, name: 'thesunny.in', description: o.credits + ' credits',
        prefill: { name: o.name, email: o.email }, theme: { color: '#1E6BFF' },
        handler: async r => {
          say('Confirming payment…', true);
          const v = await api('credits-verify', r);
          say(v.msg || (v.ok ? 'Payment received.' : 'Payment could not be confirmed.'), !!v.ok);
          reload();
        },
        modal: { ondismiss: () => say('Payment window closed. Nothing was charged.', false) },
      }).open();
    } catch (e) { say('Payment window could not load. Check your connection and try again.', false); }
  };
  const LIMIT_LABELS = [['mkt_max_brands', 'Brands'], ['mkt_max_websites', 'Websites'], ['mkt_max_social', 'Social profiles'], ['mkt_video_month', 'Videos per month']];
  memberTabs2.credits = ['Credits', async () => {
    const j = await api('credits'); clear(panel);
    if (!j.ok) { panel.append(h('p', {}, j.msg || 'Could not load your credits.')); return; }
    const bal = j.balance || {}, lim = j.limits || {}, st = j.storage || {}, reload = () => memberTabs2.credits[1]();
    const packs = j.online ? (j.packs || []) : [];
    put(panel, roNote(),
      h('div', { style: 'display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px' },
        tile('Total credits', String(bal.total ?? 0), (bal.total ?? 0) < 0 ? 'Buy credits to continue.' : null),
        tile('Monthly credits', String(bal.month ?? 0), j.next_grant_at ? 'Next grant on ' + istDate(j.next_grant_at) : 'No monthly credits on your current plan.'),
        tile('Purchased credits', String(bal.paid ?? 0), 'These never expire.')),
      h('h3', {}, 'Buy credits'),
      packs.length ? h('div', { class: 'btn-row' }, packs.map((p, i) => button(p.credits + ' credits for ₹' + (p.price_paise / 100), () => buyPack(i, reload), 'btn btn-primary')))
        : h('p', {}, 'To buy credits, write to me from the Contact page. ', h('a', { href: '/contact.html?topic=credits' }, 'Open the Contact page')),
      h('h3', {}, 'Your plan: ' + ((j.plan && j.plan.name) || '—')),
      h('ul', {}, LIMIT_LABELS.map(([k, l]) => h('li', {}, l + ': ' + (lim[k] ?? '—'))), h('li', {}, 'Storage: ' + (lim.mkt_storage_mb ?? '—') + ' MB')),
      h('p', {}, 'Storage used: ' + mb(st.used || 0) + ' / ' + mb(st.cap || 0)),
      h('h3', {}, 'Usage (credits)'),
      table(['Month', 'Text', 'Image', 'Video', 'Voice', 'Publishing'], (j.usage || []).map(u => [u.month, String(u.text ?? 0), String(u.image ?? 0), String(u.video ?? 0), String(u.voice ?? 0), String(u.publishing ?? 0)])),
      h('h3', {}, 'Recent activity'),
      table(['When', 'Change', 'Kind', 'Bucket', 'Usage', 'Note'], (j.ledger || []).map(l => [fmt(l.at), (l.delta > 0 ? '+' : '') + l.delta, l.kind || '', l.bucket || '', l.usage || '', l.note || ''])));
  }];
  memberTabs2.connections = ['Connections', async () => {
    const j = await api('connections'); clear(panel);
    if (!j.ok) { panel.append(h('p', {}, j.msg || 'Could not load your connections.')); return; }
    const lim = (j.meta || j.google || {}).limit || {};
    put(panel, roNote(), h('p', {}, 'Connect your own accounts so approved pieces post there for you. Social accounts: ' + (lim.used ?? 0) + ' of ' + (lim.max ?? '—')));
    for (const [p, label] of PLATFORMS) if (j[p]) panel.append(memberConnCard(p, label, j[p], () => memberTabs2.connections[1]()));
  }];
  Object.assign(memberTabs, memberTabs2);
  const onboarding = () => {
    clear(tabsEl); clear(panel); app.hidden = false;
    const name = h('input', { type: 'text', maxLength: 80, required: true, style: 'width:100%' });
    const cat = h('select', { style: 'width:100%' }, h('option', { value: '' }, 'Choose a category'), CATEGORIES.map(c => h('option', { value: c }, c)));
    const country = h('input', { type: 'text', maxLength: 56, value: 'India', style: 'width:100%' });
    const site = h('input', { type: 'text', maxLength: 200, placeholder: 'https://example.com', style: 'width:100%' });
    const form = h('form', { novalidate: true },
      h('h3', {}, 'Set up your business'), h('p', {}, 'Tell the agent about your business. You can add your logo, colours and tone later.'),
      field('Business name', name), field('Category', cat), field('Country', country), field('Website', site),
      h('button', { type: 'submit', class: 'btn btn-primary' }, 'Create my workspace'));
    form.addEventListener('submit', e => {
      e.preventDefault();
      const btn = form.querySelector('button[type=submit]');
      guarded(btn, async () => {
        const r = await api('onboard', { business_name: name.value, category: cat.value, country: country.value, website_url: site.value });
        if (r.ok) location.reload(); else say(r.msg || 'Could not create your workspace.', false);
      });
    });
    panel.append(form);
  };
  const active = member ? memberTabs : tabs;

  const select = key => {
    say('');
    for (const b of tabsEl.children) b.classList.toggle('active', b.dataset.tab === key);
    clear(panel).append(h('p', {}, 'Loading…'));
    Promise.resolve(active[key][1]()).catch(() => { clear(panel).append(h('p', {}, 'Something went wrong. Please reload the page.')); });
  };
  for (const [key, [label]] of Object.entries(active)) tabsEl.append(h('button', { type: 'button', class: 'btn btn-ghost', 'data-tab': key, on: { click: () => select(key) } }, label));

  const memberInit = async () => {
    let me;
    try { const r = await fetch('/api/me', { credentials: 'same-origin' }); me = r.status === 401 ? { ok: false } : await r.json(); } catch { me = { ok: false, net: true }; }
    if (me.net) { app.hidden = false; clear(tabsEl); clear(panel).append(h('p', {}, 'Could not reach thesunny.in. Check your connection and reload.')); return; }
    if (!me.ok) { document.getElementById('mkt-login').hidden = false; return; }
    csrf = me.csrf;
    const w = await api('workspaces');
    if (signedOut) return;
    if (!w.ok) { app.hidden = false; clear(panel).append(h('p', {}, w.msg || 'Could not load your workspaces.')); return; }
    if (!(w.workspaces || []).length) { onboarding(); return; }
    const ov = await api('overview');
    if (signedOut) return;
    if (ov && ov.need === 'onboarding') { onboarding(); return; }
    readOnly = !!(ov && ov.read_only);
    app.hidden = false;
    const hk = String(location.hash || '').replace(/^#/, '');
    const cm = /^connections\?(connected|connect_error)=([a-z_]+)$/.exec(hk);
    if (cm) {
      select('connections');
      history.replaceState(null, '', location.pathname + location.search + '#connections');
      if (cm[1] === 'connected') say('Connected: ' + (cm[2] === 'google' ? 'YouTube' : cm[2] === 'meta' ? 'Facebook / Instagram' : 'your account') + '.', true);
      else say(MEMBER_CONNECT_ERRORS[cm[2]] || 'The connection did not work. Please try again.', false);
      return;
    }
    select(Object.prototype.hasOwnProperty.call(active, hk) ? hk : 'overview');
  };
  if (member) { memberInit(); return; }

  (async () => {
    let me;
    try { me = await (await fetch('/api/admin/me', { credentials: 'same-origin' })).json(); } catch { me = { ok: false }; }
    if (!me.ok) { location.replace('/admin.html'); document.getElementById('mkt-login').hidden = false; return; }
    csrf = me.csrf; app.hidden = false;
    // back from the OAuth redirect: #settings?connected=meta or #settings?connect_error=<code>
    const m = /^#settings\?(connected|connect_error)=([a-z_]+)$/.exec(location.hash);
    if (m) {
      select('settings');
      history.replaceState(null, '', location.pathname + location.search);
      if (m[1] === 'connected') say(m[2] === 'google' ? 'YouTube connected.' : m[2] === 'meta' ? 'Facebook / Instagram connected.' : 'Connected.', true);
      else say(CONNECT_ERRORS[m[2]] || 'The connection did not work. Please try again.', false);
    } else select('overview');
  })();
})();
