// Phase 6a end-to-end check (Tally Connector -> TVIEW real app over SSO) in real headless Chrome, LOCAL ONLY:
//   thesunny.in on php -S (temp SQLite, TS_SSO_KEY_DIR, TS_SSO_HOST_TV, fake mail, captcha key) with its real SSO
//   TVIEW real mode (TVIEW_MODE=real) on a second php -S against a throwaway local MariaDB 12.3 on a free port
//   (tv_prov made by a copy of deploy/tv-db-init/01-prov.sh), TV_CENTRAL_URL = the local thesunny.in
//   the node fake Tally (tests/tv/fake-tally-tv.js, invented fixtures of tests/tv/fixtures)
//   the real agent from the downloaded zip, run with Windows PowerShell 5.1 (TV_AGENT_TEST=1 -Server http://127.0.0.1:<port>)
// Run: node tests/e2e-phase6.js   (Node 22+, Chrome, PHP with C:/php/ext, MariaDB in MARIADB_BIN, Git bash, powershell.exe)
// Ruling R12 (as Phases 4/5): nothing may load a non-local URL. Every browser request goes through CDP Fetch:
// 127.0.0.1/localhost continue, anything else is failed and recorded (TVIEW's fixed https://thesunny.in/* links end there).
// The alive window: the test makes the TVIEW session's last alive check old (alive_checked_at in the session file)
// and clears the tenant's cached ts_state, so no production interval is changed.
// Screenshots go to E2E_SHOTS (default <tmp>/ts-e2e6-shots). It stops only the processes it started and removes
// only the files it added under demos/tview/app/storage.
const { spawn, execFileSync } = require('node:child_process');
const fs = require('node:fs'), path = require('node:path'), os = require('node:os'), net = require('node:net'), crypto = require('node:crypto');

const ROOT = path.resolve(__dirname, '..');
const APP = path.join(ROOT, 'demos/tview/app');
const STORAGE = path.join(APP, 'storage');
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const MDB = (process.env.MARIADB_BIN || 'C:/Program Files/MariaDB 12.3/bin').replace(/\\/g, '/');
const BASH = process.env.BASH_EXE || (fs.existsSync('C:/Program Files/Git/bin/bash.exe') ? 'C:/Program Files/Git/bin/bash.exe' : 'bash');
const SHOTS = process.env.E2E_SHOTS || path.join(os.tmpdir(), 'ts-e2e6-shots');
const fwd = p => p.replace(/\\/g, '/');
const EXT = ['-d', 'extension_dir=C:/php/ext', '-d', 'extension=openssl', '-d', 'extension=mbstring', '-d', 'extension=gd', '-d', 'extension=fileinfo'];
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'ts-e2e6-'));
const P = n => fwd(path.join(TMP, n));
const DB = P('e2e.sqlite'), UPL = P('up'), MAIL = P('mail'), TMAIL = P('tv-mail'), KEY = P('captcha.key'), KEYS = P('sso-keys'),
  SECRETS = P('tv-secrets'), SESS = P('tv-sess'), DATA = P('mdb-data'), DL = P('downloads');
[UPL, MAIL, TMAIL, KEYS, SECRETS, SESS, DL, SHOTS].forEach(d => fs.mkdirSync(d, { recursive: true }));
for (const f of fs.readdirSync(SHOTS)) if (f.endsWith('.png')) fs.rmSync(path.join(SHOTS, f));
const hex = () => crypto.randomBytes(32).toString('hex');
fs.writeFileSync(KEY, hex());
// secrets as in production: 64 hex + newline; the SSO key is the same bytes on both sides. Never printed.
const SSO_KEY = hex(), ROOTPW = hex();
fs.writeFileSync(KEYS + '/sso-tview.key', SSO_KEY + '\n');
fs.writeFileSync(SECRETS + '/sso.key', SSO_KEY + '\n');
fs.writeFileSync(SECRETS + '/tv-prov.pass', hex() + '\n');
fs.writeFileSync(SECRETS + '/tv-master.key', hex() + '\n');
const ROOT_CNF = P('root.cnf');

const U = { name: 'E2E Owner TV', email: 'e2e.tv.a@example.test', mobile: '98765 43230', password: 'E2e-Customer-Pass-TV' };
const COMPANY = U.name + "'s Company";
const TALLY_CO = 'Sample Traders Pvt Ltd';
// tests/tv/fixtures (README): customers of the fake Tally, and their outstanding = 3 sales (11,800 + 5,900 + 2,360)
// minus the one receipt (5,000 from Shree Ganesh Enterprises)
const HINDI = '\u0930\u093E\u092E \u091F\u094D\u0930\u0947\u0921\u0930\u094D\u0938';
const FIXTURE_CUSTOMERS = ['Shree Ganesh Enterprises', HINDI, 'Om Sai Distributors'];
const FIXTURE_OUTSTANDING = 11800 + 5900 + 2360 - 5000;
const READ_ONLY_TEXT = 'Your free trial has ended. Your data is safe and read-only.';
const SERVER_HTTPS = 'https://receivables.thesunny.in';
const FORBIDDEN = /endolite|saral|seema/i;

