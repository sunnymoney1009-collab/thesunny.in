<?php
// Publication rows (one per piece and target): created on approve, state rules for claim/skip/fail/retry/cancel.
// No social API call lives here; the worker publishers throw the exceptions below and call these state functions.

class PubRateLimit extends RuntimeException { public function __construct(string $msg, public int $retry_in = 3600) { parent::__construct($msg); } }
class PubAuthError extends RuntimeException {}
class PubUnsupported extends RuntimeException {}
class MediaException extends RuntimeException {}
// The final posting call failed in a way that does not say whether the post went live (timeout, 5xx, non-JSON reply): never auto-retry.
class PubUncertain extends RuntimeException {}

const MKT_PUB_TARGETS = ['ig_post' => 'ig_image', 'ig_carousel' => 'ig_carousel', 'ig_reel' => 'ig_reel', 'ig_story' => 'ig_story',
  'fb_post' => 'fb_photo', 'fb_reel' => 'fb_reel', 'fb_story' => 'fb_story', 'yt_short' => 'yt_upload', 'yt_video' => 'yt_upload'];
const MKT_PUB_MAX_TRIES = 3;
// Note of a row whose post is live but whose result could not be saved: the owner must NOT press Retry.
const MKT_PUB_SAVED_FAIL = 'Posted, but the status could not be saved: do NOT Retry.';
// Note of a failed row whose final call did not say whether the post went live: the UI asks before Retry.
const MKT_PUB_MAYBE = 'May have posted: check the account, then Retry';
const MKT_PUB_INTERRUPTED = 'Interrupted while posting: check the account, then Retry';
const MKT_PUB_YT_PRIVATE = "YouTube kept this private until Google's audit; publish it in YouTube Studio";
// Note of a skipped row whose platform was not connected when it came up: Retry is allowed once the account is connected.
// The Instagram form (Meta connected, no Instagram business account linked) adds a suffix.
const MKT_PUB_NOT_CONNECTED = 'not connected';
// Note of a member row whose platform review is still pending (at approve or at run time): it is posted by hand.
const MKT_PUB_MEMBER_REVIEW = 'Post by hand: posting to your own accounts opens after platform approval';
const MKT_PUB_MEMBER_HAND = MKT_PUB_MEMBER_REVIEW; // M4 name, kept as an alias
// Note of a member row whose publish job was stopped for credits: failed, retryable, never re-armed by the orphan sweep.
const MKT_PUB_NO_CREDITS_NOTE = 'Out of credits: buy credits, then press Retry';
const MKT_PUB_TERMINAL = ['posted', 'failed', 'skipped', 'cancelled', 'by_hand'];

function pub_note_not_connected(string $note): bool {
  return $note === MKT_PUB_NOT_CONNECTED || $note === MKT_PUB_NOT_CONNECTED . ' (Instagram)';
}

function pub_target_platform(string $target): string { return str_starts_with($target, 'yt_') ? 'google' : 'meta'; }

// Runs inside act_do's open transaction (same PDO): no BEGIN here. Returns the number of queued rows.
function pub_enqueue(int $version_id): int {
  $db = mkt_db(); $t = now();
  $v = mkt_row('SELECT campaign_id FROM versions WHERE id = ?', [$version_id]);
  if (!$v) throw new RuntimeException('pub_enqueue: unknown version');
  $cid = (int)$v['campaign_id'];
  $pieces = $db->prepare('SELECT id, format FROM pieces WHERE version_id = ? ORDER BY id');
  $pieces->execute([$version_id]);
  $ins = $db->prepare('INSERT OR IGNORE INTO publications (piece_id, version_id, campaign_id, target, status, note, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)');
  $queued = 0;
  $member = mkt_ws_current() > 0;
  foreach ($pieces->fetchAll() as $p) {
    $map = MKT_PUB_TARGETS[$p['format']] ?? null;
    if ($map === null) { // unmapped formats keep a stable target so the unique key still guards a second approve
      $ins->execute([$p['id'], $version_id, $cid, (string)$p['format'], 'by_hand', 'Post by hand: no API for this format', $t, $t]);
      continue;
    }
    if ($member && mkt_review_state(pub_target_platform($map)) !== 'approved') { // member posting waits for the platform review
      $ins->execute([$p['id'], $version_id, $cid, $map, 'by_hand', MKT_PUB_MEMBER_REVIEW, $t, $t]);
      continue;
    }
    $ins->execute([$p['id'], $version_id, $cid, $map, 'queued', null, $t, $t]);
    if ($ins->rowCount() === 1) { job_add('publish', ['pub_id' => (int)$db->lastInsertId()]); $queued++; }
  }
  return $queued;
}

