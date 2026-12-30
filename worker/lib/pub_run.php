<?php
// Worker side of a `publish` job: claim one publication row, call its publisher, map the outcome to row state,
// then send the summary / "now posted" mail when due. The publishers (pub_meta.php, pub_youtube.php) fit media themselves.
// Calls go through mkt_call so tests can fake the publishers.


// Row -> failed without touching tries and without queueing anything (the owner decides with Retry). A member publish
// job stopped for credits or the platform cap before it ran uses mkt_publish_stop instead (queued rows only).
function pub_stop(int $pub_id, string $note, string $err): void {
  pub_set($pub_id, 'failed', mb_substr(mkt_redact($note), 0, 500), mb_substr(mkt_redact($err), 0, 1000));
}

// Never throws: a publish job always ends done, because the row owns its retries (a re-run job could post twice).
// Returns true only when this very run posted the row (the member charge for publishing depends on it).
function pub_run(int $pub_id): bool {
  $posted = false;
  try {
    if (pub_quota_wait($pub_id)) return false;
    try { $row = pub_claim($pub_id); }
    catch (Throwable $e) { // a rolled-back claim never posted: try again later instead of stranding the queued row
      mkt_log("pub $pub_id: claim failed: " . mkt_err($e));
      try { job_add('publish', ['pub_id' => $pub_id], now() + 60); } catch (Throwable $e2) { mkt_log("pub $pub_id: could not re-queue: " . mkt_err($e2)); }
      return false;
    }
    if ($row === null) return false;
    $platform = pub_target_platform((string)$row['target']);
    // member: the platform review may have gone back to pending since approve; workspace 0 never checks the flag
    if (mkt_ws_current() > 0 && mkt_review_state($platform) !== 'approved') { pub_by_hand($pub_id, MKT_PUB_MEMBER_REVIEW); return false; }
    $conn = mkt_conn($platform);
    if (!$conn['connected']) { pub_skip($pub_id, MKT_PUB_NOT_CONNECTED); return false; }
    // Meta connected without an Instagram business account: waits (skipped, retryable) until Instagram is linked (spec section 8)
    if (str_starts_with((string)$row['target'], 'ig_') && (string)(($conn['ids'] ?? [])['ig_id'] ?? '') === '') { pub_skip($pub_id, MKT_PUB_NOT_CONNECTED . ' (Instagram)'); return false; }
    try {
      $r = mkt_call(str_starts_with((string)$row['target'], 'yt_') ? 'yt_publish' : 'meta_publish', $row);
    } catch (PubRateLimit $e) {
      pub_fail($pub_id, mkt_err($e), false, $e->retry_in); return false;
    } catch (PubAuthError $e) {
      $err = mkt_err($e);
      pub_stop($pub_id, '', $err);
      try { mkt_conn_note($platform, false, $err); } catch (Throwable $e2) { mkt_log("pub $pub_id: conn note failed: " . mkt_err($e2)); }
      pub_reconnect_once($platform, $err);
      return false;
    } catch (PubUnsupported $e) {
      pub_by_hand($pub_id, mkt_err($e)); return false;
    } catch (PubUncertain $e) {
      $err = mkt_err($e);
      pub_stop($pub_id, MKT_PUB_MAYBE . ': ' . $err, $err); return false; // never re-queued automatically
    } catch (MediaException $e) {
      $err = mkt_err($e);
      pub_stop($pub_id, $err, $err); return false; // the media is the problem, not the post: no try used
    } catch (Throwable $e) {
      pub_fail($pub_id, mkt_err($e)); return false;
    }
    // The post is live from here on: nothing below may re-queue the row.
    for ($i = 0; !$posted && $i < 2; $i++) {
      try { pub_done($pub_id, (string)($r['remote_id'] ?? ''), (string)($r['permalink'] ?? ''), (string)($r['note'] ?? '')); $posted = true; }
      catch (Throwable $e) { mkt_log("pub $pub_id: could not record the post (try " . ($i + 1) . '): ' . mkt_err($e)); }
    }
    if (!$posted) { // the post is live: tell the owner NOT to retry, and keep the ids if the row can still take them
      $link = (string)($r['permalink'] ?? ''); $rid = (string)($r['remote_id'] ?? '');
      $ref = $link !== '' ? "Link: $link" : "Post id: $rid";
      try { pub_stop($pub_id, MKT_PUB_SAVED_FAIL . ' ' . $ref, 'could not record the post'); } catch (Throwable $e) { mkt_log("pub $pub_id: could not flag the row: " . mkt_err($e)); }
      try { mkt_db()->prepare('UPDATE publications SET remote_id = ?, permalink = ? WHERE id = ?')->execute([$rid, $link, $pub_id]); } catch (Throwable $e) { /* best effort */ }
      return false;
    }
    try { mkt_conn_note($platform, true); } catch (Throwable $e) { mkt_log("pub $pub_id: conn note failed: " . mkt_err($e)); }
  } catch (Throwable $e) {
    mkt_log("pub $pub_id failed: " . mkt_err($e));
  } finally {
    try {
      $cid = (int)mkt_db()->query('SELECT campaign_id FROM publications WHERE id = ' . (int)$pub_id)->fetchColumn();
      if ($cid) pub_after($cid, $pub_id, $posted);
    } catch (Throwable $e) { mkt_log("pub $pub_id: summary mail failed: " . mkt_err($e)); }
  }
  return $posted;
}

