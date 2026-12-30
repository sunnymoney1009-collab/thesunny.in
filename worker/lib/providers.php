<?php
// Real AI providers (worker container only). Ported from an earlier in-house marketing app.
// Claude via the anthropic-ai/sdk composer package; OpenAI and Gemini via curl. System prompts come from the caller.
declare(strict_types=1);
if (is_file(__DIR__ . '/../vendor/autoload.php')) require_once __DIR__ . '/../vendor/autoload.php';

const MKT_CLAUDE_MODELS = ['claude-opus-5-5', 'claude-sonnet-5-5'];
const MKT_CLAUDE_PRICE = ['claude-opus-5-5' => [4.0, 20.0], 'claude-sonnet-5-5' => [2.0, 10.0]]; // USD per 1M tokens in / out
const MKT_GEMINI_PRICE = [0.30, 2.50];                                                           // gemini-2.5-flash estimate, USD per 1M in / out
const MKT_IMAGE_USD = 0.05;                                                                      // fixed per-call estimates (see mkt_ai.php)
const MKT_VOICE_USD = 0.02;

// Output token caps per task: the campaign answer (up to 20 pieces with scripts) needs more room than the rest.
const MKT_TASK_MAX_TOKENS = ['campaign' => 32000];
const MKT_STREAM_OVER = 16000; // above this many output tokens the Claude call streams (SDK guidance: avoids HTTP timeouts on long answers)

/** JSON that matches $schema. Returns ['data','provider','model','in','out','usd']. */
function provider_json(string $task, string $system, string $prompt, array $schema): array {
  $max = MKT_TASK_MAX_TOKENS[$task] ?? 16000;
  @set_time_limit($max > MKT_STREAM_OVER ? 900 : 300);
  if (mkt_setting('text_provider', 'claude') === 'gemini') return provider_gemini_json($system, $prompt, $schema, $max);
  return provider_claude_json($system, $prompt, $schema, $max);
}

function provider_claude_client(float $timeout = 280.0): \Anthropic\Client {
  $key = mkt_secret_get('anthropic_key');
  if ($key === '') throw new RuntimeException('Claude API key is not set.');
  // the SDK finds the installed PSR-18 client (symfony/http-client) itself; timeout is the SDK's own request option
  return new \Anthropic\Client(apiKey: $key, requestOptions: ['timeout' => $timeout, 'maxRetries' => 1]);
}

function provider_claude_json(string $system, string $prompt, array $schema, int $maxTokens = 16000): array {
  $model = (string)mkt_setting('claude_model', 'claude-opus-5-5');
  if (!in_array($model, MKT_CLAUDE_MODELS, true)) $model = 'claude-opus-5-5';
  $args = [
    'model' => $model,
    'maxTokens' => $maxTokens,
    'system' => [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
    'messages' => [['role' => 'user', 'content' => $prompt]],
    'outputConfig' => ['effort' => mkt_setting('claude_effort', 'medium'), 'format' => ['type' => 'json_schema', 'schema' => $schema]],
    'fallbacks' => 'default',
    'betas' => ['server-side-fallback-2026-07-01'],
  ];
  try {
    if ($maxTokens > MKT_STREAM_OVER) {
      // long answer: stream and collect the final message (createStream + MessageAccumulator, per the PHP SDK docs)
      $stream = provider_claude_client(840.0)->beta->messages->createStream(...$args);
      $acc = \Anthropic\Lib\Streaming\MessageAccumulator::forBetaMessages();
      foreach ($stream as $event) $acc->accumulate($event);
      $msg = $acc->message();
    } else {
      $msg = provider_claude_client()->beta->messages->create(...$args);
    }
  } catch (\Anthropic\Core\Exceptions\AuthenticationException $e) {
    throw new RuntimeException('Claude rejected the API key: ' . mkt_redact(mb_substr($e->getMessage(), 0, 200)));
  } catch (\Anthropic\Core\Exceptions\RateLimitException $e) {
    throw new RuntimeException('Claude is busy (rate limit).');
  } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
    throw new RuntimeException('Claude error: ' . mkt_redact(mb_substr($e->getMessage(), 0, 300)));
  } catch (\Anthropic\Core\Exceptions\APIConnectionException $e) {
    throw new RuntimeException('Could not reach Claude (network/timeout): ' . mb_substr($e->getMessage(), 0, 200));
  }
  $in = (int)($msg->usage->inputTokens ?? 0) + (int)($msg->usage->cacheReadInputTokens ?? 0) + (int)($msg->usage->cacheCreationInputTokens ?? 0);
  $out = (int)($msg->usage->outputTokens ?? 0);
  $used = (string)($msg->model ?? $model);
  $p = MKT_CLAUDE_PRICE[$used] ?? [4.0, 20.0];
  $usd = round($in / 1e6 * $p[0] + $out / 1e6 * $p[1], 4);
  $meta = ['provider' => 'claude', 'model' => $used, 'in' => $in, 'out' => $out, 'usd' => $usd]; // billed even when unusable
  if ($msg->stopReason === 'refusal') throw new ProviderException('Claude declined this request.', $meta);
  if ($msg->stopReason === 'max_tokens') throw new ProviderException('Claude answer was cut off (max_tokens).', $meta);
  $text = '';
  foreach ($msg->content as $block) if ($block->type === 'text') $text .= $block->text;
  $data = json_decode($text, true);
  if (!is_array($data)) throw new ProviderException('Claude returned unreadable JSON.', $meta);
  return ['data' => $data, 'provider' => 'claude', 'model' => $used, 'in' => $in, 'out' => $out, 'usd' => $usd];
}

