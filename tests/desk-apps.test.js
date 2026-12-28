// Desk skin on the apps: every app links assets/desk.css after its own CSS and uses the site's desk tokens.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path');
const root = path.join(__dirname, '..');
const read = p => fs.readFileSync(path.join(root, p), 'utf8');
const site = read('site/css/style.css');

// token value as declared in the site's light (lamp on) block
function siteToken(name) {
  const block = site.match(/:root\[data-theme="light"\]\{([^}]*)\}/);
  assert.ok(block, 'site light block');
  const m = block[1].match(new RegExp('--' + name + ':([^;]+);'));
  assert.ok(m, 'site token ' + name);
  return m[1].trim();
}

const GST = 'demos/gst-bill/app/';
const gstSkin = () => read(GST + 'assets/desk.css');

test('GST Bill: desk.css is linked right after app.css on app, login and read-only pages', () => {
  for (const f of ['inc/layout.php', 'login.php', 'inc/real.php']) {
    const src = read(GST + f);
    const apps = src.split('assets/app.css').length - 1;
    const desks = src.split('assets/desk.css').length - 1;
    assert.ok(apps > 0, f + ' has app.css');
    assert.equal(desks, apps, f + ': one desk.css per app.css');
    assert.ok(src.indexOf('assets/desk.css') > src.indexOf('assets/app.css'), f + ': desk after app');
  }
});

test('GST Bill: invoice print/view pages stay plain', () => {
  for (const f of ['doc_view.php', 'view.php']) assert.ok(!read(GST + f).includes('desk.css'), f);
});

test('GST Bill: skin uses the site desk tokens (walnut, grain, brass)', () => {
  const s = gstSkin();
  for (const t of ['tex', 'key-blue', 'metal']) assert.ok(s.includes('--' + t + ':' + siteToken(t) + ';'), 'token ' + t);
  assert.match(s, /--desk:#5d3a1f/);
  assert.match(s, /\[data-theme="dark"\][^{]*\{[^}]*--desk:#3a2211/);
  assert.match(s, /color-scheme:light/);
});

test('GST Bill: section colours all become brass, no blue/purple/pink left', () => {
  const s = gstSkin();
  assert.match(s, /body\[class\][^{]*\{[^}]*--acc:#a88332/);
  assert.ok(!/#(2563eb|4f46e5|7c3aed|db2777|3b82f6|8b5cf6|1f6feb)/i.test(s));
});

test('GST Bill: skin covers the colourful pieces', () => {
  const s = gstSkin();
  for (const sel of ['.side', '.hello', '.stat.tile', '.qa a', '.btn.primary', '.side nav a.on', '.bars.colorful .b i', '.send-btns .sb', 'body.auth', '.auth-card', '.foot', '.top h1'])
    assert.ok(s.includes(sel), 'covers ' + sel);
});

test('GST Bill: printing resets to white paper', () => {
  assert.match(gstSkin(), /@media print\s*\{[^@]*body[^{]*\{[^}]*background:#fff/);
});

test('GST Bill: heading font file exists and is referenced', () => {
  assert.match(gstSkin(), /url\("?fonts\/playfair\.woff2"?\)/);
  assert.ok(fs.existsSync(path.join(root, GST, 'assets/fonts/playfair.woff2')));
});

test('GST Bill: version bumped so browsers fetch the skin', () => {
  assert.ok(!read(GST + 'inc/bootstrap.php').includes("define('APP_VERSION', '1.5.8')"));
});

test('GST Bill: tab rows and the editor save bar are paper, never bare wood', () => {
  const s = gstSkin();
  assert.match(s, /\n\.tabs\{background:[^}]*var\(--paper\)/);
  assert.ok(!/--bg:#(5d3a1f|3a2211)/.test(s), '--bg (inline sticky bar) is paper, the desk uses --desk');
});
