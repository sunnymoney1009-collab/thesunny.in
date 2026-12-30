// Offline checks of the live two-member E2E script (tests/e2e-mkt.js). Nothing here touches a network.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const SCRIPT = path.join(__dirname, 'e2e-mkt.js');

test('no env: exits 2 with a usage line, before any network call', () => {
  const env = { ...process.env };
  for (const k of ['E2E_BASE', 'E2E_A_EMAIL', 'E2E_A_PASS', 'E2E_B_EMAIL', 'E2E_B_PASS']) delete env[k];
  env.E2E_BASE = 'http://127.0.0.1:1'; // would fail loudly if it were ever used
  const r = spawnSync(process.execPath, [SCRIPT], { env, encoding: 'utf8', timeout: 15000 });
  assert.strictEqual(r.status, 2);
  assert.match(r.stdout + r.stderr, /usage/i);
});

test('one missing variable is enough for exit 2', () => {
  const env = { ...process.env, E2E_A_EMAIL: 'x', E2E_A_PASS: 'x', E2E_B_EMAIL: 'x' };
  delete env.E2E_B_PASS;
  const r = spawnSync(process.execPath, [SCRIPT], { env, encoding: 'utf8', timeout: 15000 });
  assert.strictEqual(r.status, 2);
});

test('crossChecks builds 404 expectations from B ids, with B ws on every path', () => {
  const { crossChecks } = require('./e2e-mkt.js');
  const a = { ws: 5, campaign_id: 1, file_id: 1, site_id: 1 };
  const b = { ws: 9, campaign_id: 41, file_id: 42, site_id: 43 };
  const list = crossChecks(a, b);
  assert.ok(Array.isArray(list) && list.length >= 8);
  for (const c of list) {
    assert.strictEqual(c.expect, 404);
    assert.ok(['GET', 'POST'].includes(c.method));
    assert.ok(c.name && c.path.startsWith('/api/mkt/my/'));
    assert.match(c.path, /[?&]ws=9(&|$)/);
    assert.doesNotMatch(c.path, /ws=5/);
  }
  const has = re => list.some(c => re.test(c.path));
  assert.ok(has(/my\/overview/) && has(/my\/campaigns/) && has(/my\/mydata\?/) && has(/my\/websites/) && has(/my\/brand/));
  assert.ok(list.some(c => /my\/campaign\?/.test(c.path) && /id=41/.test(c.path)));
  assert.ok(list.some(c => /my\/mydata-file\?/.test(c.path) && /id=42/.test(c.path)));
  assert.ok(list.some(c => c.method === 'POST' && /my\/brand/.test(c.path)));
  assert.ok(list.some(c => c.method === 'POST' && /website-delete/.test(c.path) && JSON.stringify(c.body || {}).includes('43')));
});

test('crossChecks skips a check whose id is missing', () => {
  const { crossChecks } = require('./e2e-mkt.js');
  const list = crossChecks({ ws: 1 }, { ws: 2, campaign_id: null, file_id: null, site_id: null });
  assert.ok(!list.some(c => /my\/campaign\?|mydata-file|website-delete/.test(c.path)));
  assert.ok(list.some(c => /my\/overview/.test(c.path)));
});

test('the script holds no @ address and no password literal', () => {
  const src = fs.readFileSync(SCRIPT, 'utf8');
  assert.doesNotMatch(src, /[\w.+-]+@[\w-]+\.[\w.]+/);
  assert.doesNotMatch(src, /pass(word)?\s*[:=]\s*['"][^'"]+['"]/i);
});

test('skippedChecks names each omitted check and why', () => {
  const { skippedChecks, summaryLine } = require('./e2e-mkt.js');
  const s = skippedChecks({ ws: 2, campaign_id: null, file_id: 3, site_id: '' });
  assert.deepStrictEqual(s.map(x => x.line), [
    "SKIP B's first campaign (B has no campaign)",
    "SKIP B's first site (delete) (B has no website)",
  ]);
  assert.strictEqual(skippedChecks({ ws: 2, campaign_id: 1, file_id: 1, site_id: 1 }).length, 0);
  assert.strictEqual(skippedChecks({ ws: 2 }).length, 3);
  assert.ok(skippedChecks({ ws: 2 }).some(x => /My Data file/.test(x.line)));
  assert.strictEqual(summaryLine(0, 0), 'all checks passed');
  assert.strictEqual(summaryLine(0, 2), 'all checks passed, 2 skipped');
  assert.match(summaryLine(1, 2), /1 check\(s\) FAILED/);
});
