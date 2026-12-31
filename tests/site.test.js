const { test, before } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path'), { execFileSync } = require('child_process');

const ROOT = path.join(__dirname, '..');
const read = f => fs.readFileSync(path.join(ROOT, 'site', f), 'utf8');
const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures', 'ids.json'), 'utf8'));
const PUBLIC_PAGES = ['index', 'about', 'services', 'experience', 'contact', 'plans', 'privacy', 'terms', '404'].map(p => p + '.html').concat(['blog/index.html', 'blog/welcome.html']);
const ALL_PAGES = fs.readdirSync(path.join(ROOT, 'site')).filter(f => f.endsWith('.html'));
const navLabels = h => {
  const nav = h.match(/<nav[^>]*id="nav"[^>]*>([\s\S]*?)<\/nav>/)[1];
  return [...nav.matchAll(/<a class="key[^"]*"[^>]*>([^<]*)<\/a>/g)].map(m => m[1]);
};

before(() => { execFileSync('node', ['build.js'], { cwd: ROOT, stdio: 'pipe' }); });

test('menu order is exact', () => {
  for (const f of PUBLIC_PAGES) {
    assert.deepEqual(navLabels(read(f)), ['HOME', 'ABOUT ME', 'SERVICES', 'ALL PROJECTS', 'MY DASHBOARD', 'EXPERIENCE', 'BLOG', 'CONTACT', 'LOGIN / SIGN UP'], f);
  }
});
test('menu hrefs', () => {
  const nav = read('index.html').match(/<nav[^>]*id="nav"[^>]*>([\s\S]*?)<\/nav>/)[1];
  assert.deepEqual([...nav.matchAll(/<a class="key[^"]*"[^>]*href="([^"]*)"/g)].map(m => m[1]),
    ['/', '/about.html', '/services.html', '/projects.html', '/desk.html', '/experience.html', '/blog/', '/contact.html', '/login.html']);
});
test('trial cta on every public page', () => {
  for (const f of PUBLIC_PAGES) assert.match(read(f), /<a class="btn btn-cta[^"]*" href="\/projects\.html">EXPLORE ALL SOFTWARE – START FREE 90-DAY TRIAL<\/a>/, f);
});
test('theme toggle button in header', () => {
  assert.match(read('index.html'), /<button[^>]*class="theme-toggle"[^>]*aria-label="Switch dark or light theme"/);
});
test('theme script loads before stylesheet, not deferred', () => {
  const h = read('index.html');
  assert.ok(h.indexOf('<script src="/js/theme.js') > -1);
  assert.ok(h.indexOf('<script src="/js/theme.js') < h.indexOf('<link rel="stylesheet"'));
  assert.doesNotMatch(h, /theme\.js[^>]*(defer|async)/);
});
test('no inline scripts except ld+json', () => {
  for (const f of ALL_PAGES) for (const tag of read(f).match(/<script\b[^>]*>/g) || [])
    assert.ok(/\bsrc=/.test(tag) || /application\/ld\+json/.test(tag), f + ': ' + tag);
});
test('every baseline id still exists', () => {
  for (const [f, ids] of Object.entries(fixture)) for (const id of ids) assert.match(read(f), new RegExp(`id="${id}"`), f + ' lost #' + id);
});
test('owner line in footer', () => assert.match(read('index.html'), /I\.T\. Professional \| Infrastructure &amp; Full-Stack Developer/));
test('lamp switch is gone', () => {
  for (const f of ALL_PAGES) assert.doesNotMatch(read(f), /desk lamp|class="switch/i, f);
});
test('theme.js exposes tsTheme and ignores old lamp key', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/theme.js'), 'utf8');
  assert.match(js, /tsTheme/);
  assert.match(js, /prefers-color-scheme: light/);
  assert.doesNotMatch(js, /lamp/);
});

// ---------- Task 3: every page on the new components ----------
test('no old decoration classes in any page', () => { for (const f of ALL_PAGES) assert.doesNotMatch(read(f), /class="[^"]*\b(brass|leather|screw|plaque|folder|gauge|keycap|envelope-cta|wax|gold-foil|engraved)\b/, f); });
test('exactly one h1 per page', () => { for (const f of ALL_PAGES.filter(f => !f.startsWith('google'))) assert.equal((read(f).match(/<h1\b/g) || []).length, 1, f); });
test('content kept', () => {
  const s = read('services.html'); for (const t of ['Servers &amp; IT Infrastructure','Business Email Hosting','Cloud &amp; Hosting','Web, App &amp; AI Development','Tally, ERP &amp; CRM','Backup, Security &amp; VPN']) assert.ok(s.includes(t), t);
});
test('home hero has name, designation, cta', () => { const h = read('index.html'); assert.match(h, /<h1[^>]*>[\s\S]*Sunny Kumar/); assert.ok(h.includes('Infrastructure &amp; Full-Stack Developer')); });
test('cookie banner uses new buttons', () => {
  const h = read('index.html');
  assert.match(h, /class="btn btn-ghost" data-consent="denied"/); assert.match(h, /class="btn btn-primary" data-consent="granted"/);
});
test('js emits no old decoration classes', () => {
  for (const f of ['main.js', 'account.js', 'admin.js']) assert.doesNotMatch(fs.readFileSync(path.join(ROOT, 'site/js', f), 'utf8'), /\b(btn-brass|btn-leather|brass|leather|embossed)\b|class="key\b/, f);
  // gauge needles are gone (#desk-needle stays as the id of the days-left bar)
  assert.doesNotMatch(fs.readFileSync(path.join(ROOT, 'site/js/main.js'), 'utf8'), /needle|data-type/);
  assert.doesNotMatch(fs.readFileSync(path.join(ROOT, 'site/js/account.js'), 'utf8'), /rotate\(/);
});

// ---------- Task 4: blog ----------
test('blog index lists welcome post', () => assert.ok(read('blog/index.html').includes('href="/blog/welcome.html"')));
test('blog post has canonical https://thesunny.in/blog/welcome.html', () => assert.ok(read('blog/welcome.html').includes('<link rel="canonical" href="https://thesunny.in/blog/welcome.html">')));
test('blog index canonical', () => assert.ok(read('blog/index.html').includes('<link rel="canonical" href="https://thesunny.in/blog/">')));
test('blog post uses prose and back link', () => { const h = read('blog/welcome.html'); assert.ok(h.includes('class="prose"')); assert.ok(h.includes('href="/blog/"')); });
test('blog welcome names no customers', () => assert.doesNotMatch(read('blog/welcome.html'), /endolite/i));

// ---------- Task 5: SEO ----------
const title = h => h.match(/<title>([^<]*)<\/title>/)[1];
const desc = h => h.match(/<meta name="description" content="([^"]*)"/)[1];
const ldJson = h => JSON.parse(h.match(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/)[1]);
test('unique titles and descriptions', () => { const seen = new Set(); for (const f of PUBLIC_PAGES) { const t = title(read(f)); assert.ok(!seen.has(t), t); seen.add(t); assert.ok(desc(read(f)).length >= 70 && desc(read(f)).length <= 160, f + ' ' + desc(read(f)).length); } });
test('person job title updated', () => assert.equal(ldJson(read('index.html'))['@graph'].find(x => x['@type'] === 'Person').jobTitle, 'I.T. Professional | Infrastructure & Full-Stack Developer'));
test('theme-color is walnut', () => assert.match(read('index.html'), /<meta name="theme-color" content="#3a2211">/i));
test('home has the first-day desk pieces', () => { const h = read('index.html'); assert.equal((h.match(/class="dial"/g) || []).length, 4); for (const c of ['class="cork"', 'class="crt', 'class="envelope', 'class="id-badge"', 'class="hero-panel']) assert.ok(h.includes(c), c); assert.ok(h.includes('/fonts/playfair.woff2')); });
test('projects page and sitemap are live (PHP), not static files', () => { assert.ok(!fs.existsSync(path.join(ROOT, 'site', 'projects.html'))); assert.ok(!fs.existsSync(path.join(ROOT, 'site', 'sitemap.xml'))); });
test('page shell has every placeholder', () => { const s = fs.readFileSync(path.join(ROOT, 'api', 'tpl', 'shell.html'), 'utf8'); for (const k of ['TITLE', 'DESC', 'CANONICAL', 'URL', 'PAGE', 'HEAD_EXTRA', 'BODY']) assert.ok(s.includes('{{' + k + '}}'), k); });
test('static sitemap list has blog and projects, no desk', () => { const s = fs.readFileSync(path.join(ROOT, 'api', 'tpl', 'sitemap-static.txt'), 'utf8'); for (const u of ['https://thesunny.in/', 'https://thesunny.in/blog/', 'https://thesunny.in/blog/welcome.html', 'https://thesunny.in/projects.html']) assert.ok(s.split('\n').includes(u), u); assert.ok(!s.includes('desk.html') && !s.includes('admin.html')); });
test('home software cards link to /p/<slug>', () => { const h = read('index.html'); for (const s of ['gst-bill', 'pc-remote', 'hrms', 'endosmart-erp', 'tview']) assert.ok(h.includes(`href="/p/${s}"`), s); });
test('admin page has projects tab', () => {
  assert.ok(read('admin.html').includes('data-tab="projects"'));
  const js = read('js/admin.js');
  assert.match(js, /\bprojects\s*[:(]/); assert.ok(js.includes('project-upload') && js.includes('project-save') && js.includes('project-image-delete'));
});

// ---------- Task 7 (phase 3): signup mobile + OTP, WhatsApp ----------
test('signup page has mobile and confirm password', () => {
  const h = read('signup.html');
  assert.ok(h.includes('name="mobile"') && h.includes('type="tel"') && h.includes('name="password2"') && h.includes('id="f-pass2"') && h.includes('id="f-mobile"'));
});
test('verify page has otp form and resend button', () => {
  const h = read('verify.html');
  assert.ok(h.includes('id="otp-form"') && h.includes('id="otp-resend"') && h.includes('pattern="[0-9]{6}"') && h.includes('autocomplete="one-time-code"'));
});
test('every page references ?v=22', () => {
  for (const f of ALL_PAGES.filter(x => !/^google/.test(x))) { const h = read(f); assert.ok(h.includes('?v=22'), f); assert.doesNotMatch(h, /\?v=21/, f); }
});
test('main.js whatsapp button uses DOM methods only', () => {
  const js = read('js/main.js');
  assert.ok(js.includes('wa.me/'));
  const m = js.match(/\/\/ whatsapp start([\s\S]*?)\/\/ whatsapp end/);
  assert.ok(m, 'markers'); assert.doesNotMatch(m[1], /innerHTML/);
});
test('account.js sends to verify page on otp and checks passwords match', () => {
  const js = read('js/account.js');
  assert.ok(js.includes('/verify.html?email=') && js.includes('Passwords do not match.') && js.includes('/api/otp/verify') && js.includes('/api/otp/resend'));
});
test('whatsapp strips non-digits with \D and main.js sets --cookie-h', () => {
  const js = read('js/main.js');
  assert.ok(js.match(/\/\/ whatsapp start([\s\S]*?)\/\/ whatsapp end/)[1].includes('/\\D/g'));
  assert.ok(js.includes("'--cookie-h'"));
});

// ---------- strict template-interpolation checker (shared by admin.js and desk.js tests) ----------
function scanTemplate(s, i) { // s[i] === '`'; returns index after the closing backtick
  for (i++; i < s.length; i++) {
    if (s[i] === '\\') i++;
    else if (s[i] === '`') return i + 1;
    else if (s[i] === '$' && s[i + 1] === '{') { let d = 1; i += 2; while (i < s.length && d) { if (s[i] === '`') { i = scanTemplate(s, i); continue; } if (s[i] === '{') d++; else if (s[i] === '}') d--; i++; } i--; }
  }
  return s.length;
}
function wholeCall(e, names) { // e is exactly one call name( ... ) with nothing after the closing paren
  const m = e.match(/^([A-Za-z_$][\w$]*)\(/); if (!m || !names.includes(m[1])) return false;
  let d = 0;
  for (let i = m[1].length; i < e.length; i++) {
    const c = e[i];
    if (c === "'" || c === '"') { const q = c; for (i++; i < e.length && e[i] !== q; i++) if (e[i] === '\\') i++; }
    else if (c === '`') i = scanTemplate(e, i) - 1;
    else if (c === '(') d++;
    else if (c === ')') { d--; if (d === 0) return i === e.length - 1; }
  }
  return false;
}
function ternary(e) { // top-level "c ? a : b" -> [c, a, b] or null
  let d = 0, q = -1;
  for (let i = 0; i < e.length; i++) {
    const c = e[i];
    if (c === "'" || c === '"') { for (i++; i < e.length && e[i] !== c; i++) if (e[i] === '\\') i++; }
    else if (c === '`') i = scanTemplate(e, i) - 1;
    else if ('([{'.includes(c)) d++; else if (')]}'.includes(c)) d--;
    else if (d === 0 && c === '?' && q < 0) q = i;
    else if (d === 0 && c === ':' && q >= 0) return [e.slice(0, q), e.slice(q + 1, i).trim(), e.slice(i + 1).trim()];
  }
  return null;
}
const RAW_OK = /^(rows\.join\(''\)|kind|hosts|media|view|subs|usage|logins|modes|access\(u\)|shots \|\| '[^'$]*')$/;
function checkInterpolations(js, names, rawOk = RAW_OK) {
  const lit = v => /^'[^'\\$]*'$/.test(v) || /^\d+$/.test(v) || (v[0] === '`' && scanTemplate(v, 0) === v.length);
  const safeVal = v => lit(v) || (/^'[^'\\$]*'\s*\+\s*/.test(v) && wholeCall(v.replace(/^'[^'\\$]*'\s*\+\s*/, ''), names));
  const okRaw = a => rawOk.test(a) || (() => { const t = ternary(a); return !!t && safeVal(t[1]) && safeVal(t[2]); })();
  const okExpr = e => {
    if (wholeCall(e, names.filter(n => n !== 'raw'))) return true;
    if (/^[A-Za-z_$][\w$.]*\.length$/.test(e)) return true;
    if (wholeCall(e, ['raw'])) return names.includes('raw') && okRaw(e.slice(4, -1).trim());
    const t = ternary(e); if (t) return safeVal(t[1]) && safeVal(t[2]);
    const m = e.match(/^(.*?)\.map\(\s*(\([^)]*\)|[\w$]+)\s*=>\s*(?=`)/);
    if (m) {
      // receiver: a plain path, (path || []), Object.entries(path || {}) or an array literal of strings / string pairs
      const recvOk = /^([\w$.]+|\([\w$.]+ \|\| \[\]\)|Object\.entries\([\w$.]+ \|\| \{\}\)|\[('[^']*'(, )?)+\]|\[(\['[^']*', '[^']*'\](, )?)+\])$/.test(m[1].trim());
      return recvOk && /^\s*\)\.join\(('[^']*'|"[^"]*")\)$/.test(e.slice(scanTemplate(e, m[0].length)));
    }
    return false;
  };
  const bad = []; let i = 0;
  while ((i = js.indexOf('${', i)) !== -1) {
    let d = 1, j = i + 2;
    while (j < js.length && d) { if (js[j] === '{') d++; else if (js[j] === '}') d--; j++; }
    const e = js.slice(i + 2, j - 1).trim(); if (!okExpr(e)) bad.push(e); i += 2;
  }
  return bad;
}
test('interpolation checker rejects unsafe and accepts safe snippets', () => {
  const N = ['esc', 'num', 'day', 'stamp', 'raw'];
  for (const s of ['${esc(a) + b}', '${raw(x.name)}', "${list.map(u => u.email).join('')}", '${u.name + l.length}', '${u.name}', '${esc(a)}${b}', "${list.map(u => `<i>${esc(u)}</i>` + u.x).join('')}", "${c ? u.name : 'x'}", '${raw(c ? u.name : \'x\')}', '${esc(a)} + ${b}', "${u.name + list.map(x => `<i>`).join('')}", "${u.name + list.map(x => `<i>`).join(',')}", "${u.name, list.map(x => `<i>`).join('')}"])
    assert.ok(checkInterpolations(s, N).length > 0, 'should reject: ' + s);
  for (const s of ['${esc(a.b(c))}', '${num(x)}', '${list.length}', "${raw(rows.join(''))}", "${list.map(u => `<i>${esc(u.n)}</i>`).join('')}", "${c ? 'a' : 'b'}", "${raw(c ? '<b>x</b>' : 'y ' + esc(z))}", '${raw(c ? `<i>${esc(q)}</i>` : \'\')}'])
    assert.deepEqual(checkInterpolations(s, N), [], 'should accept: ' + s);
});

// ---------- Task 8: dashboard v2 ----------
test('desk page has all sections and loads desk.js after account.js', () => {
  const h = read('desk.html');
  for (const id of ['welcome', 'software', 'recent', 'notifications', 'tickets', 'profile', 'sessions', 'help']) assert.ok(h.includes('id="' + id + '"'), id);
  assert.ok(h.includes('/js/desk.js?v=22'));
  assert.ok(h.indexOf('/js/account.js') < h.indexOf('/js/desk.js'));
  assert.ok(!read('index.html').includes('desk.js'));
});
test('desk.js escapes every template interpolation', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/desk.js'), 'utf8');
  assert.ok((js.match(/[$][{]/g) || []).length > 10);
  assert.deepEqual(checkInterpolations(js, ['esc', 'days', 'date']), []);
});
test('account.js no longer holds the old desk block', () => assert.doesNotMatch(fs.readFileSync(path.join(ROOT, 'site/js/account.js'), 'utf8'), /desk-projects/));
test('desk.js guards all four form submits against double-submit', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/desk.js'), 'utf8');
  const h = js.match(/const guarded = [\s\S]*?\n  };/);
  assert.ok(h, 'guarded helper'); assert.match(h[0], /\.disabled = true/); assert.match(h[0], /finally/); assert.match(h[0], /\.disabled = false/);
  assert.ok((js.match(/guarded\(/g) || []).length >= 4, '4 forms use it');
});

// ---------- Task 9: admin tabs + project-admin mode ----------
test('admin page has the new tabs', () => {
  const h = read('admin.html');
  for (const t of ['users', 'plans', 'payments', 'projects', 'tickets', 'notify', 'reports', 'logins', 'audit', 'settings']) assert.ok(h.includes('data-tab="' + t + '"'), t);
  assert.ok(h.includes('id="admin-who"'));
});
test('admin.js has padmin mode, one base variable and csv link', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/admin.js'), 'utf8');
  assert.ok(js.includes('/api/padmin/') && js.includes('users.csv') && js.includes('/api/admin/'));
  assert.doesNotMatch(js, /fetch\('\/api\/admin\/'/); // paths go through base
  assert.ok(js.includes('base + path'));
});
test('admin.js escapes every template interpolation (nested too)', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/admin.js'), 'utf8');
  assert.ok((js.match(/[$][{]/g) || []).length > 80);
  assert.deepEqual(checkInterpolations(js, ['esc', 'day', 'stamp', 'num', 'raw']), []);
});
test('admin.js guards form submits and button actions against double-submit', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/admin.js'), 'utf8');
  const h = js.match(/const guarded = [\s\S]*?\n  };/);
  assert.ok(h, 'guarded helper'); assert.match(h[0], /\.disabled = true/); assert.match(h[0], /finally/); assert.match(h[0], /\.disabled = false/);
  assert.ok((js.match(/\b(submit|click)\(/g) || []).length >= 15, 'forms and buttons go through guarded helpers');
  assert.doesNotMatch(js, /\.onsubmit = async/);
});

