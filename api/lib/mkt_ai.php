<?php
// AI gateway: provider-neutral, fakeable, cost-logged, budget-capped. The web container never calls AI;
// the worker defines provider_json / provider_image / provider_voice (worker/lib/providers.php).

class BudgetException extends RuntimeException {}
// A provider call that failed after it was billed; meta = provider, model, in, out, usd (logged so the budget cap sees it).
class ProviderException extends RuntimeException {
  public function __construct(string $message, public array $meta = []) { parent::__construct($message); }
}

const MKT_AI_EST = ['json' => 0.30, 'image' => 0.05, 'voice' => 0.02]; // USD pre-flight estimate per call

function ai_cost_log(string $task, string $provider, string $model, int $in, int $out, float $usd, bool $ok, string $err = '', ?int $cid = null): void {
  $job = isset($GLOBALS['MKT_JOB_ID']) ? (int)$GLOBALS['MKT_JOB_ID'] : null; // set by the worker while a job runs (credit settle)
  mkt_db()->prepare('INSERT INTO ai_calls (campaign_id, task, provider, model, tokens, cost, ok, error, at, job_id) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute([$cid, $task, $provider, mb_substr($model, 0, 60), $in + $out, $usd, $ok ? 1 : 0, $err === '' ? null : mb_substr(mkt_redact($err), 0, 500), now(), $job]);
  if ($cid && $ok && $usd > 0) mkt_db()->prepare('UPDATE campaigns SET budget_used = budget_used + ? WHERE id = ?')->execute([$usd, $cid]);
}

function mkt_month_start(): int {
  $tz = new DateTimeZone('Asia/Kolkata');
  return (new DateTimeImmutable('@' . now()))->setTimezone($tz)->modify('first day of this month')->setTime(0, 0)->getTimestamp();
}

function budget_left_usd(): float {
  $cap = (float)mkt_setting('budget_inr_month', '3000') / max(0.0001, (float)mkt_setting('usd_inr', '85'));
  $st = mkt_db()->prepare('SELECT COALESCE(SUM(cost), 0) FROM ai_calls WHERE at >= ?');
  $st->execute([mkt_month_start()]);
  return $cap - (float)$st->fetchColumn();
}

// Member workspaces (w > 0) are bounded by the platform cap on all member spend; budget_inr_month limits workspace 0 only.
function budget_check(float $estimate_usd): void {
  if (mkt_ws_current() > 0) {
    if (mkt_platform_spent_inr() >= (float)mkt_credit_setting('mkt_platform_cap_inr_month')) throw new BudgetException(MKT_PLATFORM_BUSY);
    return;
  }
  $left = budget_left_usd();
  if ($left < $estimate_usd) throw new BudgetException(sprintf('Monthly AI budget used up (%.2f USD left, %.2f needed).', max(0, $left), $estimate_usd));
}

function ai_voice_ext(?string $set = null): string {
  static $ext = 'mp3';
  if ($set !== null) $ext = $set;
  return $ext;
}

// Runs one provider call: budget check, dispatch, log (ok or failed), return the provider result.
function ai_dispatch(string $kind, string $task, array $args, ?int $cid): array {
  budget_check(MKT_AI_EST[$kind]);
  $fake = $GLOBALS['MKT_AI_FAKE'] ?? null;
  if (is_callable($fake)) $fn = fn() => $fake($kind, $args);
  elseif (function_exists('provider_' . $kind)) $fn = fn() => ('provider_' . $kind)(...array_values($args));
  else throw new RuntimeException('AI runs in the worker only');
  try {
    $r = $fn();
  } catch (Throwable $e) {
    $m = $e instanceof ProviderException ? $e->meta : [];
    ai_cost_log($task, (string)($m['provider'] ?? ''), (string)($m['model'] ?? ''), (int)($m['in'] ?? 0), (int)($m['out'] ?? 0), (float)($m['usd'] ?? 0), false, $e->getMessage(), $cid);
    throw $e;
  }
  ai_cost_log($task, (string)($r['provider'] ?? ''), (string)($r['model'] ?? ''), (int)($r['in'] ?? 0), (int)($r['out'] ?? 0), (float)($r['usd'] ?? 0), true, '', $cid);
  return $r;
}

function ai_json(string $task, string $system, string $prompt, array $schema, ?int $campaign_id = null): array {
  return ai_dispatch('json', $task, ['task' => $task, 'system' => $system, 'prompt' => $prompt, 'schema' => $schema], $campaign_id)['data'];
}
function ai_image(string $prompt, string $size, ?int $campaign_id = null): string {
  return ai_dispatch('image', 'image', ['prompt' => $prompt, 'size' => $size], $campaign_id)['bytes'];
}
function ai_voice(string $text, string $lang, ?int $campaign_id = null): string {
  $r = ai_dispatch('voice', 'voice', ['text' => $text, 'lang' => $lang], $campaign_id);
  ai_voice_ext((string)($r['ext'] ?? 'mp3'));
  return $r['bytes'];
}

// Pre-flight cost of a set of calls, from the per-call estimates above (USD).
function ai_estimate(int $json, int $images, int $voices): float {
  return $json * MKT_AI_EST['json'] + $images * MKT_AI_EST['image'] + $voices * MKT_AI_EST['voice'];
}

// Provider error text without API keys or their masked tails (sk-...****abcd, AIza..., ****1234), before it reaches logs, jobs or mail.
// Also masks OAuth/API token shapes (Meta EAA..., Google ya29./1//, access_token=) as [redacted].
function mkt_redact(string $s): string {
  $s = (string)preg_replace(['/EAA[A-Za-z0-9]+/', '/ya29\.[\w-]+/', '~1//[\w-]+~', '/sk-[\w-]+/', '/AIza[\w-]+/', '/access_token=[^&\s]+/'], '[redacted]', $s);
  $s = (string)preg_replace('/(?<![A-Za-z0-9])(?:sk-|AIza|xai-)[A-Za-z0-9_\-*.]{3,}/', '[key hidden]', $s);
  $s = (string)preg_replace('/[A-Za-z0-9_\-]*\*{2,}[A-Za-z0-9_\-*]*/', '[key hidden]', $s);
  return $s;
}
