<?php
function test_seed_has_two_plans() {
  $rows = db()->query('SELECT name, price_paise, days FROM plans ORDER BY sort')->fetchAll(PDO::FETCH_NUM);
  assert_eq([['Monthly', 49900, 30], ['Yearly', 499900, 365], ['Free/trial', 0, 30]], $rows);
}
function test_seed_projects() {
  $slugs = fn($k) => db()->query("SELECT slug FROM projects WHERE kind='$k' ORDER BY sort")->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(['gst-bill', 'pc-remote', 'hrms', 'endosmart-erp', 'tview'], $slugs('demo'));
  assert_eq(['remote-portal', 'tally-backup', 'mail-migration'], $slugs('case'));
  assert_eq(0, (int)db()->query("SELECT COUNT(*) FROM projects WHERE slug = 'tally-web'")->fetchColumn(), 'Tally Web is gone');
  $titles = implode('|', db()->query('SELECT title || blurb FROM projects')->fetchAll(PDO::FETCH_COLUMN));
  assert_true(!preg_match('/MarketLens|PDF|Samanvay/i', $titles), 'excluded project present');
}
function test_demo_hosts() {
  $h = db()->query("SELECT slug, host FROM projects WHERE kind='demo' ORDER BY sort")->fetchAll(PDO::FETCH_KEY_PAIR);
  assert_eq(['gst-bill' => 'bill.thesunny.in', 'pc-remote' => 'remote.thesunny.in', 'hrms' => 'hrms.thesunny.in', 'endosmart-erp' => 'erp.thesunny.in', 'tview' => 'tview.thesunny.in'], $h);
}
function test_trial_days_setting() { assert_eq('90', setting('trial_days')); }
function test_migrate_twice_is_safe() {
  migrate(db()); seed(db());
  assert_eq(3, (int)db()->query('SELECT COUNT(*) FROM plans')->fetchColumn());
}

// F6: a concurrent migrate adds the column between our check and our ALTER: tolerated; other errors still throw.
class RacingPdo extends PDO {
  public bool $raced = false;
  public function exec(string $statement): int|false {
    if (!$this->raced && str_starts_with($statement, 'ALTER TABLE')) { $this->raced = true; parent::exec($statement); } // the other process wins
    return parent::exec($statement);
  }
}
function test_add_column_once_tolerates_concurrent_add() {
  $db = new RacingPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $db->exec('CREATE TABLE t (a INTEGER)');
  add_column_once($db, 't', 'b', 'TEXT');
  assert_true($db->raced, 'race simulated');
  assert_eq(['a', 'b'], array_column($db->query('PRAGMA table_info(t)')->fetchAll(), 'name'));
  $threw = false; try { add_column_once($db, 'missing', 'b', 'TEXT'); } catch (PDOException $e) { $threw = true; }
  assert_true($threw, 'other errors rethrown');
}
