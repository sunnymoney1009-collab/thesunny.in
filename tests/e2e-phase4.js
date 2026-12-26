// Phase 4 end-to-end check (SSO + tenants) in real headless Chrome, LOCAL ONLY:
//   thesunny.in on php -S (temp SQLite, TS_SSO_KEY_DIR, TS_SSO_HOST_GST, fake mail, captcha key)
//   GST Bill real mode on a second php -S (GST_MODE=real) against a throwaway local MariaDB (EILHO, MariaDB 12.3)
//   two separate headless Chrome profiles = two customers.
// Run: node tests/e2e-phase4.js   (Node 24, Chrome, PHP with C:/php/ext, MariaDB in MARIADB_BIN; no npm packages)
// Ruling R12: nothing may load a non-local URL. Every browser request goes through CDP Fetch: 127.0.0.1/localhost
// continue, anything else is failed and recorded (the GST app's fixed https://thesunny.in/* redirects end there).
// Screenshots go to E2E_SHOTS (default <tmp>/ts-e2e4-shots). It stops only the processes it started.
const { spawn, execFileSync } = require('node:child_process');
const fs = require('node:fs'), path = require('node:path'), os = require('node:os'), net = require('node:net'), crypto = require('node:crypto');

const ROOT = path.resolve(__dirname, '..');
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const MDB = (process.env.MARIADB_BIN || 'C:/Program Files/MariaDB 12.3/bin').replace(/\\/g, '/');
const SHOTS = process.env.E2E_SHOTS || path.join(os.tmpdir(), 'ts-e2e4-shots');
const fwd = p => p.replace(/\\/g, '/');
const EXT = ['-d', 'extension_dir=C:/php/ext', '-d', 'extension=openssl', '-d', 'extension=mbstring', '-d', 'extension=gd', '-d', 'extension=fileinfo'];
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'ts-e2e4-'));
const P = n => fwd(path.join(TMP, n));
const DB = P('e2e.sqlite'), UPL = P('up'), MAIL = P('mail'), GMAIL = P('gst-mail'), KEY = P('captcha.key'), KEYS = P('sso-keys'),
  SECRETS = P('gst-secrets'), SESS = P('gst-sess'), DATA = P('mdb-data'), DL = P('downloads');
[UPL, MAIL, GMAIL, KEYS, SECRETS, SESS, DL, SHOTS].forEach(d => fs.mkdirSync(d, { recursive: true }));
const rand = () => crypto.randomBytes(24).toString('hex');
fs.writeFileSync(KEY, crypto.randomBytes(32).toString('hex'));
const SSO_KEY = rand(), ROOTPW = rand(), PROVPW = rand();
fs.writeFileSync(KEYS + '/sso-gst-bill.key', SSO_KEY);
fs.writeFileSync(SECRETS + '/sso.key', SSO_KEY);
fs.writeFileSync(SECRETS + '/gst-prov.pass', PROVPW);
const MASTER = rand();
fs.writeFileSync(SECRETS + '/gst-master.key', MASTER);
const ROOT_CNF = P('root.cnf');

const ADMIN = { user: 'e2eadmin', password: 'E2e-Admin-Pass-1', secret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP' };
const C1 = { name: 'E2E Customer', email: 'e2e.one@example.test', mobile: '98765 43210', password: 'E2e-Customer-Pass-1' };
const C2 = { name: 'E2E Second', email: 'e2e.two@example.test', mobile: '98765 43211', password: 'E2e-Customer-Pass-2' };
const PARTY = 'E2E Party One Traders';
const PARTY_RO = 'E2E Party Refused';

const sleep = ms => new Promise(r => setTimeout(r, ms));
const freePort = () => new Promise((res, rej) => { const s = net.createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => res(p)); }); s.on('error', rej); });
const steps = [];
const log = m => { steps.push(m); console.log('  ok  ' + m); };
const check = (cond, msg) => { if (!cond) throw new Error('ASSERT: ' + msg); log(msg); };
const qs = JSON.stringify;
const isLocal = u => { try { const x = new URL(u); return !/^https?:$/.test(x.protocol) || ['127.0.0.1', 'localhost'].includes(x.hostname); } catch (_) { return true; } };