// ---------- Phase 4 Task 4: real app card + Tenants tab ----------
test('desk.js SSO card has Open my app, Export my data, Live demo and posts to /api/open', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/desk.js'), 'utf8');
  for (const t of ['Open my app', 'Export my data', 'Live demo', 'Open (read-only)', 'Preparing your private database… (first time only)', 'Setup failed — we have been told. Please try again later or raise a ticket.']) assert.ok(js.includes(t), t);
  assert.ok(js.includes("'/api/open'") && js.includes('data-open'));
  assert.match(js, /location\.href = j\.url/);
  assert.match(js, /guarded\(/);
  assert.deepEqual(checkInterpolations(js, ['esc', 'days', 'date']), []);
});
test('admin has a Tenants tab; delete asks confirm() then prompt() equal to the db name', () => {
  assert.ok(read('admin.html').includes('data-tab="tenants"'));
  const js = fs.readFileSync(path.join(ROOT, 'site/js/admin.js'), 'utf8');
  const t = js.match(/async tenants\(\)[\s\S]*?\n    },/);
  assert.ok(t, 'tenants tab'); assert.ok(t[0].includes("api('tenants')"));
  assert.match(t[0], /confirm\(/); assert.match(t[0], /prompt\(/); assert.ok(t[0].includes('tenant-delete'));
  assert.ok(t[0].indexOf('confirm(') < t[0].indexOf('prompt('));
  assert.match(t[0], /!==\s*[a-z]+\.db_name/);
});
test('desk.js Recent opens SSO projects through /api/open (data-open), others by host', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/desk.js'), 'utf8');
  const line = js.split('\n').find(l => l.includes("$('#desk-recent').innerHTML"));
  assert.ok(line && /recentKey/.test(line), 'recent render uses recentKey');
  const rec = js.slice(js.indexOf('const recentKey'), js.indexOf("$('#desk-recent').innerHTML"));
  assert.ok(js.includes('const recentKey'), 'recentKey helper');
  assert.match(rec, /p\.sso\s*\?/, 'branches on p.sso');
  // a <button> (guarded() needs one), the same data-open flow as the card's "Open my app"
  assert.match(rec, /<button class="desk-key" type="button" data-open="\$\{esc\(p\.slug\)\}">/, 'SSO entry is a data-open button');
  assert.doesNotMatch(rec.split(':')[0], /p\.host/, 'SSO entry never links the demo host');
  assert.ok(read('css/style.css').includes('#desk-recent button.desk-key{'), 'button styled like the links');
});

