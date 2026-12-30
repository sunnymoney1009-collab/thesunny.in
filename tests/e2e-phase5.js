// Phase 5 end-to-end check (HRMS real app over SSO) in real headless Chrome, LOCAL ONLY:
//   thesunny.in on php -S (temp SQLite, TS_SSO_KEY_DIR, TS_SSO_HOST_HR, fake mail, captcha key)
//   HRMS real mode (HRMS_MODE=real) on node, serving the built client, against a throwaway Postgres 16 cluster
//   (initdb in a temp dir, free port, trust auth, hr_prov made by a rewritten copy of deploy/hr-db-init/01-prov.sh)
//   two separate headless Chrome profiles = two customers.
// Run: node tests/e2e-phase5.js   (Node 22+, Chrome, PHP with C:/php/ext, Postgres 16 binaries in PG_BIN, Git sh)
// Ruling R12 (as Phase 4): nothing may load a non-local URL. Every browser request goes through CDP Fetch:
// 127.0.0.1/localhost continue, anything else is failed and recorded (HRMS's fixed https://thesunny.in/* links end there).
// Screenshots go to E2E_SHOTS (default <tmp>/ts-e2e5-shots). It stops only the processes it started.
const { spawn, execFileSync, execSync } = require('node:child_process');
const fs = require('node:fs'), path = require('node:path'), os = require('node:os'), net = require('node:net'), crypto = require('node:crypto');

const ROOT = path.resolve(__dirname, '..');
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const PG = (process.env.PG_BIN || 'C:/Program Files/PostgreSQL/16/bin').replace(/\\/g, '/');
const SH = process.env.SH || (fs.existsSync('C:/Program Files/Git/bin/sh.exe') ? 'C:/Program Files/Git/bin/sh.exe' : 'sh');
const SHOTS = process.env.E2E_SHOTS || path.join(os.tmpdir(), 'ts-e2e5-shots');
const SERVER = path.join(ROOT, 'demos/hrms/server'), CLIENT = path.join(ROOT, 'demos/hrms/client');
const fwd = p => p.replace(/\\/g, '/');
const EXT = ['-d', 'extension_dir=C:/php/ext', '-d', 'extension=openssl', '-d', 'extension=mbstring', '-d', 'extension=gd', '-d', 'extension=fileinfo'];
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'ts-e2e5-'));
const P = n => fwd(path.join(TMP, n));
const DB = P('e2e.sqlite'), UPL = P('up'), MAIL = P('mail'), HMAIL = P('hr-mail'), KEY = P('captcha.key'), KEYS = P('sso-keys'),
  SECRETS = P('hr-secrets'), DATA = P('pg-data'), DL = P('downloads'), HUPL = P('hr-uploads');
[UPL, MAIL, HMAIL, KEYS, SECRETS, DL, HUPL, SHOTS].forEach(d => fs.mkdirSync(d, { recursive: true }));
for (const f of fs.readdirSync(SHOTS)) if (f.endsWith('.png')) fs.rmSync(path.join(SHOTS, f));
const hex = () => crypto.randomBytes(32).toString('hex');
fs.writeFileSync(KEY, hex());
// secrets as in production: 64 hex + newline; the SSO key is the same bytes on both sides. Never printed.
const SSO_KEY = hex();
fs.writeFileSync(KEYS + '/sso-hrms.key', SSO_KEY + '\n');
fs.writeFileSync(SECRETS + '/sso-hrms.key', SSO_KEY + '\n');
fs.writeFileSync(SECRETS + '/hr-prov.pass', hex() + '\n');
fs.writeFileSync(SECRETS + '/hr-master.key', hex() + '\n');

const A = { name: 'E2E Owner A', email: 'e2e.hr.a@example.test', mobile: '98765 43220', password: 'E2e-Customer-Pass-A' };
const B = { name: 'E2E Owner B', email: 'e2e.hr.b@example.test', mobile: '98765 43221', password: 'E2e-Customer-Pass-B' };
const DEPT = { name: 'E2E Quality Dept', code: 'E2EQA' };
const EMP = { first: 'Asha', last: 'Ekadasi', code: 'E2EHR0001' };
const EMP_RO = { first: 'Refused', last: 'Readonly', code: 'E2EHR0002' };
const READ_ONLY_TEXT = 'Your plan has ended. You can view and export your data. To keep working, choose a plan.';
const ALIVE_SEC = 5;