// ---------- TOTP (RFC 6238, SHA1, 6 digits) ----------
const b32 = s => { const A = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; for (const c of s) bits += A.indexOf(c).toString(2).padStart(5, '0'); const out = []; for (let i = 0; i + 8 <= bits.length; i += 8) out.push(parseInt(bits.slice(i, i + 8), 2)); return Buffer.from(out); };
const totp = (secret, t = Date.now()) => {
  const buf = Buffer.alloc(8); buf.writeBigUInt64BE(BigInt(Math.floor(t / 30000)));
  const h = crypto.createHmac('sha1', b32(secret)).update(buf).digest(); const o = h[19] & 15;
  return String(((h[o] & 0x7f) << 24 | h[o + 1] << 16 | h[o + 2] << 8 | h[o + 3]) % 1e6).padStart(6, '0');
};

// ---------- processes (only these PIDs are ever stopped) ----------
const procs = [];
let mariadbd = null;
const killTree = p => { if (!p || p.exitCode !== null || !p.pid) return; try { if (process.platform === 'win32') execFileSync('taskkill', ['/PID', String(p.pid), '/T', '/F'], { stdio: 'ignore' }); else p.kill('SIGKILL'); } catch (_) { /* already gone */ } };
const started = (p, label) => { procs.push(p); p.label = label; p.err = ''; if (p.stderr) p.stderr.on('data', d => { p.err += d; if (p.err.length > 20000) p.err = p.err.slice(-10000); }); return p; };

// ---------- local MariaDB (same steps as tests/gst/run.sh, on a free port) ----------
// as root by default; `as` = other client options (e.g. a tenant user's --defaults-file)
const sql = (q, as = null) => execFileSync(MDB + '/mariadb.exe', [...(as || ['--defaults-extra-file=' + ROOT_CNF]), '-N', '-B'], { input: q, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }).trim();
async function startMariaDb() {
  const port = await freePort();
  fs.writeFileSync(ROOT_CNF, `[client]\nuser=root\npassword=${ROOTPW}\nhost=127.0.0.1\nport=${port}\n`);
  execFileSync(MDB + '/mariadb-install-db.exe', ['--datadir=' + DATA, '--port=' + port, '--password=' + ROOTPW, '--silent'], { stdio: 'ignore' });
  mariadbd = started(spawn(MDB + '/mariadbd.exe', ['--no-defaults', '--datadir=' + DATA, '--port=' + port, '--bind-address=127.0.0.1', '--console'], { stdio: ['ignore', 'ignore', 'pipe'] }), 'mariadbd');
  for (let i = 0; ; i++) {
    try { sql('SELECT 1'); break; } catch (_) { /* not up yet */ }
    if (i > 120 || mariadbd.exitCode !== null) throw new Error('mariadbd did not start: ' + mariadbd.err.slice(-600));
    await sleep(250);
  }
  sql(`CREATE USER 'gst_prov'@'%' IDENTIFIED BY '${PROVPW}';\nGRANT ALL ON \`t%\`.* TO 'gst_prov'@'%' WITH GRANT OPTION;\nGRANT CREATE USER ON *.* TO 'gst_prov'@'%';\n`);
  return port;
}
async function stopMariaDb() {
  if (!mariadbd || mariadbd.exitCode !== null) return;
  try { execFileSync(MDB + '/mariadb-admin.exe', ['--defaults-extra-file=' + ROOT_CNF, '--connect-timeout=5', 'shutdown'], { stdio: 'ignore' }); } catch (_) { /* fall back to kill */ }
  for (let i = 0; i < 40 && mariadbd.exitCode === null; i++) await sleep(250);
  killTree(mariadbd);
}

// ---------- php dev servers ----------
async function startPhp(label, args, env, probe) {
  const port = await freePort(), base = 'http://127.0.0.1:' + port;
  const p = started(spawn('php', [...args.slice(0, -1), '-S', '127.0.0.1:' + port, ...args.slice(-1)], { cwd: ROOT, env, stdio: ['ignore', 'ignore', 'pipe'] }), label);
  for (let i = 0; ; i++) {
    try { const r = await fetch(base + probe, { redirect: 'manual' }); if (r.status > 0) break; } catch (_) { /* not up yet */ }
    if (i > 60) throw new Error(label + ' did not start: ' + p.err.slice(-400));
    await sleep(250);
  }
  return base;
}