test('marketing-agent act page carries no analytics and sends no referrer', () => {
  const h = read('marketing-agent/act.html');
  assert.doesNotMatch(h, /data-ga=|data-gtm=/);
  assert.match(h, /<meta name="referrer" content="no-referrer">/);
  assert.match(h, /noindex/);
});

test('marketing-agent page is noindex and loads mkt.js', () => {
  const h = read('marketing-agent/index.html');
  assert.match(h, /<meta name="robots" content="noindex, nofollow">/);
  assert.match(h, /<script src="\/js\/mkt\.js\?v=[^"]+" defer><\/script>/);
  assert.doesNotMatch(h, /data-ga=|data-gtm=/);
  assert.match(h, /<meta name="referrer" content="no-referrer">/);
  for (const t of ['Overview', 'Email Commands', 'Campaigns', 'Pending', 'Approved', 'Calendar', 'Website Data', 'Music', 'Settings', 'Activity'])
    assert.ok(read('js/mkt.js').includes("'" + t + "'"), 'tab ' + t);
  assert.match(read('js/mkt.js'), /ai-calls/, 'Activity lists AI calls');
  assert.doesNotMatch(read('js/mkt.js'), /innerHTML/, 'no innerHTML with data');
  assert.doesNotMatch(read('js/mkt.js'), /Analytics/);
  assert.match(h, /href="\/admin\.html"/);
});

