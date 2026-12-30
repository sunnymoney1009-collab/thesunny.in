// Task 7 (M5): member Connections tab, publication results and monthly report. Same strict fake DOM as mkt_member_ui.test.js.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'site', 'js', 'mkt.js'), 'utf8');
const PENDING = 'Posting to your own Facebook and Instagram opens after Meta approves thesunny.in. Until then, approved pieces are ready to post by hand.';

class Text { constructor(d) { this.nodeType = 3; this.data = d; this.parentNode = null; } }
class El {
  constructor(tag) {
    this.nodeType = 1; this.tagName = tag.toUpperCase(); this.childNodes = []; this.parentNode = null; this.attrs = {}; this.listeners = {};
    this.className = ''; this.value = ''; this.type = ''; this.checked = false; this.selected = false; this.disabled = false; this.hidden = false; this.dataset = {}; this.classList = { toggle: () => {} };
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

const plat = (over = {}) => ({ connected: false, label: '', picture: '', expires_at: 0, last_ok: 0, last_error: '', granted: [], missing: [], review: 'pending', limit: { used: 0, max: 3 }, app_ready: true, ...over });
const CONN = (m = {}, g = {}) => ({ ok: true, meta: { ...plat(), pages: [], page_id: '', ...m }, google: plat(g) });
const campaign = rows => ({ ok: true, campaign: { id: 5, name: 'Camp', status: 'approved', language: 'en', platforms: 'instagram', publish_status: 'posted' },
  versions: [{ id: 9, n: 1, status: 'approved', editable: false, pieces: [{ id: 1, index: 1, format: 'image', platform: 'instagram', caption: 'Hi', hashtags: '', media: {}, flags: [], pub_rows: rows }] }] });

const run = async ({ hash = '', routes = {}, tab, readOnly = false, clicks = [] } = {}) => {
  const els = {}; const calls = []; const confirms = []; const state = { href: '', replaced: null };
  for (const id of ['mkt-app', 'mkt-panel', 'mkt-tabs', 'mkt-flash', 'mkt-login']) els[id] = new El('div');
  els['mkt-app'].dataset.mode = 'member';
  const document = { getElementById: id => els[id] || null, createElement: t => new El(t), body: new El('body') };
  const canned = { '/api/me': { ok: true, csrf: 'tok' }, workspaces: { ok: true, workspaces: [{ id: 1, name: 'Acme' }] },
    overview: { ok: true, ws: { id: 1, name: 'Acme' }, business: {}, connections: {}, access: { state: 'active' }, read_only: readOnly, credits: 5 }, ...routes };
  const fetch = async (url, opt) => {
    const p = String(url).split('?')[0]; const key = p === '/api/me' ? p : p.replace('/api/mkt/my/', '');
    calls.push({ key, url: String(url), body: opt && opt.body ? JSON.parse(opt.body) : null });
    return { status: 200, json: async () => canned[key] || { ok: false, msg: 'unexpected ' + key } };
  };
  const location = { reload() {}, replace() {}, hash, pathname: '/marketing-agent/dashboard/', search: '', set href(v) { state.href = v; } };
  const history = { replaceState: (a, b, u) => { state.replaced = u; } };
  const ctx = { document, fetch, navigator: {}, window: { isSecureContext: false }, location, history, confirm: m => { confirms.push(m); return true; }, FormData: class {}, setTimeout, clearTimeout, console, URL, encodeURIComponent };
  vm.createContext(ctx); vm.runInContext(SRC, ctx);
  const tick = async () => { for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r)); };
  await tick();
  const all = () => { const a = []; els['mkt-panel'].walk(n => a.push(n)); return a; };
  if (tab) { const b = els['mkt-tabs'].children.find(x => x.attrs['data-tab'] === tab); b.listeners.click[0](); await tick(); }
  for (const label of clicks) { all().find(n => n.tagName === 'BUTTON' && n.textContent === label).listeners.click[0](); await tick(); }
  return { confirms, all: all(), text: els['mkt-panel'].textContent, flash: els['mkt-flash'].textContent, calls, state, tabs: els['mkt-tabs'].children.map(x => x.attrs['data-tab']) };
};
const btn = (o, label) => o.all.filter(n => n.tagName === 'BUTTON' && n.textContent === label);

