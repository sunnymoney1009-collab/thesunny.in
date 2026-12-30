// Approval page script: passes the workspace (w) through, only when the link has one.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'site', 'js', 'mkt-act.js'), 'utf8');

const run = async search => {
  const mk = () => ({ textContent: '', hidden: true, disabled: false, listeners: {}, firstChild: { textContent: '' }, value: '', addEventListener(e, f) { this.listeners[e] = f; } });
  const els = { '#mkt-act': mk(), '#mkt-msg': mk(), '#mkt-sum': mk(), '#mkt-form': mk(), '#mkt-go': mk(), '#mkt-note': mk(), '#mkt-note-l': mk() };
  const calls = [];
  const fetch = async (url, opt) => { calls.push({ url: String(url), opt }); return { json: async () => ({ ok: true, state: 'ready', action: 'approve', campaign: 'C', version: 1, pieces: 2, message: 'm' }) }; };
  const ctx = { document: { querySelector: s => els[s] || null }, location: { search }, fetch, URLSearchParams, encodeURIComponent, JSON, console };
  vm.createContext(ctx); vm.runInContext(SRC, ctx);
  for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r));
  els['#mkt-go'].listeners.click(); for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r));
  return calls;
};

test('act page sends the workspace', async () => {
  const c = await run('?w=3&t=abc');
  assert.match(c[0].url, /w=3&t=abc/);
  assert.deepEqual(Object.keys(JSON.parse(c[1].opt.body)).sort(), ['note', 't', 'w']);
  const b = JSON.parse(c[1].opt.body); assert.strictEqual(b.w, '3'); assert.strictEqual(b.t, 'abc');
});
test('act page passes no w when the link has none', async () => {
  const c = await run('?t=abc');
  assert.strictEqual(c[0].url, '/api/mkt/act?t=abc');
  assert.ok(!('w' in JSON.parse(c[1].opt.body)));
});
