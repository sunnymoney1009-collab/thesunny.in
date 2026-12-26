// Phase 3 end-to-end check in a real (headless) Chrome against a LOCAL php dev server with a temp SQLite DB.
// Run: node tests/e2e-phase3.js   (Node 24, Chrome, PHP with the extension flags below; no npm packages)
// LOCAL ONLY: it never contacts a server, a live site or a real mailbox. Mail goes to a temp dir (TS_MAIL_FAKE_DIR).
// Screenshots go to E2E_SHOTS (default: <tmp>/ts-e2e-shots). It stops only the PHP and Chrome processes it started.
const { spawn, execFileSync } = require('node:child_process');
const fs = require('node:fs'), path = require('node:path'), os = require('node:os'), net = require('node:net'), crypto = require('node:crypto');

const ROOT = path.resolve(__dirname, '..');
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const SHOTS = process.env.E2E_SHOTS || path.join(os.tmpdir(), 'ts-e2e-shots');
const PHP_FLAGS = ['-d', 'extension_dir=C:/php/ext', '-d', 'extension=pdo_sqlite', '-d', 'extension=openssl', '-d', 'extension=mbstring', '-d', 'extension=gd', '-d', 'extension=fileinfo'];
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'ts-e2e-'));
const DB = path.join(TMP, 'e2e.sqlite'), UPL = path.join(TMP, 'up'), MAIL = path.join(TMP, 'mail'), PROF = path.join(TMP, 'chrome-prof'), KEY = path.join(TMP, 'captcha.key');
[UPL, MAIL, PROF, SHOTS].forEach(d => fs.mkdirSync(d, { recursive: true }));
fs.writeFileSync(KEY, crypto.randomBytes(32).toString('hex'));

const ENV = { ...process.env, TS_DB: DB, TS_COOKIE_DOMAIN: '', TS_UPLOADS: UPL, TS_MAIL_FAKE_DIR: MAIL, TS_CAPTCHA_KEY: KEY };
const ADMIN = { user: 'e2eadmin', password: 'E2e-Admin-Pass-1', secret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP' };
const CUST = { name: 'E2E Customer', email: 'e2e.customer@example.test', mobile: '98765 43210', password: 'E2e-Customer-Pass-1' };

const sleep = ms => new Promise(r => setTimeout(r, ms));
const freePort = () => new Promise((res, rej) => { const s = net.createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => res(p)); }); s.on('error', rej); });
const steps = [];
const log = m => { steps.push(m); console.log('  ok  ' + m); };
const check = (cond, msg) => { if (!cond) throw new Error('ASSERT: ' + msg); log(msg); };

// ---------- TOTP (RFC 6238, SHA1, 6 digits) ----------
const b32 = s => { const A = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; for (const c of s) bits += A.indexOf(c).toString(2).padStart(5, '0'); const out = []; for (let i = 0; i + 8 <= bits.length; i += 8) out.push(parseInt(bits.slice(i, i + 8), 2)); return Buffer.from(out); };
const totp = (secret, t = Date.now()) => {
  const buf = Buffer.alloc(8); buf.writeBigUInt64BE(BigInt(Math.floor(t / 30000)));
  const h = crypto.createHmac('sha1', b32(secret)).update(buf).digest(); const o = h[19] & 15;
  return String(((h[o] & 0x7f) << 24 | h[o + 1] << 16 | h[o + 2] << 8 | h[o + 3]) % 1e6).padStart(6, '0');
};

// ---------- PHP helpers ----------
const phpRun = (file, args = []) => execFileSync('php', [...PHP_FLAGS, file, ...args], { env: ENV, cwd: ROOT, encoding: 'utf8' });
const setupPhp = path.join(TMP, 'setup-admin.php');
fs.writeFileSync(setupPhp, `<?php
require ${JSON.stringify(ROOT.replace(/\\/g, '/') + '/api/boot.php')};
db()->prepare('INSERT INTO admin (user, pass_hash, totp_secret) VALUES (?,?,?)')->execute([$argv[1], password_hash($argv[2], PASSWORD_DEFAULT), $argv[3]]);
echo "admin created\\n";
`);

let php, chrome, ws, id = 0, base;
const waits = {}, pageErrors = []; let expect401Probe = false;
const killTree = p => { if (!p || p.exitCode !== null || !p.pid) return; try { if (process.platform === 'win32') execFileSync('taskkill', ['/PID', String(p.pid), '/T', '/F'], { stdio: 'ignore' }); else p.kill('SIGKILL'); } catch (_) { /* already gone */ } };

