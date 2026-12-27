<?php
function ai_fake_install(?array &$calls = null): void {
  $calls = [];
  $GLOBALS['MKT_AI_FAKE'] = function (string $kind, array $args) use (&$calls) {
    $calls[] = [$kind, $args];
    return match ($kind) {
      'json' => ['data' => ['hello' => 'world'], 'provider' => 'fake', 'model' => 'fake-m', 'in' => 1000, 'out' => 500, 'usd' => 0.014],
      'image' => ['bytes' => 'PNGDATA', 'provider' => 'fake', 'model' => 'fake-i', 'usd' => 0.04],
      'voice' => ['bytes' => 'WAVDATA', 'ext' => 'wav', 'provider' => 'fake', 'model' => 'fake-v', 'usd' => 0.01],
    };
  };
}
function test_ai_fake_used_and_logged() {
  $GLOBALS['TS_NOW'] = 1000; $calls = [];
  ai_fake_install($calls);
  assert_eq(['hello' => 'world'], ai_json('plan', 'sys', 'prompt', ['type' => 'object'], 7));
  assert_eq('PNGDATA', ai_image('a bg', '1024x1024', 7));
  assert_eq('WAVDATA', ai_voice('namaste', 'hi', 7));
  assert_eq('wav', ai_voice_ext());
  assert_eq(['json', 'image', 'voice'], array_column($calls, 0));
  $rows = mkt_db()->query('SELECT * FROM ai_calls ORDER BY id')->fetchAll();
  assert_eq(3, count($rows));
  assert_eq('plan', $rows[0]['task']); assert_eq('fake', $rows[0]['provider']); assert_eq(1500, (int)$rows[0]['tokens']);
  assert_eq(7, (int)$rows[0]['campaign_id']); assert_eq(1, (int)$rows[0]['ok']); assert_eq(1000, (int)$rows[0]['at']);
  assert_true(abs((float)$rows[0]['cost'] - 0.014) < 1e-9);
  assert_eq('image', $rows[1]['task']); assert_eq('voice', $rows[2]['task']);
  unset($GLOBALS['MKT_AI_FAKE']);
}
function test_budget_blocks_when_spent() {
  $GLOBALS['TS_NOW'] = 1000;
  ai_fake_install($calls);
  ai_cost_log('x', 'fake', 'm', 0, 0, 35.0, true);
  assert_true(abs(budget_left_usd() - 0.294117647) < 1e-3, 'left ' . budget_left_usd());
  $threw = false;
  try { ai_json('plan', 's', 'p', []); } catch (BudgetException $e) { $threw = true; }
  assert_true($threw, 'BudgetException expected');
  assert_eq(0, count($calls), 'provider must not be called');
  mkt_setting_set('budget_inr_month', '6000');
  assert_eq('{"hello":"world"}', json_encode(ai_json('plan', 's', 'p', [])));
  unset($GLOBALS['MKT_AI_FAKE']);
}
function test_budget_counts_only_this_ist_month() {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-02-10 12:00:00');
  ai_cost_log('old', 'fake', 'm', 0, 0, 34.0, true, '', null);
  assert_true(budget_left_usd() < 1.5);
  $GLOBALS['TS_NOW'] = strtotime('2027-03-01 00:30:00 Asia/Kolkata');
  assert_true(abs(budget_left_usd() - 3000 / 85) < 1e-6, 'new month starts fresh');
  // 2027-02-28 19:00 UTC is already 1 March IST
  $GLOBALS['TS_NOW'] = strtotime('2027-02-28 19:00:00 UTC');
  assert_true(abs(budget_left_usd() - 3000 / 85) < 1e-6, 'IST boundary');
}
function test_budget_check_estimate_and_failed_calls_logged() {
  $GLOBALS['TS_NOW'] = 1000;
  ai_cost_log('x', 'fake', 'm', 0, 0, 35.2, true);
  $threw = false;
  try { budget_check(0.30); } catch (BudgetException $e) { $threw = true; }
  assert_true($threw);
  budget_check(0.05);
  $GLOBALS['MKT_AI_FAKE'] = fn($k, $a) => throw new RuntimeException('boom');
  mkt_setting_set('budget_inr_month', '9000');
  $t = false;
  try { ai_image('p', '1024x1024', 3); } catch (RuntimeException $e) { $t = $e->getMessage() === 'boom'; }
  assert_true($t, 'rethrown');
  $r = mkt_db()->query("SELECT * FROM ai_calls WHERE task = 'image'")->fetch();
  assert_eq(0, (int)$r['ok']); assert_eq('boom', $r['error']); assert_eq(3, (int)$r['campaign_id']);
  unset($GLOBALS['MKT_AI_FAKE']);
}
function test_ai_web_side_refuses_real_ai() {
  unset($GLOBALS['MKT_AI_FAKE']);
  $t = false;
  try { ai_json('plan', 's', 'p', []); } catch (RuntimeException $e) { $t = $e->getMessage() === 'AI runs in the worker only'; }
  assert_true($t);
}
function test_budget_billed_failed_call_costs_budget() {
  $GLOBALS['TS_NOW'] = 1000;
  $before = budget_left_usd();
  $GLOBALS['MKT_AI_FAKE'] = fn($k, $a) => throw new ProviderException('declined', ['provider' => 'claude', 'model' => 'claude-opus-5-5', 'in' => 100, 'out' => 50, 'usd' => 0.32]);
  $t = false;
  try { ai_json('plan', 's', 'p', []); } catch (ProviderException $e) { $t = true; }
  assert_true($t, 'rethrown');
  $r = mkt_db()->query("SELECT * FROM ai_calls")->fetch();
  assert_eq(0, (int)$r['ok']); assert_eq('claude', $r['provider']); assert_eq(150, (int)$r['tokens']);
  assert_true(abs((float)$r['cost'] - 0.32) < 1e-9);
  assert_true(abs($before - budget_left_usd() - 0.32) < 1e-9);
  unset($GLOBALS['MKT_AI_FAKE']);
}