const sleep = ms => new Promise(r => setTimeout(r, ms));
const freePort = () => new Promise((res, rej) => { const s = net.createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => res(p)); }); s.on('error', rej); });
const steps = [];
const log = m => { steps.push(m); console.log('  ok  ' + m); };
const check = (cond, msg) => { if (!cond) throw new Error('ASSERT: ' + msg); log(msg); };
const qs = JSON.stringify;
const isLocal = u => { try { const x = new URL(u); return !/^https?:$/.test(x.protocol) || ['127.0.0.1', 'localhost'].includes(x.hostname); } catch (_) { return true; } };

// ---------- processes (only these PIDs are ever stopped) ----------
const procs = [];
const killTree = p => { if (!p || p.exitCode !== null || !p.pid) return; try { if (process.platform === 'win32') execFileSync('taskkill', ['/PID', String(p.pid), '/T', '/F'], { stdio: 'ignore' }); else p.kill('SIGKILL'); } catch (_) { /* already gone */ } };
const started = (p, label) => { procs.push(p); p.label = label; p.err = ''; const keep = d => { d = String(d).split('\n').filter(l => !/ (Accepted|Closing)\r?$/.test(l)).join('\n'); p.err += d; if (p.err.length > 40000) p.err = p.err.slice(-20000); }; if (p.stderr) p.stderr.on('data', keep); if (p.stdout) p.stdout.on('data', keep); return p; };

