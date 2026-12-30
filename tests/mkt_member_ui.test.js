// Render smoke test: runs site/js/mkt.js in member mode against a strict fake DOM.
// The fake append() throws on arrays, null, undefined and non-node objects (native append would turn them into text).
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'site', 'js', 'mkt.js'), 'utf8');

class Text { constructor(d) { this.nodeType = 3; this.data = d; this.parentNode = null; } }
class El {
  constructor(tag) {
    this.nodeType = 1; this.tagName = tag.toUpperCase(); this.childNodes = []; this.parentNode = null; this.attrs = {}; this.listeners = {};
    this.className = ''; this.value = ''; this.type = ''; this.checked = false; this.selected = false; this.disabled = false; this.hidden = false; this.dataset = {};
    this.classList = { toggle: () => {} };
  }
  get firstChild() { return this.childNodes[0] || null; }
  get children() { return this.childNodes.filter(c => c.nodeType === 1); }
  set textContent(t) { this.childNodes = [new Text(String(t))]; }
  get textContent() { return this.childNodes.map(c => c.nodeType === 3 ? c.data : c.textContent).join(''); }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  addEventListener(ev, fn) { (this.listeners[ev] = this.listeners[ev] || []).push(fn); }
  append(...kids) {
    for (const c of kids) {
      if (typeof c === 'string') this.childNodes.push(new Text(c));
      else if (c && typeof c === 'object' && (c.nodeType === 1 || c.nodeType === 3)) { c.parentNode = this; this.childNodes.push(c); }
      else throw new Error('append() got a non-node: ' + (Array.isArray(c) ? 'array' : String(c)));
    }
  }
  removeChild(c) { this.childNodes.splice(this.childNodes.indexOf(c), 1); return c; }
  remove() {} select() {} focus() {}
  walk(fn) { fn(this); for (const c of this.childNodes) c.nodeType === 1 ? c.walk(fn) : fn(c); }
}

const CREDITS = () => ({ ok: true, balance: { total: 150, month: 100, paid: 50 }, next_grant_at: 1798761600, plan: { name: 'Free trial', paid: false },
  limits: { mkt_credits_month: 100, mkt_max_brands: 1, mkt_max_websites: 2, mkt_max_social: 3, mkt_video_month: 2, mkt_storage_mb: 500, mkt_yt_per_day: 1, mkt_analytics: 0 },
  usage: [{ month: '2026-12', text: 5, image: 4, video: 20, voice: 0, publishing: 1 }],
  ledger: [{ at: 1798761600, delta: 100, kind: 'grant', bucket: 'month', usage: null, note: 'Monthly grant' }, { at: 1798761700, delta: -2, kind: 'spend', bucket: 'month', usage: 'image', note: '' }],
  storage: { used: 1048576, cap: 524288000 }, packs: [], online: false });

