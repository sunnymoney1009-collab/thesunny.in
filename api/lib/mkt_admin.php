<?php
// Dashboard API for the marketing agent (Task 11). Reads are plain arrays; every POST goes through adm() (audited, CSRF) in router.php.
// Nothing here calls a social API: posting is done by the worker (worker/lib/pub_*.php); this file only reads state and queues Retry/Cancel.

const MKT_MUSIC_MAX = 15 * 1024 * 1024;
const MKT_JOB_STATUSES = ['queued', 'running', 'done', 'failed'];

function mkt_admin_media_root(): string { return mkt_ws_media_root(); }
function mkt_admin_fail(string $m): array { return ['ok' => false, 'msg' => $m]; }
// Audit actor of the signed-in owner (same form as adm() uses).
function mkt_admin_actor(): string { $a = current_admin(); return $a ? 'admin:' . $a['id'] : 'admin'; }
function mkt_admin_key_ok(string $k): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{8,64}$/', $k); }

// relative path inside a campaign's media folder -> clean path or '' (no .., no absolute, no odd chars)
function mkt_rel_ok($rel): string {
  if (!is_string($rel) || $rel === '' || strlen($rel) > 200 || $rel[0] === '/' || str_contains($rel, '..') || str_contains($rel, '\\') || str_contains($rel, "\0")) return '';
  return preg_match('~^[A-Za-z0-9._/-]+$~', $rel) ? $rel : '';
}
function mkt_media_url(string $key, string $rel): string {
  return mkt_ws_media_url_base() . $key . '/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
}

// files_json -> ['image' => url, 'thumb' => url, 'video' => url, 'yt_thumb' => url, 'slides' => [url...]] (only what exists in the record)
function mkt_piece_urls(string $media_key, string $files_json): array {
  $f = json_decode($files_json, true);
  if (!is_array($f) || !mkt_admin_key_ok($media_key)) return [];
  $out = [];
  foreach (['image', 'thumb', 'video', 'yt_thumb'] as $k) if (($rel = mkt_rel_ok($f[$k] ?? null)) !== '') $out[$k] = mkt_media_url($media_key, $rel);
  if (is_array($f['slides'] ?? null)) {
    $s = [];
    foreach ($f['slides'] as $rel) if (($rel = mkt_rel_ok($rel)) !== '') $s[] = mkt_media_url($media_key, $rel);
    if ($s) $out['slides'] = $s;
  }
  return $out;
}

// ---------- reads ----------

function mkt_overview(): array {
  $db = mkt_db();
  $one = fn(string $sql, array $a = []) => (function () use ($db, $sql, $a) { $st = $db->prepare($sql); $st->execute($a); return $st->fetchColumn(); })();
  $cur = 'FROM pieces p JOIN versions v ON v.id = p.version_id JOIN campaigns c ON c.id = v.campaign_id AND c.current_version = v.n';
  $vids = "('" . implode("','", MKT_VIDEO_FORMATS) . "')";
  $spend = (float)$one('SELECT COALESCE(SUM(cost), 0) FROM ai_calls WHERE at >= ?', [mkt_month_start()]);
  return ['ok' => true,
    'campaigns' => (int)$one('SELECT COUNT(*) FROM campaigns'),
    'pieces' => (int)$one("SELECT COUNT(*) $cur"),
    'videos' => (int)$one("SELECT COUNT(*) $cur WHERE p.format IN $vids"),
    'pending' => (int)$one("SELECT COUNT(*) FROM campaigns c JOIN versions v ON v.campaign_id = c.id AND v.n = c.current_version WHERE v.status = 'sent' AND c.status NOT IN ('approved','rejected')"),
    'approved' => (int)$one("SELECT COUNT(*) FROM campaigns WHERE status = 'approved'"),
    'posted_month' => (int)$one("SELECT COUNT(*) FROM publications WHERE status = 'posted' AND posted_at >= ?", [mkt_month_start()]),
    'failed_jobs' => (int)$one("SELECT COUNT(*) FROM jobs WHERE status = 'failed'"),
    'spend_usd_month' => round($spend, 4),
    'budget_left_usd' => round(budget_left_usd(), 4)];
}

function mkt_mails(): array {
  return ['ok' => true, 'mails' => mkt_db()->query('SELECT id, from_addr, subject, received, auth_result, status, kind, campaign_id, reason, attachments_ignored FROM mails ORDER BY id DESC LIMIT 200')->fetchAll()];
}