// ---------- throwaway Postgres 16 (same steps as tests/hr/run.sh, on a free port) ----------
let pgPort = 0, pgStarted = false;
const psql = (q, db = 'postgres') => execFileSync(PG + '/psql.exe', ['-X', '-q', '-t', '-A', '-v', 'ON_ERROR_STOP=1', '-h', '127.0.0.1', '-p', String(pgPort), '-U', 'postgres', '-d', db, '-c', q], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
async function startPostgres() {
  pgPort = await freePort();
  execFileSync(PG + '/initdb.exe', ['-U', 'postgres', '-A', 'trust', '-E', 'UTF8', '--locale=C', '-D', DATA], { stdio: 'ignore' });
  fs.appendFileSync(DATA + '/postgresql.conf', "\nlisten_addresses = '127.0.0.1'\nunix_socket_directories = ''\nfsync = off\n");
  pgStarted = true;
  execFileSync(PG + '/pg_ctl.exe', ['-D', DATA, '-o', '-p ' + pgPort, '-l', P('pg.log'), '-w', 'start'], { stdio: 'ignore' });
  // hr_prov, by the init script Docker's postgres entrypoint runs on Oracle; its one fixed secret path is rewritten
  const src = fs.readFileSync(path.join(ROOT, 'deploy/hr-db-init/01-prov.sh'), 'utf8');
  const copy = src.split('/run/secrets/hr-prov.pass').join(SECRETS + '/hr-prov.pass');
  if (!copy.includes(SECRETS + '/hr-prov.pass')) throw new Error('01-prov.sh: secret path not found');
  fs.writeFileSync(P('01-prov.sh'), copy);
  execFileSync(SH, [P('01-prov.sh')], { env: { ...process.env, PATH: PG.replace(/\//g, '\\') + ';' + process.env.PATH, PGHOST: '127.0.0.1', PGPORT: String(pgPort), POSTGRES_USER: 'postgres' }, stdio: 'ignore' });
  if (psql("SELECT rolname FROM pg_roles WHERE rolname = 'hr_prov' AND rolcreatedb AND rolcreaterole") !== 'hr_prov') throw new Error('hr_prov missing');
}
function stopPostgres() {
  if (!pgStarted) return;
  try { execFileSync(PG + '/pg_ctl.exe', ['-D', DATA, '-m', 'fast', '-w', 'stop'], { stdio: 'ignore' }); } catch (_) { /* not running */ }
  pgStarted = false;
}

// ---------- the built HRMS client (rebuilt when any source file is newer than dist/index.html) ----------
function newestMtime(dir, skip) {
  let m = 0;
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (skip.includes(e.name)) continue;
    const p = path.join(dir, e.name);
    m = Math.max(m, e.isDirectory() ? newestMtime(p, skip) : fs.statSync(p).mtimeMs);
  }
  return m;
}
function ensureClient() {
  if (!fs.existsSync(path.join(CLIENT, 'node_modules'))) execSync('npm ci --no-audit --no-fund', { cwd: CLIENT, stdio: 'ignore' });
  const idx = path.join(CLIENT, 'dist/index.html');
  if (!(fs.existsSync(idx) && fs.statSync(idx).mtimeMs > newestMtime(CLIENT, ['node_modules', 'dist']))) execSync('npm run build', { cwd: CLIENT, stdio: 'ignore' });
  return path.join(CLIENT, 'dist');
}

// ---------- servers ----------
async function waitHttp(base, probe, p, label) {
  for (let i = 0; ; i++) {
    try { const r = await fetch(base + probe, { redirect: 'manual' }); if (r.status > 0) return r; } catch (_) { /* not up yet */ }
    if (i > 120 || p.exitCode !== null) throw new Error(label + ' did not start: ' + p.err.slice(-1500));
    await sleep(250);
  }
}

// ---------- a headless Chrome with its own profile and a raw CDP client ----------
const allowedLog = []; // [RegExp] for log lines a step expects (e.g. the 403 of a refused write)
class Browser {
  constructor(name) { this.name = name; this.id = 0; this.waits = {}; this.loaded = false; this.errors = []; this.blocked = []; this.blockedAfter = []; this.requests = []; }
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
      else { this.blocked.push(url); this.blockedAfter.push(url + ' (after: ' + (steps[steps.length - 1] || 'start').slice(0, 12) + ')'); this.send('Fetch.failRequest', { requestId: pr.requestId, errorReason: 'BlockedByClient' }); }
    } else if (d.method === 'Page.loadEventFired') this.loaded = true;
    else if (d.method === 'Runtime.exceptionThrown') { const x = pr.exceptionDetails; this.errors.push('exception: ' + (x.exception && x.exception.description || x.text)); }
    else if (d.method === 'Runtime.consoleAPICalled' && pr.type === 'error') this.errors.push('console.error: ' + pr.args.map(a => a.value || a.description).join(' '));
    else if (d.method === 'Log.entryAdded' && pr.entry.level === 'error') {
      const e = pr.entry, u = e.url || '';
      if (/\/api\/(admin\/|padmin\/)?me$/.test(u) && /40[13]/.test(e.text)) return; // central's logged-out probes
      if (this.blocked.includes(u)) return; // a request we failed on purpose (R12)
      if (allowedLog.some(re => re.test(u + ' ' + e.text))) return;
      this.errors.push('log: ' + e.text + ' ' + u);
    }
  }
  send(method, params = {}) {
    return new Promise((res, rej) => { const i = ++this.id; this.waits[i] = res; setTimeout(() => { if (this.waits[i]) { delete this.waits[i]; rej(new Error(this.name + ': CDP timeout ' + method)); } }, 30000); this.ws.send(JSON.stringify({ id: i, method, params })); });
  }
  async ev(expr) {
    const d = await this.send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true });
    if (d.error) throw new Error('eval: ' + d.error.message); const r = d.result;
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
  async navBy(expr, what) { this.loaded = false; await this.ev(expr); await this.settle(what); }
  async shot(name, full) {
    const r = await this.send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: !!full });
    if (r.result) { fs.writeFileSync(path.join(SHOTS, name), Buffer.from(r.result.data, 'base64')); console.log('  shot ' + name); }
  }
  fill(form, vals) { return this.ev(`(()=>{const f=document.querySelector(${qs(form)});if(!f)throw new Error('no form');const v=${qs(vals)};for(const k in v){const e=f.elements[k];if(!e)throw new Error('no field '+k);e.value=v[k];}return 1})()`); }
  // React-controlled inputs/selects: the native value setter plus an input/change event, so React's state follows
  react(vals) {
    return this.ev(`(()=>{const v=${qs(vals)};for(const id in v){const e=document.getElementById(id);if(!e)throw new Error('no field '+id);
      const proto=e.tagName==='SELECT'?HTMLSelectElement.prototype:e.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;
      Object.getOwnPropertyDescriptor(proto,'value').set.call(e,v[id]);e.dispatchEvent(new Event(e.tagName==='SELECT'?'change':'input',{bubbles:true}));}return 1})()`);
  }
  clickText(sel, text) { return this.ev(`(()=>{const b=[...document.querySelectorAll(${qs(sel)})].find(x=>x.textContent.trim()===${qs(text)}&&!x.disabled);if(!b)return 0;b.click();return 1})()`); }
  body() { return this.ev(`document.body ? document.body.innerText : ''`); }
  async cookie(name, url) { const r = await this.send('Network.getCookies', { urls: [url] }); return ((r.result || {}).cookies || []).find(c => c.name === name); }
  close() { try { if (this.ws) this.ws.close(); } catch (_) { /* ignore */ } killTree(this.proc); }
}

