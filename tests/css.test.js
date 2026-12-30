// Design-system checks on site/css/style.css (plain regex parsing, no CSS parser dependency).
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const css = fs.readFileSync(path.join(__dirname, '..', 'site', 'css', 'style.css'), 'utf8');

// custom properties declared in the first `<selector>{...}` block (selector matched literally)
function block(selector) {
  const esc = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const m = css.match(new RegExp(esc + '\\s*\\{([^}]*)\\}'));
  assert.ok(m, `block ${selector} missing`);
  const out = {};
  for (const d of m[1].matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)) out[d[1]] = d[2].trim();
  return out;
}
const vars = (t) => block(`:root[data-theme="${t}"]`);

function lum(hex) {
  const h = hex.replace('#', '');
  assert.match(h, /^[0-9a-f]{6}$/i, `not a plain hex colour: ${hex}`);
  const c = [0, 2, 4].map(i => parseInt(h.slice(i, i + 2), 16) / 255)
    .map(x => (x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4));
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}
function contrast(a, b) {
  const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p);
  return (x + 0.05) / (y + 0.05);
}

test('brand tokens exact', () => { for (const [k, v] of [['--navy', '#0B1B3F'], ['--blue', '#1E6BFF'], ['--purple', '#7C5CFF'], ['--white', '#FFFFFF']]) assert.match(css, new RegExp(`${k}:\\s*${v}`, 'i')); });

test('text contrast >= 4.5 in both themes', () => {
  for (const t of ['dark', 'light']) {
    const v = vars(t);
    assert.ok(contrast(v['--text'], v['--bg']) >= 4.5, `${t} --text`);
    assert.ok(contrast(v['--text-soft'], v['--bg']) >= 4.5, `${t} --text-soft`);
  }
});

test('semantic tokens defined in both themes', () => {
  for (const t of ['dark', 'light']) {
    const v = vars(t);
    for (const k of ['--bg', '--surface', '--glass', '--border', '--text', '--text-soft', '--accent', '--shadow-1', '--shadow-2', '--radius', '--tex', '--bevel', '--press', '--sunken', '--metal', '--key-blue']) assert.ok(v[k], `${t} ${k}`);
  }
});

test('material tokens use no images', () => {
  for (const t of ['dark', 'light']) for (const k of ['--tex', '--metal', '--key-blue']) assert.doesNotMatch(vars(t)[k], /url\(/,`${t} ${k}`);
});

test('no-js default repeats dark, media query repeats light', () => {
  assert.deepStrictEqual(block(':root:not([data-theme])'), vars('dark'));
  const m = css.match(/@media\s*\(prefers-color-scheme:\s*light\)\s*\{\s*:root:not\(\[data-theme\]\)\s*\{([^}]*)\}/);
  assert.ok(m, 'light media block missing');
  const light = {};
  for (const d of m[1].matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)) light[d[1]] = d[2].trim();
  assert.deepStrictEqual(light, vars('light'));
});

test('css has no-js theme fallback', () => assert.match(css, /@media\s*\(prefers-color-scheme:\s*light\)\s*\{\s*:root:not\(\[data-theme\]\)/));
test('css has backdrop-filter fallback', () => assert.match(css, /@supports\s+not\s+\(\(backdrop-filter:[^)]*\)\s+or\s+\(-webkit-backdrop-filter:[^)]*\)\)/));
test('reduced motion honoured', () => assert.match(css, /@media\s*\(prefers-reduced-motion:\s*reduce\)/));
test('old skeuomorphic classes gone', () => assert.doesNotMatch(css, /\.(brass|leather|screw|plaque|folder|gauge|keycap|envelope-cta|wax)\b/));

test('component classes defined', () => {
  for (const c of ['wrap', 'section', 'section-head', 'eyebrow', 'hero', 'hero-grid', 'glass', 'card', 'card-3d', 'grid-2', 'grid-3', 'grid-4', 'btn', 'btn-primary', 'btn-ghost', 'btn-cta', 'badge', 'badge-trial', 'chip', 'tag-row', 'timeline', 'stat', 'form', 'status', 'prose', 'reveal', 'site-header', 'site-footer', 'nav', 'drawer-btn', 'theme-toggle', 'cookie']) {
    assert.match(css, new RegExp(`\\.${c}(?![\\w-])`), `.${c} missing`);
  }
});

