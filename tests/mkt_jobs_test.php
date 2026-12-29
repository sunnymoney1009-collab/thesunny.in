<?php
function test_job_claim_order_and_run_at() {
  $GLOBALS['TS_NOW'] = 1000;
  $a = job_add('t1', ['n' => 1]);
  $future = job_add('t2', [], 5000);
  $b = job_add('t3', ['n' => 3]);
  $j = job_claim();
  assert_eq($a, (int)$j['id']);
  assert_eq('t1', $j['kind']);
  assert_eq(['n' => 1], $j['payload']);
  assert_eq('running', $j['status']);
  assert_eq($b, (int)job_claim()['id']);
  assert_true(job_claim() === null, 'future job must not be claimed');
  $GLOBALS['TS_NOW'] = 5000;
  assert_eq($future, (int)job_claim()['id']);
}
function test_job_fail_retries_then_fails_and_notifies_once() {
  $GLOBALS['TS_NOW'] = 1000;
  $id = job_add('work', ['x' => 1]);
  job_claim(); job_fail($id, 'e1');
  $r = mkt_db()->query("SELECT * FROM jobs WHERE id = $id")->fetch();
  assert_eq('queued', $r['status']); assert_eq(1060, (int)$r['run_at']); assert_eq(1, (int)$r['tries']);
  assert_true(job_claim() === null);
  $GLOBALS['TS_NOW'] = 1060; job_claim(); job_fail($id, 'e2');
  assert_eq(1060 + 120, (int)mkt_db()->query("SELECT run_at FROM jobs WHERE id = $id")->fetchColumn());
  $GLOBALS['TS_NOW'] = 1180; job_claim(); job_fail($id, 'e3');
  $r = mkt_db()->query("SELECT * FROM jobs WHERE id = $id")->fetch();
  assert_eq('failed', $r['status']); assert_eq(3, (int)$r['tries']); assert_eq('e3', $r['error']);
  $n = mkt_db()->query("SELECT * FROM jobs WHERE kind = 'notify_fail'")->fetchAll();
  assert_eq(1, count($n));
  assert_eq(['job_id' => $id, 'err' => 'e3'], json_decode($n[0]['payload_json'], true));
}
function test_notify_fail_failure_does_not_loop() {
  $GLOBALS['TS_NOW'] = 1000;
  $id = job_add('notify_fail', ['job_id' => 9, 'err' => 'x']);
  for ($i = 0; $i < 3; $i++) { $GLOBALS['TS_NOW'] += 1000; job_claim(); job_fail($id, 'smtp down'); }
  assert_eq('failed', mkt_db()->query("SELECT status FROM jobs WHERE id = $id")->fetchColumn());
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'notify_fail'")->fetchColumn());
}
function test_running_job_not_claimed_twice() {
  $GLOBALS['TS_NOW'] = 1000;
  job_add('once', []);
  assert_true(job_claim() !== null);
  assert_true(job_claim() === null);
}
function test_job_done_and_retry() {
  $GLOBALS['TS_NOW'] = 1000;
  $id = job_add('w', []);
  job_claim(); job_done($id);
  assert_eq('done', mkt_db()->query("SELECT status FROM jobs WHERE id = $id")->fetchColumn());
  $id2 = job_add('w2', []);
  for ($i = 0; $i < 3; $i++) { $GLOBALS['TS_NOW'] += 1000; job_claim(); job_fail($id2, 'e'); }
  job_retry($id2);
  $r = mkt_db()->query("SELECT * FROM jobs WHERE id = $id2")->fetch();
  assert_eq('queued', $r['status']); assert_eq(0, (int)$r['tries']);
}

function test_member_job_fail_queues_no_notify() {
  $m = mkt_test_member('jobfail@x.in'); $w = mkt_ws_create($m['id'], 'Acme'); mkt_ws_use($w);
  $GLOBALS['TS_NOW'] = 1000;
  $id = job_add('make_brief', ['mail_id' => 1]);
  for ($i = 0; $i < 3; $i++) { job_claim(); job_fail($id, 'boom'); $GLOBALS['TS_NOW'] += 1000; }
  assert_eq('failed', mkt_db()->query("SELECT status FROM jobs WHERE id = $id")->fetchColumn());
  assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'notify_fail'")->fetchColumn());
  mkt_ws_use(0);
}