function mkt_campaigns(string $status = ''): array {
  $where = match ($status) {
    'pending' => "WHERE v.status = 'sent' AND c.status NOT IN ('approved','rejected')",
    'approved', 'rejected' => "WHERE c.status = '$status'",
    default => '',
  };
  $rows = mkt_db()->query("SELECT c.id, c.name, c.objective, c.language, c.platforms, c.status, c.current_version, c.budget_used, c.created_at, v.status AS version_status, v.id AS version_id,
      (SELECT COUNT(*) FROM pieces p WHERE p.version_id = v.id) AS pieces
    FROM campaigns c LEFT JOIN versions v ON v.campaign_id = c.id AND v.n = c.current_version $where ORDER BY c.id DESC LIMIT 300")->fetchAll();
  $by = [];
  foreach (mkt_db()->query('SELECT campaign_id, status FROM publications') as $b) $by[(int)$b['campaign_id']][] = (string)$b['status'];
  foreach ($rows as &$r) $r['publish_status'] = mkt_publish_status($by[(int)$r['id']] ?? []);
  unset($r);
  return ['ok' => true, 'campaigns' => $rows];
}

// A publication row as the browser may see it: explicit fields only (never container_id, which can hold a YouTube upload URL).
function mkt_pub_view(array $b): array {
  $note = (string)($b['note'] ?? '');
  return ['id' => (int)$b['id'], 'version_id' => (int)$b['version_id'], 'target' => (string)$b['target'], 'status' => (string)$b['status'], 'note' => $note,
    'permalink' => (string)($b['permalink'] ?? ''), 'error' => (string)($b['error'] ?? ''), 'posted_at' => $b['posted_at'] === null ? null : (int)$b['posted_at'],
    'saved_fail' => str_starts_with($note, MKT_PUB_SAVED_FAIL), 'not_connected' => (string)$b['status'] === 'skipped' && pub_note_not_connected($note), 'maybe' => str_starts_with($note, MKT_PUB_MAYBE) || str_starts_with($note, MKT_PUB_INTERRUPTED),
    'yt_private' => str_contains($note, MKT_PUB_YT_PRIVATE),
    'likes' => ($b['likes'] ?? null) === null ? null : (int)$b['likes'], 'comments' => ($b['comments'] ?? null) === null ? null : (int)$b['comments'],
    'views' => ($b['views'] ?? null) === null ? null : (int)$b['views'], 'reach' => ($b['reach'] ?? null) === null ? null : (int)$b['reach']];
}

function mkt_campaign(int $id): array {
  $db = mkt_db();
  $st = $db->prepare('SELECT * FROM campaigns WHERE id = ?'); $st->execute([$id]);
  $c = $st->fetch();
  if (!$c) json_out(['ok' => false, 'msg' => 'Campaign not found.'], 404);
  $key = (string)$c['media_key'];
  $vs = $db->prepare('SELECT id, n, status, summary, note, decision, sent_at, decided_at, brief_json FROM versions WHERE campaign_id = ? ORDER BY n DESC'); $vs->execute([$id]);
  $pubs = [];
  $pst = [];
  foreach (pub_rows($id) as $b) { $pubs[(int)$b['piece_id']][] = mkt_pub_view($b); $pst[] = (string)$b['status']; }
  $c['publish_status'] = mkt_publish_status($pst);
  $ps = $db->prepare('SELECT id, platform, format, hook, caption, hashtags, cta, slot_at, script_json, files_json, status, flags_json FROM pieces WHERE version_id = ? ORDER BY slot_at, id');
  $versions = [];
  foreach ($vs->fetchAll() as $v) {
    $ps->execute([$v['id']]);
    $pieces = [];
    foreach ($ps->fetchAll() as $i => $p) {
      $p['index'] = $i; $p['media'] = mkt_piece_urls($key, (string)$p['files_json']); unset($p['files_json']);
      $p['script'] = json_decode($p['script_json'], true) ?: new stdClass(); unset($p['script_json']);
      $p['flags'] = mkt_flags_list($p['flags_json']); unset($p['flags_json']);
      $p['pub_rows'] = $pubs[(int)$p['id']] ?? [];
      $pieces[] = $p;
    }
    $v['sources'] = mkt_brief_sources(json_decode((string)$v['brief_json'], true) ?: []); unset($v['brief_json']);
    $v['pieces'] = $pieces; $v['editable'] = $v['status'] === 'sent' && (int)$v['n'] === (int)$c['current_version'];
    $versions[] = $v;
  }
  unset($c['media_key']);
  return ['ok' => true, 'campaign' => $c, 'versions' => $versions];
}

function mkt_calendar(string $month): array {
  if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month)) return mkt_admin_fail('month must be YYYY-MM');
  $tz = new DateTimeZone('Asia/Kolkata');
  $from = (new DateTimeImmutable("$month-01 00:00:00", $tz));
  $st = mkt_db()->prepare("SELECT p.id, p.format, p.platform, p.slot_at, substr(p.caption, 1, 120) AS caption, c.id AS campaign_id, c.name, v.status AS version_status
    FROM pieces p JOIN versions v ON v.id = p.version_id JOIN campaigns c ON c.id = v.campaign_id AND c.current_version = v.n
    WHERE p.slot_at >= ? AND p.slot_at < ? AND c.status != 'rejected' ORDER BY p.slot_at, p.id");
  $st->execute([$from->getTimestamp(), $from->modify('+1 month')->getTimestamp()]);
  return ['ok' => true, 'month' => $month, 'items' => $st->fetchAll()];
}

