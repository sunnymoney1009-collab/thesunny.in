<?php
// Marketing agent storage: own SQLite file (TS_MKT_DB, default /var/www/data/marketing.sqlite), encrypted secrets, activity log.

function mkt_db(): PDO {
  if (!empty($GLOBALS['TS_MKT_PDO'])) return $GLOBALS['TS_MKT_PDO'];
  $path = mkt_ws_db_path();
  $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
  if ($path !== ':memory:') $pdo->exec('PRAGMA journal_mode = WAL;');
  mkt_migrate($pdo);
  return $GLOBALS['TS_MKT_PDO'] = $pdo;
}

function mkt_migrate(PDO $db): void {
  $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS mails (id INTEGER PRIMARY KEY, message_id TEXT NOT NULL UNIQUE, from_addr TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
  received INTEGER NOT NULL DEFAULT 0, auth_result TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'new', campaign_id INTEGER,
  kind TEXT CHECK (kind IN ('command','reply','ignored')), attachments_ignored INTEGER DEFAULT 0);
CREATE TABLE IF NOT EXISTS campaigns (id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT '', objective TEXT NOT NULL DEFAULT '', audience TEXT NOT NULL DEFAULT '',
  platforms TEXT NOT NULL DEFAULT '', language TEXT NOT NULL DEFAULT 'en', status TEXT NOT NULL DEFAULT 'new', current_version INTEGER NOT NULL DEFAULT 0,
  budget_used REAL NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0, media_key TEXT);
CREATE TABLE IF NOT EXISTS versions (id INTEGER PRIMARY KEY, campaign_id INTEGER NOT NULL, n INTEGER NOT NULL, brief_json TEXT NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'draft', sent_at INTEGER, decided_at INTEGER, decision TEXT, note TEXT, message_id TEXT, UNIQUE (campaign_id, n));
CREATE TABLE IF NOT EXISTS pieces (id INTEGER PRIMARY KEY, version_id INTEGER NOT NULL, platform TEXT NOT NULL DEFAULT '', format TEXT NOT NULL DEFAULT '',
  caption TEXT NOT NULL DEFAULT '', hashtags TEXT NOT NULL DEFAULT '', cta TEXT NOT NULL DEFAULT '', slot_at INTEGER, visual_json TEXT NOT NULL DEFAULT '{}',
  script_json TEXT NOT NULL DEFAULT '{}', files_json TEXT NOT NULL DEFAULT '[]', status TEXT NOT NULL DEFAULT 'new', touched INTEGER DEFAULT 1);
CREATE TABLE IF NOT EXISTS act_tokens (id INTEGER PRIMARY KEY, hash TEXT NOT NULL UNIQUE, version_id INTEGER NOT NULL, action TEXT NOT NULL,
  expires INTEGER NOT NULL, used_at INTEGER, ip TEXT);
CREATE TABLE IF NOT EXISTS jobs (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, payload_json TEXT NOT NULL DEFAULT '{}', status TEXT NOT NULL DEFAULT 'queued',
  tries INTEGER NOT NULL DEFAULT 0, run_at INTEGER NOT NULL DEFAULT 0, error TEXT, created_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0);
CREATE INDEX IF NOT EXISTS jobs_due ON jobs (status, run_at);
CREATE TABLE IF NOT EXISTS kb_pages (url TEXT PRIMARY KEY, title TEXT NOT NULL DEFAULT '', text TEXT NOT NULL DEFAULT '', hash TEXT NOT NULL DEFAULT '', fetched_at INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS assets (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS ai_calls (id INTEGER PRIMARY KEY, campaign_id INTEGER, task TEXT NOT NULL DEFAULT '', provider TEXT NOT NULL DEFAULT '', model TEXT NOT NULL DEFAULT '',
  tokens INTEGER NOT NULL DEFAULT 0, cost REAL NOT NULL DEFAULT 0, ok INTEGER NOT NULL DEFAULT 1, error TEXT, at INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY, campaign_id INTEGER, kind TEXT NOT NULL, text TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS events_at ON events (at);
CREATE TABLE IF NOT EXISTS publications (id INTEGER PRIMARY KEY, piece_id INTEGER NOT NULL, version_id INTEGER NOT NULL, campaign_id INTEGER NOT NULL, target TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'queued', tries INTEGER NOT NULL DEFAULT 0, container_id TEXT, remote_id TEXT, permalink TEXT, note TEXT, error TEXT,
  created_at INTEGER, posted_at INTEGER, updated_at INTEGER, UNIQUE (piece_id, target));
CREATE INDEX IF NOT EXISTS publications_campaign ON publications (campaign_id, status);
CREATE TABLE IF NOT EXISTS social_posts (id INTEGER PRIMARY KEY, platform TEXT NOT NULL, remote_id TEXT NOT NULL, kind TEXT, caption TEXT, hashtags TEXT, permalink TEXT,
  posted_at INTEGER, likes INTEGER, comments INTEGER, views INTEGER, score REAL DEFAULT 0, fetched_at INTEGER, UNIQUE (platform, remote_id));
CREATE TABLE IF NOT EXISTS mydata_notes (id INTEGER PRIMARY KEY, title TEXT, body TEXT, valid_until INTEGER NULL, active INTEGER DEFAULT 1, created_at INTEGER, updated_at INTEGER);
CREATE TABLE IF NOT EXISTS websites (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  origin TEXT NOT NULL UNIQUE,
  kind TEXT NOT NULL DEFAULT 'primary' CHECK (kind IN ('primary','extra')),
  sitemap_url TEXT NOT NULL DEFAULT '',
  extra_urls_json TEXT NOT NULL DEFAULT '[]',
  token TEXT NOT NULL,
  verified_at INTEGER,
  method TEXT,
  checked_at INTEGER,
  last_error TEXT NOT NULL DEFAULT '',
  created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS mydata_files (id INTEGER PRIMARY KEY, kind TEXT CHECK (kind IN ('image','pdf')), name TEXT, path TEXT, bytes INTEGER,
  text_status TEXT DEFAULT 'none', created_at INTEGER);
CREATE TABLE IF NOT EXISTS mydata_videos (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT,
  path TEXT,
  bytes INTEGER,
  created_at INTEGER
);
SQL);
  // Columns added after the first schema: guarded so existing DB files upgrade.
  foreach (['mails' => ['text' => "TEXT NOT NULL DEFAULT ''", 'reason' => "TEXT NOT NULL DEFAULT ''", 'version_id' => 'INTEGER'],
            'kb_pages' => ['source' => "TEXT NOT NULL DEFAULT 'site'", 'images_json' => "TEXT NOT NULL DEFAULT '[]'", 'page_type' => "TEXT NOT NULL DEFAULT ''"],
            'campaigns' => ['publish_summary_at' => 'INTEGER'],
            'publications' => ['likes' => 'INTEGER', 'comments' => 'INTEGER', 'views' => 'INTEGER', 'reach' => 'INTEGER', 'insights_at' => 'INTEGER'],
            'versions' => ['summary' => "TEXT NOT NULL DEFAULT ''"],
            'mydata_notes' => ['category' => "TEXT NOT NULL DEFAULT 'business'"],
            'mydata_files' => ['doc_type' => "TEXT NOT NULL DEFAULT ''"],
            'ai_calls' => ['job_id' => 'INTEGER'],
            'pieces' => ['hook' => "TEXT NOT NULL DEFAULT ''", 'created_at' => 'INTEGER NOT NULL DEFAULT 0', 'flags_json' => "TEXT NOT NULL DEFAULT '[]'"]] as $table => $cols)
    foreach ($cols as $c => $def) mkt_add_column($db, $table, $c, $def);
  // FTS5 may be missing from some SQLite builds; the knowledge base then falls back to LIKE search.
  try { $db->exec('CREATE VIRTUAL TABLE IF NOT EXISTS kb_fts USING fts5(url, title, text)'); } catch (PDOException $e) {}
}

// Adds a column if missing. The web container and the worker may migrate the same file at once: when the other one
// wins, our ALTER fails with "duplicate column", which is fine once the column is confirmed to exist.
function mkt_add_column(PDO $db, string $table, string $col, string $def): void {
  $has = fn() => in_array($col, array_column($db->query("PRAGMA table_info($table)")->fetchAll(), 'name'), true);
  if ($has()) return;
  try { $db->exec("ALTER TABLE $table ADD COLUMN $col $def"); }
  catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false || !$has()) throw $e; }
}

function mkt_setting(string $k, ?string $default = null): ?string {
  $st = mkt_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]);
  $v = $st->fetchColumn();
  return $v === false ? $default : $v;
}
function mkt_setting_set(string $k, string $v): void {
  mkt_db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$k, $v]);
}

