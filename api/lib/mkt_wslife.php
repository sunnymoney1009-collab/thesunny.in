<?php
// Marketing workspace life cycle (M6 Task 1): deletion with a 30-day final copy, the purge, and the lapse sweep.
// Workspace 0 is never deleted, purged or swept. Purge is a column (purged_at), not a status.

const MKT_WS_TRASH_DAYS = 30;
const MKT_WS_LAPSE_WARN_DAYS = 180;
const MKT_WS_LAPSE_DELETE_DAYS = 210;

function mkt_ws_trash_dir(): string { return rtrim(getenv('TS_MKT_TRASH') ?: '/var/www/data/mkt-trash', '/\\'); }

// The source paths of member workspace $w, computed without leaving the caller's selected workspace.
function mkt_wl_paths(int $w): array {
  $prev = $GLOBALS['TS_MKT_WS'] ?? null;
  try {
    mkt_ws_use($w);
    $db = mkt_ws_dir() . "/w$w.sqlite";
    return ['db' => [$db, "$db-wal", "$db-shm", "$db-journal"], 'media' => mkt_ws_media_root(), 'mydata' => mkt_ws_mydata_root()];
  } finally { mkt_ws_use($prev === null ? 0 : (int)$prev); }
}

function mkt_wl_rmtree(string $p): bool {
  if (is_link($p) || is_file($p)) return @unlink($p);
  if (!is_dir($p)) return true;
  foreach (array_diff(scandir($p) ?: [], ['.', '..']) as $e) mkt_wl_rmtree("$p/$e");
  return @rmdir($p);
}
function mkt_wl_copytree(string $from, string $to): bool {
  if (is_file($from)) return @copy($from, $to);
  if (!is_dir($to) && !@mkdir($to, 0750, true) && !is_dir($to)) return false;
  foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $e) if (!mkt_wl_copytree("$from/$e", "$to/$e")) return false;
  return true;
}
// Moves a file or folder: rename, or copy then remove the source where rename fails (another mount).
function mkt_wl_move(string $from, string $to): bool {
  if (!file_exists($from)) return true;
  $d = dirname($to);
  try { if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) return false; } catch (Throwable $e) { return false; } // a file in the way
  if (file_exists($to)) mkt_wl_rmtree($to);
  if (@rename($from, $to)) return true;
  if (!mkt_wl_copytree($from, $to)) return false;
  return mkt_wl_rmtree($from);
}

function mkt_ws_delete(int $w, string $actor, string $why): array {
  if ($w <= 0) throw new InvalidArgumentException('workspace 0 can never be deleted');
  if (($GLOBALS['TS_MKT_WS'] ?? null) === $w) mkt_ws_use(0); // no cached PDO for w while its file moves
  db()->exec('BEGIN IMMEDIATE');
  try {
    $st = db()->prepare('SELECT status FROM mkt_workspaces WHERE id = ?'); $st->execute([$w]); $s = $st->fetchColumn();
    if ($s === false) { db()->exec('ROLLBACK'); return ['ok' => false, 'msg' => 'Workspace not found.']; }
    if ($s === 'deleted') { db()->exec('ROLLBACK'); return ['ok' => false, 'msg' => 'Already deleted.']; }
    db()->prepare("UPDATE mkt_workspaces SET status = 'deleted', deleted_at = ? WHERE id = ?")->execute([now(), $w]);
    db()->exec('COMMIT');
  } catch (Throwable $e) { try { db()->exec('ROLLBACK'); } catch (Throwable $x) {} throw $e; }
  // Credits held for open jobs go back to the member; purchased credits and ledger rows stay.
  foreach (mkt_open_hold_jobs($w) as $jobId) {
    try { mkt_job_unhold($w, (int)$jobId, 'workspace deleted'); }
    catch (Throwable $e) { error_log("mkt_ws_delete w$w: hold of job $jobId not returned: " . get_class($e)); }
  }
  db()->prepare('DELETE FROM mkt_meta_users WHERE w = ?')->execute([$w]);
  db()->prepare('DELETE FROM mkt_oauth_states WHERE w = ?')->execute([$w]);
  $p = mkt_wl_paths($w); $t = mkt_ws_trash_dir() . "/w$w";
  $failed = [];
  foreach ($p['db'] as $f) if (!mkt_wl_move($f, "$t/db/" . basename($f))) { $failed[] = 'db ' . basename($f); error_log("mkt_ws_delete w$w: could not move " . basename($f)); }
  if (!mkt_wl_move($p['media'], "$t/media")) { $failed[] = 'media'; error_log("mkt_ws_delete w$w: could not move media"); }
  if (!mkt_wl_move($p['mydata'], "$t/mydata")) { $failed[] = 'my data'; error_log("mkt_ws_delete w$w: could not move my data"); }
  audit($actor, 'mkt-ws-delete', "w$w: $why");
  if ($failed) audit($actor, 'mkt-ws-delete-incomplete', "w$w: could not move " . implode(', ', $failed));
  return ['ok' => true];
}

