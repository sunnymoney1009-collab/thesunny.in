// Uploads, mail and export per tenant (HRMS real mode, Rulings H7/H8 and the mail line of the Global Constraints).
'use strict';
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

process.env.HRMS_MODE = 'real';
const UPLOADS = fs.mkdtempSync(path.join(os.tmpdir(), 'hr-up-'));
const MAILS = fs.mkdtempSync(path.join(os.tmpdir(), 'hr-mail-'));
process.env.UPLOAD_DIR = UPLOADS;
process.env.HR_MAIL_FAKE_DIR = MAILS;

const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const h = require('./helpers');

const pools = h.server('src/tenant/pools');
const ctx = h.server('src/tenant/context');
const db = h.server('src/config/db');

const A = 501;
const B = 502;
let base;
let appServer;
let central;

before(async () => {
  central = await h.fakeCentral();
  process.env.HR_CENTRAL_URL = central.url;
  appServer = h.server('src/app').listen(0, '127.0.0.1');
  await new Promise((r) => appServer.once('listening', r));
  base = `http://127.0.0.1:${appServer.address().port}`;
});
after(async () => {
  if (appServer) { appServer.closeAllConnections(); await new Promise((r) => appServer.close(r)); }
  await central.close();
  await pools.destroyAll();
  fs.rmSync(UPLOADS, { recursive: true, force: true });
  fs.rmSync(MAILS, { recursive: true, force: true });
});

const inTenant = (tenantId, fn) => ctx.run({ tenantId, grantId: 1, readOnly: false }, fn);
const signIn = (tenant, opts) => h.signIn(base, central, tenant, opts);

// An employee row made directly in the tenant's database (optionally with a chosen id).
const addEmployee = (tenantId, code, extra = {}) => inTenant(tenantId, async () => {
  const c = await db('companies').first('id');
  const b = await db('branches').first('id');
  const [row] = await db('employees').insert({
    employee_code: code, company_id: c.id, branch_id: b.id, first_name: code, date_of_joining: '2026-01-01', ...extra,
  }).returning(['id']);
  if (extra.id) await db.raw("select setval(pg_get_serial_sequence('employees', 'id'), (select max(id) from employees))");
  return row.id;
});

const PNG = Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), Buffer.alloc(64, 7)]);

test('upload lands under t<id>/ and B cannot fetch A\'s photo', async () => {
  const a = await signIn(A);
  const b = await signIn(B);
  const empA = await addEmployee(A, 'A-PHOTO-1');

  const fd = new FormData();
  fd.append('photo', new Blob([PNG], { type: 'image/png' }), 'me.png');
  const up = await fetch(`${base}/api/v1/employees/${empA}/photo`, { method: 'POST', body: fd, headers: { Authorization: `Bearer ${a.access}` } });
  assert.equal(up.status, 200, await up.clone().text());
  const rel = (await up.json()).data.photo_path;
  assert.match(rel, /^photos\/emp_/);
  assert.ok(fs.existsSync(path.join(UPLOADS, `t${A}`, rel)), 'stored under the tenant root');
  assert.ok(!fs.existsSync(path.join(UPLOADS, rel)), 'not under the shared upload dir');
  if (process.platform !== 'win32') assert.equal(fs.statSync(path.join(UPLOADS, `t${A}`)).mode & 0o777, 0o700);

  const own = await fetch(`${base}/api/v1/employees/${empA}/photo`, { headers: { Authorization: `Bearer ${a.access}` } });
  assert.equal(own.status, 200);
  assert.deepEqual(Buffer.from(await own.arrayBuffer()), PNG);

  // B has an employee with the same id pointing at A's file: by the same relative path, and by a path out of B's root
  await inTenant(B, () => db('employees').where({ id: empA }).del());
  await addEmployee(B, 'B-PHOTO-1', { id: empA, photo_path: rel });
  const same = await fetch(`${base}/api/v1/employees/${empA}/photo`, { headers: { Authorization: `Bearer ${b.access}` } });
  assert.equal(same.status, 404);
  for (const p of [`../t${A}/${rel}`, path.join(UPLOADS, `t${A}`, rel)]) {
    await inTenant(B, () => db('employees').where({ id: empA }).update({ photo_path: p }));
    const r = await fetch(`${base}/api/v1/employees/${empA}/photo`, { headers: { Authorization: `Bearer ${b.access}` } });
    assert.equal(r.status, 404, p);
  }
});