const sleep = ms => new Promise(r => setTimeout(r, ms));
const freePort = () => new Promise((res, rej) => { const s = net.createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => res(p)); }); s.on('error', rej); });
const steps = [];
const log = m => { steps.push(m); console.log('  ok  ' + m); };
const check = (cond, msg) => { if (!cond) throw new Error('ASSERT: ' + msg); log(msg); };
const qs = JSON.stringify;
const isLocal = u => { try { const x = new URL(u); return !/^https?:$/.test(x.protocol) || ['127.0.0.1', 'localhost'].includes(x.hostname); } catch (_) { return true; } };

// ---------- what was already under demos/tview/app/storage (only files added by this run are removed) ----------
const listTree = d => { const out = []; if (!fs.existsSync(d)) return out; for (const e of fs.readdirSync(d, { withFileTypes: true })) { const p = path.join(d, e.name); out.push(p); if (e.isDirectory()) out.push(...listTree(p)); } return out; };
const storageBefore = new Set(listTree(STORAGE));
function cleanStorage() {
  const added = listTree(STORAGE).filter(p => !storageBefore.has(p)).sort((a, b) => b.length - a.length);
  for (const p of added) { try { fs.statSync(p).isDirectory() ? fs.rmdirSync(p) : fs.rmSync(p); } catch (_) { /* in use or gone */ } }
}

// ---------- processes (only these PIDs are ever stopped) ----------
const procs = [];
let mariadbd = null;
const killTree = p => { if (!p || p.exitCode !== null || !p.pid) return; try { if (process.platform === 'win32') execFileSync('taskkill', ['/PID', String(p.pid), '/T', '/F'], { stdio: 'ignore' }); else p.kill('SIGKILL'); } catch (_) { /* already gone */ } };
const started = (p, label) => { procs.push(p); p.label = label; p.err = ''; const keep = d => { d = String(d).split('\n').filter(l => !/ (Accepted|Closing)\r?$/.test(l)).join('\n'); p.err += d; if (p.err.length > 40000) p.err = p.err.slice(-20000); }; if (p.stderr) p.stderr.on('data', keep); if (p.stdout) p.stdout.on('data', keep); return p; };

// ---------- throwaway MariaDB (same steps as tests/tv/run.sh, on a free port) ----------
const sql = q => execFileSync(MDB + '/mariadb.exe', ['--defaults-extra-file=' + ROOT_CNF, '-N', '-B'], { input: q, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }).trim();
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
  // tv_prov, by the init script Docker's mariadb entrypoint runs on Oracle; its one fixed secret path is rewritten,
  // and docker_process_sql (defined by the entrypoint there) is a root client on this server
  const src = fs.readFileSync(path.join(ROOT, 'deploy/tv-db-init/01-prov.sh'), 'utf8');
  const copy = src.split('/run/secrets/tv-prov.pass').join(SECRETS + '/tv-prov.pass');
  if (!copy.includes(SECRETS + '/tv-prov.pass')) throw new Error('01-prov.sh: secret path not found');
  fs.writeFileSync(P('01-prov.sh'), copy);
  fs.writeFileSync(P('run-init.sh'), `docker_process_sql() { "${MDB}/mariadb.exe" --defaults-extra-file="${ROOT_CNF}" "$@"; }\n. "${P('01-prov.sh')}"\n`);
  execFileSync(BASH, [P('run-init.sh')], { stdio: 'ignore' });
  if (sql("SELECT User FROM mysql.user WHERE User = 'tv_prov'") !== 'tv_prov') throw new Error('tv_prov missing');
  return port;
}
async function stopMariaDb() {
  if (!mariadbd || mariadbd.exitCode !== null) return;
  try { execFileSync(MDB + '/mariadb-admin.exe', ['--defaults-extra-file=' + ROOT_CNF, '--connect-timeout=5', 'shutdown'], { stdio: 'ignore' }); } catch (_) { /* fall back to kill */ }
  for (let i = 0; i < 40 && mariadbd.exitCode === null; i++) await sleep(250);
  killTree(mariadbd);
}

async function waitHttp(base, probe, p, label, opts = {}) {
  for (let i = 0; ; i++) {
    try { const r = await fetch(base + probe, { redirect: 'manual', ...opts }); if (r.status > 0) return r; } catch (_) { /* not up yet */ }
    if (i > 120 || p.exitCode !== null) throw new Error(label + ' did not start: ' + p.err.slice(-1500));
    await sleep(250);
  }
}