// ---------- a headless Chrome with its own profile and a raw CDP client ----------
const allowedLog = []; // [RegExp] for log lines a step expects (e.g. the 400 page of a reused link)
class Browser {
  constructor(name) { this.name = name; this.id = 0; this.waits = {}; this.loaded = false; this.errors = []; this.blocked = []; this.passedNonLocal = []; this.requests = []; }
  async start() {
    const cport = await freePort(), prof = P('chrome-' + this.name);
    this.proc = started(spawn(CHROME, ['--headless=new', '--remote-debugging-port=' + cport, '--user-data-dir=' + prof, '--no-first-run', '--no-default-browser-check', '--window-size=1280,900', 'about:blank'], { stdio: 'ignore' }), 'chrome-' + this.name);
    let target;
    for (let i = 0; !target; i++) { try { target = (await (await fetch('http://127.0.0.1:' + cport + '/json')).json()).find(t => t.type === 'page'); } catch (_) { /* wait */ } if (!target) { if (i > 80) throw new Error('chrome did not start'); await sleep(250); } }
    this.ws = new WebSocket(target.webSocketDebuggerUrl); await new Promise((r, j) => { this.ws.onopen = r; this.ws.onerror = j; });
    this.ws.onmessage = m => this.onMessage(JSON.parse(m.data));
    await this.send('Page.enable'); await this.send('Runtime.enable'); await this.send('Log.enable');
    await this.send('Fetch.enable', { patterns: [{ urlPattern: '*', requestStage: 'Request' }] });
    const dl = { behavior: 'allow', downloadPath: path.resolve(DL) };
    if ((await this.send('Browser.setDownloadBehavior', dl)).error) await this.send('Page.setDownloadBehavior', dl);
    await this.send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
  }
  onMessage(d) {
    if (d.id && this.waits[d.id]) { this.waits[d.id](d); delete this.waits[d.id]; return; }
    const pr = d.params || {};
    if (d.method === 'Fetch.requestPaused') {
      const url = pr.request.url; this.requests.push(url);
      if (isLocal(url)) this.send('Fetch.continueRequest', { requestId: pr.requestId });
      else { this.blocked.push(url); this.send('Fetch.failRequest', { requestId: pr.requestId, errorReason: 'BlockedByClient' }); }
    } else if (d.method === 'Page.loadEventFired') this.loaded = true;
    else if (d.method === 'Runtime.exceptionThrown') { const x = pr.exceptionDetails; this.errors.push('exception: ' + (x.exception && x.exception.description || x.text)); }
    else if (d.method === 'Runtime.consoleAPICalled' && pr.type === 'error') this.errors.push('console.error: ' + pr.args.map(a => a.value || a.description).join(' '));
    else if (d.method === 'Log.entryAdded' && pr.entry.level === 'error') {
      const e = pr.entry, u = e.url || '';
      if (/\/api\/(admin\/|padmin\/)?me$/.test(u) && /40[13]/.test(e.text)) return; // logged-out probes
      if (this.blocked.includes(u)) return; // a request we failed on purpose (R12)
      if (allowedLog.some(re => re.test(u + ' ' + e.text))) return;
      this.errors.push('log: ' + e.text + ' ' + u);
    }
  }
  send(method, params = {}) {
    return new Promise((res, rej) => { const i = ++this.id; this.waits[i] = res; setTimeout(() => { if (this.waits[i]) { delete this.waits[i]; rej(new Error(this.name + ': CDP timeout ' + method)); } }, 30000); this.ws.send(JSON.stringify({ id: i, method, params })); });
  }
  async ev(expr) {
    const r = (await this.send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true })).result;
    if (r.exceptionDetails) throw new Error('eval failed: ' + expr.slice(0, 120) + ' -> ' + JSON.stringify(r.exceptionDetails.exception || r.exceptionDetails.text).slice(0, 300));
    return r.result.value;
  }
  async waitFor(expr, what, ms = 20000) {
    const end = Date.now() + ms; let last;
    while (Date.now() < end) { try { last = await this.ev(expr); if (last) return last; } catch (e) { last = e.message; } await sleep(150); }
    throw new Error(this.name + ': TIMEOUT waiting for ' + what + ' (' + expr.slice(0, 110) + ') last=' + String(last).slice(0, 200));
  }
  async settle(what) {
    const end = Date.now() + 20000; while (!this.loaded && Date.now() < end) await sleep(100);
    await this.waitFor(`document.readyState === 'complete'`, 'page load ' + what); await sleep(300);
  }
  async go(url) { this.loaded = false; await this.send('Page.navigate', { url }); await this.settle(url); }
  // a page action that navigates (form submit, button that sets location)
  async navBy(expr, what) { this.loaded = false; await this.ev(expr); await this.settle(what); }
  async shot(name, full) {
    const r = await this.send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: !!full });
    if (r.result) { fs.writeFileSync(path.join(SHOTS, name), Buffer.from(r.result.data, 'base64')); console.log('  shot ' + name); }
  }
  fill(form, vals) { return this.ev(`(()=>{const f=document.querySelector(${qs(form)});if(!f)throw new Error('no form');const v=${qs(vals)};for(const k in v){const e=f.elements[k];if(!e)throw new Error('no field '+k);e.value=v[k];}return 1})()`); }
  text(sel) { return this.ev(`(document.querySelector(${qs(sel)})||{}).textContent||''`); }
  body() { return this.ev(`document.body ? document.body.innerText : ''`); }
  path() { return this.ev(`location.pathname`); }
  async cookie(name, url) { const r = await this.send('Network.getCookies', { urls: [url] }); return ((r.result || {}).cookies || []).find(c => c.name === name); }
  close() { try { if (this.ws) this.ws.close(); } catch (_) { /* ignore */ } killTree(this.proc); }
}

