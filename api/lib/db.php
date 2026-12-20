<?php
// SQLite storage for the membership platform. File lives outside the web root (TS_DB, default /var/www/data/app.sqlite).

function db(): PDO {
  if (!empty($GLOBALS['TS_PDO'])) return $GLOBALS['TS_PDO'];
  $path = getenv('TS_DB') ?: '/var/www/data/app.sqlite';
  $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
  if ($path !== ':memory:') $pdo->exec('PRAGMA journal_mode = WAL;');
  return $GLOBALS['TS_PDO'] = $pdo;
}

function migrate(PDO $db): void {
  $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, pass_hash TEXT NOT NULL,
  verified_at INTEGER, trial_ends INTEGER, plan_id INTEGER, plan_ends INTEGER, blocked INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS plans (id INTEGER PRIMARY KEY, name TEXT NOT NULL, price_paise INTEGER NOT NULL, days INTEGER NOT NULL,
  projects_json TEXT NOT NULL DEFAULT '[]', active INTEGER NOT NULL DEFAULT 1, sort INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS projects (slug TEXT PRIMARY KEY, title TEXT NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('demo','case','soon')),
  blurb TEXT NOT NULL DEFAULT '', image TEXT, host TEXT, sort INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS payments (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, plan_id INTEGER NOT NULL, amount_paise INTEGER NOT NULL,
  method TEXT NOT NULL CHECK (method IN ('razorpay','manual')), ref TEXT, status TEXT NOT NULL DEFAULT 'paid', created_at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS tokens (id INTEGER PRIMARY KEY, purpose TEXT NOT NULL, user_id INTEGER NOT NULL, hash TEXT NOT NULL UNIQUE,
  expires INTEGER NOT NULL, used_at INTEGER);
CREATE TABLE IF NOT EXISTS admin (id INTEGER PRIMARY KEY, user TEXT NOT NULL UNIQUE, pass_hash TEXT NOT NULL, totp_secret TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS mail_log (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, kind TEXT NOT NULL, sent_at INTEGER NOT NULL, UNIQUE (user_id, kind));
CREATE TABLE IF NOT EXISTS sessions (id_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, csrf TEXT NOT NULL, expires INTEGER NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS rate (key TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS rate_key ON rate (key, ts);
SQL);
  // Phase 2: Razorpay payment id on payments (added to existing databases once)
  $cols = array_column($db->query('PRAGMA table_info(payments)')->fetchAll(), 'name');
  if (!in_array('pay_id', $cols, true)) $db->exec('ALTER TABLE payments ADD COLUMN pay_id TEXT');
  $db->exec('CREATE INDEX IF NOT EXISTS payments_ref ON payments (ref)');
}

function seed(PDO $db): void {
  $demos = ['gst-bill', 'tally-web', 'hrms', 'endosmart-erp', 'tview'];
  if (!(int)$db->query('SELECT COUNT(*) FROM plans')->fetchColumn()) {
    $ins = $db->prepare('INSERT INTO plans (name, price_paise, days, projects_json, active, sort) VALUES (?,?,?,?,1,?)');
    $ins->execute(['Monthly', 49900, 30, json_encode($demos), 1]);
    $ins->execute(['Yearly', 499900, 365, json_encode($demos), 2]);
  }
  if (!(int)$db->query('SELECT COUNT(*) FROM projects')->fetchColumn()) {
    $ins = $db->prepare('INSERT INTO projects (slug, title, kind, blurb, image, host, sort) VALUES (?,?,?,?,?,?,?)');
    $rows = [
      ['gst-bill', 'GST Bill', 'demo', 'GST invoices, customers, items and reports in the browser.', null, 'bill.thesunny.in', 1],
      ['tally-web', 'Tally Web', 'demo', 'See Tally ledgers, outstanding and vouchers from any browser — demo company data.', null, 'tally.thesunny.in', 2],
      ['hrms', 'HRMS & Payroll', 'demo', 'Employees, attendance, leave and payroll with statutory components — sample staff.', null, 'hrms.thesunny.in', 3],
      ['endosmart-erp', 'EndoSmart ERP', 'demo', 'Orders, components, inventory, asset bank and staff — built for a medical-device maker.', null, 'erp.thesunny.in', 4],
      ['tview', 'TVIEW Receivables', 'demo', 'Receivables, ageing and follow-ups from Tally data, multi-company — sample companies.', null, 'tview.thesunny.in', 5],
      ['remote-portal', 'Remote Access Portal', 'case', 'Secure browser access for branch staff to office systems.', null, null, 10],
      ['tally-backup', 'Automated Tally Backup', 'case', 'Snapshot backups with verification and an off-site copy over VPN.', null, null, 11],
      ['mail-migration', 'Company Mail Server → Cloud', 'case', 'Self-hosted Mailcow on Oracle Cloud with full mail history migrated.', null, null, 12],
    ];
    foreach ($rows as $r) $ins->execute($r);
  }
  $db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('trial_days','90'), ('reminders','on')");
}

function setting(string $key, ?string $default = null): ?string {
  $st = db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$key]);
  $v = $st->fetchColumn();
  return $v === false ? $default : $v;
}
function setting_set(string $key, string $value): void {
  db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
}