const send = (method, params = {}) => new Promise((res, rej) => { const i = ++id; waits[i] = res; setTimeout(() => { if (waits[i]) { delete waits[i]; rej(new Error('CDP timeout ' + method)); } }, 30000); ws.send(JSON.stringify({ id: i, method, params })); });
const ev = async expr => {
  const r = (await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true })).result;
  if (r.exceptionDetails) throw new Error('eval failed: ' + expr.slice(0, 120) + ' -> ' + JSON.stringify(r.exceptionDetails.exception || r.exceptionDetails.text).slice(0, 300));
  return r.result.value;
};
const waitFor = async (expr, what, ms = 15000) => {
  const end = Date.now() + ms; let last;
  while (Date.now() < end) { try { last = await ev(expr); if (last) return last; } catch (e) { last = e.message; } await sleep(150); }
  throw new Error('TIMEOUT waiting for ' + what + ' (' + expr.slice(0, 110) + ') last=' + String(last).slice(0, 200));
};
let loaded = false;
const go = async url => {
  loaded = false; await send('Page.navigate', { url: url.startsWith('http') ? url : base + url });
  const end = Date.now() + 15000; while (!loaded && Date.now() < end) await sleep(100);
  await waitFor(`document.readyState === 'complete'`, 'page load ' + url);
  await sleep(300);
};
const viewport = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
const shot = async (name, full) => {
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: !!full });
  fs.writeFileSync(path.join(SHOTS, name), Buffer.from(r.result.data, 'base64')); console.log('  shot ' + name);
};
const qs = JSON.stringify;
const fill = (form, vals) => ev(`(()=>{const f=document.querySelector(${qs(form)});const v=${qs(vals)};for(const k in v){const e=f.elements[k];if(!e)throw new Error('no field '+k);e.value=v[k];}return 1})()`);
const submitForm = form => ev(`document.querySelector(${qs(form)}).requestSubmit()`);
const click = sel => ev(`(()=>{const e=document.querySelector(${qs(sel)});if(!e)throw new Error('no element ${sel.replace(/'/g, '')}');e.click();return 1})()`);
const text = sel => ev(`(document.querySelector(${qs(sel)})||{}).textContent||''`);

const mails = () => fs.readdirSync(MAIL).filter(f => f.endsWith('.txt')).sort().map(f => fs.readFileSync(path.join(MAIL, f), 'utf8'));
const mailTo = (to, subjPart) => mails().filter(m => m.startsWith('To: ' + to + '\n') && m.includes('Subject: ') && (!subjPart || (m.split('\n')[1] || '').includes(subjPart)));