// ---------- a headless Chrome with its own profile and a raw CDP client ----------
const allowedLog = []; // [RegExp] for log lines a step expects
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
    else if (d.method === 'Page.javascriptDialogOpening') this.send('Page.handleJavaScriptDialog', { accept: true });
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
  // TVIEW's plain Dashboard opened from outside goes back to the last page (cookie tv_last); the test means the Dashboard
  async dash(base, q = '') { await this.send('Network.deleteCookies', { name: 'tv_last', url: base + '/admin/' }); await this.go(base + '/admin/dashboard.php' + q); }
  async go(url) { this.loaded = false; await this.send('Page.navigate', { url }); await this.settle(url); }
  async navBy(expr, what) { this.loaded = false; await this.ev(expr); await this.settle(what); }
  async shot(name, full) {
    const r = await this.send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: !!full });
    if (r.result) { fs.writeFileSync(path.join(SHOTS, name), Buffer.from(r.result.data, 'base64')); console.log('  shot ' + name); }
  }
  fill(form, vals) { return this.ev(`(()=>{const f=document.querySelector(${qs(form)});if(!f)throw new Error('no form');const v=${qs(vals)};for(const k in v){const e=f.elements[k];if(!e)throw new Error('no field '+k);e.value=v[k];}return 1})()`); }
  body() { return this.ev(`document.body ? document.body.innerText : ''`); }
  html() { return this.ev(`document.documentElement.outerHTML`); }
  async cookie(name, url) { const r = await this.send('Network.getCookies', { urls: [url] }); return ((r.result || {}).cookies || []).find(c => c.name === name); }
  close() { try { if (this.ws) this.ws.close(); } catch (_) { /* ignore */ } killTree(this.proc); }
}

// ---------- mail + php helpers ----------
const mails = () => fs.readdirSync(MAIL).filter(f => f.endsWith('.txt')).sort().map(f => fs.readFileSync(path.join(MAIL, f), 'utf8'));
const mailTo = to => mails().filter(m => m.startsWith('To: ' + to + '\n'));
let ENV;
const phpScript = (name, code, args = []) => { const f = P(name); fs.writeFileSync(f, code); return execFileSync('php', [...EXT, '-d', 'extension=pdo_sqlite', f, ...args], { env: ENV, cwd: ROOT, encoding: 'utf8' }); };

let central, tv, tallyPort;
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
const tvCard = b => b.ev(`(()=>{const c=[...document.querySelectorAll('#desk-projects .desk-card')].find(c=>c.querySelector('h3').textContent==='TVIEW Receivables');return c?[...c.querySelectorAll('.btn')].map(x=>x.textContent.trim()):null})()`);
async function waitUntil(fn, what, ms = 20000) {
  const end = Date.now() + ms;
  while (Date.now() < end) { const v = fn(); if (v) return v; await sleep(100); }
  throw new Error('TIMEOUT: ' + what);
}
// click Open / Export on the desk card; returns the sso.php URL the browser was sent to
async function openTv(b, next = '') {
  const n = b.requests.length;
  b.loaded = false;
  await b.ev(`document.querySelector('[data-open="tview"]${next ? '[data-next="' + next + '"]' : ':not([data-next])'}').click()`);
  return waitUntil(() => b.requests.slice(n).find(u => u.startsWith(tv + '/sso.php?t=')), 'browser goes to the local TVIEW sso.php');
}
const onPage = (b, p, text) => b.waitFor(`location.origin === ${qs(tv)} && location.pathname === ${qs(p)} && document.body.textContent.includes(${qs(text)})`, p + ' with ' + text, 30000);

