// vm smoke test for the admin Marketing tab (site/js/admin.js) with a stubbed DOM and fetch.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'site', 'js', 'admin.js'), 'utf8');

const WS = (o) => Object.assign({ w: 3, name: 'Acme Co', status: 'active', user_id: 9, email: 'a@b.in', plan: 'Pro', credits: 120, storage_mb: 4.5, websites: 2, websites_verified: 1,
  meta: { connected: true, last_error: '' }, google: { connected: false, last_error: 'token expired' }, campaigns: 7, pending: 2, published: 5, last_error: 'boom', ai_inr_month: 12.5, deleted_at: null, stats: true }, o || {});

const stub = () => {
  const e = { hidden: false, textContent: '', className: '', style: {}, dataset: {}, listeners: {}, disabled: false, innerHTML: '', value: '', checked: false,
    classList: { toggle() {}, add() {}, remove() {} }, addEventListener(ev, fn) { (this.listeners[ev] = this.listeners[ev] || []).push(fn); },
    querySelector: () => null, querySelectorAll: () => [], reset() {} };
  return e;
};

const run = async (opts = {}) => {
  const posts = [], gets = [], els = {}, panel = stub();
  let html = '', btns = null;
  Object.defineProperty(panel, 'innerHTML', { get: () => html, set: v => { html = v; btns = null; } });
  const q = sel => sel === '#admin-panel' ? panel : (els[sel] = els[sel] || stub());
  // buttons in the rendered panel html: [data-mk="x" data-w="n"] and [data-c="n"]
  panel.querySelectorAll = sel => {
    const am = /\[(data-[a-z]+)\]/.exec(sel); if (!am) return [];
    const attr = am[1], out = [];
    if (btns && btns[attr]) return btns[attr];
    for (const m of panel.innerHTML.matchAll(/<button[^>]*>/g)) {
      const t = m[0], mm = new RegExp(attr + '="([^"]*)"').exec(t); if (!mm) continue;
      const b = stub(); b.dataset = {}; for (const a of t.matchAll(/data-([a-z]+)="([^"]*)"/g)) b.dataset[a[1]] = a[2]; out.push(b);
    }
    btns = btns || {}; btns[attr] = out;
    return out;
  };
  const tabBtns = ['users', 'marketing', 'logins'].map(t => { const b = stub(); b.dataset.tab = t; return b; });
  const document = { querySelector: q, querySelectorAll: s => s.includes('[data-tab]') ? tabBtns : [], createElement: () => stub() };
  const canned = Object.assign({
    me: { ok: true, csrf: 'tok' }, users: { ok: true, users: [] }, plans: { ok: true, plans: [], demos: [] }, settings: { ok: true, settings: {} },
    'mkt-workspaces': { ok: true, workspaces: [WS(), WS({ w: 4, name: 'Bad Co', status: 'suspended', stats: false, error: 'Could not read this workspace.', campaigns: null, pending: null, published: null, websites: null, storage_mb: null })] },
    'mkt-platform': { ok: true, settings: { mkt_meta_review: 'pending', mkt_google_review: 'pending', mkt_yt_units_day: '10000', mkt_yt_owner_share: '2', mkt_meta_insight_scopes: '0' } },
    'mkt-ws-errors': { ok: true, errors: [{ source: 'job', what: 'publish', at: 1798761600, error: 'failed once' }] },
    'mkt-content-open': { ok: true, campaigns: [{ id: 11, name: 'Diwali', status: 'sent', current_version: 1, pieces: 2, created_at: 1798761600 }] },
    'mkt-content-campaign': { ok: true, campaign: { id: 11, name: 'Diwali', status: 'sent' }, versions: [{ n: 1, status: 'sent', summary: 'S', pieces: [{ platform: 'ig', format: 'image', hook: 'H', caption: 'C', hashtags: '#a', cta: 'Buy', status: 'draft' }] }] },
    'mkt-ws-status': { ok: true }, 'mkt-ws-delete': { ok: true },
  }, opts.canned || {});
  const fetch = async (url, o) => {
    const key = String(url).replace('/api/admin/', '').split('?')[0];
    (o && o.method === 'POST' ? posts : gets).push({ key, url: String(url), body: o && o.body ? Object.fromEntries(o.body) : null });
    return { status: 200, json: async () => canned[key] || { ok: true } };
  };
  const answers = opts.prompts || [];
  const ctx = { document, fetch, URLSearchParams, FormData: class {}, confirm: () => (opts.confirm === undefined ? true : opts.confirm), prompt: () => answers.shift(), console, encodeURIComponent,
    setTimeout, clearTimeout, location: { reload() {} }, Number, String };
  vm.createContext(ctx);
  vm.runInContext(SRC, ctx);
  const tick = async () => { for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r)); };
  await tick();
  const mk = tabBtns.find(b => b.dataset.tab === 'marketing');
  mk.onclick(); await tick();
  const click = async (action, w) => {
    const b = panel.querySelectorAll('[data-mk]').find(x => x.dataset.mk === action && x.dataset.w === String(w));
    assert.ok(b, 'button ' + action);
    for (const fn of b.listeners.click) await fn(); await tick();
  };
  return { panel, posts, gets, click, tick, q, ctx };
};

