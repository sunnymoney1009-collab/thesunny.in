// Live two-member isolation check for the AI Marketing Agent (spec 6.11, run once before launch).
//   E2E_BASE=<site url> E2E_A_EMAIL=.. E2E_A_PASS=.. E2E_B_EMAIL=.. E2E_B_PASS=.. node tests/e2e-mkt.js
// Logs in two real test members, reads each one's workspace, campaigns and My Data, then as A asks for B's workspace
// (and B's campaign, My Data file and site ids) and expects 404 on every request. One write is tried with B's ws
// (a brand POST) and B's brand is checked to be unchanged. Nothing is created; no campaign is started.
// Logins are read from the environment only. Exit codes: 0 all PASS, 1 any FAIL, 2 missing variables (no network used).
const REQUIRED = ['E2E_A_EMAIL', 'E2E_A_PASS', 'E2E_B_EMAIL', 'E2E_B_PASS'];
const USAGE = 'usage: E2E_BASE=<url, default https://thesunny.in> E2E_A_EMAIL= E2E_A_PASS= E2E_B_EMAIL= E2E_B_PASS= node tests/e2e-mkt.js';

// Pure: the 404 checks A must get for B's ids. a and b are {ws, campaign_id, file_id, site_id}; a missing id skips its check.
function crossChecks(a, b) {
  const w = '?ws=' + encodeURIComponent(b.ws);
  const q = (p, extra = '') => '/api/mkt/my/' + p + w + extra;
  const has = v => v !== null && v !== undefined && v !== '';
  const list = [
    { name: "B's overview", method: 'GET', path: q('overview'), expect: 404 },
    { name: "B's campaigns", method: 'GET', path: q('campaigns'), expect: 404 },
    { name: "B's My Data list", method: 'GET', path: q('mydata'), expect: 404 },
    { name: "B's websites", method: 'GET', path: q('websites'), expect: 404 },
    { name: "B's brand", method: 'GET', path: q('brand'), expect: 404 },
    { name: "write to B's brand", method: 'POST', path: q('brand'), body: { tagline: 'isolation-check' }, expect: 404 },
  ];
  if (has(b.campaign_id)) list.push({ name: "B's first campaign", method: 'GET', path: q('campaign', '&id=' + encodeURIComponent(b.campaign_id)), expect: 404 });
  if (has(b.file_id)) list.push({ name: "B's first My Data file", method: 'GET', path: q('mydata-file', '&type=file&id=' + encodeURIComponent(b.file_id)), expect: 404 });
  if (has(b.site_id)) list.push({ name: "B's first site (delete)", method: 'POST', path: q('website-delete'), body: { id: b.site_id }, expect: 404 });
  return list;
}

// Pure: the checks crossChecks leaves out because B has no such item (each is reported as a SKIP line, never silently).
function skippedChecks(b) {
  const has = v => v !== null && v !== undefined && v !== '';
  const out = [];
  if (!has(b.campaign_id)) out.push({ name: "B's first campaign", line: "SKIP B's first campaign (B has no campaign)" });
  if (!has(b.file_id)) out.push({ name: "B's first My Data file", line: "SKIP B's first My Data file (B has no My Data file)" });
  if (!has(b.site_id)) out.push({ name: "B's first site (delete)", line: "SKIP B's first site (delete) (B has no website)" });
  return out;
}
function summaryLine(fails, skipped) {
  if (fails) return fails + ' check(s) FAILED' + (skipped ? ', ' + skipped + ' skipped' : '');
  return 'all checks passed' + (skipped ? ', ' + skipped + ' skipped' : '');
}