function mkt_kb_list(): array {
  $rows = mkt_db()->query('SELECT url, title, source, fetched_at, length(text) AS chars, images_json FROM kb_pages ORDER BY source, url')->fetchAll();
  foreach ($rows as &$r) { $r['images'] = count(json_decode((string)$r['images_json'], true) ?: []); unset($r['images_json']); }
  return ['ok' => true, 'pages' => $rows, 'refreshed' => (string)mkt_setting('kb_refresh_date', '')];
}

function mkt_assets(): array {
  return ['ok' => true, 'assets' => mkt_db()->query('SELECT id, kind, name, path, created_at FROM assets ORDER BY id DESC')->fetchAll()];
}

function mkt_events_list(): array {
  return ['ok' => true, 'events' => mkt_db()->query('SELECT e.id, e.campaign_id, e.kind, e.text, e.at FROM events e ORDER BY e.id DESC LIMIT 200')->fetchAll()];
}

const MKT_AI_CALLS_PER_PAGE = 50;
// AI call log for the Activity tab, latest first, 50 per page (page from 1).
function mkt_ai_calls(int $page = 1): array {
  $page = max(1, min(10000, $page));
  $db = mkt_db();
  $total = (int)$db->query('SELECT COUNT(*) FROM ai_calls')->fetchColumn();
  $st = $db->prepare('SELECT id, at, campaign_id, task, provider, model, tokens, cost, ok, error FROM ai_calls ORDER BY at DESC, id DESC LIMIT ? OFFSET ?');
  $st->execute([MKT_AI_CALLS_PER_PAGE, ($page - 1) * MKT_AI_CALLS_PER_PAGE]);
  $calls = $st->fetchAll();
  foreach ($calls as &$c) if ($c['error'] !== null) $c['error'] = mkt_redact((string)$c['error']);
  return ['ok' => true, 'calls' => $calls, 'page' => $page, 'per_page' => MKT_AI_CALLS_PER_PAGE, 'total' => $total];
}

function mkt_jobs_list(string $status = 'failed'): array {
  $w = in_array($status, MKT_JOB_STATUSES, true) ? "WHERE status = '$status'" : '';
  return ['ok' => true, 'jobs' => mkt_db()->query("SELECT id, kind, status, tries, run_at, error, updated_at FROM jobs $w ORDER BY id DESC LIMIT 200")->fetchAll()];
}

const MKT_SETTING_DEFAULTS = ['owner_emails' => '', 'budget_inr_month' => '3000', 'usd_inr' => '85', 'text_provider' => 'claude', 'image_provider' => 'openai', 'voice_provider' => 'openai',
  'claude_model' => 'claude-opus-5-5', 'gemini_model' => 'gemini-2.5-flash', 'openai_image_model' => 'gpt-image-1', 'gemini_image_model' => 'gemini-2.5-flash-image',
  'openai_tts_model' => 'gpt-4o-mini-tts', 'gemini_tts_model' => 'gemini-2.5-flash-preview-tts', 'brand_line' => 'thesunny.in - business software by Sunny Kumar',
  'contact_line' => 'thesunny.in', 'default_lang' => 'en', 'src_site' => '1', 'src_social' => '1', 'src_manual' => '1',
  // platform-wide knobs (workspace 0; members read them through mkt_platform_setting)
  'mkt_meta_review' => 'pending', 'mkt_google_review' => 'pending', 'mkt_yt_units_day' => '10000', 'mkt_yt_owner_share' => '3', 'mkt_meta_insight_scopes' => '0'];
const MKT_SECRETS = ['anthropic_key', 'openai_key', 'gemini_key'];

// Secrets are write-only: only *_set booleans leave the server.
function mkt_settings_get(): array {
  $s = [];
  foreach (MKT_SETTING_DEFAULTS as $k => $d) $s[$k] = (string)mkt_setting($k, $d);
  foreach (MKT_SECRETS as $k) $s[$k . '_set'] = mkt_secret_isset($k);
  return ['ok' => true, 'settings' => $s];
}

// The five platform-wide knobs (workspace 0). Returns ['ok' => true, 'set' => [k => v]] or ['ok' => false, 'msg' => ...]; only keys present in $in are checked.
function mkt_platform_validate(array $in): array {
  $has = fn(string $k) => array_key_exists($k, $in);
  $w = [];
  foreach (['mkt_meta_review', 'mkt_google_review'] as $k) {
    if (!$has($k)) continue;
    if (!is_string($in[$k]) || !in_array($in[$k], ['pending', 'approved'], true)) return mkt_admin_fail("$k must be pending or approved.");
    $w[$k] = $in[$k];
  }
  foreach (['mkt_yt_units_day' => [1000, 1000000], 'mkt_yt_owner_share' => [0, 6]] as $k => [$lo, $hi]) {
    if (!$has($k)) continue;
    $v = $in[$k];
    if (!(is_int($v) || (is_string($v) && preg_match('/^\d{1,7}$/', $v))) || (int)$v < $lo || (int)$v > $hi) return mkt_admin_fail("$k must be a whole number from $lo to $hi.");
    $w[$k] = (string)(int)$v;
  }
  if ($has('mkt_meta_insight_scopes')) {
    $v = $in['mkt_meta_insight_scopes'];
    if ($v === true || $v === 1 || $v === '1') $w['mkt_meta_insight_scopes'] = '1';
    elseif ($v === false || $v === 0 || $v === '0') $w['mkt_meta_insight_scopes'] = '0';
    else return mkt_admin_fail('mkt_meta_insight_scopes must be 1 or 0.');
  }
  return ['ok' => true, 'set' => $w];
}