// YouTube daily quota gate, run before the claim. True = the row must wait (note set, one job at the next Pacific midnight + 60 s).
// Rows that will not upload anyway (not queued, review pending for a member, not connected) never take quota.
// Units are not refunded when the upload later fails: Google counts the attempt too. A future-dated queued publish job
// counts as a job for pub_sweep_orphans (it only looks at status), so the sweep does not add a second one.
function pub_quota_wait(int $pub_id): bool {
  $row = mkt_row('SELECT b.status, b.target, p.files_json FROM publications b JOIN pieces p ON p.id = b.piece_id WHERE b.id = ?', [$pub_id]);
  if (!$row || $row['status'] !== 'queued' || !str_starts_with((string)$row['target'], 'yt_')) return false;
  if (pub_check($pub_id) !== null) return false; // the claim marks it skipped / leaves it
  $w = mkt_ws_current();
  if ($w > 0 && mkt_review_state('google') !== 'approved') return false; // the post-claim check sends it by hand
  if (!mkt_conn('google')['connected']) return false;
  $thumb = !empty(yt_files($row)['yt_thumb']);
  if (mkt_quota_take($w, MKT_YT_UPLOAD_UNITS + ($thumb ? MKT_YT_THUMB_UNITS : 0))) return false;
  mkt_db()->prepare("UPDATE publications SET note = ?, updated_at = ? WHERE id = ? AND status = 'queued'")->execute([MKT_YT_QUOTA_NOTE, now(), $pub_id]);
  job_add('publish', ['pub_id' => $pub_id], mkt_pt_next_midnight(now()) + 60);
  return true;
}

// One reconnect mail per platform per IST day; the day is stored only after the mail went out.
function pub_reconnect_once(string $platform, string $err): void {
  $day = mkt_ist_date('Y-m-d');
  if (mkt_setting("reconnect_mail:$platform") === $day) return;
  try { if (send_reconnect($platform, $err)) mkt_setting_set("reconnect_mail:$platform", $day); }
  catch (Throwable $e) { mkt_log("reconnect mail failed: " . mkt_err($e)); }
}

// $just_posted: this very run posted the row (null = derive from the row status).
function pub_after(int $campaign_id, int $pub_id, ?bool $just_posted = null): void {
  $c = mkt_row('SELECT publish_summary_at FROM campaigns WHERE id = ?', [$campaign_id]);
  if (!$c) return;
  if ($c['publish_summary_at'] === null) {
    if (pub_campaign_final($campaign_id)) send_publish_summary($campaign_id);
    return;
  }
  if ($just_posted ?? (mkt_row('SELECT status FROM publications WHERE id = ?', [$pub_id])['status'] ?? '') === 'posted') send_publish_late($pub_id);
}

// A queued row with no queued/running publish job would wait forever (deploy order, a failed claim re-queue, a lost job_add):
// give it one job. Only 'queued' rows are touched; every other status is owned by the claim / the owner. Returns the number of jobs added.
function pub_sweep_orphans(): int {
  $ids = mkt_db()->query("SELECT b.id FROM publications b WHERE b.status = 'queued' AND NOT EXISTS (
      SELECT 1 FROM jobs j WHERE j.kind = 'publish' AND j.status IN ('queued', 'running') AND json_extract(j.payload_json, '$.pub_id') = b.id)")->fetchAll(PDO::FETCH_COLUMN);
  $n = 0;
  foreach ($ids as $id) {
    try { job_add('publish', ['pub_id' => (int)$id]); $n++; }
    catch (Throwable $e) { mkt_log("pub $id: orphan sweep could not queue a job: " . mkt_err($e)); }
  }
  return $n;
}

// Worker loop hook: reaps rows stuck in 'posting', re-arms orphan queued rows (when $force, i.e. at worker start and then every 300 s),
// then sends the summary for any campaign that is now final without one.
function pub_sweep(bool $force = false): int {
  $n = pub_reap_stale();
  if ($force) { $o = pub_sweep_orphans(); if ($o) mkt_log("publish sweep: $o orphan queued row(s) re-armed"); }
  if (!$n && !$force) return 0;
  $ids = mkt_db()->query("SELECT c.id FROM campaigns c WHERE c.publish_summary_at IS NULL
    AND EXISTS (SELECT 1 FROM publications b WHERE b.campaign_id = c.id)
    AND NOT EXISTS (SELECT 1 FROM publications b WHERE b.campaign_id = c.id AND b.status NOT IN ('" . implode("','", MKT_PUB_TERMINAL) . "'))")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($ids as $cid) {
    $k = "summary_try_at:$cid"; // a mail that cannot be sent is retried at most hourly
    if (now() - (int)mkt_setting($k, '0') < 3600) continue;
    mkt_setting_set($k, (string)now());
    try { send_publish_summary((int)$cid); } catch (Throwable $e) { mkt_log("campaign $cid: summary mail failed: " . mkt_err($e)); }
  }
  return $n;
}