// AES-256-GCM key = sha256 of the key file (workspace 0); w > 0 derives its own key from it. Never cached, never logged.
function mkt_key(): string { return mkt_key_for(mkt_ws_current()); }
function mkt_key_for(int $w): string {
  $f = getenv('TS_MKT_KEY') ?: '/var/www/secret/mkt.key';
  $raw = is_file($f) ? @file_get_contents($f) : false;
  if ($raw === false || $raw === '') throw new RuntimeException('marketing key file missing or empty');
  $key = hash('sha256', $raw, true);
  return $w === 0 ? $key : hash_hmac('sha256', 'mkt-ws-' . $w, $key, true);
}
function mkt_secret_set(string $k, string $plain): void {
  $key = mkt_key(); $iv = random_bytes(12); $tag = '';
  $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
  if ($ct === false) throw new RuntimeException('encryption failed');
  mkt_setting_set('secret:' . $k, base64_encode($iv . $tag . $ct));
}
function mkt_secret_get(string $k): string {
  $v = mkt_setting('secret:' . $k);
  if ($v === null || $v === '') return '';
  $raw = base64_decode($v, true);
  if ($raw === false || strlen($raw) < 28) throw new RuntimeException('bad secret value');
  $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', mkt_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
  if ($plain === false) throw new RuntimeException('secret could not be decrypted');
  return $plain;
}
function mkt_secret_isset(string $k): bool { return (string)mkt_setting('secret:' . $k, '') !== ''; }

// Platform-wide settings and secrets live in workspace 0. Member workspaces read them through the read-only ws0 connection.
function mkt_pf(string $k, ?string $default = null): ?string {
  return mkt_ws_current() === 0 ? mkt_setting($k, $default) : mkt_platform_setting($k, $default);
}
function mkt_platform_secret(string $k): string {
  if (mkt_ws_current() === 0) return mkt_secret_get($k);
  $v = mkt_platform_setting('secret:' . $k);
  if ($v === null || $v === '') return '';
  $raw = base64_decode($v, true);
  if ($raw === false || strlen($raw) < 28) throw new RuntimeException('bad secret value');
  $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', mkt_key_for(0), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
  if ($plain === false) throw new RuntimeException('secret could not be decrypted');
  return $plain;
}
function mkt_platform_secret_isset(string $k): bool { return (string)mkt_pf('secret:' . $k, '') !== ''; }

function mkt_event(string $kind, string $text, ?int $campaign_id = null): void {
  mkt_db()->prepare('INSERT INTO events (campaign_id, kind, text, at) VALUES (?,?,?,?)')->execute([$campaign_id, $kind, $text, now()]);
}