// ---------- mail + php helpers ----------
const mails = () => fs.readdirSync(MAIL).filter(f => f.endsWith('.txt')).sort().map(f => fs.readFileSync(path.join(MAIL, f), 'utf8'));
const mailTo = to => mails().filter(m => m.startsWith('To: ' + to + '\n'));
let ENV;
const phpScript = (name, code, args = []) => { const f = P(name); fs.writeFileSync(f, code); return execFileSync('php', [...EXT, '-d', 'extension=pdo_sqlite', f, ...args], { env: ENV, cwd: ROOT, encoding: 'utf8' }); };

let central, gst;
async function signup(b, c) {
  await b.go(central + '/signup.html');
  const q = await b.waitFor(`(document.querySelector('#cap-q')||{}).textContent && /\\d\\s*\\+\\s*\\d/.test(document.querySelector('#cap-q').textContent) && document.querySelector('#cap-q').textContent`, 'captcha question');
  const answer = q.split('+').map(s => Number(s.trim())).reduce((a, x) => a + x, 0);
  await b.waitFor(`document.querySelector('[name=ctoken]').value.length > 10`, 'captcha token');
  await b.fill('#signup-form', { name: c.name, email: c.email, mobile: c.mobile, password: c.password, password2: c.password, captcha: String(answer) });
  await b.ev(`document.querySelector('#signup-form').requestSubmit()`);
  await b.waitFor(`location.pathname === '/verify.html'`, 'verify page');
  await b.waitFor(`document.querySelector('#f-email').value !== ''`, 'verify email prefilled');
  const code = ((mailTo(c.email)[0] || '').match(/\b(\d{6})\b/) || [])[1];
  if (!code) throw new Error('no OTP mail for ' + c.email);
  await b.fill('#otp-form', { code });
  await b.ev(`document.querySelector('#otp-form').requestSubmit()`);
  await deskReady(b);
}
const deskReady = async b => {
  await b.waitFor(`location.pathname === '/desk.html'`, 'desk');
  await b.waitFor(`document.querySelectorAll('#desk-projects .desk-card').length > 0 && !/Loading/.test(document.querySelector('#desk-name').textContent)`, 'desk cards');
  await sleep(300);
};
const gstCard = b => b.ev(`(()=>{const c=[...document.querySelectorAll('#desk-projects .desk-card')].find(c=>c.querySelector('h3').textContent==='GST Bill');return c?[...c.querySelectorAll('.btn')].map(x=>x.textContent.trim()):null})()`);
// click Open / Export on the desk and follow the browser to the GST app; returns the sso.php URL it used
async function openApp(b, next = '') {
  const n = b.requests.length;
  b.loaded = false;
  await b.ev(`document.querySelector('[data-open="gst-bill"]${next ? '[data-next="' + next + '"]' : ':not([data-next])'}').click()`);
  const url = await waitUntil(() => b.requests.slice(n).find(u => u.startsWith(gst + '/sso.php?t=')), 'browser goes to the local GST sso.php');
  return url;
}
async function waitUntil(fn, what, ms = 20000) {
  const end = Date.now() + ms;
  while (Date.now() < end) { const v = fn(); if (v) return v; await sleep(100); }
  throw new Error('TIMEOUT: ' + what);
}
const partyCount = db => Number(sql(`SELECT COUNT(*) FROM \`${db}\`.parties WHERE name LIKE 'E2E Party%'`));