// ---------- mail + php helpers ----------
const mails = () => fs.readdirSync(MAIL).filter(f => f.endsWith('.txt')).sort().map(f => fs.readFileSync(path.join(MAIL, f), 'utf8'));
const mailTo = to => mails().filter(m => m.startsWith('To: ' + to + '\n'));
let ENV;
const phpScript = (name, code, args = []) => { const f = P(name); fs.writeFileSync(f, code); return execFileSync('php', [...EXT, '-d', 'extension=pdo_sqlite', f, ...args], { env: ENV, cwd: ROOT, encoding: 'utf8' }); };

let central, hr;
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
const hrCard = b => b.ev(`(()=>{const c=[...document.querySelectorAll('#desk-projects .desk-card')].find(c=>c.querySelector('h3').textContent==='HRMS & Payroll');return c?[...c.querySelectorAll('.btn')].map(x=>x.textContent.trim()):null})()`);
async function waitUntil(fn, what, ms = 20000) {
  const end = Date.now() + ms;
  while (Date.now() < end) { const v = fn(); if (v) return v; await sleep(100); }
  throw new Error('TIMEOUT: ' + what);
}
// click Open / Export on the desk card; returns the /sso URL the browser was sent to
async function openHr(b, next = '') {
  const n = b.requests.length;
  b.loaded = false;
  await b.ev(`document.querySelector('[data-open="hrms"]${next ? '[data-next="' + next + '"]' : ':not([data-next])'}').click()`);
  return waitUntil(() => b.requests.slice(n).find(u => u.startsWith(hr + '/sso?t=')), 'browser goes to the local HRMS /sso');
}
// the SPA is up and signed in: the dashboard greets with the company name
const dashboardReady = (b, company) => b.waitFor(`location.origin === ${qs(hr)} && location.pathname === '/' && document.body.innerText.includes(${qs(company)})`, 'HRMS dashboard with ' + company, 45000);
const empCount = db => Number(psql(`SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL`, db));
const hasDb = db => psql(`SELECT datname FROM pg_database WHERE datname = '${db}'`) === db;