test('marketing-agent page loads mkt.js v21.5 with connections, My Data and posting status', () => {
  assert.match(read('marketing-agent/index.html'), /\/js\/mkt\.js\?v=22.11"/);
  const js = read('js/mkt.js');
  for (const s of ['oauth/meta/start', 'oauth/google/start', 'mydata-upload', 'pub-retry', 'pub-cancel', 'Check this', 'My Data', 'Posted this month', 'Copy caption'])
    assert.ok(js.includes(s), s);
  assert.doesNotMatch(js, /Nothing is published in Phase 1/);
  assert.doesNotMatch(js, /innerHTML/);
});

test('dial labels name the skill', () => {
  const html = fs.readFileSync(path.join(__dirname, '..', 'site', 'index.html'), 'utf8');
  assert.ok(!/aria-label="\d+%"/.test(html));
  assert.match(html, /role="img" aria-label="[^"]+: \d+%"/);
});
test('CRT steps keep list semantics', () => {
  const html = fs.readFileSync(path.join(__dirname, '..', 'site', 'index.html'), 'utf8');
  assert.match(html, /<ol class="steps" role="list">/);
});

test('member marketing dashboard page', () => {
  const h = read('marketing-agent/dashboard/index.html');
  assert.match(h, /<meta name="robots" content="noindex, nofollow">/);
  assert.match(h, /data-mode="member"/);
  assert.match(h, /\/js\/mkt\.js\?v=22.11"/);
  assert.match(read('marketing-agent/index.html'), /\/js\/mkt\.js\?v=22.11"/);
  const js = read('js/mkt.js');
  for (const s of ["'/api/mkt/my/'", "'onboard'", "'workspaces'", 'Not verified yet', 'Software & IT']) assert.ok(js.includes(s), s);
  assert.doesNotMatch(js, /innerHTML/);
  assert.ok(read('js/desk.js').includes('open_url'));
});

test('member dashboard M2 tabs', () => {
  const js = read('js/mkt.js');
  for (const s of ["'brand'", "'websites'", "'website-verify'", "'kb-refresh'", "'mydata-upload'", 'thesunny-verify', '.docx', "type: 'color'", "'mydata-file'"]) assert.ok(js.includes(s), s);
  assert.doesNotMatch(js, /innerHTML/);
  assert.match(read('marketing-agent/dashboard/index.html'), /\/js\/mkt\.js\?v=22.11"/);
  assert.match(read('marketing-agent/index.html'), /\/js\/mkt\.js\?v=22.11"/);
});

test('admin credit note field says it is shown only to admins', () => {
  const js = fs.readFileSync(path.join(ROOT, 'site/js/admin.js'), 'utf8');
  assert.match(js, /<label>Note \(shown only to admins\) <input name="note"/);
});

test('act page loads mkt-act.js v22.1', () => {
  assert.match(read('marketing-agent/act.html'), /\/js\/mkt-act\.js\?v=22.1"/);
});

test('privacy has Limited Use sentence and data-deletion link; data-deletion page built', () => {
  const p = read('privacy.html'), d = read('data-deletion.html');
  assert.ok(p.includes(`thesunny.in's use and transfer of information received from Google APIs to any other app will adhere to the <a href="https://developers.google.com/terms/api-services-user-data-policy">Google API Services User Data Policy</a>, including the Limited Use requirements.`));
  assert.match(p, /href="\/data-deletion\.html"/);
  assert.match(p, /AI Marketing Agent and your social accounts/);
  assert.match(d, /Delete your data/);
  assert.match(d, /\/js\/deletion\.js\?v=/);
  assert.match(d, /id="del-status"/);
  assert.match(fs.readFileSync(path.join(ROOT, 'api', 'tpl', 'sitemap-static.txt'), 'utf8'), /data-deletion/);
  // Private names live in an untracked file so the public repo never carries them.
  const pn = path.join(__dirname, 'private-names.local');
  const names = fs.existsSync(pn) ? fs.readFileSync(pn, 'utf8').split(/\s+/).map(s => s.trim()).filter(Boolean) : [];
  for (const h of [p, d]) for (const n of names) assert.ok(!h.toLowerCase().includes(n.toLowerCase()), 'a private name is on a legal page');
});

test('legal pages keep their own Last updated line', () => {
  assert.ok(read('terms.html').includes('Last updated: 20 December 2026 (accounts, plans &amp; online payment added)'), 'terms keeps its old line');
  assert.ok(read('privacy.html').includes('Last updated: 30 December 2026 (AI Marketing Agent and social accounts added)'));
  assert.ok(read('data-deletion.html').includes('Last updated: 30 December 2026</small>'), 'data-deletion has no note');
});

test('admin page has a Marketing tab between Reports and Logins and loads admin.js v22.2', () => {
  const h = read('admin.html');
  assert.match(h, /data-tab="reports">Reports<\/button><button class="btn btn-ghost" data-tab="marketing">Marketing<\/button><button class="btn btn-ghost" data-tab="logins"/);
  assert.match(h, /\/js\/admin\.js\?v=22.2"/);
  assert.match(read('marketing-agent/index.html'), /\/js\/mkt\.js\?v=22.11"/);
  assert.match(read('marketing-agent/dashboard/index.html'), /\/js\/mkt\.js\?v=22.11"/);
});

test('services: the ten offered services sit in the card they belong to', () => {
  const s = read('services.html');
  const cardOf = t => { const i = s.indexOf('<h3>' + t + '</h3>'); assert.ok(i > 0, 'card ' + t); return s.slice(i, s.indexOf('</article>', i)); };
  const want = {
    'Servers &amp; IT Infrastructure': ['In-house server hosting'],
    'Business Email Hosting': ['Private email hosting'],
    'Cloud &amp; Hosting': ['Cloud &amp; IT infrastructure management'],
    'Web, App &amp; AI Development': ['AI agent development &amp; integration', 'AI tools &amp; business process automation', 'Web &amp; application portal development'],
    'Tally, ERP &amp; CRM': ['ERP &amp; CRM management', 'Workflow automation &amp; optimization'],
    'Backup, Security &amp; VPN': ['Firewall solutions &amp; development', 'Endpoint security solutions &amp; management'],
  };
  for (const [card, items] of Object.entries(want)) for (const it of items) assert.ok(cardOf(card).includes('<li>' + it + '</li>'), card + ' has ' + it);
});

test('account.js opens a project by slug and uses open_url (marketing agent dashboard) before the demo host', () => {
  const js = read('js/account.js');
  assert.ok(js.includes('[data-demo-slug],[data-demo-host]'), 'selects both attributes');
  assert.ok(js.includes('x.slug === a.dataset.demoSlug'), 'finds by slug');
  assert.ok(js.includes("p.open_url || 'https://' + p.host + '/'"), 'open_url first');
  assert.match(read('index.html'), /\/js\/account\.js\?v=22\.1"/);
});