function mkt_settings_save(array $in): array {
  $has = fn(string $k) => array_key_exists($k, $in);
  $str = fn(string $k, int $max = 200) => trim(mb_substr(is_scalar($in[$k] ?? null) ? (string)$in[$k] : '', 0, $max));
  $w = [];
  if ($has('owner_emails')) {
    $raw = is_array($in['owner_emails']) ? $in['owner_emails'] : explode(',', (string)$in['owner_emails']);
    $list = [];
    foreach ($raw as $e) {
      $e = strtolower(trim((string)$e));
      if ($e === '') continue;
      if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 120) return mkt_admin_fail("'" . mb_substr($e, 0, 60) . "' is not a valid email address.");
      $list[$e] = $e;
    }
    if (count($list) < 1 || count($list) > 5) return mkt_admin_fail('Give 1 to 5 owner email addresses, separated by commas.');
    $w['owner_emails'] = implode(',', $list);
  }
  foreach (['budget_inr_month' => [100, 100000, 'Monthly budget must be 100 to 100000 rupees.'], 'usd_inr' => [50, 150, 'USD to INR rate must be 50 to 150.']] as $k => [$lo, $hi, $m]) {
    if (!$has($k)) continue;
    $v = $in[$k];
    if (!is_numeric($v) || (float)$v < $lo || (float)$v > $hi) return mkt_admin_fail($m);
    $w[$k] = rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');
  }
  foreach (['text_provider' => ['claude', 'gemini'], 'image_provider' => ['openai', 'gemini'], 'voice_provider' => ['openai', 'gemini'],
            'claude_model' => ['claude-opus-5-5', 'claude-sonnet-5-5'], 'default_lang' => MKT_LANGS] as $k => $ok) {
    if (!$has($k)) continue;
    if (!is_string($in[$k]) || !in_array($in[$k], $ok, true)) return mkt_admin_fail("$k must be one of: " . implode(', ', $ok) . '.');
    $w[$k] = $in[$k];
  }
  foreach (['gemini_model', 'openai_image_model', 'gemini_image_model', 'openai_tts_model', 'gemini_tts_model'] as $k) {
    if (!$has($k)) continue;
    $v = $str($k, 60);
    if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $v)) return mkt_admin_fail("$k looks wrong.");
    $w[$k] = $v;
  }
  foreach (['src_site', 'src_social', 'src_manual'] as $k) {
    if (!$has($k)) continue;
    $v = $in[$k];
    if ($v === true || $v === 1 || $v === '1') $w[$k] = '1';
    elseif ($v === false || $v === 0 || $v === '0') $w[$k] = '0';
    else return mkt_admin_fail("$k must be 1 or 0.");
  }
  $pv = mkt_platform_validate($in);
  if (!$pv['ok']) return $pv;
  $w += $pv['set'];
  foreach (['brand_line', 'contact_line'] as $k) if ($has($k)) $w[$k] = $str($k, 200);
  $secrets = [];
  foreach (MKT_SECRETS as $k) {
    $v = is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    if ($v === '') continue;
    if (!preg_match('/^[\x21-\x7E]{8,300}$/', $v)) return mkt_admin_fail(str_replace('_', ' ', $k) . ' looks wrong.');
    $secrets[$k] = $v;
  }
  if ($secrets) { try { mkt_key(); } catch (RuntimeException $e) { return mkt_admin_fail('The server key file is missing, so API keys cannot be stored yet.'); } }
  foreach ($w as $k => $v) mkt_setting_set($k, $v);
  foreach ($secrets as $k => $v) mkt_secret_set($k, $v);
  return ['ok' => true];
}

// ---------- pack (zip) ----------