/* ---------- OpenAI ---------- */
function provider_openai_post(string $path, array $body): string {
  $key = mkt_secret_get('openai_key');
  if ($key === '') throw new RuntimeException('OpenAI API key is not set.');
  @set_time_limit(300);
  $ch = curl_init('https://api.openai.com/v1/' . $path);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 240,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
  $res = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($res === false) throw new RuntimeException('Could not reach OpenAI: ' . $err);
  if ($code >= 400) {
    $j = json_decode($res, true);
    throw new RuntimeException('OpenAI error: ' . mkt_redact(mb_substr((string)($j['error']['message'] ?? $res), 0, 300)));
  }
  return $res;
}

/** Image bytes (PNG/JPEG) for $prompt. $size like 1024x1024, 1024x1536, 1536x1024. */
function provider_image(string $prompt, string $size): array {
  if (mkt_setting('image_provider', 'openai') === 'gemini') return provider_gemini_image($prompt, $size);
  $model = (string)mkt_setting('openai_image_model', 'gpt-image-1');
  $res = provider_openai_post('images/generations', ['model' => $model, 'prompt' => $prompt, 'size' => $size, 'quality' => 'medium', 'n' => 1]);
  $b64 = json_decode($res, true)['data'][0]['b64_json'] ?? null;
  if (!$b64) throw new RuntimeException('OpenAI returned no image.');
  return ['bytes' => base64_decode($b64), 'provider' => 'openai', 'model' => $model, 'usd' => MKT_IMAGE_USD];
}

/** Voice-over bytes. mp3 from OpenAI, wav from Gemini. */
function provider_voice(string $text, string $lang): array {
  if (mkt_setting('voice_provider', 'openai') === 'gemini') return provider_gemini_voice($text, $lang);
  $model = (string)mkt_setting('openai_tts_model', 'gpt-4o-mini-tts');
  $res = provider_openai_post('audio/speech', [
    'model' => $model, 'voice' => mkt_setting('openai_voice', 'alloy'), 'input' => mb_substr($text, 0, 4000), 'response_format' => 'mp3',
    'instructions' => ($lang === 'en' ? 'Indian English accent. ' : 'Natural Hindi (Indian) pronunciation. ') . 'Warm, confident, professional advertisement narrator. Medium pace.',
  ]);
  return ['bytes' => $res, 'ext' => 'mp3', 'provider' => 'openai', 'model' => $model, 'usd' => MKT_VOICE_USD];
}

/* ---------- Google Gemini ---------- */
function provider_gemini_call(string $path, array $body): array {
  $key = mkt_secret_get('gemini_key');
  if ($key === '') throw new RuntimeException('Google Gemini API key is not set.');
  @set_time_limit(300);
  $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/' . $path);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 240, CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['x-goog-api-key: ' . $key, 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
  $res = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($res === false) throw new RuntimeException('Could not reach Google Gemini: ' . $err);
  $j = json_decode($res, true);
  if ($code >= 400 || !is_array($j)) throw new RuntimeException('Gemini error: ' . mkt_redact(mb_substr((string)($j['error']['message'] ?? $res), 0, 300)), $code);
  return $j;
}

function provider_gemini_text_of(array $j): string {
  $t = '';
  foreach ($j['candidates'][0]['content']['parts'] ?? [] as $p) if (isset($p['text']) && empty($p['thought'])) $t .= $p['text'];
  return $t;
}