// ---------- the downloaded agent zip ----------
let unzips = 0;
// first: the "Download agent" button, saved by Chrome; later: the same form posted by fetch() in the browser session
// (Chrome holds a second automatic download from one page for a permission no one can answer in headless mode)
async function downloadZip(b, viaFetch = false) {
  const form = `[...document.querySelectorAll('form')].find(f=>f.elements.action&&f.elements.action.value==='download')`;
  let file;
  if (!viaFetch) {
    const before = new Set(fs.readdirSync(DL));
    await b.ev(`(()=>{const f=${form};if(!f)throw new Error('no download form');f.querySelector('button').click();return 1})()`);
    file = await waitUntil(() => fs.readdirSync(DL).find(f => !before.has(f) && f.endsWith('.zip')), 'an agent .zip download', 30000);
  } else {
    const r = await b.ev(`(async()=>{const f=${form};if(!f)throw new Error('no download form');const res=await fetch(f.getAttribute('action')||location.href,{method:'POST',body:new URLSearchParams(new FormData(f)),credentials:'same-origin'});
      const buf=new Uint8Array(await res.arrayBuffer());let s='';for(let i=0;i<buf.length;i+=32768)s+=String.fromCharCode.apply(null,buf.subarray(i,i+32768));
      return {status:res.status,type:res.headers.get('content-type'),cd:res.headers.get('content-disposition')||'',b64:btoa(s)}})()`);
    const name = (r.cd.match(/filename="([^"]+)"/) || [])[1] || '';
    if (r.status !== 200 || r.type !== 'application/zip' || !/^thesunnyTallyConnector-[A-Za-z0-9-]+\.zip$/.test(name)) throw new Error('agent download refused: ' + r.status + ' ' + r.type + ' ' + r.cd);
    file = 'fetch-' + (unzips + 1) + '-' + name;
    fs.writeFileSync(path.join(DL, file), Buffer.from(r.b64, 'base64'));
  }
  await sleep(800);
  const dir = P('agent-' + (++unzips)); // its own new, empty folder
  fs.mkdirSync(dir);
  const lit = s => "'" + s.replace(/'/g, "''") + "'"; // a PowerShell literal string
  execFileSync('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-Command', 'Expand-Archive -LiteralPath ' + lit(path.resolve(DL, file)) + ' -DestinationPath ' + lit(path.resolve(dir))], { stdio: 'ignore' });
  const cfg = JSON.parse(fs.readFileSync(path.join(dir, 'thesunnyTallyConnector/config.json'), 'utf8'));
  return { file, dir: path.join(dir, 'thesunnyTallyConnector'), cfg };
}
// the agent from that folder, once, against the local TVIEW and the fake Tally; its config is a temp copy of the
// zip's config.json with only tally_port changed (the key and the https server stay as downloaded)
function runAgent(z, label) {
  const cfgPath = path.join(TMP, 'agent-config-' + label + '.json');
  fs.writeFileSync(cfgPath, JSON.stringify({ ...z.cfg, tally_port: tallyPort }));
  const logf = path.join(z.dir, 'agent.log');
  try { fs.rmSync(logf); } catch (_) { /* none yet */ }
  const env = { ...process.env, TV_AGENT_TEST: '1' };
  return new Promise((res, rej) => {
    const p = started(spawn('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', path.join(z.dir, 'tally-sync.ps1'), '-ConfigPath', cfgPath, '-Once', '-Server', tv], { env, stdio: ['ignore', 'pipe', 'pipe'] }), 'agent-' + label);
    const t = setTimeout(() => { killTree(p); rej(new Error('agent ' + label + ' timed out')); }, 600000);
    p.on('exit', code => { clearTimeout(t); res({ code, log: fs.existsSync(logf) ? fs.readFileSync(logf, 'utf8') : '', out: p.err }); });
  });
}
const showAgent = r => '\n--- agent output ---\n' + r.out.slice(-1500) + '\n--- agent.log ---\n' + r.log.slice(-2500);

// the TVIEW session file of the browser (php's default "files" handler, in the app's storage/sessions)
async function sessionFile(b) {
  const c = await b.cookie('PHPSESSID', tv + '/');
  if (!c || !/^[A-Za-z0-9,-]+$/.test(c.value)) throw new Error('no TVIEW session cookie');
  const f = path.join(STORAGE, 'sessions', 'sess_' + c.value);
  if (!fs.existsSync(f)) throw new Error('TVIEW session file not found');
  return f;
}
// set the session's last alive check (unix seconds); nothing else in the session changes
async function setAliveCheckedAt(b, at) {
  const f = await sessionFile(b), sess = fs.readFileSync(f, 'utf8');
  if (!/alive_checked_at\|i:\d+;/.test(sess)) throw new Error('alive_checked_at not in the session');
  fs.writeFileSync(f, sess.replace(/alive_checked_at\|i:\d+;/, 'alive_checked_at|i:' + at + ';'));
}

