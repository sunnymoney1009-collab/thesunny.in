// Helpers for the HRMS real-mode tests (run by tests/hr/run.sh against its throwaway cluster).
'use strict';
const path = require('node:path');
const { createRequire } = require('node:module');

const SERVER = path.resolve(__dirname, '../../demos/hrms/server');
const serverRequire = createRequire(path.join(SERVER, 'package.json'));
const { Client } = serverRequire('pg');

if (!process.env.HR_SECRETS_DIR || process.env.DB_PORT !== '55433') {
  throw new Error('Run the HRMS tests via sh tests/hr/run.sh (throwaway cluster on port 55433).');
}

// Load a server module by its path under demos/hrms/server.
const server = (p) => serverRequire(path.join(SERVER, p));

// hr_prov connection to the maintenance database, as provisioning uses it.
async function prov() {
  const c = new Client({
    host: process.env.DB_HOST, port: Number(process.env.DB_PORT), database: 'postgres',
    user: 'hr_prov', password: server('src/tenant/secrets').readSecret('hr-prov.pass'),
  });
  await c.connect();
  return c;
}

// Superuser connection (trust auth in the throwaway cluster): only for test setup such as dropping a database.
async function superuser() {
  const c = new Client({ host: process.env.DB_HOST, port: Number(process.env.DB_PORT), database: 'postgres', user: 'postgres' });
  await c.connect();
  return c;
}

// Create tenant <id>'s role and database the way Ruling H4 provisions them (idempotent), then
// run the migrations connected as the tenant's own role.
async function createTenant(id) {
  const db = `t${id}_hr`;
  const user = `u${id}_hr`;
  if (!/^t[0-9]{1,9}_hr$/.test(db) || !/^u[0-9]{1,9}_hr$/.test(user)) throw new Error('bad tenant id');
  const pw = server('src/tenant/secrets').tenantPassword(db); // 32 hex chars, safe to inline
  const c = await prov();
  try {
    if (!(await c.query('SELECT 1 FROM pg_roles WHERE rolname = $1', [user])).rowCount) {
      await c.query(`CREATE ROLE ${user} LOGIN PASSWORD '${pw}'`);
    }
    // createrole_self_grant normally gives hr_prov SET on the new role; grant it if it is missing.
    const m = await c.query(
      `SELECT m.set_option FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.roleid
        JOIN pg_roles g ON g.oid = m.member WHERE r.rolname = $1 AND g.rolname = 'hr_prov'`, [user]);
    if (!m.rows.some((r) => r.set_option)) await c.query(`GRANT ${user} TO hr_prov WITH SET TRUE, INHERIT TRUE`);
    if (!(await c.query('SELECT 1 FROM pg_database WHERE datname = $1', [db])).rowCount) {
      await c.query(`CREATE DATABASE ${db} OWNER ${user}`);
    }
    await c.query(`REVOKE CONNECT, TEMP ON DATABASE ${db} FROM PUBLIC`);
  } finally {
    await c.end();
  }
  await server('src/tenant/pools').tenantKnex(id).migrate.latest();
}

// A plain pg client connected as tenant <asId>'s role to tenant <dbId>'s database.
async function connectAs(asId, dbId) {
  const c = new Client({
    host: process.env.DB_HOST, port: Number(process.env.DB_PORT), database: `t${dbId}_hr`,
    user: `u${asId}_hr`, password: server('src/tenant/secrets').tenantPassword(`t${asId}_hr`),
  });
  await c.connect();
  return c;
}

// A fake thesunny.in for the real-mode HTTP tests: answers /api/sso/redeem, /alive and /provisioned.
// openGrant(tenant, {next, readOnly}) is what /api/open would hand the browser (token + nonce cookie).
async function fakeCentral() {
  const http = require('node:http');
  const { readSecret } = server('src/tenant/secrets');
  const grants = new Map();
  const alive = new Map();
  const tenants = new Map();
  let nextGrant = 1;
  const srv = http.createServer((req, res) => {
    let raw = '';
    req.on('data', (c) => { raw += c; });
    req.on('end', () => {
      const send = (code, j) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(j)); };
      if (req.headers.host !== 'thesunny.in' || req.headers['x-sso-key'] !== readSecret('sso-hrms.key')) return send(401, { ok: false });
      const b = JSON.parse(raw || '{}');
      if (req.url === '/api/sso/redeem') {
        const g = grants.get(b.t);
        if (!g || g.used || g.nonce !== b.n) return send(400, { ok: false, error: 'invalid' });
        g.used = true;
        return send(200, {
          ok: true, grant_id: g.grant_id, next: g.next, read_only: g.read_only, user: g.user,
          tenant: { id: g.tenant, db: `t${g.tenant}_hr`, status: tenants.get(g.tenant) || 'new' },
        });
      }
      if (req.url === '/api/sso/alive') return send(200, { ok: true, ...(alive.get(b.grant_id) || { alive: true, read_only: false }) });
      if (req.url === '/api/sso/provisioned') {
        if (b.ok === true) tenants.set(b.tenant_id, 'ready');
        return send(200, { ok: true });
      }
      return send(404, { ok: false });
    });
  });
  await new Promise((r) => srv.listen(0, '127.0.0.1', r));
  const owner = (id) => ({ id: 9000 + id, email: `owner${id}@customer.example`, name: `Owner ${id}`, mobile: '9000000000' });
  function openGrant(tenant, { next = '', readOnly = false } = {}) {
    const t = `tok${Math.random().toString(36).slice(2)}${Date.now()}`;
    const nonce = `n${Math.random().toString(36).slice(2)}`;
    const grant_id = nextGrant++;
    grants.set(t, { grant_id, nonce, tenant, user: owner(tenant), next, read_only: readOnly, used: false });
    return { t, nonce, grant_id };
  }
  return {
    url: `http://127.0.0.1:${srv.address().port}`, owner, openGrant, alive, tenants,
    close: () => new Promise((r) => srv.close(r)),
  };
}

const cookieOf = (res, name) => {
  for (const c of res.headers.getSetCookie()) {
    const m = new RegExp(`^${name}=([^;]*)`).exec(c);
    if (m) return m[1];
  }
  return null;
};

// Full sign-in against the app at base: /sso -> refresh cookie -> /auth/refresh -> access token.
async function signIn(base, central, tenant, opts) {
  const g = central.openGrant(tenant, opts);
  const res = await fetch(`${base}/sso?t=${encodeURIComponent(g.t)}`, { redirect: 'manual', headers: { Cookie: `ts_sso_n=${g.nonce}` } });
  if (res.status !== 302) throw new Error(`sso for tenant ${tenant}: ${res.status}`);
  const r = await fetch(`${base}/api/v1/auth/refresh`, { method: 'POST', headers: { Cookie: `hrms_rt=${cookieOf(res, 'hrms_rt')}` } });
  if (r.status !== 200) throw new Error(`refresh for tenant ${tenant}: ${r.status}`);
  const j = await r.json();
  return { ...g, cookie: cookieOf(r, 'hrms_rt'), access: j.data.accessToken };
}

module.exports = {
  SERVER, server, serverRequire, prov, superuser, createTenant, connectAs, fakeCentral, cookieOf, signIn,
};
