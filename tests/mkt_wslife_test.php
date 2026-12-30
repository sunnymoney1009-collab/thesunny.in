<?php
// M6 Task 1: workspace deletion, 30-day trash, purge, lapse sweep. Temp dirs only; no network.
require_once __DIR__ . '/../worker/lib/dispatch.php';

function wsl_env(): string {
  $root = sys_get_temp_dir() . '/ts-wsl-' . bin2hex(random_bytes(6));
  foreach (['mkt', 'media', 'mydata', 'trash'] as $d) mkdir("$root/$d", 0700, true);
  putenv("TS_MKT_WS_DIR=$root/mkt"); putenv("TS_MKT_MEDIA=$root/media"); putenv("TS_MKT_MYDATA=$root/mydata"); putenv("TS_MKT_TRASH=$root/trash");
  return $root;
}
function wsl_done(string $root): void {
  mkt_ws_use(0); putenv('TS_MKT_MEDIA'); putenv('TS_MKT_MYDATA'); putenv('TS_MKT_TRASH'); putenv('TS_APP_DB'); rm_tree($root);
}
// A member (plan active) with a workspace that has a DB, a media file and a My Data file.
function wsl_member(string $email = 'a@x.in', bool $files = true): array {
  $a = mkt_test_member($email); mkt_test_plan($a['id']); $w = mkt_ws_create($a['id'], 'Acme Co');
  if ($files) {
    mkt_ws_use($w); mkt_db()->exec("INSERT INTO campaigns (name) VALUES ('x')");
    mkdir(mkt_ws_media_root() . '/c1', 0700, true); file_put_contents(mkt_ws_media_root() . '/c1/a.png', 'img');
    mkdir(mkt_ws_mydata_root(), 0700, true); file_put_contents(mkt_ws_mydata_root() . '/doc.txt', 'doc');
    mkt_ws_use(0);
  }
  return ['uid' => $a['id'], 'w' => $w, 'email' => $email];
}
function wsl_row(int $w): array { return db()->query("SELECT * FROM mkt_workspaces WHERE id = $w")->fetch(); }
function wsl_lapse(array $m): void { // plan ended, no purchased credits
  db()->prepare('UPDATE users SET plan_id = NULL, plan_ends = NULL, trial_ends = 1 WHERE id = ?')->execute([$m['uid']]);
  db()->prepare("UPDATE subscriptions SET status = 'expired', ends = 1 WHERE user_id = ?")->execute([$m['uid']]);
}

function test_wslife_delete_moves_files_to_trash() {
  $root = wsl_env();
  try {
    $m = wsl_member(); $w = $m['w'];
    $src = ["$root/mkt/w$w.sqlite", "$root/media/w$w/c1/a.png", "$root/mydata/w$w/doc.txt"];
    foreach ($src as $s) assert_true(file_exists($s), "source $s");
    assert_eq(['ok' => true], mkt_ws_delete($w, 'admin:1', 'test'));
    $r = wsl_row($w); assert_eq('deleted', $r['status']); assert_true((int)$r['deleted_at'] > 0);
    foreach ($src as $s) assert_true(!file_exists($s), "moved $s");
    foreach (["db/w$w.sqlite", 'media/c1/a.png', 'mydata/doc.txt'] as $t) assert_true(file_exists("$root/trash/w$w/$t"), "trash $t");
    $a = db()->query("SELECT target FROM audit_log WHERE action = 'mkt-ws-delete'")->fetchAll(PDO::FETCH_COLUMN);
    assert_eq(["w$w: test"], $a);
  } finally { wsl_done($root); }
}
function test_wslife_delete_incomplete_is_audited() {
  $root = wsl_env();
  try {
    $m = wsl_member(); $w = $m['w'];
    file_put_contents("$root/trash/w$w", 'x'); // a file where the trash folder must go: every move fails
    assert_eq(['ok' => true], mkt_ws_delete($w, 'admin:1', 'test'));
    $a = db()->query("SELECT target FROM audit_log WHERE action = 'mkt-ws-delete-incomplete'")->fetchAll(PDO::FETCH_COLUMN);
    assert_eq(1, count($a)); assert_true(strpos($a[0], "w$w: could not move") === 0 && strpos($a[0], 'media') !== false, $a[0]);
    $ok = db()->query("SELECT COUNT(*) FROM audit_log WHERE action = 'mkt-ws-delete'")->fetchColumn();
    assert_eq(1, (int)$ok);
  } finally { wsl_done($root); }
}

