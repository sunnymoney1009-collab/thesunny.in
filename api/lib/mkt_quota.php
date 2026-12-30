<?php
// Shared YouTube Data API daily quota. Google resets the budget at midnight Pacific time, so usage is counted per
// Pacific day in the central app DB (one row per day and workspace). Workspace 0 (the owner) keeps a reserved share.

const MKT_YT_UPLOAD_UNITS = 1600;
const MKT_YT_THUMB_UNITS = 50;
const MKT_YT_QUOTA_NOTE = 'YouTube daily limit, retries after 13:30 IST';

function mkt_pt_day(int $t): string {
  return (new DateTime('@' . $t))->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('Y-m-d');
}

// Unix time of the next Los Angeles midnight after $t (DST-safe: the calendar day is advanced, not 86400 s).
function mkt_pt_next_midnight(int $t): int {
  return (new DateTime('@' . $t))->setTimezone(new DateTimeZone('America/Los_Angeles'))->modify('tomorrow')->getTimestamp();
}

// Takes $units for workspace $w from today's Pacific-day budget in one immediate transaction. False = nothing changed.
function mkt_quota_take(int $w, int $units): bool {
  $budget = (int)mkt_platform_setting('mkt_yt_units_day', '10000');
  $reserve = (int)mkt_platform_setting('mkt_yt_owner_share', '3') * (MKT_YT_UPLOAD_UNITS + MKT_YT_THUMB_UNITS);
  $perDay = 0;
  if ($w > 0) { $uid = mkt_ws_user($w); $perDay = $uid === null ? 0 : (int)mkt_user_limits($uid)['mkt_yt_per_day']; }
  $day = mkt_pt_day(now());
  return (bool)mkt_credit_tx(function () use ($w, $units, $budget, $reserve, $perDay, $day) {
    $st = db()->prepare('SELECT w, units, uploads FROM mkt_quota WHERE day_pt = ?'); $st->execute([$day]);
    $total = 0; $own = ['units' => 0, 'uploads' => 0]; $ws0 = 0;
    foreach ($st->fetchAll() as $r) {
      $total += (int)$r['units'];
      if ((int)$r['w'] === 0) $ws0 = (int)$r['units'];
      if ((int)$r['w'] === $w) $own = ['units' => (int)$r['units'], 'uploads' => (int)$r['uploads']];
    }
    $limit = $w === 0 ? $budget : $budget - max(0, $reserve - $ws0);
    if ($total + $units > $limit) return false;
    if ($w > 0 && $perDay > 0 && $own['uploads'] >= $perDay) return false;
    db()->prepare('INSERT INTO mkt_quota (day_pt, w, units, uploads) VALUES (?,?,?,1) ON CONFLICT (day_pt, w) DO UPDATE SET units = units + excluded.units, uploads = uploads + 1')
      ->execute([$day, $w, $units]);
    return true;
  });
}
