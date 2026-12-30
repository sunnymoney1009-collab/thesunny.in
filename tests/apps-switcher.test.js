// The "Apps" switcher: every app serves an exact copy of shared/apps.js and loads it with its own data-app.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path');
const root = path.join(__dirname, '..');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const SRC = read('shared/apps.js');

const APPS = [
  // [copy served by the app, file that loads it, script src as written there, data-app]
  ['demos/gst-bill/app/assets/apps.js', 'demos/gst-bill/app/inc/layout.php', 'assets/apps.js', 'gst-bill'],
  ['demos/tview/app/assets/apps.js', 'demos/tview/app/includes/header.php', '../assets/apps.js', 'tview'],
  ['demos/hrms/client/public/apps.js', 'demos/hrms/client/index.html', '/apps.js', 'hrms'],
  ['demos/erp/app/public/apps.js', 'demos/erp/app/index.html', '/apps.js', 'endosmart-erp'],
  ['demos/ecom/app/apps.js', 'demos/ecom/app/index.html', 'apps.js', 'ecom'],
];

for (const [copy, page, src, app] of APPS) {
  test(`apps switcher in ${app}: same copy, loaded with data-app`, () => {
    assert.equal(read(copy), SRC, copy + ' differs from shared/apps.js');
    const h = read(page);
    const tag = h.match(new RegExp(`<script src="${src.replace(/[.\/]/g, '\\$&')}(\\?v=\\d+)?" data-app="([a-z-]+)" defer></script>`));
    assert.ok(tag, 'script tag in ' + page);
    assert.equal(tag[2], app);
  });
}

test('apps switcher: every app listed, single-login apps go through the desk, no innerHTML', () => {
  for (const slug of ['gst-bill', 'hrms', 'tview']) assert.ok(SRC.includes(`'https://thesunny.in/desk.html?go=${slug}'`), slug);
  for (const u of ['https://erp.thesunny.in/', 'https://remote.thesunny.in/', 'https://ecom.thesunny.in/', 'https://thesunny.in/desk.html']) assert.ok(SRC.includes(`'${u}'`), u);
  assert.ok(!/innerHTML|insertAdjacentHTML|eval\(|setAttribute\('style'/.test(SRC));
});

test('desk: ?go=<slug> opens that app once the member is loaded; login keeps it', () => {
  const d = read('site/js/desk.js');
  assert.match(d, /get\('go'\)/);
  assert.match(d, /api\('\/api\/open', \{ slug: go/);
  const a = read('site/js/account.js');
  assert.match(a, /desk\\\.html\\\?go=\[a-z0-9-\]\+\$/);
});

test('apps switcher in MeshCentral (remote.thesunny.in): Mailcow nginx serves it same-origin and adds it to every page', () => {
  const s = read('deploy/remote.conf');
  assert.match(s, /location = \/ts-apps\.js \{\s*proxy_pass http:\/\/\$ts_web\/apps\.js;/);
  assert.match(s, /set \$ts_web thesunny-web:8096;/);
  assert.ok(s.includes(`sub_filter '</body>' '<script src="/ts-apps.js?v=1" data-app="pc-remote" defer></script></body>';`));
  assert.ok(s.includes('proxy_set_header Accept-Encoding "";'));
  assert.ok(SRC.includes("['pc-remote',"), 'pc-remote is in the list');
});