test('first-day fonts: Inter, Playfair Display, Special Elite', () => {
  for (const f of ['inter', 'playfair', 'special-elite']) assert.match(css, new RegExp('@font-face\\s*\\{[^}]*' + f + '\\.woff2'), f);
});
test('desk pieces are styled', () => {
  for (const c of ['hero-panel', 'frame', 'id-badge', 'dial', 'needle', 'hub', 'cork', 'crt', 'screen', 'envelope', 'seal', 'tile']) assert.match(css, new RegExp(`\\.${c}(?![\\w-])`), `.${c} missing`);
});
test('paper surfaces switch to ink text', () => {
  const m = css.match(/\.card,\.card-3d,\.glass[^{]*\{([^}]*)\}/);
  assert.ok(m, 'paper scope rule missing'); assert.match(m[1], /--text:#2b2118/); assert.match(m[1], /--tex:/);
});
test('first-day walnut desk colours in both themes', () => {
  assert.equal(vars('light')['--bg'], '#5d3a1f'); assert.equal(vars('dark')['--bg'], '#3a2211');
  for (const t of ['dark', 'light']) assert.match(vars(t)['--key-blue'], /#c9a24a/i, t);
});

test('no-js header is not sticky on narrow screens', () => {
  const m = css.match(/@media\s*\(max-width:\s*1099\.98px\)\s*\{([\s\S]*?)\n\}/);
  assert.ok(m, 'max-width media block missing');
  assert.match(m[1], /:root:not\(\[data-theme\]\)\s+\.site-header\s*\{[^}]*position:\s*static/);
});

// declarations of the first rule whose selector list is exactly `sel`
function rule(sel) {
  const esc = sel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const m = css.match(new RegExp('(?:^|[}\\n])\\s*' + esc + '\\s*\\{([^}]*)\\}'));
  assert.ok(m, `rule ${sel} missing`);
  return m[1];
}
test('buttons press in', () => { assert.match(rule('.btn:active'), /var\(--press\)/); assert.match(rule('.btn'), /var\(--bevel\)/); });
test('disabled buttons do not look pressable', () => assert.match(rule('.btn:disabled,.btn[aria-disabled="true"]'), /box-shadow:\s*none/));
test('cards are textured objects', () => { assert.match(rule('.card-3d'), /var\(--tex\)/); assert.match(rule('.card'), /var\(--tex\)/); });
test('fields are sunken', () => assert.match(rule('.form input,.form select,.form textarea'), /var\(--sunken\)/));
test('admin inputs stay compact', () => assert.match(rule('.admin-panel input:not([type="checkbox"]),.admin-panel select'), /min-height:38px/));
test('header and footer are solid material', () => { for (const s of ['.site-header', '.site-footer']) { assert.match(rule(s), /var\(--metal\)/); assert.doesNotMatch(rule(s), /backdrop-filter/); } });
test('plan is a ticket', () => assert.match(css, /\.plan::(before|after)\{[^}]*radial-gradient/));
test('desk card is an app tile', () => assert.match(rule('.desk-card'), /var\(--bevel\)/));
test('reduced motion covers plan and desk card', () => assert.match(css, /prefers-reduced-motion: reduce\)\{[\s\S]*?\.plan[\s\S]*?\.desk-card[^{]*\{[^}]*transform:none/));

test('admin inputs keep a focus ring', () => assert.match(rule('.admin-panel input:not([type="checkbox"]):focus,.admin-panel select:focus'), /0 0 0 3px/));
test('project form toggles keep their track', () => assert.ok(!css.includes('.proj-form label.chk input{width:auto}')));
test('disabled buttons stay flat on hover and press', () => {
  const i = css.lastIndexOf('.btn-primary:active,.btn-cta:active');
  const m = css.slice(i).match(/\.btn:disabled:hover[^{]*\{([^}]*)\}/);
  assert.ok(m, 'disabled hover/active rule after the key buttons'); assert.match(m[1], /box-shadow:none/);
});
test('ticket button sits above the tear line', () => assert.match(rule('.plan > .btn'), /position:relative/));
test('no-js header hides the stitch (header is static there)', () => assert.ok(css.includes(':root:not([data-theme]) .site-header::after{display:none}')));
test('ok/err status lines sit on opaque paper (readable on wood)', () => {
  assert.match(rule('.status.ok,.letter-status.ok'), /#f6eedb/);
  assert.match(rule('.status.err,.letter-status.err'), /#f6eedb/);
});
test('no-backdrop fallback keeps header and footer off ivory', () => {
  const m = css.match(/@supports not \(\(backdrop-filter:none\)[^{]*\{([^}]*)\}/);
  assert.ok(m); assert.ok(!/site-footer|site-header/.test(m[1]));
});
test('input focus ring is opaque brass', () => assert.match(rule('.form input:focus,.form select:focus,.form textarea:focus,.admin-panel input:not([type="checkbox"]):focus,.admin-panel select:focus'), /0 0 0 3px #a88332/));
test('coming-soon folders are not faded', () => assert.ok(!/\.card-soon\{opacity:/.test(css)));
test('no leftover blue on checkboxes/radios', () => {
  assert.ok(!css.includes('#1450D0'));
  assert.ok(!/accent-color:var\(--blue\)/.test(css));
});
test('folder tab text is hidden from screen readers', () => {
  assert.match(css, /content:"SOFTWARE" \/ ""/);
  assert.match(css, /content:"CASE FILE" \/ ""/);
  assert.match(css, /content:"COMING SOON" \/ ""/);
});
test('lamp glow in light theme is soft enough for text contrast', () => {
  assert.ok(!css.includes('--glow-1:rgba(255,214,140,.30)'));
  assert.ok(css.includes('--glow-1:rgba(255,214,140,.18)'));
});
test('pinned cards do not lift under reduced motion', () => assert.ok(css.includes('.cork .card-3d:hover,.cork .card-3d.reveal.in:hover,.chip:hover{transform:none}')));
