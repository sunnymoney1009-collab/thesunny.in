<?php
// SQLite storage for the membership platform. File lives outside the web root (TS_DB, default /var/www/data/app.sqlite).

// Begins a write transaction (BEGIN IMMEDIATE) and returns true, or returns false when one is already open on $db.
// Before PHP 8.4, PDO::inTransaction() does not see a transaction begun with exec('BEGIN ...'), so SQLite's own error is the check.
function db_begin_immediate(PDO $db): bool {
  if ($db->inTransaction()) return false;
  try { $db->exec('BEGIN IMMEDIATE'); return true; }
  catch (PDOException $e) { if (str_contains($e->getMessage(), 'within a transaction')) return false; throw $e; }
}
// ROLLBACK that is a no-op when nothing is open (no PDO::inTransaction() check, see db_begin_immediate).
function db_rollback_quiet(PDO $db): void { try { $db->exec('ROLLBACK'); } catch (PDOException $e) {} }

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
CREATE TABLE IF NOT EXISTS mkt_workspaces (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  name TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','deleted')),
  created_at INTEGER NOT NULL,
  deleted_at INTEGER
);
CREATE INDEX IF NOT EXISTS mkt_workspaces_user ON mkt_workspaces (user_id);
SQL);
  migrate_projects($db);
  // Phase 2: Razorpay payment id on payments (added to existing databases once)
  $cols = array_column($db->query('PRAGMA table_info(payments)')->fetchAll(), 'name');
  if (!in_array('pay_id', $cols, true)) $db->exec('ALTER TABLE payments ADD COLUMN pay_id TEXT');
  $db->exec('CREATE INDEX IF NOT EXISTS payments_ref ON payments (ref)');
  migrate_accounts($db);
  migrate_sso($db);
  migrate_credits($db);
  migrate_mkt_oauth($db);
}

// M5: member OAuth state (single-use, bound to workspace + member session) and the Meta user -> workspace map. Additive only.
function migrate_mkt_oauth(PDO $db): void {
  $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS mkt_oauth_states (hash TEXT PRIMARY KEY, w INTEGER NOT NULL, user_id INTEGER NOT NULL, p TEXT NOT NULL, sid_hash TEXT NOT NULL, exp INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS mkt_meta_users (fb_user_id TEXT NOT NULL, w INTEGER NOT NULL, PRIMARY KEY (fb_user_id, w));
CREATE TABLE IF NOT EXISTS mkt_deletions (code TEXT PRIMARY KEY, at INTEGER NOT NULL, workspaces INTEGER NOT NULL, status TEXT NOT NULL);
SQL);
  foreach (["lapsed_at", "lapse_warned_at", "purged_at"] as $c) add_column_once($db, "mkt_workspaces", $c, "INTEGER"); // M6: lapse clock, 180-day warning, purge time
}