function mkt_pack(int $version_id) {
  $v = mkt_row('SELECT v.id, v.n, c.id AS cid, c.name, c.media_key FROM versions v JOIN campaigns c ON c.id = v.campaign_id WHERE v.id = ?', [$version_id]);
  if (!$v) json_out(['ok' => false, 'msg' => 'Version not found.'], 404);
  if (!class_exists('ZipArchive')) json_out(['ok' => false, 'msg' => 'Zip support is not installed on this server.'], 501);
  $key = (string)$v['media_key'];
  if (!mkt_admin_key_ok($key)) json_out(['ok' => false, 'msg' => 'This campaign has no media folder.'], 404);
  $root = realpath(mkt_admin_media_root() . '/' . $key);
  $st = mkt_db()->prepare('SELECT * FROM pieces WHERE version_id = ? ORDER BY slot_at, id'); $st->execute([$version_id]);
  $pieces = $st->fetchAll();
  if (!$pieces) json_out(['ok' => false, 'msg' => 'This version has no pieces.'], 404);
  $tmp = tempnam(sys_get_temp_dir(), 'mktpack');
  $zip = new ZipArchive();
  if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { @unlink($tmp); json_out(['ok' => false, 'msg' => 'Could not build the zip.'], 500); }
  foreach ($pieces as $i => $p) {
    $dir = sprintf('%02d-%s/', $i + 1, preg_replace('/[^a-z_]/', '', (string)$p['format']));
    $zip->addFromString($dir . 'caption.txt', trim($p['caption'] . "\n\n" . $p['hashtags'] . ($p['cta'] !== '' ? "\n\n" . $p['cta'] : '')) . "\n");
    $f = json_decode((string)$p['files_json'], true);
    $rels = [];
    if (is_array($f)) { foreach (['image', 'thumb', 'video', 'yt_thumb'] as $k) $rels[] = $f[$k] ?? null; foreach ((array)($f['slides'] ?? []) as $s) $rels[] = $s; }
    foreach ($rels as $rel) {
      $rel = mkt_rel_ok($rel);
      $real = $rel !== '' && $root ? realpath($root . '/' . $rel) : false;
      if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real)) continue;
      $zip->addFile($real, $dir . basename($real));
    }
  }
  $zip->close();
  $name = 'campaign-' . $v['cid'] . '-v' . $v['n'] . '.zip';
  $h = ['Content-Disposition' => 'attachment; filename="' . $name . '"', 'Cache-Control' => 'no-store'];
  if (!empty($GLOBALS['TS_TEST'])) { $b = (string)file_get_contents($tmp); @unlink($tmp); text_out($b, 'application/zip', $h); }
  header('Content-Type: application/zip');
  header('Content-Length: ' . filesize($tmp));
  foreach ($h as $k => $x) header("$k: $x");
  readfile($tmp); @unlink($tmp);
  exit;
}

// ---------- writes ----------

// Decisions take the same path as the emailed links: issue tokens for the version, consume the one for the action.
function mkt_decide(int $version_id, string $action, string $note, string $ip = '', string $actor = 'admin'): array {
  if (!in_array($action, MKT_ACT_ACTIONS, true)) return mkt_admin_fail('Action must be approve, changes or reject.');
  $v = mkt_row('SELECT v.id, v.status, v.n, c.current_version FROM versions v JOIN campaigns c ON c.id = v.campaign_id WHERE v.id = ?', [$version_id]);
  if (!$v) return mkt_admin_fail('Version not found.');
  $len = mb_strlen(trim($note));
  if ($action === 'changes' && ($len < 3 || $len > 2000)) return mkt_admin_fail('Please describe the changes you want (3 to 2000 characters).');
  // checked before act_issue: issuing tokens retires the mailed links, which must not happen for a refused decision
  if ($v['status'] !== 'sent' || (int)$v['n'] !== (int)$v['current_version']) return ['ok' => false, 'state' => 'decided', 'msg' => 'This version is not waiting for a decision.', 'message' => 'This version is not waiting for a decision.'];
  $r = act_do(act_issue($version_id)[$action], $note, $ip, $actor);
  return $r + ['msg' => $r['message'] ?? ''];
}

function mkt_piece_row(int $piece_id): ?array {
  return mkt_row('SELECT p.*, v.status AS vstatus, v.n AS vn, v.campaign_id, c.current_version FROM pieces p JOIN versions v ON v.id = p.version_id JOIN campaigns c ON c.id = v.campaign_id WHERE p.id = ?', [$piece_id]);
}
function mkt_piece_pending(array $p): bool { return $p['vstatus'] === 'sent' && (int)$p['vn'] === (int)$p['current_version']; }