async function main() {
  console.log('E2E temp dir ' + TMP);
  const mport = await startMariaDb();
  log('throwaway local MariaDB up on 127.0.0.1:' + mport + ' with gst_prov');

  // central first (its port goes into GST_CENTRAL_URL), GST port chosen up front (it goes into TS_SSO_HOST_GST)
  const gport = await freePort(); const gstBase = 'http://127.0.0.1:' + gport;
  ENV = { ...process.env, TS_DB: DB, TS_COOKIE_DOMAIN: '', TS_UPLOADS: UPL, TS_MAIL_FAKE_DIR: MAIL, TS_CAPTCHA_KEY: KEY, TS_SSO_KEY_DIR: KEYS, TS_SSO_HOST_GST: gstBase };
  phpScript('setup.php', `<?php
require ${qs(fwd(ROOT) + '/api/boot.php')};
db()->prepare('INSERT INTO admin (user, pass_hash, totp_secret) VALUES (?,?,?)')->execute([$argv[1], password_hash($argv[2], PASSWORD_DEFAULT), $argv[3]]);
db()->prepare("UPDATE projects SET app_host = 'gst.thesunny.in' WHERE slug = 'gst-bill'")->execute();
echo "ok\\n";
`, [ADMIN.user, ADMIN.password, ADMIN.secret]);
  central = await startPhp('central', [...EXT, '-d', 'extension=pdo_sqlite', 'tests/dev-router.php'], ENV, '/api/site');
  const GENV = { ...process.env, GST_MODE: 'real', GST_DB_HOST: '127.0.0.1', GST_DB_PORT: String(mport), GST_SECRETS_DIR: SECRETS, GST_CENTRAL_URL: central, GST_MAIL_FAKE_DIR: GMAIL };
  for (const k of Object.keys(GENV)) if (k.startsWith('TS_')) delete GENV[k];
  // php -S picks its own port; we need the one already given to central, so start it by hand
  const gp = started(spawn('php', [...EXT, '-d', 'extension=pdo_mysql', '-d', 'session.save_path=' + SESS, '-S', '127.0.0.1:' + gport, '-t', 'demos/gst-bill/app'], { cwd: ROOT, env: GENV, stdio: ['ignore', 'ignore', 'pipe'] }), 'gst');
  for (let i = 0; ; i++) { try { await fetch(gstBase + '/login.php', { redirect: 'manual' }); break; } catch (_) { /* not up */ } if (i > 60) throw new Error('gst did not start: ' + gp.err.slice(-400)); await sleep(250); }
  gst = gstBase;
  const gl = await fetch(gst + '/dashboard.php', { redirect: 'manual' });
  check(gl.status === 302 && gl.headers.get('location') === 'https://thesunny.in/desk.html', 'GST Bill real mode up on ' + gst + ' (no session -> fixed thesunny.in desk URL, not followed)');
  log('thesunny.in dev server up on ' + central + ' (temp SQLite, SSO key dir, TS_SSO_HOST_GST=' + gst + ')');

  const b1 = new Browser('one'), b2 = new Browser('two'); browsers.push(b1, b2);
  await b1.start(); await b2.start();
  log('two headless Chrome profiles connected, every non-local request is failed and recorded');

  // ---- 1. signup + OTP -> desk ----
  await signup(b1, C1);
  const card = await gstCard(b1);
  check(card && card.includes('Open my app') && card.includes('Export my data'), '1. signup + OTP -> desk; GST Bill card offers "Open my app" + "Export my data" (' + card + ')');
  await b1.shot('01-desk-c1.png', true);

  // ---- 2. Open my app -> GST dashboard, company named after the user ----
  const sso1 = await openApp(b1);
  await b1.settle('GST dashboard');
  await b1.waitFor(`location.pathname === '/dashboard.php'`, 'GST dashboard');
  check((await b1.ev(`location.origin`)) === gst, '2a. Open navigated to the local GST app (' + sso1.replace(/t=.*/, 't=…') + ')');
  const brand1 = await b1.text('.brand');
  check(brand1.includes(C1.name + "'s business"), '2b. GST dashboard shows the company "' + C1.name + "'s business\"");
  check(sql("SHOW DATABASES LIKE 't1\\_gst'") === 't1_gst', '2c. tenant database t1_gst was provisioned on first Open');
  await b1.shot('02-gst-dashboard-c1.png', true);

  // ---- 3. create a party ----
  await b1.go(gst + '/parties.php?t=customer&edit=new');
  await b1.ev(`(()=>{const f=document.querySelector('input[name=name]').form;f.elements.name.value=${qs(PARTY)};const s=f.elements.state_code;s.value=[...s.options].map(o=>o.value).find(v=>v)||'';return 1})()`);
  await b1.navBy(`document.querySelector('input[name=name]').form.requestSubmit()`, 'party saved');
  check(/Customer added/.test(await b1.body()) && (await b1.body()).includes(PARTY), '3. party "' + PARTY + '" created (flash "Customer added.")');
  check(partyCount('t1_gst') === 1, '3b. the party row is in t1_gst');
  await b1.shot('03-gst-party-c1.png', true);

  // ---- 4. second customer -> Open -> sees no party ----
  await signup(b2, C2);
  await openApp(b2);
  await b2.settle('GST dashboard 2');
  await b2.waitFor(`location.pathname === '/dashboard.php'`, 'GST dashboard (2)');
  check((await b2.text('.brand')).includes(C2.name + "'s business"), '4a. second customer lands on their own company "' + C2.name + "'s business\"");
  await b2.go(gst + '/parties.php?t=customer&tenant=1&tenant_id=1');
  const list2 = await b2.body();
  check(!list2.includes(PARTY), '4b. second customer\'s party list does not show the first customer\'s party (even with ?tenant=1)');
  check(partyCount('t2_gst') === 0 && partyCount('t1_gst') === 1, '4c. t2_gst has no party; t1_gst still has its one');
  // tenant 2's real DB credentials (password = HMAC of the db name with the master key, Ruling P3)
  const cnf2 = P('u2.cnf'), pw2 = crypto.createHmac('sha256', MASTER).update('t2_gst').digest('hex').slice(0, 32);
  fs.writeFileSync(cnf2, `[client]\nuser=u2_gst\npassword=${pw2}\nhost=127.0.0.1\nport=${mport}\n`);
  const own2 = sql('SELECT COUNT(*) FROM t2_gst.users;', ['--defaults-file=' + cnf2]);
  let crossDenied = false;
  try { sql('USE t1_gst; SELECT 1;', ['--defaults-file=' + cnf2]); } catch (_) { crossDenied = true; }
  check(Number(own2) >= 1 && crossDenied, '4d. tenant 2\'s own DB user reads t2_gst but cannot USE t1_gst');
  await b2.shot('04-gst-parties-c2.png', true);

  // ---- 5. reuse of the first SSO URL -> error page ----
  allowedLog.push(/sso\.php\?t=.*status of 400/);
  await b1.go(sso1);
  check(/This sign-in link is not valid or has expired/.test(await b1.body()), '5a. reusing the first SSO link shows the error page');
  await b1.shot('05-gst-sso-reused.png');
  await b1.go(gst + '/dashboard.php');
  check((await b1.text('.brand')).includes(C1.name + "'s business"), '5b. the failed reuse left customer 1\'s GST session as it was');

  // ---- 6. log out on thesunny.in; forced alive -> thesunny.in login ----
  await b1.go(central + '/desk.html'); await deskReady(b1);
  await b1.navBy(`document.querySelector('#desk-logout').click()`, 'central logout');
  check((await b1.ev(`fetch('/api/me').then(r=>r.status)`)) === 401, '6a. customer 1 logged out on thesunny.in');
  const sid = (await b1.cookie('gstbill', gst + '/')).value;
  const sfile = SESS + '/sess_' + sid;
  const before = fs.readFileSync(sfile, 'utf8');
  check(/alive_checked_at\|i:\d+;/.test(before), '6b. found the GST session file with alive_checked_at');
  fs.writeFileSync(sfile, before.replace(/alive_checked_at\|i:\d+;/, 'alive_checked_at|i:1;'));
  const nb = b1.blocked.length;
  b1.loaded = false;
  await b1.send('Page.navigate', { url: gst + '/dashboard.php' });
  const target = await waitUntil(() => b1.blocked[nb], 'redirect after the forced alive check');
  check(target === 'https://thesunny.in/login.html', '6c. GST request after a forced alive check goes to ' + target + ' (blocked, not loaded)');
  await sleep(500);
  check(!fs.existsSync(sfile) || !/tenant_id/.test(fs.readFileSync(sfile, 'utf8')), '6d. the GST session was ended');
  const again = await fetch(gst + '/dashboard.php', { redirect: 'manual', headers: { Cookie: 'gstbill=' + sid } });
  check(again.status === 302 && again.headers.get('location') === 'https://thesunny.in/desk.html', '6e. the old GST session cookie no longer opens the dashboard');

  // ---- 7. admin marks customer 1 expired -> Open (read-only) -> banner, POST refused ----
  await b2.go(central + '/admin.html');
  await b2.fill('#admin-login', { user: ADMIN.user, password: ADMIN.password, code: totp(ADMIN.secret) });
  await b2.ev(`document.querySelector('#admin-login').requestSubmit()`);
  await b2.waitFor(`!document.querySelector('#admin-app').hidden`, 'admin app');
  await b2.ev(`document.querySelector('[data-tab=users]').click()`);
  await b2.waitFor(`document.querySelector('#admin-panel td.acts [data-a=open]')`, 'users table');
  await b2.ev(`(()=>{const r=[...document.querySelectorAll('#admin-panel tr')].find(r=>r.textContent.includes(${qs(C1.email)}));r.querySelector('[data-a=open]').click();return 1})()`);
  await b2.waitFor(`document.querySelector('#t-revoke')`, 'user detail');
  await b2.ev(`window.confirm = () => true; document.querySelector('#t-revoke').click(); 1`);
  await b2.waitFor(`/Trial revoked/.test(document.querySelector('#admin-msg').textContent)`, 'trial revoked');
  log('7a. admin (password + TOTP) revoked customer 1\'s account trial in the admin UI');
  await b2.shot('07-admin-revoked.png', true);
  await b1.go(central + '/login.html');
  await b1.fill('#login-form', { email: C1.email, password: C1.password });
  await b1.ev(`document.querySelector('#login-form').requestSubmit()`);
  await deskReady(b1);
  const card7 = await gstCard(b1);
  check(card7 && card7.includes('Open (read-only)') && card7.includes('Export my data'), '7b. desk now offers "Open (read-only)" (' + card7 + ')');
  await openApp(b1);
  await b1.settle('GST read-only');
  await b1.waitFor(`location.pathname === '/dashboard.php'`, 'GST dashboard read-only');
  const roBody = await b1.body();
  check(roBody.includes('Your free trial has ended. Your data is safe and read-only.'), '7c. GST dashboard shows the read-only banner');
  await b1.shot('07-gst-read-only.png', true);
  await b1.go(gst + '/parties.php?t=customer');
  check((await b1.body()).includes(PARTY), '7d. the first customer\'s data is still there');
  allowedLog.push(/parties\.php.*status of 403/);
  await b1.go(gst + '/parties.php?t=customer&edit=new');
  await b1.ev(`(()=>{const f=document.querySelector('input[name=name]').form;f.elements.name.value=${qs(PARTY_RO)};const s=f.elements.state_code;s.value=[...s.options].map(o=>o.value).find(v=>v)||'';return 1})()`);
  await b1.navBy(`document.querySelector('input[name=name]').form.requestSubmit()`, 'read-only POST');
  const refused = await b1.body();
  check(/Read-only/.test(refused) && refused.includes('Your free trial has ended'), '7e. a POST in read-only mode is refused with the read-only page');
  check(partyCount('t1_gst') === 1, '7f. nothing was written to t1_gst');
  await b1.shot('07-gst-post-refused.png');

  // ---- 8. Export my data downloads a .sql ----
  await b1.go(central + '/desk.html'); await deskReady(b1);
  await openApp(b1, 'export');
  const file = await waitUntil(() => fs.readdirSync(DL).find(f => f.endsWith('.sql')), 'a .sql download', 30000);
  await sleep(500);
  const dump = fs.readFileSync(path.join(DL, file), 'utf8');
  check(/^gstbill_company\d+_\d{8}_\d{6}\.sql$/.test(file) && dump.includes(PARTY), '8a. "Export my data" downloaded ' + file + ' with the first customer\'s party');
  check(!dump.includes(C2.name) && !dump.includes(C2.email), '8b. the export holds nothing of the second customer');

  // ---- 9. admin Tenants tab lists both with ready ----
  await b2.go(central + '/admin.html');
  await b2.waitFor(`!document.querySelector('#admin-app').hidden`, 'admin session kept');
  await b2.ev(`document.querySelector('[data-tab=tenants]').click()`);
  await b2.waitFor(`/Database/.test((document.querySelector('#admin-panel tr')||{}).textContent||'') && document.querySelectorAll('#admin-panel tr').length >= 3`, 'tenants table');
  const rows = await b2.ev(`[...document.querySelectorAll('#admin-panel tr')].map(r=>[...r.cells].map(c=>c.textContent.trim()))`);
  const row = e => rows.find(r => r.includes(e)) || [];
  check(row(C1.email).includes('t1_gst') && row(C1.email).includes('ready') && row(C2.email).includes('t2_gst') && row(C2.email).includes('ready'), '9. admin Tenants tab lists both tenants as ready (' + qs(rows.slice(1).map(r => r.slice(1, 5).join(' '))) + ')');
  await b2.shot('09-admin-tenants.png', true);

  // ---- verdict ----
  const passed = [b1, b2].flatMap(b => b.requests.filter(u => !isLocal(u) && !b.blocked.includes(u)));
  check(passed.length === 0, 'no non-local request was let through (blocked: ' + [...new Set([b1, b2].flatMap(b => b.blocked))].join(', ') + ')');
  const errs = [b1, b2].flatMap(b => b.errors.map(e => b.name + ': ' + e));
  if (errs.length) { console.log('PAGE ERRORS:'); errs.forEach(e => console.log('  ' + e)); throw new Error(errs.length + ' page/console error(s)'); }
  log('no pageerror / console error in either browser');
  check(fs.readdirSync(SHOTS).length > 0, '10. screenshots written to ' + SHOTS);
}

const browsers = [];
const cleanup = async () => {
  for (const b of browsers) b.close();
  for (const p of procs) if (p !== mariadbd) killTree(p);
  await stopMariaDb();
  await sleep(1500);
  for (let i = 0; i < 8; i++) { try { fs.rmSync(TMP, { recursive: true, force: true }); break; } catch (_) { await sleep(700); } }
};
const dumpLogs = () => { for (const p of procs) if (p.err && p.label !== 'mariadbd') console.error('--- ' + p.label + ' stderr (tail) ---\n' + p.err.slice(-1500)); };

main().then(async () => { await cleanup(); console.log('E2E OK (' + steps.length + ' checks)'); console.log('screenshots: ' + SHOTS); process.exit(0); })
  .catch(async e => {
    console.error('E2E FAILED: ' + (e && e.stack || e)); dumpLogs();
    for (const b of browsers) { try { if (b.ws && b.ws.readyState === 1) await b.shot('zz-failure-' + b.name + '.png', true); } catch (_) { /* ignore */ } }
    await cleanup(); process.exit(1);
  });
