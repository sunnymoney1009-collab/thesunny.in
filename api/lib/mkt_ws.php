<?php
// Marketing workspace selection. Workspace 0 is the owner data at the original paths; w > 0 gets its own
// SQLite file, media folder, My Data folder and secrets key. Nothing falls back to workspace 0 silently.

function mkt_ws_use(int $w): void {
  if ($w < 0) throw new InvalidArgumentException('workspace id must be 0 or more');
  $cur = $GLOBALS['TS_MKT_WS'] ?? null;
  if ($cur !== $w) {
    // Workspace 0's PDO is parked while another workspace is selected and handed back on return, so the worker does not
    // reopen and migrate it every round. It is only handed back for the path it was opened on. Member PDOs are reopened.
    $path0 = getenv('TS_MKT_DB') ?: '/var/www/data/marketing.sqlite';
    if ($cur === 0 && !empty($GLOBALS['TS_MKT_PDO'])) $GLOBALS['TS_MKT_PDO0'] = ['path' => $path0, 'pdo' => $GLOBALS['TS_MKT_PDO']];
    unset($GLOBALS['TS_MKT_PDO']);
    if ($w === 0 && isset($GLOBALS['TS_MKT_PDO0'])) {
      if ($GLOBALS['TS_MKT_PDO0']['path'] === $path0) $GLOBALS['TS_MKT_PDO'] = $GLOBALS['TS_MKT_PDO0']['pdo'];
      unset($GLOBALS['TS_MKT_PDO0']);
    }
  }
  $GLOBALS['TS_MKT_WS'] = $w;
}

function mkt_ws_current(): int {
  if (!isset($GLOBALS['TS_MKT_WS'])) throw new RuntimeException('no marketing workspace selected');
  return (int)$GLOBALS['TS_MKT_WS'];
}

function mkt_ws_dir(): string { return rtrim(getenv('TS_MKT_WS_DIR') ?: '/var/www/data/mkt', '/\\'); }

function mkt_ws_db_path(): string {
  $w = mkt_ws_current();
  if ($w === 0) return getenv('TS_MKT_DB') ?: '/var/www/data/marketing.sqlite';
  $d = mkt_ws_dir();
  if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) throw new RuntimeException('marketing workspace folder is not available');
  return "$d/w$w.sqlite";
}

function mkt_ws_media_root(): string {
  $r = rtrim(getenv('TS_MKT_MEDIA') ?: '/var/www/mkt-media', '/\\');
  $w = mkt_ws_current();
  return $w === 0 ? $r : "$r/w$w";
}

function mkt_ws_media_url_base(): string {
  $w = mkt_ws_current();
  return $w === 0 ? MKT_MEDIA_URL : MKT_MEDIA_URL . "w$w/";
}

function mkt_ws_mydata_root(): string {
  $r = rtrim(getenv('TS_MKT_MYDATA') ?: '/var/www/data/mydata', '/\\');
  $w = mkt_ws_current();
  return $w === 0 ? $r : "$r/w$w";
}