function mkt_piece_save(array $in): array {
  $p = mkt_piece_row((int)($in['piece_id'] ?? 0));
  if (!$p) return mkt_admin_fail('Piece not found.');
  if (!mkt_piece_pending($p)) return mkt_admin_fail('Only a version that is waiting for approval can be edited.');
  $set = [];
  if (array_key_exists('caption', $in)) {
    if (!is_string($in['caption'])) return mkt_admin_fail('Caption must be text.');
    $cap = trim($in['caption']);
    if (mb_strlen($cap) > 2200) return mkt_admin_fail('Caption can have at most 2200 characters.');
    $set['caption'] = $cap;
  }
  if (array_key_exists('hashtags', $in)) {
    $list = is_array($in['hashtags']) ? $in['hashtags'] : (is_string($in['hashtags']) ? preg_split('/[\s,]+/u', trim($in['hashtags']), -1, PREG_SPLIT_NO_EMPTY) : null);
    if ($list === null) return mkt_admin_fail('Hashtags must be a list.');
    if (count($list) > 30) return mkt_admin_fail('At most 30 hashtags.');
    $set['hashtags'] = mkt_hashtags($list);
  }
  if (array_key_exists('slot_at', $in)) {
    $s = $in['slot_at'];
    if ($s === null || $s === '') $set['slot_at'] = null;
    else {
      $ts = is_int($s) ? $s : (is_string($s) ? mkt_parse_slot($s) : null);
      if ($ts === null || $ts < 946684800 || $ts > 4102444800) return mkt_admin_fail('Posting time is not a valid date and time.');
      $set['slot_at'] = $ts;
    }
  }
  if (!$set) return mkt_admin_fail('Nothing to save.');
  $sql = 'UPDATE pieces SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($set))) . ' WHERE id = ?';
  mkt_db()->prepare($sql)->execute([...array_values($set), (int)$p['id']]);
  mkt_event('piece_edited', 'Piece #' . (int)$p['id'] . ' edited in the dashboard', (int)$p['campaign_id']);
  return ['ok' => true];
}

// Reuses revise: a change request scoped to one piece (the version becomes changes_requested through the normal act path).
function mkt_piece_regenerate(array $in, string $ip = '', string $actor = 'admin'): array {
  $p = mkt_piece_row((int)($in['piece_id'] ?? 0));
  if (!$p) return mkt_admin_fail('Piece not found.');
  if (!mkt_piece_pending($p)) return mkt_admin_fail('Only a version that is waiting for approval can be changed.');
  $note = trim(is_string($in['note'] ?? null) ? $in['note'] : '');
  if (mb_strlen($note) < 3 || mb_strlen($note) > 1800) return mkt_admin_fail('Please describe what should change (3 to 1800 characters).');
  $st = mkt_db()->prepare('SELECT id FROM pieces WHERE version_id = ? ORDER BY slot_at, id'); $st->execute([(int)$p['version_id']]);
  $index = array_search((int)$p['id'], array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
  return mkt_decide((int)$p['version_id'], 'changes', 'Only change piece #' . (int)$index . ': ' . $note, $ip, $actor);
}

function mkt_kb_refresh_queue(): array {
  $n = (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'kb_refresh' AND status IN ('queued','running')")->fetchColumn();
  if ($n > 0) return ['ok' => true, 'msg' => 'A refresh is already queued.'];
  job_add('kb_refresh', []);
  return ['ok' => true, 'msg' => 'Refresh queued. The worker picks it up within a few seconds.'];
}

function mkt_job_retry(int $id): array {
  $j = mkt_row('SELECT status FROM jobs WHERE id = ?', [$id]);
  if (!$j) return mkt_admin_fail('Job not found.');
  if ($j['status'] !== 'failed') return mkt_admin_fail('Only failed jobs can be retried');
  job_retry($id);
  return ['ok' => true];
}

function mkt_music_store(string $tmp, int $size, string $orig): array {
  if ($tmp === '' || !is_file($tmp) || $size <= 0) return mkt_admin_fail('No file received.');
  if ($size > MKT_MUSIC_MAX || filesize($tmp) > MKT_MUSIC_MAX) return mkt_admin_fail('Music file is larger than 15 MB.');
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
  $ext = match ($mime) { 'audio/mpeg', 'audio/mp3' => 'mp3', 'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'video/mp4' => 'm4a', default => '' };
  if ($ext === '') return mkt_admin_fail('Only MP3 or M4A music files are allowed.');
  // video/mp4 is only accepted when the file is named like audio; a real video must not become "music"
  if ($mime === 'video/mp4' && !preg_match('/\.m4a$/i', $orig)) return mkt_admin_fail('Only MP3 or M4A music files are allowed.');
  $dir = mkt_admin_media_root() . '/music';
  if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return mkt_admin_fail('Music folder is not available.');
  $file = bin2hex(random_bytes(12)) . '.' . $ext;
  if (!@move_uploaded_file($tmp, "$dir/$file") && !(!empty($GLOBALS['TS_TEST']) && @rename($tmp, "$dir/$file"))) return mkt_admin_fail('Could not save the music file.');
  @chmod("$dir/$file", 0644);
  $name = trim(mb_substr(preg_replace('/[^\p{L}\p{N} ._-]+/u', '', pathinfo($orig, PATHINFO_FILENAME)), 0, 80)) ?: 'music';
  mkt_db()->prepare("INSERT INTO assets (kind, name, path, created_at) VALUES ('music', ?, ?, ?)")->execute([$name, "music/$file", now()]);
  return ['ok' => true, 'id' => (int)mkt_db()->lastInsertId(), 'path' => "music/$file"];
}

function mkt_music_upload($f): array {
  if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) return mkt_admin_fail('Music file is larger than 15 MB.');
  if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) return mkt_admin_fail('No file received.');
  if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) return mkt_admin_fail('Music file is larger than 15 MB.');
  if ($f['error'] !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null) || !is_uploaded_file($f['tmp_name'])) return mkt_admin_fail('No file received.');
  return mkt_music_store($f['tmp_name'], (int)($f['size'] ?? 0), (string)($f['name'] ?? ''));
}