// M3: marketing plan limits, credit ledger and credit orders. Additive only.
function migrate_credits(PDO $db): void {
  foreach (['mkt_credits_month' => 0, 'mkt_max_brands' => 1, 'mkt_max_websites' => 1, 'mkt_max_social' => 1, 'mkt_video_month' => 0, 'mkt_storage_mb' => 500, 'mkt_yt_per_day' => 0, 'mkt_analytics' => 0, 'is_trial_plan' => 0] as $c => $d)
    add_column_once($db, 'plans', $c, "INTEGER NOT NULL DEFAULT $d");
  add_column_once($db, 'users', 'mkt_credits', 'INTEGER NOT NULL DEFAULT 0');
  add_column_once($db, 'users', 'mkt_credits_month', 'INTEGER NOT NULL DEFAULT 0');
  add_column_once($db, 'users', 'mkt_grant_at', 'INTEGER');
  $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS credit_ledger (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, delta INTEGER NOT NULL,
  kind TEXT NOT NULL CHECK (kind IN ('grant','purchase','spend','refund','admin','expire')),
  bucket TEXT NOT NULL CHECK (bucket IN ('month','paid')), usage TEXT, ref TEXT, note TEXT NOT NULL DEFAULT '',
  real_inr REAL NOT NULL DEFAULT 0, ws INTEGER, at INTEGER NOT NULL);
CREATE UNIQUE INDEX IF NOT EXISTS credit_ledger_ref ON credit_ledger (ref, bucket) WHERE ref IS NOT NULL;
CREATE INDEX IF NOT EXISTS credit_ledger_user_at ON credit_ledger (user_id, at);
CREATE TABLE IF NOT EXISTS mkt_quota (day_pt TEXT NOT NULL, w INTEGER NOT NULL, units INTEGER NOT NULL DEFAULT 0, uploads INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (day_pt, w));
CREATE TABLE IF NOT EXISTS credit_orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, credits INTEGER NOT NULL, amount_paise INTEGER NOT NULL,
  ref TEXT NOT NULL UNIQUE, pay_id TEXT, status TEXT NOT NULL DEFAULT 'created' CHECK (status IN ('created','paid')),
  created_at INTEGER NOT NULL, paid_at INTEGER);
SQL);
}

// Phase 4: SSO into real per-customer apps. One tenant per user+project; grants are one-time, stored hashed.
function migrate_sso(PDO $db): void {
  $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS tenants (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, project_slug TEXT NOT NULL, db_name TEXT, status TEXT NOT NULL DEFAULT 'pending',
  error TEXT, created_at INTEGER NOT NULL, ready_at INTEGER, size_mb REAL, last_backup INTEGER, UNIQUE(user_id, project_slug));
CREATE TABLE IF NOT EXISTS sso_grants (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL UNIQUE, user_id INTEGER NOT NULL, project_slug TEXT NOT NULL, tenant_id INTEGER NOT NULL,
  session_hash TEXT NOT NULL, read_only INTEGER NOT NULL DEFAULT 0, next TEXT NOT NULL DEFAULT '', expires INTEGER NOT NULL, used_at INTEGER, created_at INTEGER NOT NULL, ip TEXT);
SQL);
  add_column_once($db, 'sso_grants', 'nonce_hash', 'TEXT'); // R7: sha256 of the ts_sso_n browser cookie set by sso_open
}