const run = async (readOnly, over = {}, opts = {}) => {
  const els = {};
  for (const id of ['mkt-app', 'mkt-panel', 'mkt-tabs', 'mkt-flash', 'mkt-login']) els[id] = new El('div');
  els['mkt-app'].dataset.mode = 'member'; els['mkt-login'].hidden = true; els['mkt-app'].hidden = true;
  const document = { getElementById: id => els[id] || null, createElement: t => new El(t), body: new El('body') };
  const canned = {
    '/api/me': { ok: true, csrf: 'tok' },
    workspaces: { ok: true, workspaces: [{ id: 1, name: 'Acme' }] },
    overview: { ok: true, ws: { id: 1, name: 'Acme' }, business: {}, connections: {}, access: { state: 'active' }, read_only: readOnly, credits: 150 },
    brand: { ok: true, brand: { brand_name: 'Acme Co', brand_desc: 'We sell things', audience: 'Everyone', tone: 'Warm', cta_text: 'Shop now', contact_email: 'a@b.in', whatsapp: '+91 99999', brand_color1: '#112233', brand_color2: '#445566', default_lang: 'en', brand_logo: '7' }, resolved: {} },
    websites: { ok: true, max: 2, sites: [{ id: 1, origin: 'https://acme.example', kind: 'primary', verified_at: null, method: null, last_error: '', verify_meta: '<meta name="thesunny-verify" content="abc">', verify_txt: 'thesunny-verify=abc' }] },
    kb: { ok: true, pages: [] },
    mydata: { ok: true, usage: 1048576, cap: 524288000, categories: ['product', 'faq'],
      notes: [{ id: 1, title: 'N1', body: 'b', category: 'faq', valid_until: null, active: true }],
      files: [{ id: 7, kind: 'image', doc_type: null, name: 'logo.png', bytes: 10, text_status: 'none' }, { id: 8, kind: 'pdf', doc_type: 'docx', name: 'a.docx', bytes: 10, text_status: 'done' },
        { id: 9, kind: 'pdf', doc_type: 'pdf', name: 'b.pdf', bytes: 10, text_status: 'done' }, { id: 10, kind: 'pdf', doc_type: 'txt', name: 'c.txt', bytes: 10, text_status: 'done' }],
      videos: [{ id: 3, name: 'v.mp4', bytes: 1000 }] },
    credits: CREDITS(),
  };
  Object.assign(canned, over);
  const fetch = async (url, o) => {
    const p = String(url).split('?')[0];
    if (opts.calls) opts.calls.push({ url: String(url), body: o && o.body });
    const key = p === '/api/me' ? p : p.replace('/api/mkt/my/', '');
    if (opts.throwMe && key === '/api/me') throw new Error('offline');
    return { status: (opts.status || {})[key] || 200, json: async () => canned[key] || { ok: false, msg: 'unexpected ' + key } };
  };
  const ctx = { document, fetch, navigator: {}, window: { isSecureContext: false }, location: { reload() {}, replace() {}, hash: '' }, history: {}, confirm: () => true,
    FormData: class {}, setTimeout, clearTimeout, console, URL, encodeURIComponent };
  vm.createContext(ctx);
  vm.runInContext(SRC, ctx);
  const tick = async () => { for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r)); };
  await tick();
  const out = {};
  for (const b of els['mkt-tabs'].children) {
    const key = b.attrs['data-tab'];
    b.listeners.click[0](); await tick();
    const all = []; els['mkt-panel'].walk(n => all.push(n));
    out[key] = { all, text: els['mkt-panel'].textContent };
  }
  out.flash = els['mkt-flash'].textContent;
  out.els = els;
  return out;
};

const inputs = (all, f) => all.filter(n => n.tagName === 'INPUT' && f(n));
const colorInputs = all => inputs(all, n => n.type === 'color' || n.attrs.type === 'color');

