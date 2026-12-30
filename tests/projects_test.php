<?php
function test_migration_keeps_rows_and_slugs() { // old-shape table → migrate → same slugs, titles, host; kind 'saas' now insertable
  $db = old_shape_db_with_rows(); migrate($db); seed($db);
  assert_eq(['endosmart-erp','gst-bill','hrms','mail-migration','marketing-agent','remote-portal','tally-backup','tally-web','tview'], $db->query('SELECT slug FROM projects ORDER BY slug')->fetchAll(PDO::FETCH_COLUMN));
  assert_eq('bill.thesunny.in', project_get('gst-bill')['host']);
  assert_eq('GST Bill', project_get('gst-bill')['title']);
  assert_eq([1,1,1,1,1,0,0,0,1], array_map('intval', $db->query('SELECT trial_eligible FROM projects ORDER BY sort')->fetchAll(PDO::FETCH_COLUMN)));
  assert_eq('GST Bill', $db->query("SELECT title FROM projects WHERE slug='gst-bill'")->fetchColumn());
  $db->exec("UPDATE projects SET kind='saas' WHERE slug='gst-bill'"); assert_eq('saas', project_get('gst-bill')['kind']);
}
function test_seed_fills_content() { $p = project_get('gst-bill'); assert_true(count($p['features']) >= 4); assert_true(count($p['tech']) >= 3); assert_eq(1, $p['trial_eligible']); }
function test_demo_projects_carry_their_case_text() { assert_true(str_contains(project_get('tview')['case']['text'], 'Windows agent')); assert_eq(null, project_get('receivables')); }
function test_save_creates_and_updates() { assert_eq(true, project_save(base_in(['slug'=>'inventory','title'=>'Inventory','kind'=>'soon']))['ok']); assert_eq('soon', project_get('inventory', true)['kind']); }
function test_save_rejects_bad_slug() { assert_eq(false, project_save(base_in(['slug'=>'../x']))['ok']); assert_eq(false, project_save(base_in(['slug'=>'A']))['ok']); }
function test_save_rejects_bad_video_url() { assert_eq(false, project_save(base_in(['video_url'=>'https://evil.com/watch?v=abcdefghijk']))['ok']); assert_eq(false, project_save(base_in(['video_url'=>'javascript:alert(1)']))['ok']); }
function test_save_parses_faq_lines() { project_save(base_in(['faq'=>"Is it free? :: Yes, 90 days."])); assert_eq([['q'=>'Is it free?','a'=>'Yes, 90 days.']], project_get('gst-bill')['faq']); }
function test_youtube_id_forms() { foreach (['https://youtu.be/dQw4w9WgXcQ','https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=3','https://www.youtube.com/embed/dQw4w9WgXcQ'] as $u) assert_eq('dQw4w9WgXcQ', youtube_id($u)); assert_eq(null, youtube_id('https://youtube.com.evil.io/watch?v=dQw4w9WgXcQ')); }
function test_unpublished_hidden_from_public() { project_save(base_in(['slug'=>'draft-x','title'=>'Draft','kind'=>'soon','published'=>0])); assert_eq(null, project_get('draft-x')); assert_true(!in_array('draft-x', array_column(projects_public(), 'slug'), true)); }
function test_save_validates_limits() {
  assert_eq(false, project_save(base_in(['title'=>'x']))['ok']);
  assert_eq(false, project_save(base_in(['kind'=>'bogus']))['ok']);
  assert_eq(false, project_save(base_in(['features'=>implode("\n", range(1, 21))]))['ok']);
  assert_eq(false, project_save(base_in(['docs_url'=>'http://x.com/']))['ok']);
  assert_eq(false, project_save(base_in(['host'=>'bad host']))['ok']);
  assert_eq(true, project_save(base_in(['host'=>'', 'docs_url'=>'https://docs.example.com/a']))['ok']);
}
function test_save_keeps_logo_and_screenshots() {
  db()->exec("UPDATE projects SET logo='l.webp', screenshots_json='[\"a.webp\"]' WHERE slug='gst-bill'");
  project_save(base_in(['title'=>'GST Bill 2']));
  $p = project_get('gst-bill'); assert_eq('l.webp', $p['logo']); assert_eq(['a.webp'], $p['screenshots']); assert_eq('GST Bill 2', $p['title']);
}
function test_saas_kind_still_allowed_for_trial_member() {
  $id = (int)(function () { db()->prepare('INSERT INTO users (name,email,pass_hash,verified_at,trial_ends,created_at) VALUES (?,?,?,?,?,?)')->execute(['T','t@x.com','h',now(),now()+86400,now()]); return db()->lastInsertId(); })();
  $row = db()->query("SELECT * FROM users WHERE id=$id")->fetch();
  db()->exec("UPDATE projects SET kind='saas' WHERE slug='gst-bill'");
  assert_true(allowed($row, 'gst-bill'));
}
function test_save_rejects_broken_faq_line() { $r = project_save(base_in(['faq'=>"A :: b\nbroken line"])); assert_eq(false, $r['ok']); assert_true(str_contains($r['msg'], 'line 2')); }
function test_save_rejects_bad_hostnames() { foreach (['a..b.com', '..com', '-a.com', 'a b.com'] as $h) assert_eq(false, project_save(base_in(['host'=>$h]))['ok'], $h); assert_eq(true, project_save(base_in(['host'=>'bill.thesunny.in']))['ok']); }
function test_migration_moves_image_to_logo() {
  $db = old_shape_db_with_rows(); $db->exec("UPDATE projects SET image='/img/x.png' WHERE slug='hrms'"); migrate($db);
  assert_eq('/img/x.png', project_get('hrms')['logo']);
}
function test_owner_edits_survive_later_boots() {
  project_save(base_in(['features'=>'', 'body'=>'Owner text']));
  migrate(db()); seed(db());
  $p = project_get('gst-bill'); assert_eq('Owner text', $p['body']); assert_eq([], $p['features']); assert_eq(['PHP','MySQL','JavaScript'], $p['tech']);
}
function test_migrate_twice_on_old_shape_is_safe() {
  $db = old_shape_db_with_rows(); migrate($db); migrate($db); seed($db);
  assert_eq(9, (int)$db->query('SELECT COUNT(*) FROM projects')->fetchColumn());
  assert_true(!$db->inTransaction(), 'transaction left open');
}
function test_failed_migration_rolls_back_and_leaves_no_open_transaction() {
  $db = old_shape_db_with_rows();
  $db->exec('CREATE VIEW projects_new AS SELECT 1 AS x'); // DROP TABLE projects_new will throw after BEGIN IMMEDIATE
  $threw = false;
  try { migrate_projects($db); } catch (Throwable $e) { $threw = true; }
  assert_true($threw, 'migration should have failed');
  $db->exec('BEGIN IMMEDIATE'); $db->exec('ROLLBACK'); // throws if a transaction was left open
  assert_eq(8, (int)$db->query('SELECT COUNT(*) FROM projects')->fetchColumn());
  assert_true(in_array('image', array_column($db->query('PRAGMA table_info(projects)')->fetchAll(), 'name'), true), 'old table intact');
}