// Phase 3: accounts. Guarded ADD COLUMNs plus new tables (several are only used by later tasks).
// A concurrent migrate (worker start + first web request) may add the column between the check and the ALTER: that
// "duplicate column" error is fine once the column is confirmed to exist (same as mkt_add_column); others are rethrown.
function add_column_once(PDO $db, string $table, string $col, string $def): void {
  $has = fn() => in_array($col, array_column($db->query("PRAGMA table_info($table)")->fetchAll(), 'name'), true);
  if ($has()) return;
  try { $db->exec("ALTER TABLE $table ADD COLUMN $col $def"); }
  catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false || !$has()) throw $e; }
}
function migrate_accounts(PDO $db): void {
  add_column_once($db, 'users', 'mobile', 'TEXT');
  add_column_once($db, 'users', 'role', "TEXT NOT NULL DEFAULT 'customer'");
  add_column_once($db, 'users', 'google_sub', 'TEXT');
  foreach (['ip' => 'TEXT', 'ua' => 'TEXT', 'created_at' => 'INTEGER', 'last_seen' => 'INTEGER'] as $c => $d) add_column_once($db, 'sessions', $c, $d);
  $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS otps (user_id INTEGER PRIMARY KEY, code_hash TEXT NOT NULL, expires INTEGER NOT NULL, tries INTEGER NOT NULL DEFAULT 0, sent_at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS login_history (id INTEGER PRIMARY KEY, user_id INTEGER, email TEXT NOT NULL, ok INTEGER NOT NULL, reason TEXT NOT NULL, ip TEXT, ua TEXT, at INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS login_history_user ON login_history (user_id, at);
CREATE TABLE IF NOT EXISTS subscriptions (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, project_slug TEXT NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('trial','active','expired','revoked')), starts INTEGER NOT NULL, ends INTEGER NOT NULL, plan_id INTEGER, UNIQUE(user_id, project_slug));
CREATE TABLE IF NOT EXISTS usage (user_id INTEGER NOT NULL, project_slug TEXT NOT NULL, day TEXT NOT NULL, hits INTEGER NOT NULL DEFAULT 0, last_at INTEGER NOT NULL, PRIMARY KEY(user_id, project_slug, day));
CREATE TABLE IF NOT EXISTS tickets (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, project_slug TEXT, subject TEXT NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('open','answered','closed')), created INTEGER NOT NULL, updated INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS ticket_msgs (id INTEGER PRIMARY KEY, ticket_id INTEGER NOT NULL, author TEXT NOT NULL CHECK (author IN ('user','admin','padmin')),
  author_id INTEGER NOT NULL, body TEXT NOT NULL, at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS notifications (id INTEGER PRIMARY KEY, user_id INTEGER, text TEXT NOT NULL, link TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS notification_reads (user_id INTEGER NOT NULL, notification_id INTEGER NOT NULL, PRIMARY KEY(user_id, notification_id));
CREATE TABLE IF NOT EXISTS audit_log (id INTEGER PRIMARY KEY, actor TEXT NOT NULL, action TEXT NOT NULL, target TEXT NOT NULL DEFAULT '', ip TEXT, at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS project_admins (user_id INTEGER NOT NULL, project_slug TEXT NOT NULL, PRIMARY KEY(user_id, project_slug));
SQL);
  foreach (['pending_hash', 'pending_name', 'pending_mobile'] as $c) add_column_once($db, 'otps', $c, 'TEXT'); // re-signup details held until the code is confirmed
}

function projects_ddl(string $name): string {
  return "CREATE TABLE $name (slug TEXT PRIMARY KEY, title TEXT NOT NULL,
  kind TEXT NOT NULL CHECK (kind IN ('saas','demo','case','soon')), blurb TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '',
  logo TEXT, screenshots_json TEXT NOT NULL DEFAULT '[]', video_url TEXT, features_json TEXT NOT NULL DEFAULT '[]',
  benefits_json TEXT NOT NULL DEFAULT '[]', tech_json TEXT NOT NULL DEFAULT '[]', faq_json TEXT NOT NULL DEFAULT '[]', docs_url TEXT,
  trial_eligible INTEGER NOT NULL DEFAULT 0, app_host TEXT, host TEXT, published INTEGER NOT NULL DEFAULT 1,
  sort INTEGER NOT NULL DEFAULT 0, case_json TEXT NOT NULL DEFAULT '{}', updated_at INTEGER NOT NULL DEFAULT 0)";
}

// Creates the projects table, or rebuilds the pre-Phase-2 shape (title, kind, blurb, image, host, sort) keeping every row.
function migrate_projects(PDO $db): void {
  $cols = array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name');
  if (!$cols) { $db->exec(projects_ddl('projects')); return; }
  if (in_array('body', $cols, true)) return;
  $db->exec('BEGIN IMMEDIATE'); // take the write lock, then re-check: a concurrent request may have migrated already
  try {
    $cols = array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name');
    if (in_array('body', $cols, true)) { $db->exec('COMMIT'); return; }
    $db->exec('DROP TABLE IF EXISTS projects_new');
    $db->exec(projects_ddl('projects_new'));
    $db->exec('INSERT INTO projects_new (slug, title, kind, blurb, logo, host, sort, updated_at) SELECT slug, title, kind, blurb, image, host, sort, 0 FROM projects');
    $db->exec('DROP TABLE projects');
    $db->exec('ALTER TABLE projects_new RENAME TO projects');
    $db->exec("UPDATE projects SET trial_eligible = 1 WHERE kind = 'demo'");
    seed_project_content($db);
    $db->exec('COMMIT');
  } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {} throw $e; }
}

// Public text for the seed (plain text; pages escape on output). Keys: features/tech/status/case are from the old build.js case files.
function seed_content(): array {
  $cs = fn($status, $text, $points) => ['status' => $status, 'text' => $text, 'points' => $points];
  return [
    'gst-bill' => [
      'body' => "GST Bill is a browser-based billing tool for small businesses. Create GST-compliant invoices, keep customers and items in one place and see sales and tax reports without installing anything.\n\nThe demo runs on sample data so you can click through every screen during your free trial.",
      'features' => ['GST invoices with CGST / SGST / IGST split', 'Customer and item masters', 'Sales and tax reports', 'Print-ready PDF invoices', 'Works from any browser'],
      'benefits' => ['Faster billing with fewer mistakes', 'GST summaries and reports', 'No software to install or update'],
      'tech' => ['PHP', 'MySQL', 'JavaScript'],
      'faq' => [['q' => 'Is the demo free?', 'a' => 'Yes, every new account gets a free trial.'], ['q' => 'Is my data safe?', 'a' => 'The demo uses sample data only.']],
      'case' => null,
    ],
    'hrms' => [
      'body' => "A modern HR and payroll portal covering employees, attendance, leave and payroll with statutory components. The demo uses sample staff.",
      'features' => ['Employees, attendance & leave', 'Payroll with statutory components', 'Legacy data import & checks', 'Sample staff in the demo'],
      'benefits' => ['One place for HR records', 'Payroll runs without spreadsheets', 'Years of old data carried over'],
      'tech' => ['React', 'Express', 'PostgreSQL', 'IIS'],
      'faq' => [['q' => 'Can old payroll data be imported?', 'a' => 'Yes, the live system imported years of data from a legacy payroll package.']],
      'case' => $cs('LIVE', 'A modern HR and payroll portal that imported years of data from a legacy payroll package.', ['Employees, attendance & leave', 'Payroll with statutory components', 'Legacy data import & checks', 'Hosted on the company\'s own server']),
    ],
    'endosmart-erp' => [
      'body' => "An ERP covering orders, components, inventory, asset bank and staff, built around the real workflow of a medical-device maker's branches. The demo uses sample data.",
      'features' => ['Order to delivery tracking', 'Asset & SIM / device register', 'Cloud backups + database mirror', 'Role-based dashboards'],
      'benefits' => ['Every order visible end to end', 'Assets and devices never lost track of', 'Safe backups without manual work'],
      'tech' => ['React', 'Firebase', 'Supabase', 'Cloudinary'],
      'faq' => [['q' => 'Is this a ready-made ERP?', 'a' => 'It was built for one company and is shown here with sample data.']],
      'case' => $cs('LIVE', 'An ERP covering orders, components, inventory, asset bank and staff — built around the real workflow of branches.', ['Order to delivery tracking', 'Asset & SIM / device register', 'Cloud backups + database mirror', 'Role-based dashboards']),
    ],
    'tview' => [
      'body' => "TVIEW shows receivables, ageing and follow-ups from Tally data across multiple companies. A Windows agent syncs Tally every few minutes so management sees the numbers from anywhere. The demo uses sample companies.",
      'features' => ['Multi-company & multi-user access', 'Server-driven sync jobs, auto clean-up', 'Android app wrapper for the team', 'Ageing, follow-ups & GST documents'],
      'benefits' => ['Collections follow-up from any device', 'Management sees live outstanding', 'No manual exports from Tally'],
      'tech' => ['PHP', 'MySQL', 'Tally XML', 'PowerShell'],
      'faq' => [['q' => 'How does Tally data reach the site?', 'a' => 'A small Windows agent syncs it every few minutes.']],
      'case' => $cs('LIVE', 'A web platform where a Windows agent syncs Tally data every few minutes so management sees receivables from anywhere.', ['Multi-company & multi-user access', 'Server-driven sync jobs, auto clean-up', 'Android app wrapper for the team', 'Ageing, follow-ups & GST documents']),
    ],
    'mail-migration' => [
      'body' => '',
      'features' => ['100+ mailboxes migrated with full history', 'SPF / DKIM / DMARC + cloud relay for delivery', 'Webmail, Outlook & mobile access', 'Added more domains on the same server later'],
      'benefits' => [], 'tech' => ['Mailcow', 'Oracle Cloud', 'Docker', 'DNS'], 'faq' => [],
      'case' => $cs('DEPLOYED', 'Moved an organisation\'s complete email from an ageing on-premise server to a self-hosted Mailcow platform on Oracle Cloud.', ['100+ mailboxes migrated with full history', 'SPF / DKIM / DMARC + cloud relay for delivery', 'Webmail, Outlook & mobile access', 'Added more domains on the same server later']),
    ],
    'tally-backup' => [
      'body' => '',
      'features' => ['VSS snapshot → verified zip', '14-copy rotation, disk-space guard', 'Resume-able off-site copy (Tailscale)', 'Email alert on any failure'],
      'benefits' => [], 'tech' => ['Windows Server', 'PowerShell', 'Tailscale', 'Robocopy'], 'faq' => [],
      'case' => $cs('RUNNING', 'Twice-daily snapshot backups of accounting data with verification and an off-site copy over a private VPN.', ['VSS snapshot → verified zip', '14-copy rotation, disk-space guard', 'Resume-able off-site copy (Tailscale)', 'Email alert on any failure']),
    ],
    'pc-remote' => [
      'body' => "Office & Branch PC Remote lets you reach the computers of every office and branch from a web browser. Each office or branch has its own remote group, so staff see only the PCs of their group, and the admin decides who may use which group.\n\nA small agent runs on each PC and connects out to the server, so nothing has to be opened on the office router. The service runs on its own server on Oracle Cloud, and every login needs a two-factor code.",
      'features' => ['A remote group for every office and branch', 'Remote screen, keyboard and mouse in the browser', 'File transfer and a remote command window', 'Who may use which group, set by the admin', 'Two-factor login for every account', 'Android phones can be reached too'],
      'benefits' => ['Help a branch user without travelling', 'No ports opened on the office router', 'Each team sees only its own PCs'],
      'tech' => ['MeshCentral', 'Docker', 'Oracle Cloud', 'Nginx'],
      'faq' => [['q' => 'Can I sign up on the remote site myself?', 'a' => 'No. New sign-ups are off there; accounts are created by the admin.'], ['q' => 'Does the office need a fixed IP or open ports?', 'a' => 'No. The agent on each PC connects out to the server.'], ['q' => 'Is the login protected?', 'a' => 'Yes. Every account needs a two-factor code.']],
      'case' => null,
    ],
    'remote-portal' => [
      'body' => '',
      'features' => ['Per-user access & approvals', 'Works from any browser', 'Activity log for admins', 'Runs on the company\'s own server'],
      'benefits' => [], 'tech' => ['PHP', 'MySQL', 'Windows Server', 'RDP'], 'faq' => [],
      'case' => $cs('LIVE', 'A secure web portal so branch staff reach office systems from anywhere without exposing the servers.', ['Per-user access & approvals', 'Works from any browser', 'Activity log for admins', 'Runs on the company\'s own server']),
    ],
  ];
}

function seed_project_content(PDO $db): void {
  $upd = $db->prepare('UPDATE projects SET body = ?, features_json = ?, benefits_json = ?, tech_json = ?, faq_json = ?, case_json = ? WHERE slug = ?');
  foreach (seed_content() as $slug => $c)
    $upd->execute([$c['body'], json_encode($c['features']), json_encode($c['benefits']), json_encode($c['tech']), json_encode($c['faq']), $c['case'] ? json_encode($c['case'], JSON_UNESCAPED_UNICODE) : '{}', $slug]);
}

function seed(PDO $db): void {
  $demos = ['gst-bill', 'pc-remote', 'hrms', 'endosmart-erp', 'tview'];
  if (!(int)$db->query('SELECT COUNT(*) FROM plans')->fetchColumn()) {
    $ins = $db->prepare('INSERT INTO plans (name, price_paise, days, projects_json, active, sort) VALUES (?,?,?,?,1,?)');
    $ins->execute(['Monthly', 49900, 30, json_encode($demos), 1]);
    $ins->execute(['Yearly', 499900, 365, json_encode($demos), 2]);
  }
  // Free/trial plan for the marketing agent: hidden (active 0), applied automatically, never sold.
  if (!(int)$db->query('SELECT COUNT(*) FROM plans WHERE is_trial_plan = 1')->fetchColumn())
    $db->prepare("INSERT INTO plans (name, price_paise, days, projects_json, active, sort, is_trial_plan, mkt_credits_month, mkt_max_brands, mkt_max_websites, mkt_max_social, mkt_video_month, mkt_storage_mb, mkt_yt_per_day, mkt_analytics)
      VALUES ('Free/trial', 0, 30, '[\"marketing-agent\"]', 0, 99, 1, 100, 1, 1, 1, 2, 500, 0, 0)")->execute();
  if (!(int)$db->query('SELECT COUNT(*) FROM projects')->fetchColumn()) {
    $ins = $db->prepare('INSERT INTO projects (slug, title, kind, blurb, logo, host, sort, trial_eligible, updated_at) VALUES (?,?,?,?,?,?,?,?,0)');
    $rows = [
      ['gst-bill', 'GST Bill', 'demo', 'GST invoices, customers, items and reports in the browser.', null, 'bill.thesunny.in', 1],
      ['pc-remote', 'Office & Branch PC Remote', 'demo', 'Reach office and branch PCs from any browser — each office or branch in its own remote group, two-factor login.', null, 'remote.thesunny.in', 2],
      ['hrms', 'HRMS & Payroll', 'demo', 'Employees, attendance, leave and payroll with statutory components — sample staff.', null, 'hrms.thesunny.in', 3],
      ['endosmart-erp', 'EndoSmart ERP', 'demo', 'Orders, components, inventory, asset bank and staff — built for a medical-device maker.', null, 'erp.thesunny.in', 4],
      ['tview', 'TVIEW Receivables', 'demo', 'Receivables, ageing and follow-ups from Tally data, multi-company — sample companies.', null, 'tview.thesunny.in', 5],
      ['remote-portal', 'Remote Access Portal', 'case', 'Secure browser access for branch staff to office systems.', null, null, 10],
      ['tally-backup', 'Automated Tally Backup', 'case', 'Snapshot backups with verification and an off-site copy over VPN.', null, null, 11],
      ['mail-migration', 'Company Mail Server → Cloud', 'case', 'Self-hosted Mailcow on Oracle Cloud with full mail history migrated.', null, null, 12],
    ];
    foreach ($rows as $r) $ins->execute([...$r, $r[2] === 'demo' ? 1 : 0]);
    seed_project_content($db); // once, with the rows; never re-run, so the owner's edits stay
  }
  // Marketing agent catalogue entry: hidden until the admin publishes it. Outside the empty check so live DBs get it too.
  $db->exec("INSERT OR IGNORE INTO projects (slug, title, kind, blurb, host, published, trial_eligible, sort, updated_at) VALUES ('marketing-agent', 'AI Marketing Agent', 'saas', 'Posts, reels and videos from your website, approved by you by email.', 'thesunny.in', 0, 1, 20, 0)");
  $db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('trial_days','90'), ('reminders','on'), ('trial_mode','account')");
}

function setting(string $key, ?string $default = null): ?string {
  $st = db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$key]);
  $v = $st->fetchColumn();
  return $v === false ? $default : $v;
}
function setting_set(string $key, string $value): void {
  db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
}
