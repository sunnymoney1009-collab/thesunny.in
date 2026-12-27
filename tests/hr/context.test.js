// Tenant context + per-tenant pools (Rulings H2/H3): config/db.js in real mode resolves to the current
// tenant's own knex, connected as that tenant's own role, and fails closed without a context.
'use strict';
process.env.HRMS_MODE = 'real';
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const h = require('./helpers');

const A = 101;
const B = 102;
const ctx = h.server('src/tenant/context');
const pools = h.server('src/tenant/pools');
const db = h.server('src/config/db');

before(async () => {
  await h.createTenant(A);
  await h.createTenant(B);
});
after(() => pools.destroyAll());

const inTenant = (tenantId, fn) => ctx.run({ tenantId, grantId: 1, readOnly: false }, fn);
const noContext = (e) => e.status === 500 && e.code === 'NO_TENANT_CONTEXT';

test('real mode: knex outside context throws NO_TENANT_CONTEXT', async () => {
  assert.equal(ctx.isReal(), true);
  assert.equal(ctx.current(), undefined);
  assert.equal(typeof db, 'function');
  assert.throws(() => db('settings'), noContext);
  // raw() outside a context only builds a fragment (modules do so when they load); running it fails closed
  await assert.rejects(async () => db.raw('select 1'), noContext);
  assert.equal(db.raw('x = ?', [1]).toSQL().sql, 'x = ?');
  assert.throws(() => db.transaction, noContext);
  assert.throws(() => db.schema, noContext);
});

test('queries in context A see only A', async () => {
  const dbName = await inTenant(A, async () => (await db.raw('select current_database() as d, current_user as u')).rows[0]);
  assert.deepEqual(dbName, { d: `t${A}_hr`, u: `u${A}_hr` });

  await inTenant(A, () => db('settings').insert({ key: 'only_a', value: JSON.stringify('a'), category: 'test' }));
  const inA = await inTenant(A, () => db('settings').where({ key: 'only_a' }));
  assert.equal(inA.length, 1);
  const inB = await inTenant(B, () => db('settings').where({ key: 'only_a' }));
  assert.equal(inB.length, 0);

  // Forwarded methods keep their `this` (transaction, fn, schema) and stay in the tenant's database.
  const viaTrx = await inTenant(B, () => db.transaction(async (trx) => {
    await trx('settings').insert({ key: 'only_b', value: JSON.stringify('b'), category: 'test', updated_at: db.fn.now() });
    return trx('settings').where({ key: 'only_b' }).count({ n: '*' }).first();
  }));
  assert.equal(Number(viaTrx.n), 1);
  assert.equal(await inTenant(B, () => db.schema.hasTable('settings')), true);
  const bInA = await inTenant(A, () => db('settings').where({ key: 'only_b' }));
  assert.equal(bInA.length, 0);
});

test('role B cannot connect to t<A>_hr', async () => {
  await assert.rejects(h.connectAs(B, A), /permission denied for database/);
  const own = await h.connectAs(B, B);
  await own.end();
});

test('bad tenant id rejected', () => {
  for (const bad of [0, '1;drop', -1, 1.5, 1e10, '', null, undefined, 'abc', '12 ']) {
    assert.throws(() => pools.tenantKnex(bad), `tenantKnex(${JSON.stringify(bad)}) should throw`);
  }
});

test('demo mode: db.js is the plain knex singleton', () => {
  const env = { ...process.env };
  delete env.HRMS_MODE;
  const code = `
    const db = require('./src/config/db');
    const again = require('./src/config/db');
    const out = { fn: typeof db, raw: typeof db.raw, proxy: require('util').types.isProxy(db),
      same: db === again, database: db.client.config.connection.database };
    db.destroy().then(() => process.stdout.write(JSON.stringify(out)));`;
  const r = spawnSync(process.execPath, ['-e', code], { cwd: h.SERVER, env, encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr);
  assert.deepEqual(JSON.parse(r.stdout), { fn: 'function', raw: 'function', proxy: false, same: true, database: 'hrms' });
});

test('pool cache evicts LRU over 50', async () => {
  assert.equal(pools._cap(), 50);
  pools._setCap(3);
  try {
    const k1 = pools.tenantKnex(901);
    pools.tenantKnex(902);
    pools.tenantKnex(903);
    assert.equal(pools.tenantKnex(901), k1, 'cached instance is reused');
    pools.tenantKnex(904); // 902 is now least recently used
    assert.deepEqual(pools._ids().sort(), [901, 903, 904]);
    const k3 = pools.tenantKnex(903);
    pools.tenantKnex(905); // evicts 901
    assert.deepEqual(pools._ids().sort(), [903, 904, 905]);
    await new Promise((r) => setImmediate(r));
    assert.equal(k1.client.pool, undefined, 'evicted knex is destroyed');
    assert.notEqual(k3.client.pool, undefined);
    assert.notEqual(pools.tenantKnex(901), k1, 'evicted tenant gets a fresh knex');
    await pools.destroyTenant(901);
    assert.equal(pools._ids().includes(901), false);
  } finally {
    pools._setCap(50);
    for (const id of [901, 902, 903, 904, 905]) await pools.destroyTenant(id);
  }
});
