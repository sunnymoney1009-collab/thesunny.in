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

const run = async (readOnly, over = {}) => {
  const els = {};
  for (const id of ['mkt-app', 'mkt-panel', 'mkt-tabs', 'mkt-flash', 'mkt-login']) els[id] = new El('div');
  els['mkt-app'].dataset.mode = 'member';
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
  const fetch = async url => {
    const p = String(url).split('?')[0];
    const key = p === '/api/me' ? p : p.replace('/api/mkt/my/', '');
    return { status: 200, json: async () => canned[key] || { ok: false, msg: 'unexpected ' + key } };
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