test('connections_pending_disables_connect', async () => {
  const o = await run({ hash: '#connections', routes: { connections: CONN() } });
  assert.ok(o.tabs.includes('connections'));
  assert.match(o.text, /Facebook & Instagram/); assert.match(o.text, /YouTube/);
  assert.ok(o.text.includes(PENDING), 'exact pending text');
  const cb = btn(o, 'Connect'); assert.equal(cb.length, 2); assert.ok(cb.every(b => b.disabled));
  assert.match(o.text, /Social accounts: 0 of 3/); assert.match(o.text, /Not connected/);
  assert.doesNotMatch(o.text, /null|undefined|\[object/);
});

test('connections_approved_connect_posts_oauth_start_and_redirects', async () => {
  const o = await run({ hash: '#connections', routes: { connections: CONN({ review: 'approved' }), 'oauth-start': { ok: true, url: 'https://www.facebook.com/dialog' } }, clicks: ['Connect'] });
  const c = o.calls.find(x => x.key === 'oauth-start'); assert.deepEqual(c.body, { p: 'meta' });
  assert.equal(o.state.href, 'https://www.facebook.com/dialog');
});

test('connections_shows_missing_permissions', async () => {
  const o = await run({ hash: '#connections', routes: { connections: CONN({ connected: true, label: 'My Page', review: 'approved', expires_at: 1798761600, granted: ['pages_show_list'], missing: ['pages_manage_posts'], last_error: 'token bad',
    pages: [{ id: '1', name: 'A' }, { id: '2', name: 'B' }], page_id: '2' }, { connected: true, label: 'Chan', review: 'approved', expires_at: 0 }) } });
  assert.match(o.text, /✓ See your Pages/); assert.match(o.text, /✗ Post to your Page/);
  assert.match(o.text, /Login renews by/); assert.match(o.text, /Does not expire/); assert.match(o.text, /token bad/); assert.match(o.text, /Connected/);
  assert.equal(btn(o, 'Reconnect').length, 2); assert.equal(btn(o, 'Disconnect…').length, 2);
  const sel = o.all.filter(n => n.tagName === 'SELECT'); assert.equal(sel.length, 1); assert.equal(sel[0].value, '2');
});

test('connections_hash_connected_notice', async () => {
  const o = await run({ hash: '#connections?connected=meta', routes: { connections: CONN() } });
  assert.match(o.flash, /Connected/); assert.ok(o.tabs.includes('connections'));
  assert.ok(o.text.includes('Social accounts'), 'connections tab selected');
  assert.equal(o.state.replaced, '/marketing-agent/dashboard/#connections');
  const e = await run({ hash: '#connections?connect_error=bad_state', routes: { connections: CONN() } });
  assert.match(e.flash, /expired|again/i); assert.equal(e.state.replaced, '/marketing-agent/dashboard/#connections');
});

test('connections_read_only_disables_buttons', async () => {
  const o = await run({ hash: '#connections', readOnly: true, routes: { connections: CONN({ connected: true, review: 'approved', pages: [{ id: '1', name: 'A' }, { id: '2', name: 'B' }] }) } });
  assert.ok(o.all.filter(n => n.tagName === 'BUTTON' && ['Reconnect', 'Disconnect…', 'Use this Page'].includes(n.textContent)).every(b => b.disabled));
});

test('campaign_pub_rows_show_insights_and_retry', async () => {
  const rows = [
    { id: 1, target: 'ig_image', status: 'posted', note: '', permalink: 'https://instagram.com/p/x', error: '', posted_at: 1798761600, likes: 12, comments: 3, views: null, reach: 400 },
    { id: 2, target: 'fb_photo', status: 'failed', note: 'May have posted. Check first.', permalink: '', error: 'x', posted_at: 0, maybe: true, likes: null, comments: null, views: null, reach: null },
    { id: 3, target: 'yt_upload', status: 'skipped', note: 'YouTube daily limit, retries after 13:30 IST', permalink: '', error: '', posted_at: 0, likes: null, comments: null, views: null, reach: null },
    { id: 4, target: 'fb_photo', status: 'skipped', note: 'Not connected', not_connected: true, permalink: '', error: '', posted_at: 0, likes: null, comments: null, views: null, reach: null }];
  const o = await run({ tab: 'campaigns', routes: { campaigns: { ok: true, campaigns: [{ id: 5, name: 'Camp', status: 'approved', current_version: 1, version_status: 'approved', pieces: 1, created_at: 1 }], requests: [] }, campaign: campaign(rows) }, clicks: ['Open'] });
  assert.match(o.text, /Likes: 12/); assert.match(o.text, /Comments: 3/); assert.match(o.text, /Reach: 400/); assert.doesNotMatch(o.text, /Views:/);
  assert.match(o.text, /YouTube daily limit, retries after 13:30 IST/);
  const link = o.all.find(n => n.tagName === 'A' && n.attrs.rel); assert.match(link.attrs.rel, /noopener/);
  assert.equal(btn(o, 'Retry').length, 2, 'failed and not-connected skipped rows retry; other skips stay final');
});

test('campaign_retry_confirms_when_may_have_posted', async () => {
  const rows = [{ id: 2, target: 'fb_photo', status: 'failed', note: 'May have posted. Check first.', permalink: '', error: '', posted_at: 0, likes: null, comments: null, views: null, reach: null }];
  const o = await run({ tab: 'campaigns', routes: { campaigns: { ok: true, campaigns: [{ id: 5, name: 'Camp', status: 'approved', current_version: 1, pieces: 1, created_at: 1 }], requests: [] }, campaign: campaign(rows), 'pub-retry': { ok: true } }, clicks: ['Open', 'Retry'] });
  assert.ok(o.calls.some(c => c.key === 'pub-retry' && c.body.id === 2));
  assert.equal(o.confirms.length, 1); assert.match(o.confirms[0], /may already be posted/);
});

test('report_needs_plan_line', async () => {
  const o = await run({ routes: { report: { ok: false, need: 'plan', msg: 'x' } } });
  assert.match(o.text, /Monthly reports come with the Pro and Business plans\./);
  const a = o.all.find(n => n.tagName === 'A' && n.attrs.href === '/plans.html'); assert.ok(a);
});

const thisMonth = () => { const d = new Date(Date.now() + 19800000); return d.getUTCFullYear() + '-' + String(d.getUTCMonth() + 1).padStart(2, '0'); };
test('report_shows_totals_and_month_picker', async () => {
  const o = await run({ routes: { report: { ok: true, month: thisMonth(), totals: { posted: 4, likes: 10, comments: 2, views: 0, reach: 300 }, by_platform: { facebook: { posted: 4 } } } } });
  assert.match(o.text, /Results this month/); assert.match(o.text, /Posted: 4/); assert.match(o.text, /Reach: 300/);
  const sel = o.all.find(n => n.tagName === 'SELECT'); assert.equal(sel.children.length, 6);
});

test('report_other_month_heading_and_select', async () => {
  const o = await run({ routes: { report: { ok: true, month: '2025-03', totals: { posted: 1 } } } });
  assert.match(o.text, /Results for Mar 2025/); assert.doesNotMatch(o.text, /Results this month/);
  const sel = o.all.find(n => n.tagName === 'SELECT'); assert.equal(sel.value, '2025-03');
  assert.ok(sel.children.some(c => c.attrs.value === '2025-03' || c.value === '2025-03'), 'the shown month is an option');
});

test('connections_never_connected_hides_permissions', async () => {
  const o = await run({ hash: '#connections', routes: { connections: CONN({ review: 'approved', missing: ['pages_manage_posts', 'pages_show_list'] }, { review: 'approved', missing: ['https://www.googleapis.com/auth/youtube.upload'] }) } });
  assert.doesNotMatch(o.text, /✗/); assert.doesNotMatch(o.text, /Post to your Page/);
  assert.match(o.text, /Not connected/);
});

test('campaign_member_retry_cancel_disabled_when_read_only', async () => {
  const rows = [
    { id: 2, target: 'fb_photo', status: 'failed', note: '', permalink: '', error: 'x', posted_at: 0, likes: null, comments: null, views: null, reach: null },
    { id: 3, target: 'ig_image', status: 'queued', note: '', permalink: '', error: '', posted_at: 0, likes: null, comments: null, views: null, reach: null }];
  const routes = { campaigns: { ok: true, campaigns: [{ id: 5, name: 'Camp', status: 'approved', current_version: 1, pieces: 1, created_at: 1 }], requests: [] }, campaign: campaign(rows), 'pub-cancel': { ok: true } };
  const ro = await run({ tab: 'campaigns', readOnly: true, routes, clicks: ['Open'] });
  assert.equal(btn(ro, 'Retry').length, 1); assert.equal(btn(ro, 'Cancel').length, 1);
  assert.ok([...btn(ro, 'Retry'), ...btn(ro, 'Cancel')].every(b => b.disabled), 'read-only disables Retry and Cancel');
  const o = await run({ tab: 'campaigns', routes, clicks: ['Open', 'Cancel'] });
  assert.ok(!btn(o, 'Retry')[0].disabled);
  assert.ok(o.calls.some(c => c.key === 'pub-cancel' && c.body.id === 3), 'Cancel posts to the member pub-cancel route');
});

test('connections_member_error_wording', async () => {
  const cases = { no_credentials: /not set up yet/, exchange_failed: /did not accept the login. Please try again/, read_only: /read-only/, limit: /connected accounts/ };
  for (const [code, re] of Object.entries(cases)) {
    const e = await run({ hash: '#connections?connect_error=' + code, routes: { connections: CONN() } });
    assert.match(e.flash, re, code); assert.doesNotMatch(e.flash, /App ID|Client ID/, code);
  }
});
