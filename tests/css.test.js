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
    for (const k of ['--bg', '--surface', '--glass', '--border', '--text', '--text-soft', '--accent', '--shadow-1', '--shadow-2', '--radius']) assert.ok(v[k], `${t} ${k}`);
  }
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

test('only Inter font, no Playfair / Special Elite', () => {
  assert.doesNotMatch(css, /Playfair|Special Elite/);
  assert.match(css, /@font-face\s*\{[^}]*inter\.woff2/);
});

test('no-js header is not sticky on narrow screens', () => {
  const m = css.match(/@media\s*\(max-width:\s*1099\.98px\)\s*\{([\s\S]*?)\n\}/);
  assert.ok(m, 'max-width media block missing');
  assert.match(m[1], /:root:not\(\[data-theme\]\)\s+\.site-header\s*\{[^}]*position:\s*static/);
});
