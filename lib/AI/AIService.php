<?php
/**
 * The single door to the model.
 *
 * Nothing else in HexMind talks to Featherless. Every task is a named entry in
 * Prompts with a versioned template, a declared output schema and a stored safe
 * default, and every attempt - hit, retry, rejection, fallback - lands in
 * ai_calls so any outcome can be explained to a teacher or an examiner later.
 *
 * The contract for callers:
 *   $r = AIService::run('mastery.score', $vars, ['user_id' => 7]);
 *   $r['ok']    - did the model produce schema-valid output
 *   $r['data']  - validated payload, or the safe default when it did not
 *   $r['meta']  - model, prompt_version, confidence, cached, status
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/ai.php';
require_once __DIR__ . '/Featherless.php';
require_once __DIR__ . '/AIJson.php';
require_once __DIR__ . '/Prompts.php';

final class AIService
{
    /**
     * Run a named task.
     *
     * @param array $opts user_id, context, tier (override), cache (bool),
     *                    fresh (bool - ignore a cached answer)
     */
    public static function run(string $task, array $vars = [], array $opts = []): array
    {
        $spec = Prompts::get($task);
        if ($spec === null) {
            throw new InvalidArgumentException("Unknown AI task: $task");
        }

        $tier      = (string)($opts['tier'] ?? $spec['tier'] ?? 'reason');
        $tier      = self::affordableTier($tier, $task);
        $model     = ai_model($tier);
        $version   = (string)$spec['version'];
        $maxTokens = (int)($opts['max_tokens'] ?? $spec['max_tokens'] ?? 900);
        $userId    = isset($opts['user_id']) ? (int)$opts['user_id'] : null;
        $context   = isset($opts['context']) ? mb_substr((string)$opts['context'], 0, 80) : null;

        $system = self::render($spec['system'], $vars);
        $user   = self::render($spec['user'], $vars);
        $schema = $spec['schema'] ?? null;

        // ---- cache ---------------------------------------------------------
        $ttl = (int)($spec['cache_ttl'] ?? 0);
        $key = null;
        if ($ttl > 0 && ($opts['cache'] ?? true)) {
            $key = hash('sha256', $task . '|' . $version . '|' . $model . '|' . $system . '|' . $user);
            if (empty($opts['fresh']) && ($hit = self::cacheGet($key)) !== null) {
                self::log($task, $version, $model, 'cache_hit', 1, 0, $maxTokens, $userId, $context);
                return self::result(true, $hit, $model, $version, 'cache_hit', true, $hit['confidence'] ?? null);
            }
        }

        if (!AI_ENABLED) {
            self::log($task, $version, $model, 'disabled', 1, 0, $maxTokens, $userId, $context,
                      'AI disabled or unconfigured');
            return self::result(false, self::safeDefault($spec, $vars), $model, $version, 'disabled', false, null);
        }

        // ---- call, with retries -------------------------------------------
        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $user],
        ];
        $attempts   = max(1, AI_MAX_RETRIES + 1);
        $lastError  = 'No attempt was made';
        $budget     = (int)ceil($maxTokens * ai_token_headroom($model));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $res = Featherless::chat($messages, [
                'model'       => $model,
                'max_tokens'  => $budget,
                'temperature' => (float)($spec['temperature'] ?? 0.3),
                'timeout'     => ai_timeout($tier),
                'json'        => $schema !== null,
            ]);

            if (!$res['ok']) {
                $lastError = (string)$res['error'];
                self::log($task, $version, $model, 'error', $attempt, $res['latency_ms'], $budget,
                          $userId, $context, $lastError);
                if (!$res['retryable'] || $attempt === $attempts) break;

                // The model thought until it ran out of room. Retrying with the
                // same ceiling just buys the same silence.
                if (($res['finish_reason'] ?? '') === 'length') $budget = (int)min($budget * 2, 16000);

                usleep((int)(min(8, 2 ** $attempt) * 250_000));   // 0.5s, 1s, 2s ...
                continue;
            }

            $cost = ai_cost($model, $res['prompt_tokens'], $res['completion_tokens']);

            // Prose task: no schema, the text is the answer.
            if ($schema === null) {
                self::log($task, $version, $model, $attempt === 1 ? 'ok' : 'ok_retry', $attempt,
                          $res['latency_ms'], $budget, $userId, $context, null,
                          $res['prompt_tokens'], $res['completion_tokens'], $cost);
                $data = ['text' => $res['content']];
                if ($key !== null) self::cachePut($key, $task, $data, $ttl);
                return self::result(true, $data, $model, $version,
                                    $attempt === 1 ? 'ok' : 'ok_retry', false, null);
            }

            $parsed = AIJson::extract($res['content']);
            if ($parsed === null) {
                // A reply cut off at the ceiling is unparseable for a reason the
                // prompt cannot fix: the model never got to the closing brace.
                if (($res['finish_reason'] ?? '') === 'length') {
                    $lastError = sprintf('Output truncated at %d tokens', $budget);
                    self::log($task, $version, $model, 'invalid', $attempt, $res['latency_ms'], $budget,
                              $userId, $context, $lastError, $res['prompt_tokens'],
                              $res['completion_tokens'], ai_cost($model, $res['prompt_tokens'], $res['completion_tokens']));
                    $budget = (int)min($budget * 2, 16000);
                    $messages[1]['content'] = $user . "\n\nAnswer immediately with the JSON. "
                        . "Do not show your working - keep every string short.";
                    continue;
                }
                $lastError = 'Response was not JSON';
                self::log($task, $version, $model, 'invalid', $attempt, $res['latency_ms'], $budget,
                          $userId, $context, $lastError, $res['prompt_tokens'],
                          $res['completion_tokens'], $cost);
                $messages = self::repairTurn($messages, $res['content'],
                    'That was not valid JSON. Reply with the JSON object only - no prose, no markdown fences.');
                continue;
            }

            $check = AIJson::validate($parsed, $schema);
            if (!$check['ok']) {
                $lastError = 'Schema: ' . implode('; ', array_slice($check['errors'], 0, 3));
                self::log($task, $version, $model, 'invalid', $attempt, $res['latency_ms'], $budget,
                          $userId, $context, $lastError, $res['prompt_tokens'],
                          $res['completion_tokens'], $cost);
                $messages = self::repairTurn($messages, $res['content'],
                    'That JSON did not match the required shape: ' . implode('; ', array_slice($check['errors'], 0, 5))
                    . '. Send the corrected JSON object only.');
                continue;
            }

            self::log($task, $version, $model, $attempt === 1 ? 'ok' : 'ok_retry', $attempt,
                      $res['latency_ms'], $budget, $userId, $context, null,
                      $res['prompt_tokens'], $res['completion_tokens'], $cost,
                      self::confidenceOf($check['value']));

            $data = $check['value'];
            if ($key !== null) self::cachePut($key, $task, $data, $ttl);
            return self::result(true, $data, $model, $version, $attempt === 1 ? 'ok' : 'ok_retry',
                                false, self::confidenceOf($data));
        }

        // ---- everything failed: stored safe default ------------------------
        self::log($task, $version, $model, 'fallback', $attempts, 0, $budget, $userId, $context, $lastError);
        return self::result(false, self::safeDefault($spec, $vars), $model, $version, 'fallback', false, null);
    }

    /**
     * Streaming variant, used only by the tutor. $onDelta receives text chunks.
     * Returns the assembled reply plus provenance.
     */
    public static function stream(string $task, array $vars, callable $onDelta, array $opts = []): array
    {
        $spec = Prompts::get($task);
        if ($spec === null) throw new InvalidArgumentException("Unknown AI task: $task");

        $tier    = self::affordableTier((string)($opts['tier'] ?? $spec['tier'] ?? 'reason'), $task);
        $model   = ai_model($tier);
        $version = (string)$spec['version'];
        $maxTok  = (int)($opts['max_tokens'] ?? $spec['max_tokens'] ?? 900);
        $userId  = isset($opts['user_id']) ? (int)$opts['user_id'] : null;

        if (!AI_ENABLED) {
            self::log($task, $version, $model, 'disabled', 1, 0, $maxTok, $userId, null, 'AI disabled');
            $text = (string)self::safeDefault($spec, $vars)['text'];
            $onDelta($text);
            return self::result(false, ['text' => $text], $model, $version, 'disabled', false, null);
        }

        $messages = array_merge(
            [['role' => 'system', 'content' => self::render($spec['system'], $vars)]],
            $vars['history'] ?? [],
            [['role' => 'user', 'content' => self::render($spec['user'], $vars)]]
        );

        $res = Featherless::stream($messages, ['model' => $model, 'max_tokens' => $maxTok,
                                               'temperature' => (float)($spec['temperature'] ?? 0.4),
                                               'timeout' => ai_timeout($tier)], $onDelta);

        $status = $res['ok'] ? 'ok' : ($res['content'] !== '' ? 'ok_retry' : 'error');
        self::log($task, $version, $model, $status, 1, $res['latency_ms'], $maxTok, $userId, null,
                  $res['error'] ?? null, 0, 0, 0.0);

        if (!$res['ok'] && $res['content'] === '') {
            $text = (string)self::safeDefault($spec, $vars)['text'];
            $onDelta($text);
            return self::result(false, ['text' => $text], $model, $version, 'fallback', false, null);
        }
        return self::result(true, ['text' => $res['content']], $model, $version, $status, false, null);
    }

    /* ------------------------------------------------------------------ */
    /*  Internals                                                          */
    /* ------------------------------------------------------------------ */

    private static function result(bool $ok, mixed $data, string $model, string $version,
                                   string $status, bool $cached, ?float $confidence): array
    {
        return ['ok' => $ok, 'data' => $data, 'meta' => [
            'model' => $model, 'prompt_version' => $version, 'status' => $status,
            'cached' => $cached, 'confidence' => $confidence, 'at' => date('Y-m-d H:i:s'),
        ]];
    }

    /** Templates are either a string with {{placeholders}} or a callable. */
    private static function render(mixed $tpl, array $vars): string
    {
        if (is_callable($tpl)) return (string)$tpl($vars);
        $out = (string)$tpl;
        foreach ($vars as $k => $v) {
            if (!is_scalar($v) && $v !== null) $v = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $out = str_replace('{{' . $k . '}}', (string)$v, $out);
        }
        return $out;
    }

    private static function safeDefault(array $spec, array $vars): mixed
    {
        $d = $spec['default'] ?? [];
        return is_callable($d) ? $d($vars) : $d;
    }

    private static function confidenceOf(mixed $data): ?float
    {
        if (is_array($data) && isset($data['confidence']) && is_numeric($data['confidence'])) {
            return max(0.0, min(1.0, (float)$data['confidence']));
        }
        return null;
    }

    /** Keep the failed reply in the thread so the model can see what to fix. */
    private static function repairTurn(array $messages, string $bad, string $instruction): array
    {
        $messages = array_slice($messages, 0, 2);   // system + original user
        $messages[] = ['role' => 'assistant', 'content' => mb_substr($bad, 0, 2000)];
        $messages[] = ['role' => 'user', 'content' => $instruction];
        return $messages;
    }

    /**
     * Cost governance. Past the daily ceiling, non-essential work drops to the
     * fast model rather than stopping - a cheaper answer beats no answer.
     * Verification is exempt: a judge on the generator's own tier is worthless.
     */
    private static function affordableTier(string $tier, string $task): string
    {
        if ($tier !== 'reason' || AI_DAILY_BUDGET <= 0) return $tier;
        if (str_starts_with($task, 'questions.verify')) return $tier;

        $spent = (float)qv('SELECT COALESCE(SUM(cost_usd),0) FROM ai_calls WHERE created_at >= CURDATE()', [], 0);
        return $spent >= AI_DAILY_BUDGET ? 'fast' : $tier;
    }

    /* ---- call log ----------------------------------------------------- */

    private static function log(string $task, string $version, string $model, string $status,
                               int $attempt, int $latencyMs, int $maxTokens, ?int $userId,
                               ?string $context, ?string $error = null, int $pTok = 0,
                               int $cTok = 0, float $cost = 0.0, ?float $confidence = null): void
    {
        try {
            qx('INSERT INTO ai_calls (task, prompt_version, model, user_id, context, status, attempt,
                                      latency_ms, max_tokens, prompt_tokens, completion_tokens,
                                      cost_usd, confidence, error)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
               [$task, $version, $model, $userId, $context, $status, $attempt, $latencyMs, $maxTokens,
                $pTok, $cTok, round($cost, 6), $confidence, $error === null ? null : mb_substr($error, 0, 500)]);
        } catch (Throwable $e) {
            error_log('HexMind ai_calls insert failed: ' . $e->getMessage());
        }
    }

    /* ---- cache -------------------------------------------------------- */

    private static function cacheGet(string $key): ?array
    {
        try {
            $row = q1('SELECT payload FROM ai_cache WHERE cache_key=? AND expires_at > NOW()', [$key]);
            if (!$row) return null;
            qx('UPDATE ai_cache SET hits = hits + 1, last_hit_at = NOW() WHERE cache_key=?', [$key]);
            $v = json_decode((string)$row['payload'], true);
            return is_array($v) ? $v : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function cachePut(string $key, string $task, mixed $data, int $ttlSeconds): void
    {
        try {
            qx('INSERT INTO ai_cache (cache_key, task, payload, expires_at)
                VALUES (?,?,?, DATE_ADD(NOW(), INTERVAL ? SECOND))
                ON DUPLICATE KEY UPDATE payload=VALUES(payload), expires_at=VALUES(expires_at)',
               [$key, $task, json_encode($data, JSON_UNESCAPED_UNICODE), $ttlSeconds]);
        } catch (Throwable $e) {
            error_log('HexMind ai_cache write failed: ' . $e->getMessage());
        }
    }
}
