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

// ---------- TVIEW (tview demo + receivables real app share demos/tview/app) ----------
const TV = 'demos/tview/app/';
const tvSkin = () => read(TV + 'assets/desk.css');

test('TVIEW: desk.css is the last stylesheet on app pages and login', () => {
  for (const f of ['includes/header.php', 'login.php']) {
    const src = read(TV + f);
    const head = src.slice(0, src.indexOf('</head>'));
    assert.ok(head.includes('assets/desk.css?v='), f + ' links desk.css');
    const lastCss = Math.max(head.lastIndexOf('stylesheet'), head.lastIndexOf('</style>'));
    assert.ok(head.lastIndexOf('assets/desk.css') > head.lastIndexOf('bootstrap.min.css'), f + ': after bootstrap');
    assert.ok(head.lastIndexOf('desk.css') >= head.lastIndexOf('app.css?'), f + ': after app.css');
    assert.ok(!head.slice(head.lastIndexOf('desk.css')).includes('<style'), f + ': no inline style after desk.css');
    assert.ok(lastCss > 0);
    assert.match(src, /name="theme-color" content="#3a2211"/, f + ' theme-color walnut');
  }
});

test('TVIEW: print pages stay plain', () => {
  for (const f of ['includes/print_layout.php', 'admin/print_invoice.php']) assert.ok(!read(TV + f).includes('desk.css'), f);
});