test('Marketing tab renders a row per workspace with counts, errors and platform block', async () => {
  const o = await run();
  const h = o.panel.innerHTML;
  assert.match(h, /Acme Co/); assert.match(h, /Bad Co/);
  assert.match(h, /<td>7<\/td><td>2<\/td><td>5<\/td>/, 'campaigns, pending, published');
  assert.match(h, /Could not read this workspace\./);
  assert.match(h, /Suspend/); assert.match(h, /Reactivate/);
  for (const t of ['Credits', 'Errors', 'Open content', 'Delete…', 'Platform (all customers)', 'mkt_yt_units_day']) assert.ok(h.includes(t), t);
  assert.doesNotMatch(h, /undefined|\[object|null/);
  assert.ok(o.gets.some(g => g.url.includes('mkt-workspaces?state=')));
});

test('Suspend and Reactivate post mkt-ws-status', async () => {
  const o = await run();
  await o.click('status', 3);
  const p = o.posts.find(x => x.key === 'mkt-ws-status');
  assert.deepEqual(p.body, { w: '3', status: 'suspended' });
  await o.click('status', 4);
  assert.deepEqual(o.posts.filter(x => x.key === 'mkt-ws-status')[1].body, { w: '4', status: 'active' });
});

test('Delete asks confirm() then prompt(); a different name posts nothing', async () => {
  const bad = await run({ prompts: ['acme co'] });
  await bad.click('delete', 3);
  assert.equal(bad.posts.filter(x => x.key === 'mkt-ws-delete').length, 0);
  assert.match(bad.q('#admin-msg').textContent, /did not match/);
  const no = await run({ confirm: false, prompts: ['Acme Co'] });
  await no.click('delete', 3);
  assert.equal(no.posts.filter(x => x.key === 'mkt-ws-delete').length, 0);
  const ok = await run({ prompts: ['  Acme Co '] });
  await ok.click('delete', 3);
  const p = ok.posts.find(x => x.key === 'mkt-ws-delete');
  assert.ok(p); assert.equal(p.body.w, '3'); assert.equal(p.body.confirm.trim(), 'Acme Co');
});

test('Open content posts nothing when the reason is under 10 characters; a good reason opens a read-only view', async () => {
  const short = await run({ prompts: ['too short'] });
  await short.click('content', 3);
  assert.equal(short.posts.filter(x => x.key === 'mkt-content-open').length, 0);
  assert.match(short.q('#admin-msg').textContent, /10 to 180/);
  const o = await run({ prompts: ['Customer asked support to look'] });
  await o.click('content', 3);
  const p = o.posts.find(x => x.key === 'mkt-content-open');
  assert.deepEqual(p.body, { w: '3', reason: 'Customer asked support to look' });
  assert.match(o.panel.innerHTML, /Diwali/); assert.match(o.panel.innerHTML, /Read-only/);
  assert.doesNotMatch(o.panel.innerHTML, /Approve|Download|Edit/);
});

test('Errors action reads mkt-ws-errors and shows the rows', async () => {
  const o = await run();
  await o.click('errors', 3);
  assert.ok(o.gets.some(g => g.url.includes('mkt-ws-errors?w=3')));
  assert.match(o.panel.innerHTML, /failed once/);
});

test('Platform block saves the five keys through mkt-platform', async () => {
  const o = await run();
  const form = o.q('#mk-platform');
  Object.assign(form, { mkt_meta_review: { value: 'approved' }, mkt_google_review: { value: 'pending' }, mkt_yt_units_day: { value: '20000' }, mkt_yt_owner_share: { value: '3' }, mkt_meta_insight_scopes: { checked: true } });
  form.querySelector = () => stub();
  for (const fn of form.listeners.submit) await fn({ preventDefault() {} });
  await o.tick();
  const p = o.posts.find(x => x.key === 'mkt-platform');
  assert.deepEqual(p.body, { mkt_meta_review: 'approved', mkt_google_review: 'pending', mkt_yt_units_day: '20000', mkt_yt_owner_share: '3', mkt_meta_insight_scopes: '1' });
});

test('A failed mkt-platform load renders no platform form and posts nothing', async () => {
  const o = await run({ canned: { 'mkt-platform': { ok: false, msg: 'Platform settings unavailable.' } } });
  assert.doesNotMatch(o.panel.innerHTML, /mk-platform/);
  assert.match(o.panel.innerHTML, /Acme Co/, 'the workspace list still renders');
  assert.equal(o.q('#admin-msg').textContent, 'Platform settings unavailable.');
  assert.match(o.q('#admin-msg').className, /err/);
  assert.equal(o.posts.length, 0);
});

test('the Marketing tab stays out of the project-admin allow list', () => {
  assert.match(SRC, /const allow = padmin \? \['projects', 'users', 'tickets'\] : null/);
});
