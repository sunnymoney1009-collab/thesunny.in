// Lazy tenant provisioning (Ruling H4) + neutral bootstrap (Ruling H6).
'use strict';
process.env.HRMS_MODE = 'real';
const { test, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const h = require('./helpers');

const pools = h.server('src/tenant/pools');
const { provisionTenant } = h.server('src/tenant/provision');

after(() => pools.destroyAll());

const owner = (id) => ({ email: `owner${id}@customer.example`, name: `Owner ${id}`, mobile: '9000000000' });
const tk = (id) => pools.tenantKnex(id);
const count = async (id, table, where = {}) => Number((await tk(id)(table).where(where).count({ n: '*' }).first()).n);

test('provision creates db, role, schema, owner', async () => {
  const id = 201;
  const { ownerUserId } = await provisionTenant(id, owner(id));
  assert.ok(Number.isInteger(ownerUserId) && ownerUserId > 0);

  const c = await h.prov();
  try {
    assert.equal((await c.query('SELECT 1 FROM pg_database WHERE datname = $1', [`t${id}_hr`])).rowCount, 1);
    assert.equal((await c.query('SELECT 1 FROM pg_roles WHERE rolname = $1', [`u${id}_hr`])).rowCount, 1);
    const own = await c.query(
      `SELECT r.rolname FROM pg_database d JOIN pg_roles r ON r.oid = d.datdba WHERE d.datname = $1`, [`t${id}_hr`]);
    assert.equal(own.rows[0].rolname, `u${id}_hr`);
  } finally { await c.end(); }

  const [, pending] = await tk(id).migrate.list();
  assert.equal(pending.length, 0, 'knex_migrations up to date');
  assert.ok((await count(id, 'permissions')) > 0);
  assert.ok((await count(id, 'roles', { code: 'super_admin' })) === 1);
  const u = await tk(id)('users').where({ id: ownerUserId }).first();
  assert.equal(u.email, owner(id).email);
  assert.equal(u.name, owner(id).name);
  assert.equal(u.is_super_admin, true);
  assert.equal(u.is_active, true);
  const company = await tk(id)('companies').first();
  assert.equal(company.name, "Owner 201's Company");
  assert.equal(u.company_id, company.id);
  const branch = await tk(id)('branches').where({ company_id: company.id }).first();
  assert.equal(branch.name, 'Head Office');
  for (const t of ['pf_settings', 'esi_settings', 'pt_settings', 'tax_settings', 'statutory_settings',
    'settings', 'email_templates', 'grades', 'departments', 'designations', 'employment_types', 'shifts']) {
    assert.ok((await count(id, t, { company_id: company.id })) > 0, `${t} seeded`);
  }
  assert.equal(await count(id, 'employees'), 0);
});

test('provision twice is a no-op', async () => {
  const id = 202;
  const first = await provisionTenant(id, owner(id));
  const second = await provisionTenant(id, { ...owner(id), name: 'Someone Else', email: 'else@customer.example' });
  assert.equal(second.ownerUserId, first.ownerUserId);
  assert.equal(await count(id, 'companies'), 1);
  assert.equal(await count(id, 'users', { is_super_admin: true }), 1);
  assert.equal(await count(id, 'users'), 1);
});

test('provision resumes after partial failure', async () => {
  const id = 203;
  // Simulate a crash after step 2: role and database exist, nothing else (no REVOKE, no schema).
  const pw = h.server('src/tenant/secrets').tenantPassword(`t${id}_hr`);
  const c = await h.prov();
  try {
    await c.query(`CREATE ROLE u${id}_hr LOGIN PASSWORD '${pw}'`);
    await c.query(`CREATE DATABASE t${id}_hr OWNER u${id}_hr`);
  } finally { await c.end(); }

  const { ownerUserId } = await provisionTenant(id, owner(id));
  assert.ok(ownerUserId > 0);
  const [, pending] = await tk(id).migrate.list();
  assert.equal(pending.length, 0);
  assert.equal(await count(id, 'users', { is_super_admin: true }), 1);
  await assert.rejects(h.connectAs(201, id), /permission denied for database/);
});

test('two concurrent provisions of one tenant both succeed with one owner', async () => {
  const id = 204;
  const [a, b] = await Promise.all([provisionTenant(id, owner(id)), provisionTenant(id, owner(id))]);
  assert.equal(a.ownerUserId, b.ownerUserId);
  assert.equal(await count(id, 'companies'), 1);
  assert.equal(await count(id, 'users', { is_super_admin: true }), 1);
});

test('no Endolite data', async () => {
  const id = 205;
  await provisionTenant(id, owner(id));
  for (const t of ['companies', 'branches', 'users', 'employees', 'email_templates']) {
    const rows = await tk(id).raw(`SELECT row_to_json(x)::text AS j FROM ${t} x`);
    for (const r of rows.rows) assert.doesNotMatch(r.j, /endolite/i, `${t} has Endolite data`);
  }
  const src = fs.readFileSync(path.join(h.SERVER, 'src/tenant/defaults.js'), 'utf8');
  assert.doesNotMatch(src, /endolite/i);
  assert.doesNotMatch(src, /[A-Z]{5}[0-9]{4}[A-Z]/);
});

test('PUBLIC cannot connect', async () => {
  const id = 201; // provisioned above
  const c = await h.prov();
  try {
    await c.query(`CREATE ROLE intruder_hr LOGIN PASSWORD 'x'`);
  } finally { await c.end(); }
  const { Client } = h.serverRequire('pg');
  const x = new Client({ host: process.env.DB_HOST, port: Number(process.env.DB_PORT), database: `t${id}_hr`, user: 'intruder_hr', password: 'x' });
  await assert.rejects(x.connect(), /permission denied for database/);
});

test('demo-reset refuses in real mode', () => {
  const r = spawnSync(process.execPath, ['scripts/demo-reset.js'], {
    cwd: h.SERVER, encoding: 'utf8', timeout: 30000,
    env: { ...process.env, HRMS_MODE: 'real', DEMO_MODE: '1', DB_NAME: 'hrms_demo' },
  });
  assert.equal(r.status, 1);
  assert.match(r.stderr, /HRMS_MODE=real/);
});
