<?php
// One-time (2026-12-27): the live catalogue swaps the Tally Web demo for "Office & Branch PC Remote"
// (remote.thesunny.in = MeshCentral, its own login; no membership gate). Safe to run twice.
// Run inside the central container as www-data:
//   docker cp remote-swap.php thesunny-php:/tmp/ && docker exec -u www-data thesunny-php php /tmp/remote-swap.php
// - adds the pc-remote project (demo card, host remote.thesunny.in, sort 2) with the public text from seed_content()
// - deletes the tally-web project row; plans that listed it list pc-remote instead
// The remote-portal case study is not touched. Old usage rows for tally-web stay as history. Take a DB snapshot first.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require is_file('/var/www/api/lib/db.php') ? '/var/www/api/lib/db.php' : __DIR__ . '/../../api/lib/db.php';
$db = db();
$c = seed_content()['pc-remote'];
$db->exec('BEGIN IMMEDIATE');
try {
  $add = $db->prepare("INSERT OR IGNORE INTO projects (slug, title, kind, blurb, body, features_json, benefits_json, tech_json, faq_json, trial_eligible, host, published, sort, updated_at)
    VALUES ('pc-remote', 'Office & Branch PC Remote', 'demo', ?, ?, ?, ?, ?, ?, 1, 'remote.thesunny.in', 1, 2, ?)");
  $add->execute(['Reach office and branch PCs from any browser — each office or branch in its own remote group, two-factor login.', $c['body'],
    json_encode($c['features']), json_encode($c['benefits']), json_encode($c['tech']), json_encode($c['faq']), time()]);
  $added = $add->rowCount();
  $del = $db->exec("DELETE FROM projects WHERE slug = 'tally-web'");
  $plans = 0;
  foreach ($db->query('SELECT id, projects_json FROM plans')->fetchAll() as $p) {
    $list = json_decode((string)$p['projects_json'], true) ?: [];
    $new = array_values(array_unique(array_map(fn($s) => $s === 'tally-web' ? 'pc-remote' : $s, $list)));
    if ($new !== $list) { $db->prepare('UPDATE plans SET projects_json = ? WHERE id = ?')->execute([json_encode($new), $p['id']]); $plans++; }
  }
  if ($added || $del || $plans)
    $db->prepare("INSERT INTO audit_log (actor, action, target, ip, at) VALUES ('deploy', 'project_swap', 'tally-web -> pc-remote', '', ?)")->execute([time()]);
  $db->exec('COMMIT');
  echo "pc-remote added: $added; tally-web rows deleted: $del; plans changed: $plans\n";
} catch (Throwable $e) { $db->exec('ROLLBACK'); fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\n"); exit(1); }