// Removes the final copy (and anything still at the source paths, including a stray re-created DB) 30 days after deletion.
function mkt_ws_purge_due(?int $now = null): int {
  $now ??= now(); $n = 0;
  $cut = $now - MKT_WS_TRASH_DAYS * 86400; // inlined ints: bound params are text in SQLite and would compare wrongly
  $st = db()->query("SELECT id FROM mkt_workspaces WHERE id > 0 AND status = 'deleted' AND purged_at IS NULL AND deleted_at IS NOT NULL AND deleted_at <= " . (int)$cut . " ORDER BY id");
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $w) {
    $w = (int)$w;
    if (($GLOBALS['TS_MKT_WS'] ?? null) === $w) mkt_ws_use(0);
    $p = mkt_wl_paths($w); $ok = true;
    foreach (array_merge($p['db'], [$p['media'], $p['mydata'], mkt_ws_trash_dir() . "/w$w"]) as $x) if (!mkt_wl_rmtree($x)) { $ok = false; error_log("mkt_ws_purge w$w: could not remove " . basename($x)); }
    if (!$ok) continue; // try again on the next run
    db()->prepare('UPDATE mkt_workspaces SET purged_at = ? WHERE id = ?')->execute([$now, $w]);
    $n++;
  }
  return $n;
}

function mkt_wl_warn_mail(array $ws, int $deleteAt): bool {
  $st = db()->prepare('SELECT email FROM users WHERE id = ?'); $st->execute([$ws['user_id']]); $to = (string)$st->fetchColumn();
  if ($to === '') return false;
  $d = (new DateTimeImmutable('@' . $deleteAt))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M Y');
  $body = "Hello,\n\nYour AI Marketing Agent plan ended and your workspace \"{$ws['name']}\" has been read-only for a long time.\n\n"
    . "It will be deleted on $d (IST), together with its campaigns, files and settings. A final copy is kept for 30 days and then removed.\n\n"
    . "To keep it, renew your plan or buy credits before that date: https://thesunny.in/plans.html\n\nthesunny.in";
  return mail_send($to, 'Your AI Marketing Agent workspace will be deleted in 30 days', $body);
}

function mkt_ws_lapse_sweep(?int $now = null): array {
  $now ??= now(); $r = ['marked' => 0, 'cleared' => 0, 'warned' => 0, 'deleted' => 0];
  $rows = db()->query("SELECT id, user_id, name, lapsed_at, lapse_warned_at FROM mkt_workspaces WHERE id > 0 AND status = 'active' ORDER BY id")->fetchAll();
  foreach ($rows as $ws) {
    $w = (int)$ws['id'];
    try {
      $uid = (int)$ws["user_id"];
      $st = db()->prepare("SELECT * FROM users WHERE id = ?"); $st->execute([$uid]); $u = $st->fetch();
      $lapsed = $u && project_access($u, "marketing-agent")["state"] === "expired" && mkt_balance($uid)["paid"] <= 0; // a real plan lapse only
      if (!$lapsed && mkt_member_read_only($uid, $w)) continue; // blocked / revoked / none: the clock is neither started nor cleared
      $at = $ws['lapsed_at'] === null ? null : (int)$ws['lapsed_at'];
      if (!$lapsed) {
        if ($at !== null || $ws['lapse_warned_at'] !== null) {
          db()->prepare('UPDATE mkt_workspaces SET lapsed_at = NULL, lapse_warned_at = NULL WHERE id = ?')->execute([$w]);
          $r['cleared']++;
        }
        continue;
      }
      if ($at === null) {
        db()->prepare('UPDATE mkt_workspaces SET lapsed_at = ? WHERE id = ?')->execute([$now, $w]);
        $r['marked']++; continue;
      }
      $days = intdiv($now - $at, 86400);
      if ($ws["lapse_warned_at"] !== null && $days >= MKT_WS_LAPSE_DELETE_DAYS && $now >= (int)$ws["lapse_warned_at"] + MKT_WS_TRASH_DAYS * 86400) {
        if (mkt_ws_delete($w, 'system', "lapsed $days days")['ok']) $r['deleted']++;
      } elseif ($ws['lapse_warned_at'] === null && $days >= MKT_WS_LAPSE_WARN_DAYS) {
        // The warning promises 30 days: normally lapsed + 210 days, never sooner than 30 days from the mail.
        $deleteAt = max($at + MKT_WS_LAPSE_DELETE_DAYS * 86400, $now + 30 * 86400);
        if (mkt_wl_warn_mail($ws, $deleteAt)) {
          db()->prepare('UPDATE mkt_workspaces SET lapse_warned_at = ? WHERE id = ?')->execute([$now, $w]);
          $r['warned']++;
        }
      }
    } catch (Throwable $e) { error_log("mkt_ws_lapse_sweep w$w: " . get_class($e) . ' ' . substr($e->getMessage(), 0, 120)); }
  }
  return $r;
}