async function main() {
  console.log('E2E temp dir ' + TMP);
  phpRun(setupPhp, [ADMIN.user, ADMIN.password, ADMIN.secret]);
  const port = await freePort(); base = 'http://127.0.0.1:' + port;
  php = spawn('php', [...PHP_FLAGS, '-S', '127.0.0.1:' + port, 'tests/dev-router.php'], { cwd: ROOT, env: ENV, stdio: ['ignore', 'ignore', 'pipe'] });
  let phpErr = ''; php.stderr.on('data', d => { phpErr += d; });
  for (let i = 0; ; i++) { try { if ((await fetch(base + '/api/site')).ok) break; } catch (_) { /* not up yet */ } if (i > 60) throw new Error('php server did not start: ' + phpErr.slice(-400)); await sleep(250); }
  log('local php dev server up on ' + base + ' with a temp database');

  const cport = await freePort();
  chrome = spawn(CHROME, ['--headless=new', '--remote-debugging-port=' + cport, '--user-data-dir=' + PROF, '--no-first-run', '--no-default-browser-check', '--window-size=1280,900', 'about:blank'], { stdio: 'ignore' });
  let target;
  for (let i = 0; !target; i++) { try { target = (await (await fetch('http://127.0.0.1:' + cport + '/json')).json()).find(t => t.type === 'page'); } catch (_) { /* wait */ } if (!target) { if (i > 80) throw new Error('chrome did not start'); await sleep(250); } }
  ws = new WebSocket(target.webSocketDebuggerUrl); await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
  ws.onmessage = m => {
    const d = JSON.parse(m.data);
    if (d.id && waits[d.id]) { waits[d.id](d); delete waits[d.id]; return; }
    if (d.method === 'Page.loadEventFired') loaded = true;
    else if (d.method === 'Runtime.exceptionThrown') { const x = d.params.exceptionDetails; pageErrors.push('exception: ' + (x.exception && x.exception.description || x.text)); }
    else if (d.method === 'Runtime.consoleAPICalled' && d.params.type === 'error') pageErrors.push('console.error: ' + d.params.args.map(a => a.value || a.description).join(' '));
    else if (d.method === 'Log.entryAdded' && d.params.entry.level === 'error') {
      const e = d.params.entry, u = e.url || '';
      // the account scripts probe /api/me, /api/admin/me and /api/padmin/me while logged out: a 401 there is expected
      // (padmin/me answers 403 to a member who is not a project admin)
      if (/\/api\/(admin\/|padmin\/)?me$/.test(u) && /40[13]/.test(e.text)) return;
      if (/\/api\/admin\/users$/.test(u) && /401/.test(e.text) && expect401Probe) return; // our own deliberate probe
      pageErrors.push('log: ' + e.text + ' ' + u);
    }
  };
  await send('Page.enable'); await send('Runtime.enable'); await send('Log.enable'); await viewport(1280, 900);
  log('headless Chrome connected (fresh temp profile)');

  // ---- 1. signup (name, email, mobile, password, confirm, captcha) ----
  await go('/signup.html');
  const q = await waitFor(`(document.querySelector('#cap-q')||{}).textContent && /\\d\\s*\\+\\s*\\d/.test(document.querySelector('#cap-q').textContent) && document.querySelector('#cap-q').textContent`, 'captcha question');
  const answer = q.split('+').map(s => Number(s.trim())).reduce((a, b) => a + b, 0);
  await waitFor(`document.querySelector('[name=ctoken]').value.length > 10`, 'captcha token');
  await fill('#signup-form', { name: CUST.name, email: CUST.email, mobile: CUST.mobile, password: CUST.password, password2: CUST.password, captcha: String(answer) });
  await shot('01-signup.png');
  await submitForm('#signup-form');
  await waitFor(`location.pathname === '/verify.html'`, 'redirect to verify page');
  check(await ev(`location.search.includes('email=')`), 'signup (with mobile + confirm password) lands on /verify.html?email=');

  // ---- 2. OTP from the mail dir -> verify -> desk ----
  await waitFor(`document.querySelector('#f-email').value !== ''`, 'verify email prefilled');
  const otpMail = mailTo(CUST.email)[0];
  check(!!otpMail, 'a mail to the customer was written to the temp mail dir (no real mail)');
  const code = (otpMail.match(/\b(\d{6})\b/) || [])[1];
  check(!!code, 'the mail holds a 6-digit code');
  check(!/^Mobile/m.test(otpMail), 'the mobile number is not part of OTP verification');
  await shot('02-verify.png');
  await fill('#otp-form', { code });
  await submitForm('#otp-form');
  await waitFor(`location.pathname === '/desk.html'`, 'redirect to desk after OTP');
  await waitFor(`document.querySelectorAll('#desk-projects .desk-card').length > 0 && !/Loading/.test(document.querySelector('#desk-name').textContent)`, 'desk software cards');
  const cards = await ev(`[...document.querySelectorAll('#desk-projects .desk-card h3')].map(h=>h.textContent)`);
  check(cards.length >= 5 && cards.includes('GST Bill'), 'desk shows the software cards (' + cards.join(', ') + ')');
  check((await text('#desk-name')).includes(CUST.name), 'desk greets the customer by name');
  check(/Free trial/.test(await text('#desk-state')), 'desk shows the account in Free trial');
  await sleep(500);
  await shot('03-desk-after-signup.png', true);

  // ---- 3. customer creates a ticket ----
  await click('#desk-ticket-open');
  await fill('#ticket-form', { subject: 'E2E: cannot find my invoice', project: 'gst-bill', body: 'Hello, please help me with the invoice screen.' });
  await submitForm('#ticket-form');
  await waitFor(`document.querySelectorAll('#desk-ticket-list .desk-ticket').length === 1`, 'ticket listed');
  check(/open/.test(await text('#desk-ticket-list .desk-ticket small')), 'new ticket shows in the desk list as open');
  const tMail = mailTo('info@thesunny.in', 'E2E: cannot find my invoice')[0];
  check(!!tMail && tMail.includes('Reply-To: ' + CUST.email), 'new ticket mailed info@thesunny.in with reply-to = customer');

  // ---- 4. admin logs in with password + TOTP, replies to the ticket ----
  await go('/admin.html');
  await fill('#admin-login', { user: ADMIN.user, password: ADMIN.password, code: totp(ADMIN.secret) });
  await submitForm('#admin-login');
  await waitFor(`!document.querySelector('#admin-app').hidden`, 'admin app visible');
  const tabsVisible = await ev(`[...document.querySelectorAll('.admin-tabs [data-tab]')].filter(b=>!b.hidden).map(b=>b.dataset.tab)`);
  check(['users', 'plans', 'payments', 'projects', 'tickets', 'notify', 'reports', 'logins', 'audit', 'settings'].every(t => tabsVisible.includes(t)), 'super admin sees every tab (' + tabsVisible.join(',') + ')');
  await click('[data-tab=tickets]');
  await waitFor(`document.querySelector('#admin-panel [data-open]')`, 'admin ticket list');
  await shot('04-admin-tickets.png');
  await click('#admin-panel [data-open]');
  await waitFor(`document.querySelector('#t-reply')`, 'admin ticket thread');
  const REPLY = 'Hi, your invoices are under the Invoices menu. Tell me if you still cannot see them.';
  await fill('#t-reply', { body: REPLY });
  await submitForm('#t-reply');
  await waitFor(`/Reply sent/.test(document.querySelector('#admin-msg').textContent)`, 'admin reply confirmation');
  check(mailTo(CUST.email, 'E2E: cannot find my invoice').length >= 1 || mails().some(m => m.startsWith('To: ' + CUST.email + '\n') && m.includes(REPLY)), 'admin reply mailed the customer');
  await shot('05-admin-ticket-replied.png');

  // ---- 5. customer sees the notification badge 1 and the reply ----
  await go('/desk.html');
  await waitFor(`document.querySelectorAll('#desk-projects .desk-card').length > 0 && document.querySelectorAll('#desk-ticket-list .desk-ticket').length === 1`, 'desk loaded again');
  check((await text('#desk-badge')).trim() === '1' && await ev(`!document.querySelector('#desk-badge').hidden`), 'desk bell badge shows 1 after the admin reply');
  await click('#desk-ticket-list .desk-ticket');
  await waitFor(`document.querySelector('#desk-thread .desk-msg.theirs')`, 'ticket thread');
  check((await text('#desk-thread .desk-msg.theirs p')).includes('Invoices menu'), 'customer sees the admin reply in the ticket thread');
  check(/answered/.test(await text('#desk-thread h3')), 'ticket status is answered');
  check(/Invoices menu|reply|answered|ticket/i.test(await text('#desk-notes')), 'notification text is listed');
  await shot('06-desk-ticket-reply.png', true);

  // ---- 6. admin switches trial mode to project and sets a WhatsApp number ----
  await go('/admin.html');
  await waitFor(`!document.querySelector('#admin-app').hidden`, 'admin session kept');
  await click('[data-tab=settings]');
  await waitFor(`document.querySelector('#set-form')`, 'settings form');
  await ev(`(()=>{const f=document.querySelector('#set-form');f.trial_mode.value='project';f.whatsapp.value='+91 98765 00000';return 1})()`);
  await submitForm('#set-form');
  await waitFor(`/Settings saved/.test(document.querySelector('#admin-msg').textContent)`, 'settings saved');
  check(true, 'admin set trial mode = project and a WhatsApp number');
  await shot('07-admin-settings.png');

  // ---- 7. customer: Start 90-day trial -> Open ----
  await go('/desk.html');
  await waitFor(`document.querySelectorAll('#desk-projects .desk-card').length > 0`, 'desk cards (project mode)');
  const cardAct = name => ev(`(()=>{const c=[...document.querySelectorAll('#desk-projects .desk-card')].find(c=>c.querySelector('h3').textContent===${qs(name)});return c?[...c.querySelectorAll('.btn-row .btn')].map(b=>b.textContent.trim()):null})()`);
  const before = await cardAct('GST Bill');
  check(before && before.includes('Start 90-day trial'), 'project mode: GST Bill card shows "Start 90-day trial" (' + before + ')');
  await shot('08-desk-project-mode.png', true);
  await ev(`document.querySelector('[data-activate="gst-bill"]').click()`);
  await waitFor(`!document.querySelector('[data-activate="gst-bill"]') && document.querySelectorAll('#desk-projects .desk-card').length > 0`, 'page reloaded after activation');
  await sleep(500);
  const after = await cardAct('GST Bill');
  check(after && after.some(t => /^Open/.test(t)) && !after.includes('Start 90-day trial'), 'after activation the GST Bill card shows "Open →" (' + after + ')');
  const others = await cardAct('HRMS & Payroll');
  check(others && others.includes('Start 90-day trial'), 'other projects still offer their own trial');
  await shot('09-desk-activated.png', true);

  // ---- 8. Log out other devices keeps this session ----
  const other = await fetch(base + '/api/login', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ email: CUST.email, password: CUST.password }) });
  const otherJson = await other.json();
  check(otherJson.ok === true, 'a second device (separate cookie jar) logged in');
  const otherCookie = other.headers.getSetCookie().map(c => c.split(';')[0]).join('; ');
  check((await (await fetch(base + '/api/me', { headers: { Cookie: otherCookie } })).json()).ok === true, 'second device session works');
  await go('/desk.html');
  await waitFor(`document.querySelectorAll('#desk-sessions > *').length >= 2`, 'two sessions listed');
  await shot('10-desk-sessions.png', true);
  await click('#desk-end-others');
  await waitFor(`/Other devices were logged out/.test(document.querySelector('#acct-status').textContent)`, 'end-others confirmation');
  check((await (await fetch(base + '/api/me', { headers: { Cookie: otherCookie } })).json()).ok === false, 'the other device is logged out');
  await go('/desk.html');
  await waitFor(`document.querySelectorAll('#desk-projects .desk-card').length > 0`, 'desk after end-others');
  check((await ev(`location.pathname`)) === '/desk.html', 'this browser session still works (no redirect to login)');

  // ---- 9. admin: users CSV, assign customer as project admin for gst-bill ----
  await go('/admin.html');
  await waitFor(`!document.querySelector('#admin-app').hidden`, 'admin session kept (2)');
  await click('[data-tab=users]');
  await waitFor(`document.querySelector('#admin-panel td.acts [data-a=open]')`, 'users table');
  const csv = await ev(`fetch('/api/admin/users.csv',{credentials:'same-origin'}).then(async r=>({s:r.status,t:await r.text(),d:r.headers.get('content-disposition')}))`);
  check(csv.s === 200 && /^id,name,email,mobile,role,state/.test(csv.t) && csv.t.includes(CUST.email) && /attachment/.test(csv.d || ''), 'Users CSV downloads with a header row and the customer row');
  check(await ev(`document.querySelector('a[href="/api/admin/users.csv"]') !== null`), 'Download CSV button is on the Users tab');
  await shot('11-admin-users.png');
  await click('#admin-panel td.acts [data-a=open]');
  await waitFor(`document.querySelector('#role-form')`, 'user detail');
  await ev(`(()=>{const f=document.querySelector('#role-form');f.role.value='project_admin';f.querySelector('[name=projects][value="gst-bill"]').checked=true;return 1})()`);
  await shot('12-admin-user-detail.png', true);
  await submitForm('#role-form');
  await waitFor(`/Role saved/.test(document.querySelector('#admin-msg').textContent)`, 'role saved');
  check(true, 'admin made the customer project_admin for gst-bill');
  // reports / audit tabs render
  await click('[data-tab=audit]');
  await waitFor(`/user_role|user-role|role/.test(document.querySelector('#admin-panel').textContent)`, 'audit shows the role action');
  check(true, 'audit tab lists the admin actions');
  await shot('13-admin-audit.png');
  await click('[data-tab=reports]'); await waitFor(`document.querySelector('#admin-panel table')`, 'reports table');
  await shot('14-admin-reports.png');

  // ---- 10. project admin mode on /admin (customer's normal login) ----
  await click('#admin-logout');
  await waitFor(`!document.querySelector('#admin-login').hidden`, 'admin logged out');
  await go('/admin.html');
  await waitFor(`!document.querySelector('#admin-app').hidden && !document.querySelector('#admin-who').hidden && /GST Bill/.test(document.querySelector('#admin-who').textContent)`, 'project admin mode');
  const padTabs = await ev(`[...document.querySelectorAll('.admin-tabs [data-tab]')].filter(b=>!b.hidden).map(b=>b.dataset.tab).sort()`);
  check(qs(padTabs) === qs(['projects', 'tickets', 'users']), 'project admin sees only My projects, Users and Tickets (' + padTabs + ')');
  const who = await text('#admin-who');
  check(/GST Bill/.test(who) && !/HRMS|Tally|TVIEW|EndoSmart/.test(who), '"' + who + '"');
  await waitFor(`document.querySelector('#admin-panel table, #admin-panel .admin-table, #admin-panel [data-edit]')`, 'my projects list');
  const panelTxt = await text('#admin-panel');
  check(/GST Bill/.test(panelTxt) && !/HRMS|Tally Web|TVIEW|EndoSmart/.test(panelTxt), 'project admin project list holds only GST Bill');
  await shot('15-padmin-projects.png', true);
  await click('[data-tab=users]'); await waitFor(`document.querySelector('#admin-panel')&&/users of your projects/.test(document.querySelector('#admin-panel').textContent)`, 'padmin users');
  await click('[data-tab=tickets]'); await waitFor(`document.querySelector('#admin-panel [data-open]')`, 'padmin tickets');
  check(true, 'project admin opens Users and Tickets');
  await shot('16-padmin-tickets.png');
  // a project admin gets no super-admin API
  expect401Probe = true; const forbidden = await ev(`fetch('/api/admin/users',{credentials:'same-origin'}).then(r=>r.status)`);
  check(forbidden === 401, 'project admin gets 401 on the super-admin API');

  // ---- 11. WhatsApp button must not cover the cookie banner buttons at 360 px ----
  await viewport(360, 740);
  await go('/desk.html');
  await waitFor(`document.querySelector('.wa-float')`, 'WhatsApp button');
  await waitFor(`!document.querySelector('#cookie').hidden && document.querySelector('#cookie').offsetHeight > 0`, 'cookie banner visible');
  await sleep(600);
  const geo = await ev(`(()=>{const r=e=>{const b=e.getBoundingClientRect();return{l:b.left,t:b.top,r:b.right,b:b.bottom}};const wa=r(document.querySelector('.wa-float'));
    const btns=[...document.querySelectorAll('#cookie button,#cookie a')].filter(e=>e.offsetParent).map(e=>({n:e.textContent.trim().slice(0,20),...r(e)}));
    return{wa,btns,vh:innerHeight,banner:r(document.querySelector('#cookie')),href:document.querySelector('.wa-float').href}})()`);
  check(geo.btns.length >= 2, 'cookie banner buttons are visible at 360 px (' + geo.btns.map(b => b.n).join(' | ') + ')');
  check(geo.href === 'https://wa.me/919876500000', 'WhatsApp link is https://wa.me/ + normalised digits');
  const hit = geo.btns.filter(b => !(geo.wa.r <= b.l || geo.wa.l >= b.r || geo.wa.b <= b.t || geo.wa.t >= b.b));
  check(hit.length === 0, 'WhatsApp button (y ' + Math.round(geo.wa.t) + '-' + Math.round(geo.wa.b) + ') does not overlap any cookie-banner button');
  check(geo.wa.b <= geo.banner.t + 0.5, 'WhatsApp button sits fully above the banner (banner top ' + Math.round(geo.banner.t) + ')');
  await shot('17-desk-360-cookie-whatsapp.png');
  await go('/signup.html'); await sleep(400); await shot('18-signup-360.png');

  // ---- verdict ----
  const real = pageErrors.filter(Boolean);
  if (real.length) { console.log('PAGE ERRORS:'); real.forEach(e => console.log('  ' + e)); throw new Error(real.length + ' page/console error(s)'); }
  log('no pageerror / console error in the whole run');
}

const cleanup = async () => {
  try { if (ws) ws.close(); } catch (_) { /* ignore */ }
  killTree(chrome); killTree(php);
  await sleep(1500);
  for (let i = 0; i < 8; i++) { try { fs.rmSync(TMP, { recursive: true, force: true }); break; } catch (_) { await sleep(700); } }
};

main().then(async () => { await cleanup(); console.log('E2E OK (' + steps.length + ' checks)'); console.log('screenshots: ' + SHOTS); process.exit(0); })
  .catch(async e => { console.error('E2E FAILED: ' + (e && e.stack || e)); try { if (ws && ws.readyState === 1) await shot('zz-failure.png', true); } catch (_) { /* ignore */ } await cleanup(); process.exit(1); });
