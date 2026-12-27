// HRMS client real-mode UI: builds the client, greps the bundle. The bundle is served to customers (and the public
// demo), so it must not name Endolite (anti-goal: no Endolite data reachable by customers) at all.
'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '../..');
const CLIENT = path.join(ROOT, 'demos/hrms/client');
const run = (cmd, cwd) => execSync(cmd, { cwd, stdio: 'pipe', encoding: 'utf8', maxBuffer: 1 << 26 });

function newestMtime(dir, skip) {
  let m = 0;
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (skip.includes(e.name)) continue;
    const p = path.join(dir, e.name);
    m = Math.max(m, e.isDirectory() ? newestMtime(p, skip) : fs.statSync(p).mtimeMs);
  }
  return m;
}

function bundle(dir) {
  const assets = path.join(dir, 'dist/assets');
  return fs.readdirSync(assets).filter((f) => f.endsWith('.js'))
    .map((f) => fs.readFileSync(path.join(assets, f), 'utf8')).join('\n');
}

function ensureBuilt() {
  if (!fs.existsSync(path.join(CLIENT, 'node_modules'))) run('npm ci --no-audit --no-fund', CLIENT);
  const idx = path.join(CLIENT, 'dist/index.html');
  const fresh = fs.existsSync(idx) && fs.statSync(idx).mtimeMs > newestMtime(CLIENT, ['node_modules', 'dist']);
  if (!fresh) run('npm run build', CLIENT);
}

test('client bundle has the real-mode UI and no Endolite strings', { timeout: 900000 }, () => {
  ensureBuilt();
  const js = bundle(CLIENT);
  assert.ok(js.includes('auth/mode'), 'bundle fetches /auth/mode');
  assert.ok(js.includes('SESSION_ENDED'), 'bundle handles SESSION_ENDED');
  assert.ok(js.includes('READ_ONLY'), 'bundle handles READ_ONLY');
  assert.ok(js.includes('Your plan has ended. You can view and export your data. To keep working, choose a plan.'), 'banner sentence');
  assert.ok(js.includes('https://thesunny.in/desk.html'), 'banner link');
  assert.ok(js.includes('tenant/export'), 'export link');
  assert.ok(js.includes('Back to thesunny.in'), 'back link');
  assert.deepEqual(js.match(/.{0,40}endolite.{0,40}/gi) || [], [], 'no Endolite strings in the bundle');
  assert.doesNotMatch(js, /Seema/, 'no staff first names from the import');
});

test('node_modules and dist are git-ignored', () => {
  for (const p of ['demos/hrms/client/node_modules/x', 'demos/hrms/client/dist/x']) {
    assert.doesNotThrow(() => run(`git check-ignore -q ${p}`, ROOT), `${p} ignored`);
  }
});
