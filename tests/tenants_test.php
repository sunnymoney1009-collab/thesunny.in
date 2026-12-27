<?php
function mktenant(string $status = 'ready'): array {
  $u = mkuser(); $t = tenant_ensure((int)$u['id'], 'gst-bill');
  db()->prepare('UPDATE tenants SET status = ? WHERE id = ?')->execute([$status, $t['id']]); return [$u, tenant_ensure((int)$u['id'], 'gst-bill')];
}
function test_admin_tenants_lists_without_data() {
  admin_in(); [$u, $t] = mktenant('failed'); db()->prepare("UPDATE tenants SET error = 'boom', size_mb = 1.5 WHERE id = ?")->execute([$t['id']]);
  $r = call('route', 'GET', '/api/admin/tenants'); assert_eq(true, $r['ok']); assert_eq(1, count($r['tenants']));
  $x = $r['tenants'][0]; $keys = array_keys($x); sort($keys);
  assert_eq(['created_at', 'db_name', 'email', 'error', 'id', 'last_backup', 'project_slug', 'size_mb', 'status'], $keys);
  assert_eq($u['email'], $x['email']); assert_eq('boom', $x['error']); assert_eq($t['db_name'], $x['db_name']);
}
function test_admin_tenants_needs_admin() { assert_eq(401, call('route', 'GET', '/api/admin/tenants')['_status']); }
function test_tenant_delete_needs_exact_db_name() {
  admin_in(); [, $t] = mktenant();
  assert_eq(false, post_admin('tenant-delete', ['id' => $t['id'], 'confirm' => 'wrong'])['ok']);
  assert_eq(false, post_admin('tenant-delete', ['id' => $t['id'], 'confirm' => ''])['ok']);
  assert_eq('ready', tenant_ensure((int)$t['user_id'], 'gst-bill')['status']);
  $before = count(aud_rows());
  assert_eq(true, post_admin('tenant-delete', ['id' => $t['id'], 'confirm' => $t['db_name']])['ok']);
  assert_eq('delete_requested', tenant_ensure((int)$t['user_id'], 'gst-bill')['status']);
  $rows = aud_rows(); assert_eq($before + 1, count($rows)); assert_eq('tenant-delete', end($rows)[1]); assert_eq('id=' . $t['id'], end($rows)[2]);
}
function test_report_updates_size_backup_and_deleted() {
  [, $t] = mktenant(); $n = $t['db_name'];
  assert_eq(true, tenant_report_line(['db' => $n, 'size_mb' => 1.2, 'backup_at' => 1798200000]));
  $r = tenant_ensure((int)$t['user_id'], 'gst-bill'); assert_eq(1.2, (float)$r['size_mb']); assert_eq(1798200000, (int)$r['last_backup']);
  assert_eq(false, tenant_report_line(['db' => $n, 'deleted' => true]), 'ready tenant ignores deleted');
  assert_eq('ready', db()->query('SELECT status FROM tenants WHERE id = ' . (int)$t['id'])->fetchColumn());
  db()->prepare("UPDATE tenants SET status = 'delete_requested' WHERE id = ?")->execute([$t['id']]);
  assert_eq(true, tenant_report_line(['db' => $n, 'deleted' => true]));
  assert_eq('deleted', db()->query('SELECT status FROM tenants WHERE id = ' . (int)$t['id'])->fetchColumn());
}
function test_report_ignores_bad_names() {
  [, $t] = mktenant();
  foreach (['x', 't1_gst; DROP', 'T1_gst', 't1234567890_gst', "t{$t['id']}_gst\n", 't99_gst', ''] as $b) assert_eq(false, tenant_report_line(['db' => $b, 'size_mb' => 1]), "name '$b'");
  assert_eq(false, tenant_report_line(['size_mb' => 1])); assert_eq(false, tenant_report_line(['db' => ['a'], 'size_mb' => 1]));
  assert_eq(null, db()->query('SELECT size_mb FROM tenants')->fetchColumn());
}
function test_report_accepts_hr_db() {
  $u = mkuser(); $t = tenant_ensure((int)$u['id'], 'hrms'); $n = $t['db_name'];
  assert_true((bool)preg_match('/^t\d+_hr$/', $n), $n);
  assert_eq(true, tenant_report_line(['db' => $n, 'size_mb' => 2, 'backup_at' => 1798200000]));
  $r = tenant_ensure((int)$u['id'], 'hrms'); assert_eq(2.0, (float)$r['size_mb']); assert_eq(1798200000, (int)$r['last_backup']);
  assert_eq(false, tenant_report_line(['db' => $n . 'x', 'size_mb' => 9]));
  assert_eq(false, tenant_report_line(['db' => 't5_hrx', 'size_mb' => 9]));
  db()->prepare("UPDATE tenants SET status = 'delete_requested' WHERE id = ?")->execute([$t['id']]);
  assert_eq(true, tenant_report_line(['db' => $n, 'deleted' => true]));
}
function test_pending_deletes_lists_names() {
  [, $a] = mktenant('delete_requested'); mktenant('ready');
  assert_eq([$a['db_name']], tenants_pending_deletes());
}
function test_sso_open_after_deleted_reprovisions() {
  [$u] = sso_login(); $t = tenant_ensure((int)$u['id'], 'gst-bill');
  db()->prepare("UPDATE tenants SET status = 'deleted', error = 'x', size_mb = 3 WHERE id = ?")->execute([$t['id']]);
  assert_eq(true, sso_open($u, 'gst-bill', '')['ok']);
  $n = tenant_ensure((int)$u['id'], 'gst-bill'); assert_eq($t['id'], $n['id']); assert_eq('pending', $n['status']); assert_eq(null, $n['error']); assert_eq(null, $n['size_mb']);
}