test('member Brand, Websites and My Data tabs render real inputs and no stray text', async () => {
  const o = await run(false);
  for (const k of ['overview', 'brand', 'websites', 'mydata']) {
    assert.ok(o[k], k + ' tab built');
    assert.doesNotMatch(o[k].text, /null|undefined|\[object/, k + ' text: ' + o[k].text.slice(0, 200));
  }
  const b = o.brand.all;
  for (const v of ['Acme Co', 'Shop now', 'a@b.in']) assert.ok(inputs(b, n => n.value === v).length, 'input with value ' + v);
  assert.equal(colorInputs(b).length, 2);
  assert.ok(b.some(n => n.tagName === 'SELECT'), 'language select');
  const w = o.websites.all;
  assert.ok(w.some(n => n.tagName === 'BUTTON' && n.textContent === 'Verify'));
  assert.match(o.websites.text, /thesunny-verify=abc/);
  const m = o.mydata.all;
  assert.ok(m.some(n => n.tagName === 'VIDEO' && n.attrs.preload === 'none' || n.preload === 'none'), 'video preload none');
  assert.ok(m.some(n => n.tagName === 'IMG'), 'image thumbnail');
  assert.ok(m.some(n => n.tagName === 'INPUT' && (n.attrs.accept || n.accept || '').includes('.docx')), 'upload accepts docx');
});

test('read-only member: write buttons are disabled, Clear form is not', async () => {
  const o = await run(true);
  for (const [k, labels] of [['brand', ['Save brand']], ['websites', ['Verify', 'Remove', 'Add website', 'Refresh now']], ['mydata', ['Save note', 'Upload', 'Edit', 'Delete…']]]) {
    for (const l of labels) {
      const bs = o[k].all.filter(n => n.tagName === 'BUTTON' && n.textContent === l);
      assert.ok(bs.length, k + ' has ' + l);
      assert.ok(bs.every(n => n.disabled), k + ' ' + l + ' disabled');
    }
    assert.match(o[k].text, /read-only/);
  }
  assert.ok(o.mydata.all.filter(n => n.tagName === 'BUTTON' && n.textContent === 'Clear form').every(n => !n.disabled));
});

test('Brand colour pickers default to the resolved brand colours, not the owner palette', async () => {
  const o = await run(false, { brand: { ok: true, brand: { brand_name: 'Acme Co' }, resolved: { colors: ['#AA1100', '#00BB22', '#555555'] } } });
  assert.deepEqual(colorInputs(o.brand.all).map(n => n.value), ['#AA1100', '#00BB22']);
});

test('My Data: PDF and DOCX offer Download only; TXT keeps Open (the sandboxed PDF view is blank)', async () => {
  const o = await run(false);
  const rows = o.mydata.all.filter(n => n.tagName === 'TR');
  const row = name => rows.find(r => r.childNodes.some(td => td.textContent === name));
  const links = r => { const a = []; r.walk(n => { if (n.tagName === 'A') a.push(n.textContent + ' ' + n.attrs.href); }); return a; };
  for (const [name, id] of [['a.docx', 8], ['b.pdf', 9]]) {
    const l = links(row(name));
    assert.ok(!l.some(x => x.startsWith('Open')), name + ' has no Open: ' + l);
    assert.ok(l.some(x => x.startsWith('Download') && x.includes('id=' + id) && x.endsWith('dl=1')), name + ' Download');
  }
  assert.ok(links(row('c.txt')).some(x => x.startsWith('Open') && x.endsWith('dl=0')), 'txt Open');
});

test('Credits tab: balance split, next grant, usage month, contact line without packs', async () => {
  const o = await run(false);
  assert.ok(o.credits, 'credits tab built');
  const t = o.credits.text;
  assert.match(t, /Monthly credits/); assert.match(t, /Purchased credits/); assert.match(t, /2027/); assert.match(t, /2026-12/);
  assert.match(t, /To buy credits, write to me from the Contact page./);
  assert.ok(!o.credits.all.some(n => n.tagName === 'BUTTON' && /credits for/.test(n.textContent)), 'no Buy button');
  assert.ok(o.credits.all.some(n => n.tagName === 'A' && n.attrs.href === '/contact.html?topic=credits'));
  assert.doesNotMatch(t, /null|undefined|\[object/);
  assert.match(o.overview.text, /150/);
});

test('Credits tab: one Buy button per pack when online, enabled for read-only members', async () => {
  for (const ro of [false, true]) {
    const c = CREDITS(); c.online = true; c.packs = [{ credits: 1000, price_paise: 19900 }];
    const o = await run(ro, { credits: c });
    const bs = o.credits.all.filter(n => n.tagName === 'BUTTON' && n.textContent === '1000 credits for ₹199');
    assert.equal(bs.length, 1); assert.ok(!bs[0].disabled, 'buy enabled, readOnly=' + ro);
    assert.doesNotMatch(o.credits.text, /write to me from the Contact page/);
  }
});

test('Credits tab: null next grant and empty ledger render without null', async () => {
  const c = CREDITS(); c.next_grant_at = null; c.ledger = [];
  const o = await run(false, { credits: c });
  assert.doesNotMatch(o.credits.text, /null|undefined|\[object/);
  assert.match(o.credits.text, /No monthly credits on your current plan./);
});

test('Overview credits tile shows the negative number and Buy credits note', async () => {
  const o = await run(false, { overview: { ok: true, ws: { id: 1, name: 'Acme' }, business: {}, connections: {}, access: { state: 'active' }, read_only: false, credits: -5 } });
  assert.match(o.overview.text, /-5/); assert.match(o.overview.text, /Buy credits to continue./);
});

// ---------- M4: Campaigns tab ----------
const REQS = [
  { id: 1, subject: 'Diwali <b>offer</b>', received: 1798761600, source: 'dashboard', campaign_id: null, state: 'working', message: '' },
  { id: 2, subject: 'Big sale', received: 1798761500, source: 'mail', campaign_id: null, state: 'failed', message: 'Out of credits. Buy credits to continue.', job_id: 41, out_of_credits: true },
  { id: 3, subject: 'Reel idea', received: 1798761400, source: 'mail', campaign_id: null, state: 'failed', message: 'The image service timed out.', job_id: 42, out_of_credits: false },
  { id: 4, subject: '<img src=x onerror=alert(1)>', received: 1798761300, source: 'mail', campaign_id: null, state: 'refused', message: 'We could not confirm the sender of this mail.' },
  { id: 5, subject: 'Done one', received: 1798761200, source: 'dashboard', campaign_id: 9, state: 'done', message: '' }];
const CAMP = () => ({ ok: true, campaign: { id: 9, name: 'Diwali', status: 'pending', language: 'en', platforms: 'instagram', objective: 'Sell', publish_status: null, current_version: 1 },
  versions: [{ id: 77, n: 1, status: 'sent', editable: true, summary: 'S', note: '', sources: [], sent_at: 1798761600, decided_at: null,
    pieces: [{ id: 3, index: 1, format: 'ig_image', platform: 'instagram', caption: 'Cap', hashtags: '#a', flags: [], media: {}, pub_rows: [], slot_at: null }] }], stopped: [] });

// session: a recording fake so tests can click and inspect POSTs
const session = async (over = {}, readOnly = false) => {
  const posts = [];
  const gate = over.__gate; delete over.__gate;
  const hash = over.__hash || ''; delete over.__hash;
  const els = {};
  for (const id of ['mkt-app', 'mkt-panel', 'mkt-tabs', 'mkt-flash', 'mkt-login']) els[id] = new El('div');
  els['mkt-app'].dataset.mode = 'member';
  const document = { getElementById: id => els[id] || null, createElement: t => new El(t), body: new El('body') };
  const canned = { '/api/me': { ok: true, csrf: 'tok' }, workspaces: { ok: true, workspaces: [{ id: 1, name: 'Acme' }] },
    overview: { ok: true, ws: { id: 1, name: 'Acme' }, business: {}, connections: {}, access: { state: 'active' }, read_only: readOnly, credits: 150 },
    campaigns: { ok: true, campaigns: [{ id: 9, name: 'Diwali', status: 'pending', current_version: 1, version_status: 'sent', pieces: 3, created_at: 1798761600, publish_status: null }], requests: REQS },
    campaign: CAMP(), credits: CREDITS(), 'campaign-new': { ok: true, mail_id: 5 }, decide: { ok: true, message: 'Approved.' }, 'job-retry': { ok: true } };
  Object.assign(canned, over);
  const fetch = async (url, opt) => {
    const p = String(url).split('?')[0];
    const key = p === '/api/me' ? p : p.replace('/api/mkt/my/', '');
    if (opt && opt.method === 'POST') { posts.push({ url: p, body: JSON.parse(opt.body) }); if (gate && key === 'campaign-new') await gate; }
    return { status: 200, json: async () => canned[key] || { ok: false, msg: 'unexpected ' + key } };
  };
  const ctx = { document, fetch, navigator: {}, window: { isSecureContext: false }, location: { reload() {}, replace() {}, hash }, history: {}, confirm: () => true,
    FormData: class {}, setTimeout, clearTimeout, console, URL, encodeURIComponent };
  vm.createContext(ctx); vm.runInContext(SRC, ctx);
  const tick = async () => { for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r)); };
  await tick();
  const all = () => { const a = []; els['mkt-panel'].walk(n => a.push(n)); return a; };
  const open = async key => { els['mkt-tabs'].children.find(b => b.attrs['data-tab'] === key).listeners.click[0](); await tick(); };
  const btn = label => all().find(n => n.tagName === 'BUTTON' && n.textContent === label);
  const click = async label => { btn(label).listeners.click[0](); await tick(); };
  return { els, posts, all, open, btn, click, tick, text: () => els['mkt-panel'].textContent, flash: () => els['mkt-flash'].textContent };
};

test('member campaigns tab posts a new campaign once', async () => {
  let release; const gate = new Promise(r => { release = r; });
  const s = await session({ __gate: gate });
  assert.deepEqual(Object.keys(s.els['mkt-tabs'].children.reduce((a, b) => (a[b.attrs['data-tab']] = 1, a), {})).slice(0, 2), ['overview', 'campaigns']);
  await s.open('campaigns');
  const ta = s.all().find(n => n.tagName === 'TEXTAREA');
  assert.equal(ta.maxLength ?? ta.attrs.maxLength, 4000);
  assert.match(ta.placeholder ?? ta.attrs.placeholder, /^What should the campaign be about\? For example: 3 Instagram posts and 1 reel for our Diwali offer, in Hindi and English\.$/);
  ta.value = 'Three posts for our Diwali offer please';
  const b = s.btn('Start campaign');
  b.listeners.click[0](); b.listeners.click[0]();
  await s.tick();
  assert.ok(b.disabled, 'disabled while waiting');
  assert.equal(s.posts.length, 1);
  release(); await s.tick();
  assert.equal(s.posts.length, 1);
  assert.equal(s.posts[0].url, '/api/mkt/my/campaign-new');
  assert.deepEqual(s.posts[0].body, { text: 'Three posts for our Diwali offer please' });
  assert.equal(s.flash(), 'Started. You will get the approval mail in a few minutes.');
});

test('member campaigns tab shows requests with state labels and the campaign list', async () => {
  const s = await session(); await s.open('campaigns');
  const t = s.text();
  for (const l of ['Your requests', 'Being made', 'Ready', 'Stopped', 'Not accepted', 'Diwali']) assert.ok(t.includes(l), l);
  assert.doesNotMatch(t, /null|undefined|\[object/);
});

test('member request out of credits shows Buy credits', async () => {
  const s = await session(); await s.open('campaigns');
  const bs = s.all().filter(n => n.tagName === 'BUTTON' && n.textContent === 'Buy credits');
  assert.equal(bs.length, 1);
  bs[0].listeners.click[0](); await s.tick();
  assert.match(s.text(), /Monthly credits/);
});

test('member failed request shows Retry', async () => {
  const s = await session(); await s.open('campaigns');
  const rs = s.all().filter(n => n.tagName === 'BUTTON' && n.textContent === 'Retry');
  assert.equal(rs.length, 2);
  rs[1].listeners.click[0](); await s.tick();
  assert.deepEqual(s.posts.filter(p => p.url.endsWith('job-retry')).map(p => p.body), [{ id: 42 }]);
});

test('member refused request shows reason; subject is text, not HTML', async () => {
  const s = await session(); await s.open('campaigns');
  assert.match(s.text(), /We could not confirm the sender of this mail\./);
  assert.ok(s.text().includes('<img src=x onerror=alert(1)>'));
  assert.ok(!s.all().some(n => n.tagName === 'IMG'));
});

test('member campaign view hides owner controls', async () => {
  const s = await session(); await s.open('campaigns');
  await s.click('Open');
  const t = s.text();
  assert.match(t, /Diwali \(#9\)/);
  assert.doesNotMatch(t, /AI spend/);
  assert.ok(!s.btn('Save') && !s.all().some(n => n.tagName === 'BUTTON' && /Regenerate/.test(n.textContent)), 'no piece edit controls');
  assert.ok(!s.all().some(n => n.tagName === 'TEXTAREA'), 'no caption editor');
  assert.ok(s.all().some(n => n.tagName === 'A' && n.attrs.href === '/api/mkt/my/pack?version=77'));
  await s.click('Approve…');
  assert.deepEqual(s.posts.map(p => [p.url, p.body.version_id, p.body.action]), [['/api/mkt/my/decide', 77, 'approve']]);
});

test('member campaign view lists stopped jobs with Retry / Buy credits', async () => {
  const c = CAMP(); c.stopped = [{ job_id: 50, kind: 'render_piece', error: 'Out of credits', out_of_credits: true }, { job_id: 51, kind: 'render_piece', error: 'Timed out', out_of_credits: false }];
  const s = await session({ campaign: c }); await s.open('campaigns'); await s.click('Open');
  assert.match(s.text(), /Timed out/);
  assert.ok(s.btn('Buy credits')); s.all().filter(n => n.tagName === 'BUTTON' && n.textContent === 'Retry')[1].listeners.click[0](); await s.tick();
  assert.deepEqual(s.posts.map(p => p.body), [{ id: 51 }]);
});

test('member read-only disables new campaign', async () => {
  const s = await session({}, true); await s.open('campaigns');
  assert.ok(s.btn('Start campaign').disabled);
  assert.ok(s.all().find(n => n.tagName === 'TEXTAREA').disabled);
  assert.match(s.text(), /read-only/);
});

test('Overview credits tile shows the number, never Coming soon', async () => {
  const s = await session(); assert.doesNotMatch(s.text(), /Coming soon/); assert.match(s.text(), /150/);
});

test('member request in clarify state shows Needs a detail and the message', async () => {
  const msg = 'The agent needs one more detail; we mailed you the question. Start a new campaign with that detail added.';
  const reqs = REQS.concat([{ id: 6, subject: 'Vague', received: 1798761100, source: 'mail', campaign_id: null, state: 'clarify', message: msg }]);
  const s = await session({ campaigns: { ok: true, campaigns: [], requests: reqs } }); await s.open('campaigns');
  const t = s.text();
  assert.ok(t.includes('Needs a detail') && t.includes(msg));
});

test('member dashboard opens the tab named by the URL hash, else overview', async () => {
  for (const [hash, want] of [['#campaigns', 'Your requests'], ['#credits', 'Monthly grant'], ['#nonsense', 'Pending approval'], ['', 'Pending approval']]) {
    const s = await session({ __hash: hash });
    assert.ok(s.text().includes(want), hash + ' -> ' + want);
  }
});

test('network error on /api/me shows the connection message, not the login note', async () => {
  const o = await run(false, {}, { throwMe: true });
  assert.equal(o.els['mkt-login'].hidden, true, 'login note stays hidden');
  assert.match(o.els['mkt-panel'].textContent, /Could not reach thesunny\.in\. Check your connection and reload\./);
  assert.equal(o.els['mkt-app'].hidden, false);
});

test('overview 409 need=onboarding shows the onboarding form', async () => {
  const o = await run(false, { overview: { ok: false, need: 'onboarding' } }, { status: { overview: 409 } });
  assert.match(o.els['mkt-panel'].textContent, /Set up your business/);
  assert.equal(o.els['mkt-app'].hidden, false);
});

test('a 401 after the app is shown hides the app and shows only the login note', async () => {
  const o = await run(false, { brand: { ok: false, msg: 'Please sign in.' } }, { status: { brand: 401 } });
  assert.equal(o.els['mkt-app'].hidden, true);
  assert.equal(o.els['mkt-login'].hidden, false);
});

test('mkt.js category list equals MKT_CATEGORIES in mkt_member.php', () => {
  const php = fs.readFileSync(path.join(__dirname, '..', 'api', 'lib', 'mkt_member.php'), 'utf8');
  const parse = t => [...t.matchAll(/'([^']*)'/g)].map(m => m[1]);
  const p = parse(php.match(/const MKT_CATEGORIES = \[([^\]]*)\]/)[1]);
  const j = parse(SRC.match(/const CATEGORIES = \[([^\]]*)\]/)[1]);
  assert.ok(p.length > 5);
  assert.deepEqual(j, p);
});

test('desk card: expired marketing access links to the dashboard, not the plans page', () => {
  const d = fs.readFileSync(path.join(__dirname, '..', 'site', 'js', 'desk.js'), 'utf8');
  const a = d.indexOf('const openHref'), b = d.indexOf('const renderSoftware');
  assert.ok(a > 0 && b > a);
  const esc = x => String(x);
  const ctx = { esc }; vm.createContext(ctx);
  const cardAction = vm.runInContext('(()=>{' + d.slice(a, b) + ';return cardAction;})()', ctx);
  const html = cardAction({ slug: 'marketing-agent', sso: false, open_url: '/marketing-agent/dashboard/', access: { state: 'expired' } });
  assert.match(html, /href="\/marketing-agent\/dashboard\/"/);
  assert.doesNotMatch(html, /plans\.html/);
  assert.match(cardAction({ slug: 'x', host: 'x.y', access: { state: 'expired' } }), /plans\.html/);
});

test('member overview shows the admin-viewed notice in IST, and nothing when null', async () => {
  const on = await run(false, { overview: { ok: true, ws: { id: 1, name: 'Acme' }, business: {}, connections: {}, access: { state: 'active' }, read_only: false, credits: 1, admin_viewed_at: 1798624800 } });
  assert.match(on.overview.text, /Admin viewed your workspace on 30 Dec 2026/);
  // 2026-12-30 20:00 UTC is already 31 Dec in IST
  const late = await run(false, { overview: { ok: true, ws: { id: 1, name: 'Acme' }, business: {}, connections: {}, access: { state: 'active' }, read_only: false, credits: 1, admin_viewed_at: 1798660800 } });
  assert.match(late.overview.text, /Admin viewed your workspace on 31 Dec 2026/);
  const off = await run(false, { overview: { ok: true, ws: { id: 1, name: 'Acme' }, business: {}, connections: {}, access: { state: 'active' }, read_only: false, credits: 1, admin_viewed_at: null } });
  assert.doesNotMatch(off.overview.text, /Admin viewed/);
});

test('member Delete this workspace posts workspace-delete only when the typed name matches', async () => {
  const calls = [];
  const o = await run(false, {}, { calls });
  assert.match(o.overview.text, /final copy is kept 30 days/); assert.match(o.overview.text, /Purchased credits stay on your account/);
  const btn = o.overview.all.find(n => n.tagName === 'BUTTON' && n.textContent === 'Delete this workspace');
  const input = o.overview.all.filter(n => n.tagName === 'INPUT').pop();
  assert.ok(btn && input);
  const before = calls.length;
  input.value = 'acme'; await btn.listeners.click[0](); for (let i = 0; i < 10; i++) await new Promise(r => setImmediate(r));
  assert.equal(calls.filter(c => c.url.includes('workspace-delete')).length, 0);
  assert.match(o.els['mkt-flash'].textContent, /did not match/);
  input.value = ' Acme '; await btn.listeners.click[0](); for (let i = 0; i < 10; i++) await new Promise(r => setImmediate(r));
  const p = calls.slice(before).filter(c => c.url.includes('workspace-delete'));
  assert.equal(p.length, 1); assert.equal(JSON.parse(p[0].body).confirm.trim(), 'Acme');
});

test('a 401 during member init shows only the login note, not the app', async () => {
  const o = await run(false, {}, { status: { workspaces: 401 } });
  assert.equal(o.els['mkt-app'].hidden, true);
  assert.equal(o.els['mkt-login'].hidden, false);
  const o2 = await run(false, {}, { status: { overview: 401 } });
  assert.equal(o2.els['mkt-app'].hidden, true); assert.equal(o2.els['mkt-login'].hidden, false);
});

test('owner Settings no longer render the Platform block and point to Admin -> Marketing', async () => {
  const els = {};
  for (const id of ['mkt-app', 'mkt-panel', 'mkt-tabs', 'mkt-flash', 'mkt-login']) els[id] = new El('div');
  els['mkt-login'].hidden = true; els['mkt-app'].hidden = true;
  const document = { getElementById: id => els[id] || null, createElement: t => new El(t), body: new El('body') };
  const canned = { '/api/admin/me': { ok: true, csrf: 't' }, settings: { ok: true, settings: { mkt_meta_review: 'pending', mkt_yt_units_day: '10000' } }, connections: { ok: false, msg: 'n/a' }, status: { ok: false } };
  const fetch = async url => { const p = String(url).split('?')[0]; const k = p.replace('/api/mkt/', ''); return { status: 200, json: async () => canned[p] || canned[k] || { ok: true, events: [], jobs: [], campaigns: [] } }; };
  const ctx = { document, fetch, navigator: {}, window: { isSecureContext: false }, location: { reload() {}, replace() {}, hash: '' }, history: {}, confirm: () => true, FormData: class {}, setTimeout, clearTimeout, console, URL, encodeURIComponent };
  vm.createContext(ctx); vm.runInContext(SRC, ctx);
  const tick = async () => { for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r)); };
  await tick();
  els['mkt-tabs'].children.find(b => b.attrs['data-tab'] === 'settings').listeners.click[0](); await tick();
  const all = []; els['mkt-panel'].walk(n => all.push(n));
  const text = els['mkt-panel'].textContent;
  assert.match(text, /Platform settings for all customers are in Admin → Marketing[.]/);
  assert.doesNotMatch(text, /Platform [(]all customers[)]/);
  for (const k of ['mkt_meta_review', 'mkt_google_review', 'mkt_yt_units_day', 'mkt_yt_owner_share', 'mkt_meta_insight_scopes'])
    assert.ok(!all.some(n => n.tagName === 'INPUT' && n.name === k) && !all.some(n => n.tagName === 'SELECT' && n.name === k), k);
});

test('desk: expired marketing card button says Open (read-only) →, other cards keep Upgrade →', () => {
  const d = fs.readFileSync(path.join(__dirname, '..', 'site', 'js', 'desk.js'), 'utf8');
  const a = d.indexOf('const openHref'), b = d.indexOf('const renderSoftware');
  const ctx = { esc: x => String(x) }; vm.createContext(ctx);
  const cardAction = vm.runInContext('(()=>{' + d.slice(a, b) + ';return cardAction;})()', ctx);
  const html = cardAction({ slug: 'marketing-agent', sso: false, open_url: '/marketing-agent/dashboard/', access: { state: 'expired' } });
  assert.match(html, /Open [(]read-only[)] →/); assert.doesNotMatch(html, /Upgrade/);
  assert.match(cardAction({ slug: 'x', host: 'x.y', access: { state: 'expired' } }), /Upgrade →/);
});
