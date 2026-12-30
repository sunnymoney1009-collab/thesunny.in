// SSO-only login, tenant-scoped tokens, alive + read-only guard (HRMS real mode, Rulings H2/H5).
// A fake thesunny.in answers /api/sso/redeem, /alive and /provisioned from the tables below.
'use strict';
process.env.HRMS_MODE = 'real';
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const { spawnSync } = require('node:child_process');
const h = require('./helpers');

const jwt = h.serverRequire('jsonwebtoken');
const { readSecret } = h.server('src/tenant/secrets');
const pools = h.server('src/tenant/pools');

// ---- fake central ----
const grants = new Map(); // token -> { grant_id, nonce, tenant, user, next, read_only, used }
const alive = new Map(); // grant_id -> { alive, read_only }
const provisioned = [];
const tenants = new Map(); // tenant id -> status
let centralDown = false;
let badCentralCall = null;
let nextGrant = 1;

const central = http.createServer((req, res) => {
  if (centralDown) { req.socket.destroy(); return; }
  let raw = '';
  req.on('data', (c) => { raw += c; });
  req.on('end', () => {
    const send = (code, j) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(j)); };
    if (req.headers.host !== 'thesunny.in' || req.headers['x-sso-key'] !== readSecret('sso-hrms.key')) {
      badCentralCall = { path: req.url, host: req.headers.host };
      return send(401, { ok: false, error: 'bad key' });
    }
    const b = JSON.parse(raw || '{}');
    if (b.slug !== 'hrms') return send(400, { ok: false, error: 'bad slug' });
    if (req.url === '/api/sso/redeem') {
      const g = grants.get(b.t);
      if (!g || g.used || g.nonce !== b.n) return send(400, { ok: false, error: 'invalid' });
      g.used = true;
      const status = tenants.get(g.tenant) || 'new';
      return send(200, {
        ok: true, grant_id: g.grant_id, next: g.next, read_only: g.read_only,
        user: g.user, tenant: { id: g.tenant, db: `t${g.tenant}_hr`, status },
      });
    }
    if (req.url === '/api/sso/alive') {
      const a = alive.get(b.grant_id) || { alive: true, read_only: false };
      return send(200, { ok: true, alive: a.alive, read_only: a.read_only });
    }
    if (req.url === '/api/sso/provisioned') {
      provisioned.push(b);
      if (b.ok === true) tenants.set(b.tenant_id, 'ready');
      return send(200, { ok: true });
    }
    return send(404, { ok: false });
  });
});

// ---- the app under test ----
let base;
let appServer;
let guard;
let clock = 0; // seconds added to the real clock, for realGuard only

before(async () => {
  await new Promise((r) => central.listen(0, '127.0.0.1', r));
  process.env.HR_CENTRAL_URL = `http://127.0.0.1:${central.address().port}`;
  const app = h.server('src/app');
  guard = h.server('src/middleware/realGuard');
  guard._now = () => Date.now() + clock * 1000;
  appServer = app.listen(0, '127.0.0.1');
  await new Promise((r) => appServer.once('listening', r));
  base = `http://127.0.0.1:${appServer.address().port}`;
});
after(async () => {
  if (appServer) await new Promise((r) => appServer.close(r));
  appServer?.closeAllConnections?.();
  await new Promise((r) => central.close(r));
  await pools.destroyAll();
});

const owner = (id) => ({ id: 9000 + id, email: `owner${id}@customer.example`, name: `Owner ${id}`, mobile: '9000000000' });

// thesunny.in's /api/open: a one-time token plus the nonce cookie it gives the browser.
function openGrant(tenant, { next = '', readOnly = false } = {}) {
  const t = `tok${Math.random().toString(36).slice(2)}${Date.now()}`;
  const nonce = `n${Math.random().toString(36).slice(2)}`;
  const grant_id = nextGrant++;
  grants.set(t, { grant_id, nonce, tenant, user: owner(tenant), next, read_only: readOnly, used: false });
  return { t, nonce, grant_id };
}

const cookieOf = (res, name) => {
  for (const c of res.headers.getSetCookie()) {
    const m = new RegExp(`^${name}=([^;]*)`).exec(c);
    if (m) return m[1];
  }
  return null;
};