test('mail: from/reply-to and cap 30', async () => {
  await signIn(A); // provisioned, with the owner and the email templates
  await signIn(B);
  const mail = h.server('src/modules/notifications/mail.service');
  const cidA = await inTenant(A, async () => (await db('companies').first('id')).id);
  const cidB = await inTenant(B, async () => (await db('companies').first('id')).id);
  const results = [];
  for (let i = 0; i < 31; i++) {
    results.push(await inTenant(A, () => mail.sendTemplate(`staff${i}@customer.example`, 'employee_created', { name: `N${i}`, employee_code: `E${i}` }, cidA)));
  }
  assert.deepEqual(results, [...Array(30).fill(true), false]);
  const files = fs.readdirSync(MAILS).filter((f) => f.endsWith('.eml'));
  assert.equal(files.length, 30);
  const eml = fs.readFileSync(path.join(MAILS, files[0]), 'utf8');
  assert.match(eml, /^From: noreply@thesunny\.in\r?$/m);
  assert.match(eml, new RegExp(`^Reply-To: ${central.owner(A).email.replace(/\./g, '\\.')}\\r?$`, 'm'));
  assert.match(eml, /^To: staff\d+@customer\.example\r?$/m);

  // the cap is per tenant: B still sends
  assert.equal(await inTenant(B, () => mail.sendTemplate('x@customer.example', 'employee_created', { name: 'X' }, cidB)), true);
  assert.equal(fs.readdirSync(MAILS).filter((f) => f.endsWith('.eml')).length, 31);
  const bMail = fs.readdirSync(MAILS).map((f) => fs.readFileSync(path.join(MAILS, f), 'utf8')).find((t) => /^To: x@customer/m.test(t));
  assert.match(bMail, new RegExp(`^Reply-To: ${central.owner(B).email.replace(/\./g, '\\.')}\\r?$`, 'm'));
});

const exportWith = (cookie, headers = {}) => fetch(`${base}/api/v1/tenant/export`, {
  headers: { ...(cookie ? { Cookie: `hrms_rt=${cookie}` } : {}), ...headers },
});

test('export: contains a row made in A and nothing of B', async () => {
  const a = await signIn(A);
  await signIn(B);
  await addEmployee(A, 'A-EXPORT-ONLY-501');
  await addEmployee(B, 'B-EXPORT-ONLY-502');
  const r = await exportWith(a.cookie);
  const sql = await r.text();
  assert.equal(r.status, 200, sql.slice(0, 500));
  assert.match(r.headers.get('content-disposition'), /^attachment; filename="hrms-\d{8}\.sql"$/);
  assert.equal(r.headers.getSetCookie().length, 0, 'the refresh cookie is not rotated');
  assert.match(sql, /A-EXPORT-ONLY-501/);
  assert.doesNotMatch(sql, /B-EXPORT-ONLY-502/);
  assert.doesNotMatch(sql, /OWNER TO|GRANT /, '--no-owner --no-acl');
  assert.match(sql, /\n-- PostgreSQL database dump complete\r?\n--\r?\n(\s*\\unrestrict \w+)?\s*$/);
  // the same cookie still refreshes: export did not use it up
  const rf = await fetch(`${base}/api/v1/auth/refresh`, { method: 'POST', headers: { Cookie: `hrms_rt=${a.cookie}` } });
  assert.equal(rf.status, 200);
});

test('export works read-only', async () => {
  const ro = await signIn(A, { readOnly: true });
  const r = await exportWith(ro.cookie);
  const sql = await r.text();
  assert.equal(r.status, 200, sql.slice(0, 500));
  assert.match(sql, /-- PostgreSQL database dump complete/);
});

test('export with no or invalid refresh cookie 401', async () => {
  const a = await signIn(A);
  assert.equal((await exportWith(null)).status, 401);
  assert.equal((await exportWith('not-a-jwt')).status, 401);
  // an access token alone is not the refresh cookie
  assert.equal((await exportWith(null, { Authorization: `Bearer ${a.access}` })).status, 401);
  // a refresh cookie signed with another key
  const jwt = h.serverRequire('jsonwebtoken');
  const p = jwt.decode(a.cookie);
  assert.equal((await exportWith(jwt.sign({ ...p, tid: B }, 'x'.repeat(40)))).status, 401);
  // a revoked (logged-out) refresh cookie
  const b = await signIn(A);
  assert.equal((await fetch(`${base}/api/v1/auth/logout`, { method: 'POST', headers: { Cookie: `hrms_rt=${b.cookie}`, Authorization: `Bearer ${b.access}` } })).status, 200);
  assert.equal((await exportWith(b.cookie)).status, 401);
});

const exportDirs = () => new Set(fs.readdirSync(os.tmpdir()).filter((n) => n.startsWith('hr-export-')));
async function waitFor(fn, what, ms = 20000) {
  const end = Date.now() + ms;
  for (;;) {
    const v = await fn();
    if (v) return v;
    if (Date.now() > end) throw new Error(`timed out waiting for ${what}`);
    await new Promise((r) => setTimeout(r, 50));
  }
}