async function main() {
  console.log('E2E temp dir ' + TMP);
  const dist = ensureClient();
  log('HRMS client built (' + fwd(path.relative(ROOT, dist)) + ')');
  await startPostgres();
  log('throwaway Postgres 16 up on 127.0.0.1:' + pgPort + ' (trust, temp datadir), hr_prov made by 01-prov.sh');

  // both ports first: each server's URL goes into the other's env
  const cport = await freePort(), hport = await freePort();
  central = 'http://127.0.0.1:' + cport; hr = 'http://127.0.0.1:' + hport;
  // TS_COOKIE_DOMAIN '' = host-only cookies; the ts_sso_n nonce cookie is host-only off thesunny.in (R7), and cookies
  // are not port-scoped, so the browser sends it to the HRMS port too.
  ENV = { ...process.env, TS_DB: DB, TS_COOKIE_DOMAIN: '', TS_UPLOADS: UPL, TS_MAIL_FAKE_DIR: MAIL, TS_CAPTCHA_KEY: KEY, TS_SSO_KEY_DIR: KEYS, TS_SSO_HOST_HR: hr };
  phpScript('setup.php', `<?php
require ${qs(fwd(ROOT) + '/api/boot.php')};
db()->prepare("UPDATE projects SET app_host = 'hr.thesunny.in' WHERE slug = 'hrms'")->execute();
echo "ok\\n";
`);
  const cp = started(spawn('php', [...EXT, '-d', 'extension=pdo_sqlite', '-S', '127.0.0.1:' + cport, 'tests/dev-router.php'], { cwd: ROOT, env: ENV, stdio: ['ignore', 'ignore', 'pipe'] }), 'central');
  await waitHttp(central, '/api/site', cp, 'central');
  log('thesunny.in dev server up on ' + central + ' (temp SQLite, SSO key dir, TS_SSO_HOST_HR=' + hr + ')');

  const HENV = {
    ...process.env, HRMS_MODE: 'real', DEMO_MODE: '0', NODE_ENV: 'development', PORT: String(hport),
    DB_HOST: '127.0.0.1', DB_PORT: String(pgPort), HR_SECRETS_DIR: SECRETS, HR_CENTRAL_URL: central, HR_MAIL_FAKE_DIR: HMAIL,
    HR_ALIVE_TEST_SEC: String(ALIVE_SEC), CLIENT_DIST: fwd(dist), CLIENT_URL: hr, UPLOAD_DIR: HUPL, BCRYPT_ROUNDS: '4',
    JWT_ACCESS_SECRET: hex(), JWT_REFRESH_SECRET: hex(), ENCRYPTION_KEY: hex(),
    PATH: PG.replace(/\//g, '\\') + ';' + process.env.PATH, // pg_dump (export) comes from PATH outside the image
  };
  for (const k of Object.keys(HENV)) if (k.startsWith('TS_') || ['DB_NAME', 'DB_USER', 'DB_PASSWORD'].includes(k)) delete HENV[k];
  const hp = started(spawn(process.execPath, ['src/index.js'], { cwd: SERVER, env: HENV, stdio: ['ignore', 'pipe', 'pipe'] }), 'hrms');
  const mode = await (await waitHttp(hr, '/api/v1/auth/mode', hp, 'hrms')).json();
  check((mode.data || mode).mode === 'real', 'HRMS real mode up on ' + hr + ' (GET /api/v1/auth/mode says real)');
  const noSso = await fetch(hr + '/sso?t=bogus', { redirect: 'manual' });
  check(noSso.status === 400, 'HRMS /sso with a made-up token is refused (400)');

  const b1 = new Browser('a'), b2 = new Browser('b'); browsers.push(b1, b2);
  await b1.start(); await b2.start();
  log('two headless Chrome profiles connected, every non-local request is failed and recorded');

  // ---- 1. signup A + OTP -> desk -> Open HRMS -> dashboard with the company name ----
  await signup(b1, A);
  const card = await hrCard(b1);
  check(card && card.includes('Open my app') && card.includes('Export my data'), '1a. signup + OTP -> desk; HRMS card offers "Open my app" + "Export my data" (' + card + ')');
  await b1.shot('01-desk-a.png', true);
  const ssoA = await openHr(b1);
  const companyA = A.name + "'s Company";
  await dashboardReady(b1, companyA);
  check(true, '1b. Open went through ' + ssoA.replace(/t=.*/, 't=…') + ' and A lands on the HRMS dashboard showing "' + companyA + '"');
  check(hasDb('t1_hr') && psql(`SELECT name FROM companies ORDER BY id LIMIT 1`, 't1_hr') === companyA, '1c. tenant database t1_hr was provisioned on first Open, with the neutral company "' + companyA + '"');
  check(psql(`SELECT COUNT(*) FROM companies WHERE name ILIKE '%endolite%'`, 't1_hr') === '0', '1d. no Endolite company in the tenant database');
  await b1.shot('01-hrms-dashboard-a.png', true);

  // ---- 2. A adds a department and an employee ----
  await b1.go(hr + '/masters/departments');
  await b1.waitFor(`[...document.querySelectorAll('button')].some(b=>b.textContent.trim()==='+ Add')`, 'departments page');
  await b1.clickText('button', '+ Add');
  await b1.waitFor(`!!(document.getElementById('f_name') && document.getElementById('f_code'))`, 'department form');
  await b1.react({ f_name: DEPT.name, f_code: DEPT.code });
  await b1.clickText('[role=dialog] button, .modal button, button', 'Save');
  await b1.waitFor(`!document.getElementById('f_code') && document.body.innerText.includes(${qs(DEPT.name)})`, 'department saved and listed');
  check(psql(`SELECT code FROM departments WHERE name = '${DEPT.name}' AND deleted_at IS NULL`, 't1_hr') === DEPT.code, '2a. department "' + DEPT.name + '" added in the UI and stored in t1_hr');
  await b1.shot('02-department-a.png', true);

  await b1.go(hr + '/employees/new');
  await b1.waitFor(`(()=>{const b=document.getElementById('f_branch_id'),d=document.getElementById('f_department_id');return b&&d&&b.options.length>1&&[...d.options].some(o=>o.text===${qs(DEPT.name)})})()`, 'employee form with masters');
  const deptId = await b1.ev(`[...document.getElementById('f_department_id').options].find(o=>o.text===${qs(DEPT.name)}).value`);
  const branchId = await b1.ev(`[...document.getElementById('f_branch_id').options].find(o=>o.value).value`);
  await b1.react({ f_first_name: EMP.first, f_last_name: EMP.last, f_employee_code: EMP.code, f_branch_id: branchId, f_department_id: deptId, f_date_of_joining: '2026-12-01' });
  await b1.clickText('button[type=submit]', 'Create employee');
  await b1.waitFor(`/^\\/employees\\/\\d+$/.test(location.pathname)`, 'employee detail page after create');
  await b1.waitFor(`document.body.innerText.includes(${qs(EMP.code)})`, 'employee code on the page');
  check(psql(`SELECT e.employee_code || '|' || d.name FROM employees e JOIN departments d ON d.id = e.department_id WHERE e.employee_code = '${EMP.code}'`, 't1_hr') === EMP.code + '|' + DEPT.name,
    '2b. employee ' + EMP.first + ' ' + EMP.last + ' (' + EMP.code + ') created in the UI, in "' + DEPT.name + '", stored in t1_hr');
  await b1.shot('02-employee-a.png', true);

  // ---- 3. Export my data (desk -> SSO next=export -> /api/v1/tenant/export) downloads SQL with the employee code ----
  await b1.go(central + '/desk.html'); await deskReady(b1);
  await openHr(b1, 'export');
  const file = await waitUntil(() => fs.readdirSync(DL).find(f => f.endsWith('.sql')), 'a .sql download', 45000);
  await sleep(800);
  const dump = fs.readFileSync(path.join(DL, file), 'utf8');
  check(/^hrms-\d{8}\.sql$/.test(file) && dump.includes(EMP.code) && dump.includes(DEPT.name), '3a. "Export my data" downloaded ' + file + ' (' + dump.length + ' bytes) containing ' + EMP.code);
  check(/-- PostgreSQL database dump complete/.test(dump) && !/\bOWNER TO\b/.test(dump) && !/^GRANT /m.test(dump), '3b. the export is a complete pg_dump without owner or ACL statements');

  // ---- 4. user B signs up and opens HRMS: 0 employees ----
  await signup(b2, B);
  await openHr(b2);
  const companyB = B.name + "'s Company";
  await dashboardReady(b2, companyB);
  check(!(await b2.body()).includes(companyA), '4a. B lands on their own HRMS dashboard "' + companyB + '" (not A\'s company)');
  await b2.go(hr + '/employees?tenant=1&tid=1');
  await b2.waitFor(`/\\b0 records\\b/.test(document.body.innerText) && /No employees match/.test(document.body.innerText)`, 'employee list');
  await sleep(500);
  const listB = await b2.body();
  check(!listB.includes(EMP.code) && !listB.includes(EMP.last), '4b. B\'s employee list shows none of A\'s employees (even with ?tenant=1&tid=1)');
  check(hasDb('t2_hr') && empCount('t2_hr') === 0 && empCount('t1_hr') === 1, '4c. t2_hr has 0 employees; t1_hr still has its 1');
  const dumpB = (await b2.ev(`fetch('/api/v1/tenant/export',{credentials:'include'}).then(r=>r.text())`));
  check(dumpB.includes(companyB) && !dumpB.includes(EMP.code) && !dumpB.includes(companyA), '4d. B\'s own export holds B\'s company and nothing of A');
  await b2.shot('04-employees-b.png', true);

  // ---- 5. A's plan expires -> within one alive window: read-only banner, Add employee refused with READ_ONLY ----
  await b1.go(hr + '/'); await dashboardReady(b1, companyA);
  check(!(await b1.body()).includes(READ_ONLY_TEXT), '5a. before expiry A has no read-only banner');
  phpScript('expire.php', `<?php
require ${qs(fwd(ROOT) + '/api/boot.php')};
$u = db()->prepare('SELECT id FROM users WHERE email = ?'); $u->execute([$argv[1]]); $id = (int)$u->fetchColumn();
db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 60, $id]);
db()->prepare('UPDATE subscriptions SET ends = ? WHERE user_id = ?')->execute([now() - 60, $id]);
echo "ok\\n";
`, [A.email]);
  const state = phpScript('state.php', `<?php
require ${qs(fwd(ROOT) + '/api/boot.php')};
$u = db()->prepare('SELECT * FROM users WHERE email = ?'); $u->execute([$argv[1]]);
echo project_access($u->fetch(), 'hrms')['state'], "\\n";
`, [A.email]).trim();
  check(state === 'expired', '5b. A\'s trial set to ended in the central SQLite (project_access says ' + state + ')');
  const t0 = Date.now();
  let banner = false;
  while (!banner && Date.now() - t0 < (ALIVE_SEC * 3 + 10) * 1000) {
    await sleep(1500);
    await b1.go(hr + '/');
    try { await dashboardReady(b1, companyA); } catch (_) { continue; }
    banner = (await b1.body()).includes(READ_ONLY_TEXT);
  }
  check(banner, '5c. A sees the read-only banner ' + ((Date.now() - t0) / 1000).toFixed(1) + ' s after expiry (alive every ' + ALIVE_SEC + ' s)');
  await b1.shot('05-read-only-banner-a.png', true);
  allowedLog.push(/\/api\/v1\/employees .*status of 403/, /\/api\/v1\/employees$/);
  await b1.go(hr + '/employees/new');
  await b1.waitFor(`(()=>{const b=document.getElementById('f_branch_id');return b&&b.options.length>1})()`, 'employee form (read-only)');
  const branchRo = await b1.ev(`[...document.getElementById('f_branch_id').options].find(o=>o.value).value`);
  await b1.react({ f_first_name: EMP_RO.first, f_last_name: EMP_RO.last, f_employee_code: EMP_RO.code, f_branch_id: branchRo, f_date_of_joining: '2026-12-02' });
  await b1.clickText('button[type=submit]', 'Create employee');
  await b1.waitFor(`[...document.querySelectorAll('[aria-label=Notifications] div')].some(d=>d.textContent.includes(${qs(READ_ONLY_TEXT)}))`, 'READ_ONLY toast');
  check((await b1.ev(`location.pathname`)) === '/employees/new', '5d. "Create employee" in read-only mode shows the READ_ONLY toast "' + READ_ONLY_TEXT + '" and stays on the form');
  await b1.shot('05-read-only-refused-a.png');
  check(empCount('t1_hr') === 1 && psql(`SELECT COUNT(*) FROM employees WHERE employee_code = '${EMP_RO.code}'`, 't1_hr') === '0', '5e. nothing was written to t1_hr; A\'s data is still there');
  await b1.go(hr + '/employees');
  await b1.waitFor(`document.body.innerText.includes(${qs(EMP.code)})`, 'A\'s employee list in read-only mode');
  check(true, '5f. reads still work in read-only mode (A\'s employee list shows ' + EMP.code + ')');

  // ---- 6. A logs out on thesunny.in -> the HRMS session ends ----
  const rt = (await b1.cookie('hrms_rt', hr + '/') || {}).value;
  check(!!rt, '6a. A holds an HRMS refresh cookie before logging out on thesunny.in');
  await b1.go(central + '/desk.html'); await deskReady(b1);
  await b1.navBy(`document.querySelector('#desk-logout').click()`, 'central logout');
  check((await b1.ev(`fetch('/api/me').then(r=>r.status)`)) === 401, '6b. A logged out on thesunny.in');
  await sleep((ALIVE_SEC + 1) * 1000);
  allowedLog.push(/\/api\/v1\/auth\/refresh .*status of 401/, /\/api\/v1\/auth\/refresh$/);
  const nb = b1.blocked.length;
  b1.loaded = false;
  await b1.send('Page.navigate', { url: hr + '/employees' });
  const target = await waitUntil(() => b1.blocked.slice(nb).find(u => /^https:\/\/thesunny\.in\//.test(u)), 'HRMS sends the browser back to thesunny.in', 30000);
  // SESSION_ENDED goes to the desk, deterministically: the first redirect wins, the /login route does not overtake it
  check(target === 'https://thesunny.in/desk.html', '6c. the next HRMS page load gets 401 SESSION_ENDED and the app sends the browser to ' + target + ' (blocked, not loaded)');
  await sleep(500);
  const again = await fetch(hr + '/api/v1/auth/refresh', { method: 'POST', headers: { Cookie: 'hrms_rt=' + rt } });
  const aj = await again.json().catch(() => ({}));
  check(again.status === 401 && (aj.code || (aj.error || {}).code) === 'SESSION_ENDED', '6d. A\'s old HRMS refresh cookie is refused afterwards (401 ' + (aj.code || (aj.error || {}).code) + ')');
  const exp = await fetch(hr + '/api/v1/tenant/export', { headers: { Cookie: 'hrms_rt=' + rt } });
  check(exp.status === 401, '6e. the old cookie cannot export either (' + exp.status + ')');
  // B (still logged in on thesunny.in) is not affected
  await b2.go(hr + '/'); await dashboardReady(b2, companyB);
  check(true, '6f. B\'s HRMS session is unaffected by A\'s logout');

  // ---- 7. verdict ----
  const passed = [b1, b2].flatMap(b => b.requests.filter(u => !isLocal(u) && !b.blocked.includes(u)));
  check(passed.length === 0, '7a. no non-local request was let through (blocked: ' + ([...new Set([b1, b2].flatMap(b => b.blockedAfter.map(x => b.name + ': ' + x)))].join(', ') || 'none') + ')');
  const errs = [b1, b2].flatMap(b => b.errors.map(e => b.name + ': ' + e));
  if (errs.length) { console.log('PAGE ERRORS:'); errs.forEach(e => console.log('  ' + e)); throw new Error(errs.length + ' page/console error(s)'); }
  log('7b. no pageerror / console error in either browser');
  check(fs.readdirSync(SHOTS).length > 0, '7c. screenshots written to ' + SHOTS);
}

const browsers = [];
const cleanup = async () => {
  for (const b of browsers) b.close();
  for (const p of procs) killTree(p);
  stopPostgres();
  await sleep(1500);
  for (let i = 0; i < 8; i++) { try { fs.rmSync(TMP, { recursive: true, force: true }); break; } catch (_) { await sleep(700); } }
};
const dumpLogs = () => { for (const p of procs) if (p.err && !p.label.startsWith('chrome')) console.error('--- ' + p.label + ' output (tail) ---\n' + p.err.slice(-3000)); };

main().then(async () => { await cleanup(); console.log('E2E OK (' + steps.length + ' checks)'); console.log('screenshots: ' + SHOTS); process.exit(0); })
  .catch(async e => {
    console.error('E2E FAILED: ' + (e && e.stack || e)); dumpLogs();
    try { console.error('--- pg.log (tail) ---\n' + fs.readFileSync(P('pg.log'), 'utf8').slice(-1500)); } catch (_) { /* none */ }
    for (const b of browsers) { try { if (b.ws && b.ws.readyState === 1) await b.shot('zz-failure-' + b.name + '.png', true); } catch (_) { /* ignore */ } }
    await cleanup(); process.exit(1);
  });
