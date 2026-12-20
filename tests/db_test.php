<?php
function test_seed_has_two_plans() {
  $rows = db()->query('SELECT name, price_paise, days FROM plans ORDER BY sort')->fetchAll(PDO::FETCH_NUM);
  assert_eq([['Monthly', 49900, 30], ['Yearly', 499900, 365]], $rows);
}
function test_seed_projects() {
  $slugs = fn($k) => db()->query("SELECT slug FROM projects WHERE kind='$k' ORDER BY sort")->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(['gst-bill', 'tally-web', 'hrms', 'endosmart-erp', 'tview'], $slugs('demo'));
  assert_eq(['remote-portal', 'tally-backup', 'mail-migration'], $slugs('case'));
  $titles = implode('|', db()->query('SELECT title || blurb FROM projects')->fetchAll(PDO::FETCH_COLUMN));
  assert_true(!preg_match('/MarketLens|PDF|Samanvay/i', $titles), 'excluded project present');
}
function test_demo_hosts() {
  $h = db()->query("SELECT slug, host FROM projects WHERE kind='demo' ORDER BY sort")->fetchAll(PDO::FETCH_KEY_PAIR);
  assert_eq(['gst-bill' => 'bill.thesunny.in', 'tally-web' => 'tally.thesunny.in', 'hrms' => 'hrms.thesunny.in', 'endosmart-erp' => 'erp.thesunny.in', 'tview' => 'tview.thesunny.in'], $h);
}
function test_trial_days_setting() { assert_eq('90', setting('trial_days')); }
function test_migrate_twice_is_safe() {
  migrate(db()); seed(db());
  assert_eq(2, (int)db()->query('SELECT COUNT(*) FROM plans')->fetchColumn());
}