async function main() {
  console.log('E2E temp dir ' + TMP);
  const mport = await startMariaDb();
  const T = s => '`t' + tid + '_tv`.' + s;
  let tid = 0;
  log('throwaway MariaDB up on 127.0.0.1:' + mport + ', tv_prov made by a copy of deploy/tv-db-init/01-prov.sh');

  // all ports first: each server's URL goes into the other's env
  const cport = await freePort(), tport = await freePort(); tallyPort = await freePort();
  central = 'http://127.0.0.1:' + cport; tv = 'http://127.0.0.1:' + tport;
  ENV = { ...process.env, TS_DB: DB, TS_COOKIE_DOMAIN: '', TS_UPLOADS: UPL, TS_MAIL_FAKE_DIR: MAIL, TS_CAPTCHA_KEY: KEY, TS_SSO_KEY_DIR: KEYS, TS_SSO_HOST_TV: tv };
  phpScript('setup.php', `<?php
require ${qs(fwd(ROOT) + '/api/boot.php')};
db()->prepare("UPDATE projects SET app_host = 'receivables.thesunny.in' WHERE slug = 'tview'")->execute();
echo "ok\\n";
`);
  const cp = started(spawn('php', [...EXT, '-d', 'extension=pdo_sqlite', '-S', '127.0.0.1:' + cport, 'tests/dev-router.php'], { cwd: ROOT, env: ENV, stdio: ['ignore', 'ignore', 'pipe'] }), 'central');
  await waitHttp(central, '/api/site', cp, 'central');
  log('thesunny.in dev server up on ' + central + ' (temp SQLite, SSO key dir, TS_SSO_HOST_TV=' + tv + ')');

  const TENV = { ...process.env, TVIEW_MODE: 'real', TV_DB_HOST: '127.0.0.1', TV_DB_PORT: String(mport), TV_SECRETS_DIR: SECRETS, TV_CENTRAL_URL: central, TV_MAIL_FAKE_DIR: TMAIL };
  for (const k of Object.keys(TENV)) if (k.startsWith('TS_') || (k.startsWith('TV_') && !['TV_DB_HOST', 'TV_DB_PORT', 'TV_SECRETS_DIR', 'TV_CENTRAL_URL', 'TV_MAIL_FAKE_DIR'].includes(k))) delete TENV[k];
  const tp = started(spawn('php', [...EXT, '-d', 'extension=pdo_mysql', '-d', 'extension=zip', '-d', 'session.save_path=' + SESS, '-d', 'log_errors=1', '-d', 'display_errors=0',
    '-S', '127.0.0.1:' + tport, '-t', fwd(APP)], { cwd: ROOT, env: TENV, stdio: ['ignore', 'ignore', 'pipe'] }), 'tview');
  const nos = await waitHttp(tv, '/admin/dashboard.php', tp, 'tview');
  check(nos.status === 302 && nos.headers.get('location') === 'https://thesunny.in/desk.html', 'TVIEW real mode up on ' + tv + ' (no session -> fixed thesunny.in desk URL, not followed)');
  const badSso = await fetch(tv + '/sso.php?t=bogus', { redirect: 'manual' });
  check(badSso.status === 400, 'TVIEW sso.php with a made-up token is refused (400)');
  const noKey = await fetch(tv + '/api/tally.php?action=start', { method: 'POST' });
  check(noKey.status === 401, 'the connector endpoint without a key answers 401');
  try { fs.rmSync(path.join(STORAGE, 'tally-auth'), { recursive: true, force: true }); } catch (_) { /* none */ } // that one failed try is not counted later

  const fk = started(spawn(process.execPath, [path.join(ROOT, 'tests/tv/fake-tally-tv.js'), String(tallyPort), path.join(ROOT, 'tests/tv/fixtures'), P('tally.log')], { stdio: ['ignore', 'pipe', 'pipe'] }), 'fake-tally');
  await waitHttp('http://127.0.0.1:' + tallyPort, '/', fk, 'fake Tally', { method: 'POST', body: 'x' });
  log('fake Tally up on 127.0.0.1:' + tallyPort + ' (tests/tv/fixtures)');

  const b = new Browser('a'); browsers.push(b);
  await b.start();
  log('headless Chrome connected, every non-local request is failed and recorded');

  // ---- 1. signup + OTP -> desk ----
  await signup(b, U);
  const card = await tvCard(b);
  check(card && card.includes('Open my app') && card.includes('Export my data'), '1. signup + OTP (fake mail dir) -> desk; TVIEW Receivables card offers "Open my app" + "Export my data" (' + card + ')');
  await b.shot('01-desk.png', true);

  // ---- 2. Open -> SSO -> provisioned tenant -> dashboard with "<name>'s Company" ----
  const sso = await openTv(b);
  await onPage(b, '/admin/dashboard.php', COMPANY);
  check(true, '2a. Open went through ' + sso.replace(/t=.*/, 't=…') + ' and lands on the TVIEW dashboard showing "' + COMPANY + '"');
  const html = await b.html();
  const bad = (html.match(FORBIDDEN) || [])[0];
  check(!bad, '2b. the dashboard page contains none of Endolite / Saral / Seema' + (bad ? ' (found ' + bad + ')' : ''));
  const dbs = sql("SHOW DATABASES LIKE 't%\\_tv'").split('\n').filter(Boolean);
  check(dbs.length === 1 && /^t\d+_tv$/.test(dbs[0]), '2c. exactly one tenant database was provisioned on first Open (' + dbs.join(',') + ')');
  tid = Number(dbs[0].slice(1, -3));
  check(sql(`SELECT name FROM ${T('companies')} ORDER BY id LIMIT 1`) === COMPANY, '2d. its one company is "' + COMPANY + '"');
  await b.shot('02-dashboard.png', true);

  // ---- 3. Tally page: create a key, download the zip, check config.json ----
  await b.go(tv + '/admin/tally.php?key=new');
  await b.waitFor(`!!document.querySelector('#keyform [name=name]')`, 'new key form');
  await b.ev(`(()=>{const f=document.querySelector('#keyform');f.elements.name.value='Accounts PC - Sample';document.getElementById('kall').checked=true;f.querySelector('button.btn-primary').click();return 1})()`);
  await b.settle('create key');
  await b.waitFor(`location.pathname === '/admin/tally.php' && document.body.innerText.includes('Accounts PC - Sample') && !!document.querySelector('form input[name=action][value=download]')`, 'key listed with a download button');
  const secret1 = sql(`SELECT sync_key FROM ${T('sync_keys')} WHERE name = 'Accounts PC - Sample' AND active = 1`);
  check(/^[0-9a-f]{48}$/.test(secret1), '3a. "Create key" made one active connector key in the tenant database');
  await b.shot('03-tally-key.png', true);
  const z1 = await downloadZip(b);
  const files = fs.readdirSync(z1.dir).sort();
  check(['README.txt', 'config.json', 'install.bat', 'tally-sync.ps1'].every(f => files.includes(f)), '3b. "Download agent" gave ' + z1.file + ' with ' + files.join(', '));
  check(z1.cfg.server === SERVER_HTTPS && z1.cfg.key === tid + '.' + secret1 && Number(z1.cfg.tally_port) === 9000,
    '3c. its config.json has server ' + z1.cfg.server + ', the key "' + tid + '.****" (this tenant, this key) and tally_port 9000');

  // ---- 4. the agent from the zip syncs the fake Tally; Customers lists the fixture customers, outstanding matches ----
  const r1 = await runAgent(z1, 'first');
  check(r1.code === 0, '4a. the agent (TV_AGENT_TEST=1 -Server ' + tv + ') synced the fake Tally, exit 0' + (r1.code === 0 ? '' : showAgent(r1)));
  check(!r1.log.includes(secret1) && r1.log.includes(tid + '.****'), '4b. agent.log names the key only as ' + tid + '.****');
  const cid = Number(sql(`SELECT id FROM ${T('companies')} WHERE tally_name = '${TALLY_CO}'`));
  check(cid > 0 && sql(`SELECT last_sync_status FROM ${T('companies')} WHERE id = ${cid}`) === 'OK (full sync)', '4c. the Tally company "' + TALLY_CO + '" was added, last sync "OK (full sync)"');
  await b.go(tv + '/admin/customers.php?switch_company=' + cid);
  await onPage(b, '/admin/customers.php', TALLY_CO);
  const listed = await b.ev(`(()=>{const t=[...document.querySelectorAll('table')].find(t=>[...t.querySelectorAll('th')].some(h=>h.textContent.trim()==='Outstanding'));if(!t)return null;
    const ths=[...t.querySelectorAll('thead th')].map(h=>h.textContent.trim());const io=ths.indexOf('Outstanding');
    return [...t.querySelectorAll('tbody tr')].map(r=>{const c=r.querySelectorAll('td');return c.length>io?[c[0].innerText.trim().split('\\n')[0].replace(/\\s*Tally$/,''),c[io].innerText.split('\\n')[0].trim()]:null}).filter(Boolean)})()`);
  const names = (listed || []).map(x => x[0]);
  check(FIXTURE_CUSTOMERS.every(n => names.some(x => x.includes(n))), '4d. the Customers page lists the fixture customers: ' + names.join(', '));
  const num = s => Number(String(s).replace(/[^0-9.-]/g, '')) || 0;
  const pageSum = (listed || []).reduce((a, x) => a + num(x[1]), 0);
  const dbSum = Number(sql(`SELECT (SELECT COALESCE(SUM(i.grand_total), 0) FROM ${T('invoices')} i JOIN ${T('customers')} c ON c.id = i.customer_id WHERE c.company_id = ${cid})
    - (SELECT COALESCE(SUM(p.amount), 0) FROM ${T('payments')} p JOIN ${T('customers')} c ON c.id = p.customer_id WHERE c.company_id = ${cid})`));
  check(Math.abs(pageSum - FIXTURE_OUTSTANDING) < 0.005 && Math.abs(dbSum - FIXTURE_OUTSTANDING) < 0.005,
    '4e. the outstanding total on the page is ₹ ' + pageSum.toLocaleString('en-IN') + ' = the fixtures (11,800 + 5,900 + 2,360 - 5,000 = ' + FIXTURE_OUTSTANDING.toLocaleString('en-IN') + ')');
  await b.shot('04-customers.png', true);
  await b.dash(tv, '?switch_company=' + cid);
  await onPage(b, '/admin/dashboard.php', 'Total Outstanding');
  const dash = await b.body();
  check(dash.includes('₹ 15,060'), '4f. the dashboard of "' + TALLY_CO + '" shows Total Outstanding ₹ 15,060');
  check(!FORBIDDEN.test(await b.html()), '4g. the synced dashboard contains none of Endolite / Saral / Seema');
  await b.shot('04-dashboard-synced.png', true);

  // ---- 5. Regenerate the key: the old agent gets 401 (exit 1); the new download syncs ----
  await b.go(tv + '/admin/tally.php');
  await b.navBy(`(()=>{const f=[...document.querySelectorAll('form')].find(f=>f.elements.action&&f.elements.action.value==='regen_key');if(!f)throw new Error('no regenerate form');window.confirm=()=>true;f.querySelector('button').click();return 1})()`, 'regenerate');
  await b.waitFor(`document.body.innerText.includes('New secret created for this key')`, 'regenerated flash');
  const secret2 = sql(`SELECT sync_key FROM ${T('sync_keys')} WHERE name = 'Accounts PC - Sample'`);
  check(/^[0-9a-f]{48}$/.test(secret2) && secret2 !== secret1, '5a. "Regenerate" replaced the key\'s secret');
  const invBefore = sql(`SELECT COUNT(*) FROM ${T('invoices')}`), logBefore = sql(`SELECT COUNT(*) FROM ${T('sync_log')}`);
  const r2 = await runAgent(z1, 'old');
  check(r2.code === 1 && /answered 401/.test(r2.log), '5b. the old agent is refused: 401 in agent.log, exit 1' + (r2.code === 1 ? '' : showAgent(r2)));
  check(sql(`SELECT COUNT(*) FROM ${T('invoices')}`) === invBefore && sql(`SELECT COUNT(*) FROM ${T('sync_log')}`) === logBefore, '5c. the refused agent wrote nothing in the tenant');
  const z2 = await downloadZip(b, true);
  check(z2.cfg.key === tid + '.' + secret2 && z2.cfg.server === SERVER_HTTPS, '5d. the new download carries the new key ' + tid + '.****');
  const r3 = await runAgent(z2, 'new');
  check(r3.code === 0, '5e. the agent with the new key syncs again, exit 0' + (r3.code === 0 ? '' : showAgent(r3)));
  await b.shot('05-regenerated.png', true);

  // ---- 6. the plan expires on thesunny.in: after the alive window the banner shows, the next sync gets 403 ----
  await b.dash(tv);
  check(!(await b.body()).includes(READ_ONLY_TEXT), '6a. before expiry there is no read-only banner');
  // the session was just checked with thesunny.in (as right after a sign-in), whatever the time this run took so far
  await setAliveCheckedAt(b, Math.floor(Date.now() / 1000));
  phpScript('expire.php', `<?php
require ${qs(fwd(ROOT) + '/api/boot.php')};
$u = db()->prepare('SELECT id FROM users WHERE email = ?'); $u->execute([$argv[1]]); $id = (int)$u->fetchColumn();
db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 60, $id]);
db()->prepare('UPDATE subscriptions SET ends = ? WHERE user_id = ?')->execute([now() - 60, $id]);
echo "ok\\n";
`, [U.email]);
  const state = phpScript('state.php', `<?php
require ${qs(fwd(ROOT) + '/api/boot.php')};
$u = db()->prepare('SELECT * FROM users WHERE email = ?'); $u->execute([$argv[1]]);
echo project_access($u->fetch(), 'tview')['state'], "\\n";
`, [U.email]).trim();
  check(state === 'expired', '6b. the trial set to ended in the central SQLite (project_access says ' + state + ')');
  await b.dash(tv);
  check(!(await b.body()).includes(READ_ONLY_TEXT), '6c. inside the 300 s alive window the session is not re-checked yet (no banner)');
  // the alive window passes: the session's last alive check is made old (the only change to the session)
  await setAliveCheckedAt(b, Math.floor(Date.now() / 1000) - 301);
  await b.dash(tv);
  await onPage(b, '/admin/dashboard.php', READ_ONLY_TEXT);
  check(true, '6d. after the alive window the read-only banner shows: "' + READ_ONLY_TEXT + '"');
  await b.shot('06-read-only.png', true);
  allowedLog.push(/\/admin\/customers\.php .*status of 403/, /\/admin\/customers\.php$/);
  const ro = await b.ev(`(async()=>{const r=await fetch('/admin/customers.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=save&company_name=Refused'});return r.status})()`);
  check(ro === 403, '6e. a write in read-only mode is refused (POST customers.php -> ' + ro + ')');
  // the sync side: the tenant's cached ts_state (300 s) is cleared, so the next sync asks thesunny.in again
  const stBefore = sql(`SELECT svalue FROM ${T('settings')} WHERE skey = 'ts_state'`);
  check(/"alive":true/.test(stBefore) && /"read_only":false/.test(stBefore), '6f. the tenant\'s cached ts_state still says alive, not read-only');
  sql(`DELETE FROM ${T('settings')} WHERE skey = 'ts_state'`);
  const invRo = sql(`SELECT COUNT(*) FROM ${T('invoices')}`), logRo = sql(`SELECT MAX(id) FROM ${T('sync_log')}`);
  const r4 = await runAgent(z2, 'expired');
  check(r4.code === 1 && /answered 403/.test(r4.log), '6g. the next sync is refused with 403 (exit 1)' + (r4.code === 1 ? '' : showAgent(r4)));
  check(/"read_only":true/.test(sql(`SELECT svalue FROM ${T('settings')} WHERE skey = 'ts_state'`)) && sql(`SELECT COUNT(*) FROM ${T('invoices')}`) === invRo
    && sql(`SELECT MAX(id) FROM ${T('sync_log')}`) === logRo, '6h. thesunny.in\'s answer (read_only) is cached again and nothing was written');

  // ---- 7. Export my data (desk -> SSO next=export -> export_sql.php) downloads SQL, also when read-only ----
  await b.go(central + '/desk.html'); await deskReady(b);
  const card2 = await tvCard(b);
  check(card2 && card2.includes('Open (read-only)') && card2.includes('Export my data'), '7a. the desk card now offers "Open (read-only)" + "Export my data"');
  const before = new Set(fs.readdirSync(DL));
  await openTv(b, 'export');
  const file = await waitUntil(() => fs.readdirSync(DL).find(f => !before.has(f) && f.endsWith('.sql')), 'a .sql download', 45000);
  await sleep(800);
  const dump = fs.readFileSync(path.join(DL, file), 'utf8');
  check(new RegExp('^tview-' + tid + '-\\d{8}\\.sql$').test(file) && /CREATE TABLE/.test(dump) && dump.includes(TALLY_CO) && dump.includes(HINDI) && dump.includes("'" + COMPANY.replace(/'/g, "\\'") + "'"),
    '7b. "Export my data" downloaded ' + file + ' (' + dump.length + ' bytes) with the tables, both companies and the synced customers');

  // ---- 8. verdict ----
  const passed = b.requests.filter(u => !isLocal(u) && !b.blocked.includes(u));
  check(passed.length === 0, '8a. no non-local request was let through (blocked: ' + ([...new Set(b.blockedAfter)].join(', ') || 'none') + ')');
  if (b.errors.length) { console.log('PAGE ERRORS:'); b.errors.forEach(e => console.log('  ' + e)); throw new Error(b.errors.length + ' page/console error(s)'); }
  log('8b. no pageerror / console error in the browser');
  const tvLog = tp.err;
  check(!/PHP (Fatal|Warning|Parse)/.test(tvLog), '8c. no PHP fatal or warning in the TVIEW server log');
  check(fs.readdirSync(SHOTS).length > 0, '8d. screenshots written to ' + SHOTS);
}

const browsers = [];
const cleanup = async () => {
  for (const b of browsers) b.close();
  for (const p of procs) if (p !== mariadbd) killTree(p);
  await stopMariaDb();
  await sleep(1500);
  cleanStorage();
  for (let i = 0; i < 8; i++) { try { fs.rmSync(TMP, { recursive: true, force: true }); break; } catch (_) { await sleep(700); } }
};
const dumpLogs = () => { for (const p of procs) if (p.err && !p.label.startsWith('chrome')) console.error('--- ' + p.label + ' output (tail) ---\n' + p.err.slice(-3000)); };

main().then(async () => { await cleanup(); console.log('E2E OK (' + steps.length + ' checks)'); console.log('screenshots: ' + SHOTS); process.exit(0); })
  .catch(async e => {
    console.error('E2E FAILED: ' + (e && e.stack || e)); dumpLogs();
    for (const b of browsers) { try { if (b.ws && b.ws.readyState === 1) await b.shot('zz-failure-' + b.name + '.png', true); } catch (_) { /* ignore */ } }
    await cleanup(); process.exit(1);
  });