async function login(base, email, password) {
  const r = await fetch(base + '/api/login', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ email, password }) });
  const j = await r.json().catch(() => ({}));
  if (!j.ok) throw new Error('login failed (HTTP ' + r.status + ')');
  const cookie = r.headers.getSetCookie().map(c => c.split(';')[0]).join('; ');
  let csrf = j.csrf;
  if (!csrf) { const me = await (await fetch(base + '/api/me', { headers: { Cookie: cookie } })).json(); csrf = me.csrf; }
  if (!csrf) throw new Error('no csrf token');
  return { cookie, csrf };
}
async function call(base, s, method, p, body) {
  const headers = { Cookie: s.cookie };
  if (method === 'POST') { headers['X-CSRF'] = s.csrf; headers['Content-Type'] = 'application/json'; }
  const r = await fetch(base + p, { method, headers, body: method === 'POST' ? JSON.stringify(body || {}) : undefined, redirect: 'manual' });
  let j = null; try { j = await r.json(); } catch (_) { /* not JSON */ }
  return { status: r.status, json: j };
}

// A member's own view: workspace id and the first campaign, My Data file and site ids (null when there is none).
async function overviewOf(base, s) {
  const ws = (await call(base, s, 'GET', '/api/mkt/my/workspaces')).json;
  const first = ws && ws.workspaces && ws.workspaces[0];
  if (!first) throw new Error('member has no workspace');
  const w = '?ws=' + first.id;
  const [ov, camps, md, sites, brand] = await Promise.all(['overview', 'campaigns', 'mydata', 'websites', 'brand'].map(p => call(base, s, 'GET', '/api/mkt/my/' + p + w)));
  for (const [n, r] of [['overview', ov], ['campaigns', camps], ['mydata', md], ['websites', sites], ['brand', brand]]) if (r.status !== 200) throw new Error('own ' + n + ' gave HTTP ' + r.status);
  const id = x => (x && x.id !== undefined ? x.id : null);
  return {
    ws: first.id, campaign_id: id(((camps.json || {}).campaigns || [])[0]), file_id: id(((md.json || {}).files || [])[0]),
    site_id: id(((sites.json || {}).sites || (Array.isArray(sites.json) ? sites.json : []))[0]), brand: JSON.stringify((brand.json || {}).brand || null),
  };
}

async function main() {
  const miss = REQUIRED.filter(k => !process.env[k]);
  if (miss.length) { console.log(USAGE); console.log('missing: ' + miss.join(', ')); return 2; }
  const base = (process.env.E2E_BASE || 'https://thesunny.in').replace(/\/+$/, '');
  let fails = 0;
  const report = (ok, name) => { if (!ok) fails++; console.log((ok ? 'PASS ' : 'FAIL ') + name); };
  let A, B, a, b;
  try {
    A = await login(base, process.env.E2E_A_EMAIL, process.env.E2E_A_PASS); report(true, 'member A logs in');
    B = await login(base, process.env.E2E_B_EMAIL, process.env.E2E_B_PASS); report(true, 'member B logs in');
    a = await overviewOf(base, A); report(true, 'member A reads own workspace, campaigns, My Data');
    b = await overviewOf(base, B); report(true, 'member B reads own workspace, campaigns, My Data');
  } catch (e) { report(false, 'setup: ' + e.message); return 1; }
  report(String(a.ws) !== String(b.ws), 'A and B have different workspaces');
  for (const c of crossChecks(a, b)) {
    try { const r = await call(base, A, c.method, c.path, c.body); report(r.status === c.expect, 'A: ' + c.name + ' -> ' + r.status + ' (expect ' + c.expect + ')'); }
    catch (e) { report(false, 'A: ' + c.name + ' (' + e.message + ')'); }
  }
  const skipped = skippedChecks(b);
  for (const k of skipped) console.log(k.line);
  try { const after = await overviewOf(base, B); report(after.brand === b.brand, "B's brand is unchanged"); }
  catch (e) { report(false, "B's brand re-read (" + e.message + ')'); }
  console.log(summaryLine(fails, skipped.length));
  return fails ? 1 : 0;
}

if (require.main === module) main().then(c => process.exit(c), e => { console.log('FAIL ' + e.message); process.exit(1); });
else module.exports = { crossChecks, skippedChecks, summaryLine };
