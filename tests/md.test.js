const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path'), os = require('os');
const md = require('../tools/md.js');

test('headings paragraphs lists', () => assert.equal(md.toHtml('## Hi\n\nText *em* **b**\n\n- a\n- b'), '<h2>Hi</h2>\n<p>Text <em>em</em> <strong>b</strong></p>\n<ul><li>a</li><li>b</li></ul>'));
test('ordered list and h3 and inline code', () => assert.equal(md.toHtml('### T\n\n1. a\n2. `x<y`'), '<h3>T</h3>\n<ol><li>a</li><li><code>x&lt;y</code></li></ol>'));
test('md escapes raw html', () => assert.equal(md.toHtml('<script>alert(1)</script>'), '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>'));
test('links only http(s) or relative', () => {
  assert.equal(md.toHtml('[x](javascript:alert(1))'), '<p>x</p>');
  assert.equal(md.toHtml('[x](/projects.html)'), '<p><a href="/projects.html">x</a></p>');
  assert.equal(md.toHtml('[x](https://a.b/c)'), '<p><a href="https://a.b/c">x</a></p>');
});
test('code block escaped', () => assert.equal(md.toHtml('```\n<a>\n```'), '<pre><code>&lt;a&gt;</code></pre>'));
test('front matter', () => {
  const f = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'md-')), '2026-12-25-welcome.md');
  fs.writeFileSync(f, '---\ntitle: Welcome\ndate: 2026-12-25\ndescription: Hello there\n---\n\n## Hi\n');
  const p = md.parse(f);
  assert.equal(p.slug, 'welcome'); assert.equal(p.date, '2026-12-25'); assert.equal(p.title, 'Welcome');
  assert.equal(p.description, 'Hello there'); assert.equal(p.html, '<h2>Hi</h2>');
});
test('links reject protocol-relative and backslash forms', () => {
  assert.equal(md.toHtml('[x](/\\evil.com)'), '<p>x</p>');
  assert.equal(md.toHtml('[x](//evil.com)'), '<p>x</p>');
});