function mkt_asset_delete(int $id): array {
  $a = mkt_row('SELECT id, path FROM assets WHERE id = ?', [$id]);
  if (!$a) return mkt_admin_fail('Asset not found.');
  $rel = mkt_rel_ok($a['path']);
  $root = realpath(mkt_admin_media_root());
  $real = $rel !== '' && $root ? realpath($root . '/' . $rel) : false;
  if ($real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR) && is_file($real)) @unlink($real);
  mkt_db()->prepare('DELETE FROM assets WHERE id = ?')->execute([$id]);
  return ['ok' => true];
}

// ---------- route tables (merged in router.php) ----------

function mkt_get_routes(): array {
  return [
    '/api/mkt/overview' => fn() => mkt_overview(),
    '/api/mkt/status' => fn() => mkt_worker_status(),
    '/api/mkt/mails' => fn() => mkt_mails(),
    '/api/mkt/campaigns' => fn() => mkt_campaigns((string)($_GET['status'] ?? '')),
    '/api/mkt/campaign' => fn() => mkt_campaign((int)($_GET['id'] ?? 0)),
    '/api/mkt/calendar' => fn() => mkt_calendar((string)($_GET['month'] ?? '')),
    '/api/mkt/kb' => fn() => mkt_kb_list(),
    '/api/mkt/assets' => fn() => mkt_assets(),
    '/api/mkt/settings' => fn() => mkt_settings_get(),
    '/api/mkt/events' => fn() => mkt_events_list(),
    '/api/mkt/jobs' => fn() => mkt_jobs_list((string)($_GET['status'] ?? 'failed')),
    '/api/mkt/ai-calls' => fn() => mkt_ai_calls(is_numeric($_GET['page'] ?? null) ? (int)$_GET['page'] : 1),
    '/api/mkt/pack' => fn() => mkt_pack((int)($_GET['version'] ?? 0)),
    '/api/mkt/connections' => fn() => mkt_connections(),
    '/api/mkt/mydata' => fn() => mydata_list(),
  ];
}

// These handle their own admin check (the callback arrives cross-site without the Strict cookie), so routes() does not wrap them.
function mkt_open_get_routes(): array {
  return [
    '/api/mkt/oauth/meta/start' => fn() => mkt_oauth_start_route('meta'),
    '/api/mkt/oauth/google/start' => fn() => mkt_oauth_start_route('google'),
    '/api/mkt/oauth/meta/callback' => fn() => mkt_oauth_callback_route('meta'),
    '/api/mkt/oauth/google/callback' => fn() => mkt_oauth_callback_route('google'),
    '/api/mkt/deletion-status' => fn() => mkt_deletion_status_route(),
  ];
}

// Every POST /api/mkt/* route except the public act link. path => [audit action, handler]; adm() guards and audits each.
function mkt_post_routes(): array {
  $in = fn() => body();
  return [
    '/api/mkt/settings' => ['mkt-settings', function () use ($in) { return mkt_settings_save($in()); }],
    '/api/mkt/piece-save' => ['mkt-piece-save', function () use ($in) { return mkt_piece_save($in()); }],
    '/api/mkt/piece-regenerate' => ['mkt-piece-regenerate', function () use ($in) { return mkt_piece_regenerate($in(), client_ip(), mkt_admin_actor()); }],
    '/api/mkt/decide' => ['mkt-decide', function () use ($in) { $b = $in(); return mkt_decide((int)($b['version_id'] ?? 0), is_string($b['action'] ?? null) ? $b['action'] : '', is_string($b['note'] ?? null) ? $b['note'] : '', client_ip(), mkt_admin_actor()); }],
    '/api/mkt/kb-refresh' => ['mkt-kb-refresh', function () { return mkt_kb_refresh_queue(); }],
    '/api/mkt/job-retry' => ['mkt-job-retry', function () use ($in) { return mkt_job_retry((int)($in()['id'] ?? 0)); }],
    '/api/mkt/music-upload' => ['mkt-music-upload', function () { return mkt_music_upload($_FILES['file'] ?? null); }],
    '/api/mkt/mydata-note' => ['mkt-mydata-note', function () use ($in) { return mydata_note_save($in()); }],
    '/api/mkt/mydata-note-delete' => ['mkt-mydata-note-delete', function () use ($in) { return mydata_note_delete((int)($in()['id'] ?? 0)); }],
    '/api/mkt/mydata-upload' => ['mkt-mydata-upload', function () { return mydata_upload($_FILES['file'] ?? null); }],
    '/api/mkt/mydata-file-delete' => ['mkt-mydata-file-delete', function () use ($in) { return mydata_file_delete((int)($in()['id'] ?? 0)); }],
    '/api/mkt/asset-delete' => ['mkt-asset-delete', function () use ($in) { return mkt_asset_delete((int)($in()['id'] ?? 0)); }],
    '/api/mkt/pub-retry' => ['mkt-pub-retry', function () use ($in) { return pub_retry((int)($in()['id'] ?? 0)); }],
    '/api/mkt/pub-cancel' => ['mkt-pub-cancel', function () use ($in) { return pub_cancel((int)($in()['id'] ?? 0)); }],
    '/api/mkt/connection-save' => ['mkt-connection-save', function () use ($in) { return mkt_connection_save($in()); }],
    '/api/mkt/disconnect' => ['mkt-disconnect', function () use ($in) { $p = $in()['p'] ?? ''; return mkt_disconnect(is_string($p) ? $p : ''); }],
  ];
}

