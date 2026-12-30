// thesunny.in marketing agent dashboard (owner only). All data is rendered with textContent / DOM building, never HTML strings.
(function () {
  const app = document.getElementById('mkt-app');
  if (!app) return;
  const panel = document.getElementById('mkt-panel'), tabsEl = document.getElementById('mkt-tabs'), flash = document.getElementById('mkt-flash');
  let csrf = '';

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

  const api = async (path, data) => {
    const opt = { method: data ? 'POST' : 'GET', headers: {}, credentials: 'same-origin' };
    if (csrf) opt.headers['X-CSRF'] = csrf;
    if (data instanceof FormData) opt.body = data;
    else if (data) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(data); }
    let r;
    try { r = await fetch('/api/mkt/' + path, opt); } catch { return { ok: false, msg: 'Network error. Please try again.' }; }
    const j = await r.json().catch(() => ({ ok: false, msg: r.status === 413 ? 'File too large.' : 'Bad reply from the server.' }));
    if (r.status === 401) { app.hidden = true; document.getElementById('mkt-login').hidden = false; }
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

  const pieceCard = (p, v, reload) => {
    const m = p.media || {};
    const media = h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;margin:8px 0' });
    if (m.video) media.append(h('video', { src: m.video, controls: true, preload: 'metadata', poster: m.thumb || m.image || false, style: 'max-height:320px;max-width:100%' }));
    else if (m.image) media.append(h('img', { src: m.image, alt: p.format + ' preview', loading: 'lazy', style: 'max-height:320px;max-width:100%' }));
    for (const s of m.slides || []) media.append(h('img', { src: s, alt: 'slide', loading: 'lazy', style: 'max-height:200px' }));
    if (m.yt_thumb) media.append(h('img', { src: m.yt_thumb, alt: 'YouTube thumbnail', loading: 'lazy', style: 'max-height:120px' }));
    const box = h('div', { class: 'glass panel', style: 'margin:10px 0' }, h('h3', {}, '#' + p.index + ' ' + p.format + ' (' + p.platform + ')'), media);
    if (!v.editable) {
      box.append(h('p', { style: 'white-space:pre-wrap' }, p.caption), h('p', {}, p.hashtags), p.slot_at ? h('p', {}, 'Suggested time: ' + fmt(p.slot_at) + ' IST') : null);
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
    panel.append(button('← Back', back), h('h2', {}, c.name + ' (#' + c.id + ')'),
      h('p', {}, 'Status: ' + c.status + ' · language: ' + c.language + ' · platforms: ' + (c.platforms || '—') + ' · AI spend: $' + Number(c.budget_used).toFixed(2)),
      c.objective ? h('p', {}, 'Objective: ' + c.objective) : null);
    const reload = () => showCampaign(id, back);
    for (const v of j.versions) {
      const sec = h('div', { style: 'margin:16px 0' }, h('h3', {}, 'Version ' + v.n + ' — ' + v.status),
        v.summary ? h('p', {}, v.summary) : null, v.note ? h('p', {}, 'Note: ' + v.note) : null,
        h('p', {}, 'Sent: ' + fmt(v.sent_at) + (v.decided_at ? ' · decided: ' + fmt(v.decided_at) : '')),
        h('p', {}, h('a', { href: '/api/mkt/pack?version=' + encodeURIComponent(v.id), class: 'btn btn-ghost' }, 'Download pack (zip)')));
      if (v.editable) {
        const note = h('input', { type: 'text', maxLength: 2000, placeholder: 'Note (required for changes)', style: 'width:100%' });
        sec.append(field('Decision note', note), h('div', { class: 'btn-row' },
          button('Approve…', () => decide(v.id, 'approve', note, reload), 'btn btn-primary'),
          button('Request changes…', () => decide(v.id, 'changes', note, reload)),
          button('Reject…', () => decide(v.id, 'reject', note, reload))));
      }
      for (const p of v.pieces) sec.append(pieceCard(p, v, reload));
      panel.append(sec);
    }
  };

  const campaignList = (status) => async () => {
    const j = await api('campaigns' + (status ? '?status=' + status : ''));
    clear(panel);
    const open = r => button('Open', () => showCampaign(r.id, campaignList(status)));
    panel.append(table(['#', 'Name', 'Status', 'Version', 'Pieces', 'Created', ''], (j.campaigns || []).map(r =>
      [String(r.id), r.name, r.status, 'v' + r.current_version + ' (' + (r.version_status || '—') + ')', String(r.pieces), fmt(r.created_at), open(r)])));
  };

  // ---------- tabs ----------
  const tabs = {
    overview: ['Overview', async () => {
      const o = await api('overview'); clear(panel);
      const items = [['Campaigns', o.campaigns], ['Pieces', o.pieces], ['Videos', o.videos], ['Pending approval', o.pending], ['Approved', o.approved], ['Failed jobs', o.failed_jobs],
        ['AI spend this month (USD)', Number(o.spend_usd_month).toFixed(2)], ['Budget left (USD)', Number(o.budget_left_usd).toFixed(2)]];
      panel.append(h('p', {}, 'Nothing is published in Phase 1. Approved content is kept here for you to download and post yourself.'),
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
      const s = (await api('settings')).settings || {}; clear(panel);
      const inputs = {};
      const text = (k, label, type) => { const i = h('input', { type: type || 'text', name: k, style: 'width:100%' }); i.value = s[k] ?? ''; inputs[k] = i; return field(label, i); };
      const sel = (k, label, opts) => { const e = h('select', { name: k }, opts.map(o => h('option', { value: o }, o))); e.value = s[k]; inputs[k] = e; return field(label, e); };
      const secret = (k, label) => { const i = h('input', { type: 'password', name: k, autocomplete: 'off', placeholder: s[k + '_set'] ? 'Saved — type a new key to replace it' : 'Not set', style: 'width:100%' }); inputs[k] = i; return field(label, i); };
      const form = h('form', { novalidate: true },
        text('owner_emails', 'Owner email addresses (comma separated, 1 to 5)'),
        text('budget_inr_month', 'Monthly AI budget (INR, 100 to 100000)', 'number'), text('usd_inr', 'USD to INR rate (50 to 150)', 'number'),
        sel('text_provider', 'Text provider', ['claude', 'gemini']), sel('claude_model', 'Claude model', ['claude-opus-5-5', 'claude-sonnet-5-5']), text('gemini_model', 'Gemini text model'),
        sel('image_provider', 'Image provider', ['openai', 'gemini']), text('openai_image_model', 'OpenAI image model'), text('gemini_image_model', 'Gemini image model'),
        sel('voice_provider', 'Voice provider', ['openai', 'gemini']), text('openai_tts_model', 'OpenAI voice model'), text('gemini_tts_model', 'Gemini voice model'),
        sel('default_lang', 'Default language', ['en', 'hi', 'hinglish']), text('brand_line', 'Brand line'), text('contact_line', 'Contact line'),
        h('h3', {}, 'API keys (write-only)'), secret('anthropic_key', 'Anthropic key'), secret('openai_key', 'OpenAI key'), secret('gemini_key', 'Gemini key'),
        h('button', { type: 'submit', class: 'btn btn-primary' }, 'Save settings'));
      form.addEventListener('submit', async e => {
        e.preventDefault();
        const data = {}; for (const [k, i] of Object.entries(inputs)) if (!(k.endsWith('_key') && i.value === '')) data[k] = i.value;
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

  const select = key => {
    say('');
    for (const b of tabsEl.children) b.classList.toggle('active', b.dataset.tab === key);
    clear(panel).append(h('p', {}, 'Loading…'));
    Promise.resolve(tabs[key][1]()).catch(() => { clear(panel).append(h('p', {}, 'Something went wrong. Please reload the page.')); });
  };
  for (const [key, [label]] of Object.entries(tabs)) tabsEl.append(h('button', { type: 'button', class: 'btn btn-ghost', 'data-tab': key, on: { click: () => select(key) } }, label));

  (async () => {
    let me;
    try { me = await (await fetch('/api/admin/me', { credentials: 'same-origin' })).json(); } catch { me = { ok: false }; }
    if (!me.ok) { location.replace('/admin.html'); document.getElementById('mkt-login').hidden = false; return; }
    csrf = me.csrf; app.hidden = false; select('overview');
  })();
})();