async function sso(t, nonce) {
  return fetch(`${base}/sso?t=${encodeURIComponent(t)}`, {
    redirect: 'manual', headers: nonce ? { Cookie: `ts_sso_n=${nonce}` } : {},
  });
}

async function api(method, p, { bearer, cookie, body } = {}) {
  const headers = {};
  if (bearer) headers.Authorization = `Bearer ${bearer}`;
  if (cookie) headers.Cookie = `hrms_rt=${cookie}`;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  const res = await fetch(`${base}/api/v1${p}`, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch { /* not JSON */ }
  return { status: res.status, json, text, res };
}
const codeOf = (r) => r.json?.code || r.json?.error?.code;

// Full sign-in: SSO -> refresh cookie -> refresh -> access token.
async function signIn(tenant, opts) {
  const g = openGrant(tenant, opts);
  const res = await sso(g.t, g.nonce);
  assert.equal(res.status, 302, `sso for tenant ${tenant}`);
  const cookie = cookieOf(res, 'hrms_rt');
  assert.ok(cookie, 'refresh cookie set');
  const r = await api('POST', '/auth/refresh', { cookie });
  assert.equal(r.status, 200, r.text);
  return { ...g, cookie: cookieOf(r.res, 'hrms_rt'), access: r.json.data.accessToken, location: res.headers.get('location') };
}

test('sso redeem → cookie → refresh gives access token with tid', async () => {
  const A = 301;
  const g = openGrant(A);
  const res = await sso(g.t, g.nonce);
  assert.equal(res.status, 302);
  assert.equal(res.headers.get('location'), '/');
  const cookie = cookieOf(res, 'hrms_rt');
  assert.ok(cookie);
  assert.deepEqual(provisioned.at(-1), { slug: 'hrms', tenant_id: A, ok: true, error: '' });
  assert.equal(badCentralCall, null, 'every central call carried Host thesunny.in and the sso-hrms key');

  const r = await api('POST', '/auth/refresh', { cookie });
  assert.equal(r.status, 200, r.text);
  const p = jwt.decode(r.json.data.accessToken);
  assert.equal(p.tid, A);
  assert.equal(p.gid, g.grant_id);
  assert.equal(p.ro, false);
  const rp = jwt.decode(cookieOf(r.res, 'hrms_rt'));
  assert.equal(rp.tid, A, 'refresh token keeps tid');
  assert.equal(rp.gid, g.grant_id, 'refresh token keeps gid');

  const me = await api('GET', '/auth/me', { bearer: r.json.data.accessToken });
  assert.equal(me.status, 200, me.text);
  assert.equal(me.json.data.user.email, owner(A).email);
  assert.equal(me.json.data.user.isSuperAdmin, true);
  assert.equal(me.json.data.user.readOnly, false);

  const emp = await api('GET', '/employees', { bearer: r.json.data.accessToken });
  assert.equal(emp.status, 200, emp.text);

  // a second Open of a ready tenant does not provision again; next=export goes to the export route
  const n = provisioned.length;
  const e = openGrant(A, { next: 'export' });
  const res2 = await sso(e.t, e.nonce);
  assert.equal(res2.status, 302);
  assert.equal(res2.headers.get('location'), '/api/v1/tenant/export');
  assert.equal(provisioned.length, n);
});

test('auth/mode says real', async () => {
  const r = await api('GET', '/auth/mode');
  assert.equal(r.status, 200);
  assert.equal(r.json.mode, 'real');
  assert.equal(r.json.loginUrl, 'https://thesunny.in/login.html');
  assert.equal(r.json.deskUrl, 'https://thesunny.in/desk.html');
});

test('token of tenant A rejected when tid edited', async () => {
  const s = await signIn(301);
  const p = jwt.decode(s.access);
  const forged = jwt.sign({ ...p, tid: 302 }, 'not-the-server-key-but-32-chars-long!!');
  const r = await api('GET', '/employees', { bearer: forged });
  assert.equal(r.status, 401);
  // a token without a tid at all is no good either
  const noTid = await api('GET', '/employees', { bearer: jwt.sign({ sub: p.sub }, 'x'.repeat(40)) });
  assert.equal(noTid.status, 401);
});

test('token of tenant A rejected when presented for tenant B', async () => {
  const a = await signIn(301);
  const b = await signIn(302);
  // B's refresh cookie puts the request in tenant B's context; A's access token must not work there.
  const r = await api('POST', '/auth/logout', { cookie: b.cookie, bearer: a.access });
  assert.equal(r.status, 401);
  // and B's own session is untouched
  const own = await api('GET', '/employees', { bearer: b.access });
  assert.equal(own.status, 200);
  const ownA = await api('GET', '/employees', { bearer: a.access });
  assert.equal(ownA.status, 200);
});

test('second /sso with same token fails', async () => {
  const g = openGrant(301);
  assert.equal((await sso(g.t, g.nonce)).status, 302);
  const again = await sso(g.t, g.nonce);
  assert.equal(again.status, 400);
  assert.equal(cookieOf(again, 'hrms_rt'), null);
  const html = await again.text();
  assert.match(html, /This sign-in link is not valid or has expired\. Please go back to thesunny\.in and click Open again\./);
  assert.match(html, /https:\/\/thesunny\.in\/desk\.html/);
  // a token opened in another browser (no nonce cookie) is refused as well
  const other = openGrant(301);
  const res = await sso(other.t, '');
  assert.equal(res.status, 400);
  assert.equal(cookieOf(res, 'hrms_rt'), null);
});

test('alive false → next API call 401 SESSION_ENDED and refresh fails', async () => {
  clock = 0;
  const s = await signIn(301);
  assert.equal((await api('GET', '/employees', { bearer: s.access })).status, 200);
  alive.set(s.grant_id, { alive: false, read_only: false });
  clock = 301;
  try {
    const r = await api('GET', '/employees', { bearer: s.access });
    assert.equal(r.status, 401);
    assert.equal(codeOf(r), 'SESSION_ENDED');
    const again = await api('GET', '/employees', { bearer: s.access });
    assert.equal(codeOf(again), 'SESSION_ENDED');
    const rf = await api('POST', '/auth/refresh', { cookie: s.cookie });
    assert.equal(rf.status, 401);
  } finally { clock = 0; }
});

test('alive read_only → POST /employees 403 READ_ONLY, GET /employees 200', async () => {
  clock = 0;
  const s = await signIn(301);
  alive.set(s.grant_id, { alive: true, read_only: true });
  clock = 301;
  try {
    const w = await api('POST', '/employees', { bearer: s.access, body: { first_name: 'X' } });
    assert.equal(w.status, 403);
    assert.equal(codeOf(w), 'READ_ONLY');
    assert.equal((await api('GET', '/employees', { bearer: s.access })).status, 200);
    const me = await api('GET', '/auth/me', { bearer: s.access });
    assert.equal(me.json.data.user.readOnly, true);
    // refresh still works and the new token carries ro
    const rf = await api('POST', '/auth/refresh', { cookie: s.cookie });
    assert.equal(rf.status, 200, rf.text);
    assert.equal(jwt.decode(rf.json.data.accessToken).ro, true);
  } finally { clock = 0; }

  // a session that starts read-only (expired plan) is read-only from the first request
  const ro = await signIn(301, { readOnly: true });
  assert.equal(jwt.decode(ro.access).ro, true);
  assert.equal(codeOf(await api('PUT', '/company', { bearer: ro.access, body: {} })), 'READ_ONLY');
});

test('central down: works until 900 s after last ok, then SESSION_ENDED', async () => {
  clock = 0;
  const s = await signIn(301);
  centralDown = true;
  try {
    clock = 301;
    assert.equal((await api('GET', '/employees', { bearer: s.access })).status, 200);
    clock = 602;
    assert.equal((await api('GET', '/employees', { bearer: s.access })).status, 200);
    clock = 903;
    const r = await api('GET', '/employees', { bearer: s.access });
    assert.equal(r.status, 401);
    assert.equal(codeOf(r), 'SESSION_ENDED');
  } finally { centralDown = false; clock = 0; }
});

test('central down, off the check grid: grace still ends at 900 s after last ok', async () => {
  clock = 0;
  const s = await signIn(301);
  centralDown = true;
  try {
    clock = 650; // check fails; 650 < 900, allowed
    assert.equal((await api('GET', '/employees', { bearer: s.access })).status, 200);
    clock = 899; // within the interval since the failed check, and within grace
    assert.equal((await api('GET', '/employees', { bearer: s.access })).status, 200);
    clock = 940; // only 290 s since the failed check, but 940 s since the last good answer
    const r = await api('GET', '/employees', { bearer: s.access });
    assert.equal(r.status, 401);
    assert.equal(codeOf(r), 'SESSION_ENDED');
  } finally { centralDown = false; clock = 0; }
});

test('blocked in real mode', async () => {
  const s = await signIn(301);
  const cases = [
    await api('POST', '/auth/login', { body: { email: owner(301).email, password: 'whatever-123' } }),
    await api('POST', '/auth/forgot-password', { body: { email: owner(301).email } }),
    await api('POST', '/auth/reset-password', { body: { token: 'x', newPassword: 'y' } }),
    await api('POST', '/auth/change-password', { bearer: s.access, body: {} }),
    await api('POST', '/auth/2fa/setup', { bearer: s.access }),
    await api('POST', '/users', { bearer: s.access, body: {} }),
    await api('PUT', '/roles/1', { bearer: s.access, body: {} }),
    await api('POST', '/biometric/agent/punches', { body: {} }),
  ];
  for (const r of cases) {
    assert.equal(r.status, 403, r.text);
    assert.equal(codeOf(r), 'NOT_IN_REAL_MODE');
  }
  const ic = await fetch(`${base}/iclock/cdata?SN=X`);
  assert.equal(ic.status, 403);
  // reading users and roles still works for the owner
  assert.equal((await api('GET', '/users', { bearer: s.access })).status, 200);
});

test('no token: API without a tenant gets 401, never a default database', async () => {
  assert.equal((await api('GET', '/employees')).status, 401);
  assert.equal((await api('POST', '/auth/refresh')).status, 401);
  const h1 = await api('GET', '/health');
  assert.equal(h1.status, 200);
});

test('dropped tenant database: 503, pool evicted, re-provision works', async () => {
  const D = 304;
  const s = await signIn(D);
  assert.equal((await api('GET', '/employees', { bearer: s.access })).status, 200);
  const before = pools._ids().filter((x) => x !== D);
  const c = await h.superuser();
  try { await c.query(`DROP DATABASE t${D}_hr WITH (FORCE)`); } finally { await c.end(); }

  let r = await api('GET', '/employees', { bearer: s.access });
  if (r.status === 503) { /* first request after the drop */ } else assert.equal(r.status, 401, r.text);
  r = await api('GET', '/employees', { bearer: s.access });
  assert.ok([401, 503].includes(r.status), r.text);
  assert.ok(!pools._ids().includes(D), 'dead pool evicted');
  assert.deepEqual(pools._ids().filter((x) => x !== D).sort(), before.sort(), 'no other tenant pool was touched');

  // thesunny.in re-opens the workspace: not ready, so it is provisioned again (empty)
  tenants.set(D, 'new');
  const again = await signIn(D);
  const emp = await api('GET', '/employees', { bearer: again.access });
  assert.equal(emp.status, 200, emp.text);
  assert.equal(provisioned.at(-1).ok, true);
});

test('provisioning failure reports the error class only and shows the retry page', async () => {
  const P = 305;
  const c = await h.superuser();
  try { await c.query(`CREATE DATABASE t${P}_hr`); } finally { await c.end(); } // owned by postgres: provisioning cannot migrate it
  const g = openGrant(P);
  const res = await sso(g.t, g.nonce);
  assert.equal(res.status, 503);
  assert.ok(!cookieOf(res, 'hrms_rt'), 'no session cookie');
  assert.match(await res.text(), /We could not prepare your workspace\. Please try again in a minute\./);
  const last = provisioned.at(-1);
  assert.equal(last.tenant_id, P);
  assert.equal(last.ok, false);
  assert.match(last.error, /^provisioning failed: [A-Za-z]+$/);
});

test('tenant context survives a multipart upload (multer)', async () => {
  const sess = await signIn(301);
  const express = h.serverRequire('express');
  const multer = h.serverRequire('multer');
  const ctx = h.server('src/tenant/context');
  const mini = express();
  mini.use(h.serverRequire('cookie-parser')());
  mini.use(h.server('src/tenant/scope').scope);
  mini.post('/api/v1/up', multer({ storage: multer.memoryStorage() }).single('f'),
    (req, res) => res.json({ ctx: ctx.current() || null, size: req.file?.size }));
  const srv = mini.listen(0, '127.0.0.1');
  await new Promise((r) => srv.once('listening', r));
  try {
    const fd = new FormData();
    fd.append('f', new Blob([Buffer.alloc(300000, 1)]), 'a.bin');
    const r = await fetch(`http://127.0.0.1:${srv.address().port}/api/v1/up`, {
      method: 'POST', body: fd, headers: { Authorization: `Bearer ${sess.access}` },
    });
    const j = await r.json();
    assert.equal(j.size, 300000);
    assert.equal(j.ctx?.tenantId, 301);
  } finally { srv.closeAllConnections(); srv.close(); }
});

test('ready tenant gets a newer migration on its next SSO, under the provisioning lock, without re-provisioning', async () => {
  const M = 306;
  const prov = h.server('src/tenant/provision');
  await signIn(M); // provisioned with this image's migrations; now ready
  assert.equal(tenants.get(M), 'ready');
  const n = provisioned.length;
  const again = await signIn(M); // nothing pending: plain sign-in
  assert.equal((await api('GET', '/employees', { bearer: again.access })).status, 200);

  // "a newer image": one more migration than the tenant has
  const fs = require('node:fs');
  const os = require('node:os');
  const path = require('node:path');
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'hr-mig-'));
  const NAME = '99990101000000_phase5_probe.js';
  fs.writeFileSync(path.join(dir, NAME), `exports.up = (k) => k.schema.createTable('zz_phase5_probe', (t) => { t.increments('id'); });
exports.down = (k) => k.schema.dropTable('zz_phase5_probe');
`);
  const probe = async () => {
    const c = await h.connectAs(M, M);
    try {
      return {
        table: (await c.query("SELECT to_regclass('public.zz_phase5_probe') AS r")).rows[0].r,
        rows: (await c.query('SELECT 1 FROM knex_migrations WHERE name = $1', [NAME])).rowCount,
      };
    } finally { await c.end(); }
  };
  const lock = await h.prov();
  prov._setExtraMigrationDirs([dir]);
  try {
    // hold the same advisory lock provisioning uses: the SSO's migration must wait for it
    await lock.query('SELECT pg_advisory_lock($1)', [M]);
    const g = openGrant(M);
    const pending = sso(g.t, g.nonce);
    await new Promise((r) => setTimeout(r, 500));
    assert.deepEqual(await probe(), { table: null, rows: 0 }, 'migration waits for the tenant lock');
    await lock.query('SELECT pg_advisory_unlock($1)', [M]);
    const res = await pending;
    assert.equal(res.status, 302, await res.text());
    assert.ok(cookieOf(res, 'hrms_rt'), 'signed in after migrating');
    assert.deepEqual(await probe(), { table: 'zz_phase5_probe', rows: 1 });
    assert.equal(provisioned.length, n, 'a ready tenant is not provisioned (or reported) again');

    // already at latest: the next SSO applies nothing and still signs in
    assert.equal(await prov.migrateTenant(M), 0);
    await signIn(M);
  } finally {
    prov._setExtraMigrationDirs([]);
    await lock.end();
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test('demo mode unchanged', () => {
  const script = `
    const app = require('./src/app');
    const s = app.listen(0, '127.0.0.1', async () => {
      const base = 'http://127.0.0.1:' + s.address().port;
      const out = {};
      out.sso = (await fetch(base + '/sso?t=x', { redirect: 'manual' })).status;
      const l = await fetch(base + '/api/v1/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
      out.login = l.status; out.loginBody = await l.text();
      out.mode = await (await fetch(base + '/api/v1/auth/mode')).json();
      console.log('OUT:' + JSON.stringify(out));
      s.closeAllConnections(); s.close(() => require('./src/config/db').destroy());
    });`;
  const env = { ...process.env };
  delete env.HRMS_MODE;
  delete env.HR_CENTRAL_URL;
  const r = spawnSync(process.execPath, ['-e', script], { cwd: h.SERVER, encoding: 'utf8', timeout: 30000, env });
  assert.equal(r.status, 0, r.stderr);
  const out = JSON.parse(r.stdout.split('\n').find((l) => l.startsWith('OUT:')).slice(4));
  assert.equal(out.sso, 404);
  assert.notEqual(out.login, 403);
  assert.ok([400, 401, 422].includes(out.login), out.loginBody);
  assert.doesNotMatch(out.loginBody, /NOT_IN_REAL_MODE/);
  assert.equal(out.mode.mode, 'demo');
});