function test_wslife_delete_ws0_refused() {
  $root = wsl_env();
  try {
    file_put_contents("$root/media/keep.png", 'k');
    $threw = false;
    try { mkt_ws_delete(0, 'admin:1', 'x'); } catch (InvalidArgumentException $e) { $threw = true; }
    assert_true($threw); assert_true(file_exists("$root/media/keep.png"));
    assert_eq(0, (int)db()->query("SELECT COUNT(*) FROM audit_log WHERE action = 'mkt-ws-delete'")->fetchColumn());
  } finally { wsl_done($root); }
}
function test_wslife_delete_twice() {
  $root = wsl_env();
  try {
    $m = wsl_member();
    assert_eq(true, mkt_ws_delete($m['w'], 'admin:1', 'a')['ok']);
    assert_eq(['ok' => false, 'msg' => 'Already deleted.'], mkt_ws_delete($m['w'], 'admin:1', 'b'));
    assert_eq(['ok' => false, 'msg' => 'Workspace not found.'], mkt_ws_delete(999, 'admin:1', 'b'));
  } finally { wsl_done($root); }
}
function test_wslife_delete_clears_meta_and_states() {
  $root = wsl_env();
  try {
    $m = wsl_member(); $w = $m['w'];
    foreach ([$w, 77] as $x) {
      db()->prepare('INSERT INTO mkt_meta_users (fb_user_id, w) VALUES (?,?)')->execute(["fb$x", $x]);
      db()->prepare("INSERT INTO mkt_oauth_states (hash, w, user_id, p, sid_hash, exp) VALUES (?,?,1,'meta','s',9999999999)")->execute(["h$x", $x]);
    }
    mkt_ws_delete($w, 'admin:1', 't');
    assert_eq([77], array_map('intval', db()->query('SELECT w FROM mkt_meta_users')->fetchAll(PDO::FETCH_COLUMN)));
    assert_eq([77], array_map('intval', db()->query('SELECT w FROM mkt_oauth_states')->fetchAll(PDO::FETCH_COLUMN)));
  } finally { wsl_done($root); }
}
function test_wslife_delete_returns_open_holds() {
  $root = wsl_env();
  try {
    $m = wsl_member(); $w = $m['w']; $uid = $m['uid'];
    mkt_credit_admin($uid, 50, 'bought');
    $before = mkt_balance($uid);
    mkt_ledger_add($uid, -10, 'spend', 'paid', "job:w$w:5:t1:hold", 'hold', null, 0, $w);
    assert_eq($before['total'] - 10, mkt_balance($uid)['total']);
    $rows = (int)db()->query("SELECT COUNT(*) FROM credit_ledger WHERE user_id = $uid")->fetchColumn();
    mkt_ws_delete($w, 'admin:1', 't');
    assert_eq($before, mkt_balance($uid));
    assert_eq($rows + 1, (int)db()->query("SELECT COUNT(*) FROM credit_ledger WHERE user_id = $uid")->fetchColumn(), 'ledger rows stay, one return row added');
    assert_eq(50, mkt_balance($uid)['paid'] - $before['paid'] + 50);
  } finally { wsl_done($root); }
}
function test_wslife_deleted_ws_not_in_worker_list() {
  $root = wsl_env();
  try {
    $m = wsl_member(); $f = "$root/app.sqlite";
    $p = new PDO('sqlite:' . $f);
    $p->exec("CREATE TABLE mkt_workspaces (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, status TEXT, created_at INTEGER, deleted_at INTEGER)"); $p = null;
    putenv("TS_APP_DB=$f");
    $sync = function () use ($f, $m) {
      $p = new PDO('sqlite:' . $f); $p->exec('DELETE FROM mkt_workspaces');
      $r = wsl_row($m['w']); $p->prepare('INSERT INTO mkt_workspaces VALUES (?,?,?,?,?,?)')->execute([$r['id'], $r['user_id'], $r['name'], $r['status'], $r['created_at'], $r['deleted_at']]);
    };
    $sync(); assert_true(in_array($m['w'], mkt_worker_workspaces(), true), 'listed while active');
    mkt_ws_delete($m['w'], 'admin:1', 't'); $sync();
    assert_true(!in_array($m['w'], mkt_worker_workspaces(), true), 'not listed after delete');
  } finally { wsl_done($root); }
}
function test_wslife_purge_after_30_days() {
  $root = wsl_env();
  try {
    $m = wsl_member(); $w = $m['w']; mkt_ws_delete($w, 'admin:1', 't');
    $d = (int)wsl_row($w)['deleted_at'];
    assert_eq(0, mkt_ws_purge_due($d + 30 * 86400 - 1), "before 30d");
    assert_true(is_dir("$root/trash/w$w"));
    // the worker re-created an empty DB with -wal/-shm
    foreach (['', '-wal', '-shm'] as $s) file_put_contents("$root/mkt/w$w.sqlite$s", 'x');
    assert_eq(1, mkt_ws_purge_due($d + 30 * 86400));
    assert_true(!file_exists("$root/trash/w$w"), 'trash gone');
    foreach (['', '-wal', '-shm'] as $s) assert_true(!file_exists("$root/mkt/w$w.sqlite$s"), "stray $s gone");
    assert_eq($d + 30 * 86400, (int)wsl_row($w)['purged_at']);
    assert_eq(0, mkt_ws_purge_due($d + 40 * 86400), "second run");
  } finally { wsl_done($root); }
}
function test_wslife_lapse_marks_and_clears() {
  $root = wsl_env();
  try {
    $m = wsl_member(); wsl_lapse($m);
    $now = now();
    assert_eq(['marked' => 1, 'cleared' => 0, 'warned' => 0, 'deleted' => 0], mkt_ws_lapse_sweep($now));
    assert_eq($now, (int)wsl_row($m['w'])['lapsed_at']);
    db()->prepare('UPDATE mkt_workspaces SET lapse_warned_at = ? WHERE id = ?')->execute([$now, $m['w']]);
    mkt_test_plan($m['uid']);
    assert_eq(['marked' => 0, 'cleared' => 1, 'warned' => 0, 'deleted' => 0], mkt_ws_lapse_sweep($now + 60));
    $r = wsl_row($m['w']); assert_eq(null, $r['lapsed_at']); assert_eq(null, $r['lapse_warned_at']);
  } finally { wsl_done($root); }
}
function test_wslife_lapse_warns_at_180_once() {
  $root = wsl_env();
  try {
    $m = wsl_member(); wsl_lapse($m); $now = now(); $GLOBALS["TS_MAIL_FAKE"] = [];
    db()->prepare('UPDATE mkt_workspaces SET lapsed_at = ? WHERE id = ?')->execute([$now - 179 * 86400, $m['w']]);
    assert_eq(0, mkt_ws_lapse_sweep($now)['warned']); assert_eq(0, count($GLOBALS['TS_MAIL_FAKE']));
    db()->prepare('UPDATE mkt_workspaces SET lapsed_at = ? WHERE id = ?')->execute([$now - 180 * 86400, $m['w']]);
    assert_eq(1, mkt_ws_lapse_sweep($now)['warned']);
    assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']));
    [$to, $subj, $body] = $GLOBALS['TS_MAIL_FAKE'][0];
    assert_eq($m['email'], $to); assert_eq('Your AI Marketing Agent workspace will be deleted in 30 days', $subj);
    $date = (new DateTimeImmutable('@' . ($now - 180 * 86400 + 210 * 86400)))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M Y');
    assert_true(str_contains($body, 'Acme Co')); assert_true(str_contains($body, $date)); assert_true(str_contains($body, 'https://thesunny.in/plans.html'));
    assert_eq(0, mkt_ws_lapse_sweep($now + 3600)['warned']); assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']), 'no second mail');
  } finally { wsl_done($root); }
}
function test_wslife_lapse_deletes_at_210() {
  $root = wsl_env();
  try {
    $m = wsl_member(); wsl_lapse($m); $now = now(); $w = $m['w'];
    db()->prepare('UPDATE mkt_workspaces SET lapsed_at = ?, lapse_warned_at = ? WHERE id = ?')->execute([$now - 210 * 86400, $now - 30 * 86400, $w]);
    assert_eq(['marked' => 0, 'cleared' => 0, 'warned' => 0, 'deleted' => 1], mkt_ws_lapse_sweep($now));
    assert_eq('deleted', wsl_row($w)['status']);
    assert_true(file_exists("$root/trash/w$w/db/w$w.sqlite")); assert_true(file_exists("$root/trash/w$w/media/c1/a.png"));
  } finally { wsl_done($root); }
}
function test_wslife_lapse_skips_suspended_and_ws0() {
  $root = wsl_env();
  try {
    $m = wsl_member(); wsl_lapse($m);
    db()->prepare("UPDATE mkt_workspaces SET status = 'suspended' WHERE id = ?")->execute([$m['w']]);
    assert_eq(['marked' => 0, 'cleared' => 0, 'warned' => 0, 'deleted' => 0], mkt_ws_lapse_sweep(now()));
    assert_eq(null, wsl_row($m['w'])['lapsed_at']);
    assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM mkt_workspaces WHERE id = 0')->fetchColumn());
  } finally { wsl_done($root); }
}
function test_wslife_cron_calls_lifecycle() {
  $src = file_get_contents(__DIR__ . '/../api/cron.php');
  foreach (['mkt_ws_lapse_sweep(', 'mkt_ws_purge_due('] as $fn) {
    assert_true(preg_match('/try\s*\{[^}]*' . preg_quote($fn, '/') . '[^}]*\}\s*catch/s', $src) === 1, "$fn inside its own try");
  }
}
function test_wslife_lapse_late_warning_keeps_30_days() {
  $root = wsl_env();
  try {
    $m = wsl_member(); wsl_lapse($m); $now = now(); $w = $m['w'];
    db()->prepare('UPDATE mkt_workspaces SET lapsed_at = ?, lapse_warned_at = ? WHERE id = ?')->execute([$now - 210 * 86400, $now - 10 * 86400, $w]);
    assert_eq(0, mkt_ws_lapse_sweep($now)['deleted']); assert_eq('active', wsl_row($w)['status']);
    assert_eq(0, mkt_ws_lapse_sweep($now + 20 * 86400 - 1)['deleted']);
    assert_eq(1, mkt_ws_lapse_sweep($now + 20 * 86400)['deleted']); assert_eq('deleted', wsl_row($w)['status']);
  } finally { wsl_done($root); }
}
function test_wslife_lapse_ignores_blocked_and_revoked() {
  $root = wsl_env();
  try {
    $m = wsl_member(); $w = $m['w'];
    db()->prepare('UPDATE users SET blocked = 1 WHERE id = ?')->execute([$m['uid']]);
    assert_eq(['marked' => 0, 'cleared' => 0, 'warned' => 0, 'deleted' => 0], mkt_ws_lapse_sweep(now()), 'blocked');
    db()->prepare('UPDATE users SET blocked = 0 WHERE id = ?')->execute([$m['uid']]);
    db()->prepare("UPDATE subscriptions SET status = 'revoked' WHERE user_id = ?")->execute([$m['uid']]);
    assert_eq(['marked' => 0, 'cleared' => 0, 'warned' => 0, 'deleted' => 0], mkt_ws_lapse_sweep(now()), 'revoked');
    assert_eq(null, wsl_row($w)['lapsed_at']);
    // an existing clock is left alone too
    db()->prepare('UPDATE mkt_workspaces SET lapsed_at = 5 WHERE id = ?')->execute([$w]);
    assert_eq(0, mkt_ws_lapse_sweep(now())['cleared']); assert_eq(5, (int)wsl_row($w)['lapsed_at']);
  } finally { wsl_done($root); }
}