// ---------- worker status box (Overview, refreshed every 10 s) ----------
const MKT_JOB_LABELS = ['make_brief' => 'Reading your command and planning the campaign', 'render_piece' => 'Making a post / video',
  'send_approval' => 'Sending the approval mail', 'reply' => 'Reading your reply', 'revise' => 'Making your changes (new version)',
  'kb_refresh' => 'Reading the thesunny.in pages', 'mydata_pdf' => 'Reading your PDF',
  'publish' => 'Posting to social media', 'social_import' => 'Reading your old social posts (style)',
  'member_job' => 'Working for a member workspace'];
const MKT_FORMAT_LABELS = ['ig_post' => 'Instagram post', 'ig_story' => 'Instagram story', 'ig_reel' => 'Instagram reel', 'fb_post' => 'Facebook post',
  'fb_story' => 'Facebook story', 'fb_reel' => 'Facebook reel', 'yt_short' => 'YouTube Short', 'yt_video' => 'YouTube video', 'yt_thumb' => 'YouTube thumbnail', 'banner' => 'Banner'];
// payload -> [campaign_id|null, short detail]
function mkt_job_detail(string $kind, array $p): array {
  $db = mkt_db();
  if (isset($p['piece_id'])) {
    $st = $db->prepare('SELECT p.format, p.platform, v.campaign_id, v.n FROM pieces p JOIN versions v ON v.id = p.version_id WHERE p.id = ?'); $st->execute([(int)$p['piece_id']]);
    if ($r = $st->fetch()) return [(int)$r['campaign_id'], (MKT_FORMAT_LABELS[$r['format']] ?? ($r['platform'] . ' ' . $r['format'])) . ' (v' . (int)$r['n'] . ')'];
  }
  if (isset($p['version_id'])) {
    $st = $db->prepare('SELECT campaign_id, n FROM versions WHERE id = ?'); $st->execute([(int)$p['version_id']]);
    if ($r = $st->fetch()) return [(int)$r['campaign_id'], 'version ' . (int)$r['n']];
  }
  if (isset($p['mail_id'])) {
    $st = $db->prepare('SELECT subject FROM mails WHERE id = ?'); $st->execute([(int)$p['mail_id']]);
    if (($s = $st->fetchColumn()) !== false) return [null, '“' . mb_substr((string)$s, 0, 80) . '”'];
  }
  return [null, ''];
}
function mkt_worker_status(): array {
  $now = now();
  $hb = (int)mkt_setting('worker_heartbeat', '0');
  $cur = json_decode((string)mkt_setting('worker_current', ''), true);
  $cur = is_array($cur) && isset($cur['kind']) ? $cur : null;
  $alive = $hb > 0 && ($now - $hb <= MKT_WORKER_ALIVE_SECS || ($cur && $now - (int)($cur['since'] ?? 0) <= MKT_WORKER_JOB_SECS));
  if ($cur) {
    [$ccid, $cdet] = mkt_job_detail((string)$cur['kind'], (array)($cur['payload'] ?? []));
    $cur = ['id' => (int)$cur['id'], 'kind' => (string)$cur['kind'], 'label' => MKT_JOB_LABELS[$cur['kind']] ?? (string)$cur['kind'],
      'detail' => $cdet, 'campaign_id' => $ccid, 'since' => (int)($cur['since'] ?? 0)];
  }
  $jobs = [];
  foreach (mkt_db()->query("SELECT id, kind, status, tries, run_at, payload_json FROM jobs WHERE status IN ('queued', 'running') ORDER BY run_at, id LIMIT 50") as $j) {
    [$jcid, $det] = mkt_job_detail((string)$j['kind'], json_decode((string)$j['payload_json'], true) ?: []);
    $jobs[] = ['id' => (int)$j['id'], 'kind' => $j['kind'], 'label' => MKT_JOB_LABELS[$j['kind']] ?? $j['kind'], 'detail' => $det,
      'campaign_id' => $jcid, 'status' => $j['status'], 'tries' => (int)$j['tries'], 'run_at' => (int)$j['run_at']];
  }
  return ['ok' => true, 'now' => $now, 'worker' => ['alive' => $alive, 'heartbeat' => $hb, 'last_poll' => (int)mkt_setting('worker_last_poll', '0'), 'current' => $cur], 'jobs' => $jobs];
}