function test_redact_masked_key_tails_in_errors() {
  $msg = 'OpenAI error: Incorrect API key provided: sk-proj-ab12********************************wxYZ. You can find your API key at https://platform.openai.com/account/api-keys.';
  $r = mkt_redact($msg);
  assert_true(!str_contains($r, 'wxYZ') && !str_contains($r, 'sk-proj') && !str_contains($r, '****'), $r);
  assert_true(str_contains($r, 'Incorrect API key provided'), 'message kept');
  foreach (['Gemini error: API key not valid: AIzaSyD-abcdefghijklmnop', 'Claude rejected the API key: sk-ant-api03-****x9Q', 'key ****1234 is wrong'] as $m)
    assert_true(!preg_match('/AIza|sk-ant|1234|\*\*/', mkt_redact($m)), mkt_redact($m));
  assert_eq('Claude is busy (rate limit).', mkt_redact('Claude is busy (rate limit).'));
  // the AI log, job errors and mails get the redacted text
  ai_fake_install();
  $GLOBALS['MKT_AI_FAKE'] = function () { throw new RuntimeException('OpenAI error: Incorrect API key provided: sk-****abcd.'); };
  try { ai_image('x', '1024x1024'); } catch (RuntimeException $e) {}
  unset($GLOBALS['MKT_AI_FAKE']);
  $err = (string)mkt_db()->query('SELECT error FROM ai_calls ORDER BY id DESC LIMIT 1')->fetchColumn();
  assert_true(!str_contains($err, 'abcd'), $err);
  require_once __DIR__ . '/../worker/lib/dispatch.php';
  assert_true(!str_contains(mkt_err(new RuntimeException('Claude error: bad key sk-ant-api03-****x9Qz')), 'x9Qz'), 'mkt_err redacts');
}