function provider_gemini_json(string $system, string $prompt, array $schema, int $maxTokens = 16000): array {
  $model = (string)mkt_setting('gemini_model', 'gemini-2.5-flash');
  $body = [
    'systemInstruction' => ['parts' => [['text' => $system]]],
    'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
    'generationConfig' => ['responseMimeType' => 'application/json', 'responseJsonSchema' => $schema, 'maxOutputTokens' => max($maxTokens, 8192)],
  ];
  try { $j = provider_gemini_call('models/' . rawurlencode($model) . ':generateContent', $body); }
  catch (RuntimeException $e) {
    if ($e->getCode() !== 400) throw $e;
    // older models: no JSON-schema support, so ask for the shape in the prompt
    unset($body['generationConfig']['responseJsonSchema']);
    $body['contents'][0]['parts'][0]['text'] .= "\n\nReturn ONLY a JSON object that matches this JSON schema:\n" . json_encode($schema, JSON_UNESCAPED_SLASHES);
    $j = provider_gemini_call('models/' . rawurlencode($model) . ':generateContent', $body);
  }
  $in = (int)($j['usageMetadata']['promptTokenCount'] ?? 0);
  $out = (int)($j['usageMetadata']['candidatesTokenCount'] ?? 0) + (int)($j['usageMetadata']['thoughtsTokenCount'] ?? 0);
  $finish = (string)($j['candidates'][0]['finishReason'] ?? ($j['promptFeedback']['blockReason'] ?? ''));
  $usd = round($in / 1e6 * MKT_GEMINI_PRICE[0] + $out / 1e6 * MKT_GEMINI_PRICE[1], 4);
  $meta = ['provider' => 'gemini', 'model' => $model, 'in' => $in, 'out' => $out, 'usd' => $usd];
  if (in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'RECITATION', 'OTHER'], true) || !isset($j['candidates'][0])) throw new ProviderException('Gemini declined this request (' . $finish . ').', $meta);
  if ($finish === 'MAX_TOKENS') throw new ProviderException('Gemini answer was cut off (max_tokens).', $meta);
  $text = preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim(provider_gemini_text_of($j)));
  $data = json_decode((string)$text, true);
  if (!is_array($data)) throw new ProviderException('Gemini returned unreadable JSON.', $meta);
  return ['data' => $data, 'provider' => 'gemini', 'model' => $model, 'in' => $in, 'out' => $out, 'usd' => $usd];
}

function provider_gemini_image(string $prompt, string $size): array {
  $model = (string)mkt_setting('gemini_image_model', 'gemini-2.5-flash-image');
  $ratio = ['1024x1536' => '2:3', '1536x1024' => '3:2'][$size] ?? '1:1';
  $j = provider_gemini_call('models/' . rawurlencode($model) . ':generateContent', [
    'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
    'generationConfig' => ['responseModalities' => ['IMAGE'], 'imageConfig' => ['aspectRatio' => $ratio]],
  ]);
  foreach ($j['candidates'][0]['content']['parts'] ?? [] as $p) {
    $d = $p['inlineData'] ?? $p['inline_data'] ?? null;
    if ($d && str_starts_with((string)($d['mimeType'] ?? $d['mime_type'] ?? ''), 'image/'))
      return ['bytes' => base64_decode($d['data']), 'provider' => 'gemini', 'model' => $model, 'usd' => MKT_IMAGE_USD];
  }
  throw new RuntimeException('Gemini returned no image.');
}

/** Gemini speech comes back as raw 16-bit PCM; wrap it in a WAV header. */
function provider_gemini_voice(string $text, string $lang): array {
  $model = (string)mkt_setting('gemini_tts_model', 'gemini-2.5-flash-preview-tts');
  $style = ($lang === 'en' ? 'In a warm Indian English accent' : 'In natural Hindi (Indian) pronunciation') . ', as a confident, professional advertisement narrator at a medium pace, say: ';
  $j = provider_gemini_call('models/' . rawurlencode($model) . ':generateContent', [
    'contents' => [['role' => 'user', 'parts' => [['text' => $style . mb_substr($text, 0, 4000)]]]],
    'generationConfig' => ['responseModalities' => ['AUDIO'], 'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => mkt_setting('gemini_voice', 'Kore')]]]],
  ]);
  $d = $j['candidates'][0]['content']['parts'][0]['inlineData'] ?? null;
  if (!$d || empty($d['data'])) throw new RuntimeException('Gemini returned no audio.');
  $pcm = base64_decode($d['data']);
  $rate = preg_match('/rate=(\d+)/', (string)($d['mimeType'] ?? ''), $m) ? (int)$m[1] : 24000;
  $wav = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
  return ['bytes' => $wav, 'ext' => 'wav', 'provider' => 'gemini', 'model' => $model, 'usd' => MKT_VOICE_USD];
}
