<?php
// Backup host script glue (run inside the php container):
//   php api/tools/tenant-report.php --pending-deletes     prints db names with a delete request, one per line
//   <json lines> | php api/tools/tenant-report.php        updates tenants: {"db":"t7_gst", "t7_hr" or "t7_tv","size_mb":1.2,"backup_at":1798200000} or {"db":"t7_gst","deleted":true}
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../boot.php';
if (in_array('--pending-deletes', $argv, true)) { foreach (tenants_pending_deletes() as $n) echo $n, "\n"; exit(0); }
$n = 0;
while (($line = fgets(STDIN)) !== false) {
  $j = json_decode(trim($line), true);
  if (is_array($j) && tenant_report_line($j)) $n++;
}
echo "updated $n\n";