// null when the row may post, else the reason it must not.
function pub_check(int $pub_id): ?string {
  $r = mkt_row('SELECT b.status AS pstatus, v.status AS vstatus, v.n, c.status AS cstatus, c.current_version
    FROM publications b JOIN versions v ON v.id = b.version_id JOIN campaigns c ON c.id = b.campaign_id WHERE b.id = ?', [$pub_id]);
  if (!$r) return 'cancelled';
  if ($r['pstatus'] === 'posted') return 'already posted';
  if ($r['pstatus'] === 'cancelled') return 'cancelled';
  if ((int)$r['n'] !== (int)$r['current_version']) return 'version not current';
  if ($r['vstatus'] !== 'approved') return 'version not approved';
  if ($r['cstatus'] === 'rejected') return 'campaign rejected';
  if ($r['cstatus'] === 'cancelled') return 'campaign cancelled';
  return null;
}

function pub_set(int $pub_id, string $status, string $note = '', ?string $err = null): void {
  mkt_db()->prepare("UPDATE publications SET status = ?, note = ?, error = COALESCE(?, error), updated_at = ? WHERE id = ? AND status NOT IN ('posted','cancelled')")
    ->execute([$status, $note === '' ? null : $note, $err, now(), $pub_id]);
}

// Atomically takes a queued row for posting. Returns null when the row must not post (and marks it skipped if it should).
function pub_claim(int $pub_id): ?array {
  pub_reap_stale();
  $db = mkt_db();
  $db->exec('BEGIN IMMEDIATE');
  try {
    $reason = pub_check($pub_id);
    $row = mkt_row('SELECT status FROM publications WHERE id = ?', [$pub_id]);
    $out = null;
    if (!$row) { /* gone */ }
    elseif ($reason !== null) {
      if (!in_array($reason, ['already posted', 'cancelled'], true) && in_array($row['status'], ['queued', 'failed', 'posting'], true)) pub_set($pub_id, 'skipped', $reason);
    } elseif ($row['status'] === 'queued') { // only queued rows post: failed rows come back through pub_retry or pub_fail (both set queued)
      pub_set($pub_id, 'posting', '');
      $out = mkt_row('SELECT b.*, p.format, p.caption, p.hashtags, p.cta, p.files_json, p.script_json, c.media_key, c.name
        FROM publications b JOIN pieces p ON p.id = b.piece_id JOIN campaigns c ON c.id = b.campaign_id WHERE b.id = ?', [$pub_id]);
    }
    $db->exec('COMMIT');
    return $out;
  } catch (Throwable $e) { if ($db->inTransaction()) $db->exec('ROLLBACK'); throw $e; }
}

function pub_done(int $pub_id, string $remote_id, string $permalink, string $note = ''): void {
  $t = now();
  mkt_db()->prepare("UPDATE publications SET status = 'posted', remote_id = ?, permalink = ?, note = ?, error = NULL, posted_at = ?, updated_at = ? WHERE id = ? AND status NOT IN ('posted','cancelled')")
    ->execute([$remote_id, $permalink, $note === '' ? null : $note, $t, $t, $pub_id]);
}

// Returns the new status: 'queued' (will retry) or 'failed'.
function pub_fail(int $pub_id, string $err, bool $count_try = true, int $retry_in = 0): string {
  $db = mkt_db(); $t = now();
  $r = mkt_row('SELECT tries, status FROM publications WHERE id = ?', [$pub_id]);
  if (!$r) return 'failed';
  if (in_array($r['status'], ['posted', 'cancelled'], true)) return $r['status'];
  $tries = (int)$r['tries'] + ($count_try ? 1 : 0);
  $err = mb_substr(mkt_redact($err), 0, 1000);
  if ($tries < MKT_PUB_MAX_TRIES || !$count_try) {
    $db->prepare("UPDATE publications SET status = 'queued', tries = ?, error = ?, updated_at = ? WHERE id = ?")->execute([$tries, $err, $t, $pub_id]);
    job_add('publish', ['pub_id' => $pub_id], $t + ($retry_in ?: 60 * max(1, $tries)));
    return 'queued';
  }
  $db->prepare("UPDATE publications SET status = 'failed', tries = ?, error = ?, updated_at = ? WHERE id = ?")->execute([$tries, $err, $t, $pub_id]);
  return 'failed';
}

function pub_by_hand(int $pub_id, string $reason): void { pub_set($pub_id, 'by_hand', mb_substr(mkt_redact($reason), 0, 500)); }
function pub_skip(int $pub_id, string $reason): void { pub_set($pub_id, 'skipped', mb_substr(mkt_redact($reason), 0, 500)); }

// Atomic status flip: only when the row is currently $from.
function pub_flip(int $pub_id, string $from, string $to, string $extra = ''): bool {
  $st = mkt_db()->prepare("UPDATE publications SET status = ?, updated_at = ? $extra WHERE id = ? AND status = ?");
  $st->execute([$to, now(), $pub_id, $from]);
  return $st->rowCount() === 1;
}

function pub_cancel(int $pub_id): array {
  if (!pub_flip($pub_id, 'queued', 'cancelled')) return ['ok' => false, 'msg' => 'Only a waiting post can be cancelled.'];
  return ['ok' => true, 'msg' => 'Cancelled.'];
}

function pub_retry(int $pub_id): array {
  return mkt_tx(function () use ($pub_id) {
    $r = mkt_row('SELECT status, note FROM publications WHERE id = ?', [$pub_id]);
    if (!$r) return ['ok' => false, 'msg' => 'Post not found.'];
    // the post is live: a retry would post it a second time
    if (str_starts_with((string)$r['note'], MKT_PUB_SAVED_FAIL)) return ['ok' => false, 'msg' => 'This post is already live and only its status could not be saved. Retry is refused so it is not posted twice.'];
    // a skipped "not connected" row only waited for the account; any other skip (version not current, campaign rejected...) stays final
    $from = ((string)$r['status'] === 'skipped' && pub_note_not_connected((string)$r['note'])) ? 'skipped' : 'failed';
    if (!pub_flip($pub_id, $from, 'queued', ', tries = 0, note = NULL, error = NULL')) return ['ok' => false, 'msg' => 'Only a failed post, or one skipped because the account was not connected, can be retried.'];
    job_add('publish', ['pub_id' => $pub_id]);
    return ['ok' => true, 'msg' => 'Queued again.'];
  });
}

function pub_campaign_final(int $campaign_id): bool {
  $in = "'" . implode("','", MKT_PUB_TERMINAL) . "'";
  $n = (int)mkt_db()->query("SELECT COUNT(*) FROM publications WHERE campaign_id = " . (int)$campaign_id . " AND status NOT IN ($in)")->fetchColumn();
  $any = (int)mkt_db()->query('SELECT COUNT(*) FROM publications WHERE campaign_id = ' . (int)$campaign_id)->fetchColumn();
  return $any > 0 && $n === 0;
}

// Publish state of a campaign from the statuses of its rows: 'posting' while any row is queued/posting; 'posted' when every row is posted or
// by_hand; 'partly posted' when everything is final but a row is failed or skipped; null when there are no rows (cancelled rows are ignored).
function mkt_publish_status(array $statuses): ?string {
  $st = array_values(array_filter($statuses, fn($x) => $x !== 'cancelled'));
  if (!$st) return null;
  if (array_intersect($st, ['queued', 'posting'])) return 'posting';
  if (array_intersect($st, ['failed', 'skipped'])) return 'partly posted';
  return 'posted';
}

function pub_rows(int $campaign_id): array {
  $st = mkt_db()->prepare('SELECT b.id, b.piece_id, b.version_id, b.campaign_id, b.target, b.status, b.tries, b.remote_id, b.permalink, b.note, b.error, b.posted_at, b.updated_at, b.likes, b.comments, b.views, b.reach, p.format FROM publications b JOIN pieces p ON p.id = b.piece_id WHERE b.campaign_id = ? ORDER BY b.id');
  $st->execute([$campaign_id]);
  return $st->fetchAll();
}

// A row stuck in 'posting' (worker crash) is never re-posted automatically: FB and YT have no remote dedupe check.
// It becomes 'failed' (no try counted) so the owner can check the account and press Retry. The last status change
// (updated_at, set when the row was claimed) is the claim time.
// A row that already holds a remote_id is live: it becomes failed with the "do NOT Retry" note and the post id, never "Interrupted".
function pub_reap_stale(int $older_than = 900): int {
  $db = mkt_db();
  $st = $db->prepare("UPDATE publications SET status = 'failed', note = ?, updated_at = ? WHERE status = 'posting' AND updated_at < ? AND COALESCE(remote_id, '') = ''");
  $st->execute([MKT_PUB_INTERRUPTED, now(), now() - $older_than]);
  $n = $st->rowCount();
  $live = $db->prepare("SELECT id, remote_id, permalink FROM publications WHERE status = 'posting' AND updated_at < ? AND COALESCE(remote_id, '') <> ''");
  $live->execute([now() - $older_than]);
  foreach ($live->fetchAll() as $r) {
    $ref = (string)$r['permalink'] !== '' ? 'Link: ' . $r['permalink'] : 'Post id: ' . $r['remote_id'];
    $n += pub_flip((int)$r['id'], 'posting', 'failed', ", note = " . $db->quote(mb_substr(MKT_PUB_SAVED_FAIL . ' ' . $ref, 0, 500))) ? 1 : 0;
  }
  return $n;
}