test('TVIEW: skin uses the site desk tokens and paper for Bootstrap surfaces', () => {
  const s = tvSkin();
  for (const t of ['tex', 'key-blue', 'metal']) assert.ok(s.includes('--' + t + ':' + siteToken(t) + ';'), 'token ' + t);
  assert.match(s, /--desk:#5d3a1f/);
  assert.match(s, /--bs-body-bg:#f6eedb/);
  assert.match(s, /--bs-body-color:#2b2118/);
});

test('TVIEW: colourful tiles, cards and pills are re-skinned', () => {
  const s = tvSkin();
  for (const sel of ['.sidebar-col', '.mobile-bar', '.bottom-nav', '.dkpi[class]', '.kpi[class]', '.tcard[class]', '.viz-card[class]', '.sec-grid > .sec-card[class]', '.rtab.active', '.period-bar', '.page-head h3', '.cw-pill', '.fab', '.btn-primary', 'main'])
    assert.ok(s.includes(sel), 'covers ' + sel);
  assert.ok(!/#(4338ca|2563eb|7c3aed|9333ea|c026d3|db2777|2a78d6|4f8cff)/i.test(s), 'no blue/purple/pink in the skin');
});

test('TVIEW: printing resets to white and the font is there', () => {
  const s = tvSkin();
  assert.match(s, /@media print\s*\{[^@]*body[^{]*\{[^}]*background:#fff/);
  assert.match(s, /url\("?fonts\/playfair\.woff2"?\)/);
  assert.ok(fs.existsSync(path.join(root, TV, 'assets/fonts/playfair.woff2')));
});

test('TVIEW: the ledger pad never changes the Bootstrap column width (no margin on main)', () => {
  const s = tvSkin();
  assert.ok(!/(^|[}\s])main\{[^}]*margin/.test(s), 'main has no margin');
  assert.match(s, /main::before\{[^}]*position:absolute/);
});

test('TVIEW: phone table cards are paper (no white/pink cards)', () => {
  const s = tvSkin();
  assert.match(s, /table\.stack-sm tr[^{]*\{[^}]*background:var\(--paper\)/);
  assert.match(s, /table\.co-wise tbody tr[^{]*\{[^}]*background:var\(--paper\)/);
});

// ---------- HRMS (hrms demo + hr real app share demos/hrms) ----------
const HR = 'demos/hrms/client/';
const hrDesk = () => {
  const s = read(HR + 'src/themes.css');
  const i = s.indexOf('/* ---- DESK (thesunny.in) ---- */');
  assert.ok(i >= 0, 'desk block in themes.css');
  return s.slice(i);
};

test('HRMS: Desk is the first and default UI style', () => {
  const u = read(HR + 'src/lib/uiStyle.js');
  assert.match(u, /UI_STYLES = \[\s*\['desk',/);
  assert.match(u, /return 'desk';/);
});

test('HRMS: desk style uses the site tokens and covers the shell', () => {
  const s = hrDesk();
  for (const t of ['tex', 'key-blue', 'metal']) assert.ok(s.includes('--' + t + ':' + siteToken(t) + ';'), 'token ' + t);
  assert.match(s, /--desk:#5d3a1f/);
  for (const sel of [".app-shell", ".app-sidebar", ".app-topbar", "main::before", ".card", ".btn-primary", ".btn-danger", ".input", "thead", ".bg-brand-700", ".text-brand-700", ".bg-white"])
    assert.ok(s.includes("html[data-ui='desk'] " + sel), 'covers ' + sel);
  assert.ok(!/(^|[}\s])html\[data-ui='desk'\] main\s*\{[^}]*margin/.test(s), 'main keeps its width');
});

test('HRMS: printing resets to white; font and theme-color are walnut', () => {
  const s = hrDesk();
  assert.match(s, /@media print\s*\{[^@]*body[^{]*\{[^}]*background:#fff/);
  assert.match(s, /url\('?\/fonts\/playfair\.woff2'?\)/);
  assert.ok(fs.existsSync(path.join(root, HR, 'public/fonts/playfair.woff2')));
  assert.match(read(HR + 'index.html'), /name="theme-color" content="#3a2211"/);
});

test('HRMS: sidebar stays dark wood and the shell stays walnut (beats bg-brand-900 / bg-slate-50)', () => {
  const s = hrDesk();
  assert.match(s, /\.bg-brand-900:not\(\.app-sidebar\)/);
  assert.match(s, /html\[data-ui='desk'\] \.app-shell\.app-shell[^{]*\{[^}]*var\(--desk\)/);
});

test('HRMS: only skeuomorphic styles can be chosen (Desk default, Skeuomorphism)', () => {
  const u = read(HR + 'src/lib/uiStyle.js');
  const keys = [...u.matchAll(/\['(\w+)', '/g)].map(m => m[1]);
  assert.deepEqual(keys, ['desk', 'skeuo']);
  const t = read(HR + 'src/themes.css');
  assert.ok(!/data-ui='(neu|clay|classic)'/.test(t), 'no flat/soft style CSS left');
});

// ---------- ERP demo (erp.thesunny.in, Tailwind v4: colours are CSS variables) ----------
const ERP = 'demos/erp/app/';
const erpSkin = () => read(ERP + 'src/desk.css');

test('ERP: desk.css is imported after index.css', () => {
  const m = read(ERP + 'src/main.jsx');
  assert.ok(m.includes("import './desk.css'"), 'imports desk.css');
  assert.ok(m.indexOf("import './desk.css'") > m.indexOf("import './index.css'"), 'after index.css');
});

test('ERP: skin uses the site tokens and remaps the Tailwind palette to materials', () => {
  const s = erpSkin();
  for (const t of ['tex', 'key-blue', 'metal']) assert.ok(s.includes('--' + t + ':' + siteToken(t) + ';'), 'token ' + t);
  assert.match(s, /--desk:#5d3a1f/);
  for (const fam of ['slate', 'teal', 'blue', 'indigo', 'green', 'emerald', 'red', 'rose', 'orange', 'amber', 'yellow', 'purple', 'violet', 'pink', 'sky', 'cyan', 'gray'])
    for (const n of [50, 100, 500, 600, 700, 900]) assert.match(s, new RegExp('--color-' + fam + '-' + n + ':#[0-9a-f]{6}'), fam + '-' + n);
  assert.match(s, /--color-white:#fffaf0/);
  assert.match(s, /main::before\{[^}]*position:absolute/);
});

test('ERP: header has no teal/cyan glow left', () => {
  const h = read(ERP + 'src/components/Header.jsx');
  assert.ok(!/#22d3ee|#065f46|#115e59|#0d9488|#0e7490|rgba\(6,182,212|rgba\(34,211,238/i.test(h));
});

test('ERP: print resets to white, font and theme-color are walnut', () => {
  const s = erpSkin();
  assert.match(s, /@media print\s*\{[^@]*body[^{]*\{[^}]*background:#fff/);
  assert.match(s, /url\('?\/fonts\/playfair\.woff2'?\)/);
  assert.ok(fs.existsSync(path.join(root, ERP, 'public/fonts/playfair.woff2')));
  assert.match(read(ERP + 'index.html'), /name="theme-color" content="#3a2211"/);
});

// ---------- Tally Web demo: retired 2026-12-27 ----------
test('Tally Web demo source is gone', () => {
  assert.ok(!fs.existsSync(path.join(root, 'demos/tally-web')));
});

// ---------- E-commerce GSTR-1 tool (ecom.thesunny.in, static) ----------
const EC = 'demos/ecom/app/';
const ecSkin = () => read(EC + 'desk.css');

test('E-com tool: desk.css is linked after style.css, theme-color walnut, back link to thesunny.in', () => {
  const h = read(EC + 'index.html');
  assert.ok(h.includes('href="desk.css'), 'links desk.css');
  assert.ok(h.indexOf('desk.css') > h.indexOf('style.css'), 'after style.css');
  assert.match(h, /name="theme-color" content="#3a2211"/);
  assert.match(h, /href="https:\/\/thesunny\.in\/"/);
});

test('E-com tool: skin uses the site tokens and covers every surface', () => {
  const s = ecSkin();
  for (const t of ['tex', 'key-blue', 'metal']) assert.ok(s.includes('--' + t + ':' + siteToken(t) + ';'), 'token ' + t);
  assert.match(s, /--desk:#5d3a1f/);
  for (const sel of ['.top', '.card', '.n', '.btn.pri', '.drop', '.kpi', '.tabs button', '.tbl-wrap th', 'input', '.msg.err', '.foot', '#plat'])
    assert.ok(s.includes(sel), 'covers ' + sel);
  assert.ok(!/#(1f6b4c|2e8b62|f4f7f5)/i.test(s), 'no old green left in the skin');
  assert.ok(fs.existsSync(path.join(root, EC, 'fonts/playfair.woff2')));
});