test('export aborted by the browser: pg_dump killed, no hr-export-* folder left', async () => {
  const a = await signIn(A);
  const beforeDirs = exportDirs();
  // hold a lock pg_dump must wait for, so the dump is certainly still running when the browser goes away
  const lock = await h.connectAs(A, A);
  // a second connection outside any transaction: pg_stat_activity is a snapshot per transaction
  const watch = await h.connectAs(A, A);
  const dumps = async (waitingOnLock = false) => Number((await watch.query(
    `select count(*) as n from pg_stat_activity where datname = $1 and application_name = 'pg_dump'
       ${waitingOnLock ? "and wait_event_type = 'Lock'" : ''}`, [`t${A}_hr`])).rows[0].n);
  try {
    await lock.query('BEGIN');
    await lock.query('LOCK TABLE employees IN ACCESS EXCLUSIVE MODE');
    const ac = new AbortController();
    const req = fetch(`${base}/api/v1/tenant/export`, { headers: { Cookie: `hrms_rt=${a.cookie}` }, signal: ac.signal })
      .catch((e) => e);
    const mine = await waitFor(() => {
      const fresh = [...exportDirs()].filter((d) => !beforeDirs.has(d));
      return fresh.length ? fresh : null;
    }, 'the export folder');
    assert.equal(mine.length, 1);
    if (process.platform !== 'win32') assert.equal(fs.statSync(path.join(os.tmpdir(), mine[0])).mode & 0o777, 0o700);
    await waitFor(async () => (await dumps(true)) === 1, 'pg_dump waiting on the lock');
    ac.abort();
    assert.equal((await req).name, 'AbortError');
    // The lock is still held, so pg_dump could not have finished: the route removes the folder only after pg_dump
    // has exited, so the folder going away now means pg_dump was killed. (Its server backend still waits on the lock:
    // Postgres notices the dead client only when it next writes to it.)
    await waitFor(() => !fs.existsSync(path.join(os.tmpdir(), mine[0])), 'the export folder to be removed');
    assert.equal(await dumps(true), 1, 'the lock was still held throughout');
    await lock.query('ROLLBACK');
    // once the lock is gone the orphaned backend finds its client gone and ends
    await waitFor(async () => (await dumps()) === 0, 'the killed pg_dump backend to end');
  } finally {
    await lock.query('ROLLBACK').catch(() => {});
    await lock.end();
    await watch.end();
  }
  // and the next export of the tenant works (the per-tenant lock was released)
  const r = await exportWith(a.cookie);
  assert.equal(r.status, 200);
  await r.text();
  await waitFor(() => [...exportDirs()].every((d) => beforeDirs.has(d)), 'no folder left after a sent export');
});

test('export refuses a dump without pg_dump\'s complete trailer', () => {
  const { _endsComplete } = h.server('src/tenant/export.routes');
  assert.equal(_endsComplete('x\n--\n-- PostgreSQL database dump complete\n--\n\n\\unrestrict abC12\n\n'), true);
  assert.equal(_endsComplete('x\r\n--\r\n-- PostgreSQL database dump complete\r\n--\r\n\r\n'), true);
  assert.equal(_endsComplete('COPY public.employees (id) FROM stdin;\n1\n2\n'), false);
  assert.equal(_endsComplete('-- PostgreSQL database dump complete\nINSERT INTO x VALUES (1);\n'), false);
});

test('demo: uploadRoot() === UPLOAD_DIR', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'hr-demo-up-'));
  try {
    const script = `
      const { uploadRoot } = require('./src/tenant/uploadRoot');
      const app = require('./src/app');
      const s = app.listen(0, '127.0.0.1', async () => {
        const out = { root: uploadRoot() };
        out.exportStatus = (await fetch('http://127.0.0.1:' + s.address().port + '/api/v1/tenant/export')).status;
        console.log('OUT:' + JSON.stringify(out));
        s.closeAllConnections(); s.close(() => require('./src/config/db').destroy());
      });`;
    const env = { ...process.env, UPLOAD_DIR: dir };
    delete env.HRMS_MODE;
    delete env.HR_CENTRAL_URL;
    delete env.HR_MAIL_FAKE_DIR;
    const r = spawnSync(process.execPath, ['-e', script], { cwd: h.SERVER, encoding: 'utf8', timeout: 30000, env });
    assert.equal(r.status, 0, r.stderr);
    const out = JSON.parse(r.stdout.split('\n').find((l) => l.startsWith('OUT:')).slice(4));
    assert.equal(out.root, dir);
    assert.equal(out.exportStatus, 404);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
