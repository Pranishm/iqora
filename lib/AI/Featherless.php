<?php
/**
 * Featherless transport. One HTTP call per invocation - retries, validation,
 * caching and logging all belong to AIService, so every attempt is visible in
 * the call log rather than hidden inside the client.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/ai.php';

final class Featherless
{
    /**
     * POST /chat/completions.
     *
     * @param array  $messages [['role'=>'system|user|assistant','content'=>string], ...]
     * @param array  $opts     model, max_tokens, temperature, json (bool), timeout
     * @return array{ok:bool,content:string,error:?string,latency_ms:int,
     *                prompt_tokens:int,completion_tokens:int,model:string,retryable:bool}
     */
    public static function chat(array $messages, array $opts = []): array
    {
        $model   = (string)($opts['model'] ?? AI_MODEL);
        $timeout = (int)($opts['timeout'] ?? AI_TIMEOUT);

        $body = [
            'model'       => $model,
            'messages'    => array_values($messages),
            'max_tokens'  => (int)($opts['max_tokens'] ?? 1024),
            'temperature' => (float)($opts['temperature'] ?? 0.3),
        ];
        // Only ask for JSON mode where the model actually honours it.
        if (!empty($opts['json']) && ai_supports_json_mode($model)) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $started = microtime(true);
        $res     = self::post('/chat/completions', $body, $timeout);
        $latency = (int)round((microtime(true) - $started) * 1000);

        if (!$res['ok']) {
            return self::fail($res['error'], $latency, $model, $res['retryable']);
        }

        $data    = $res['data'];
        $choice  = $data['choices'][0]['message'] ?? [];
        $finish  = (string)($data['choices'][0]['finish_reason'] ?? '');
        $content = trim((string)($choice['content'] ?? ''));

        // Reasoning models split their answer: `reasoning` holds the thinking,
        // `content` the reply. An empty content with reasoning present means the
        // model spent the whole budget thinking - retryable, not a bad answer.
        if ($content === '' && !empty($choice['reasoning'])) {
            return self::fail('Model spent its whole token budget reasoning and never answered',
                              $latency, $model, true, 'length');
        }
        if ($content === '') {
            return self::fail('Model returned an empty response', $latency, $model, true, $finish);
        }

        return [
            'ok'                => true,
            'content'           => $content,
            'error'             => null,
            'latency_ms'        => $latency,
            'prompt_tokens'     => (int)($data['usage']['prompt_tokens'] ?? 0),
            'completion_tokens' => (int)($data['usage']['completion_tokens'] ?? 0),
            'model'             => $model,
            'retryable'         => false,
            'finish_reason'     => $finish,
        ];
    }

    /**
     * Streaming chat, for the tutor only. Calls $onDelta with each text chunk
     * and returns the assembled reply.
     *
     * @return array{ok:bool,content:string,error:?string,latency_ms:int,model:string}
     */
    public static function stream(array $messages, array $opts, callable $onDelta): array
    {
        $model   = (string)($opts['model'] ?? AI_MODEL);
        $timeout = (int)($opts['timeout'] ?? AI_TIMEOUT);
        $full    = '';
        $started = microtime(true);

        $body = [
            'model'       => $model,
            'messages'    => array_values($messages),
            'max_tokens'  => (int)($opts['max_tokens'] ?? 900),
            'temperature' => (float)($opts['temperature'] ?? 0.4),
            'stream'      => true,
        ];

        $buffer = '';
        $ch = curl_init(AI_BASE_URL . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => self::headers(),
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => AI_CONNECT_TIMEOUT,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION  => function ($ch, string $chunk) use (&$buffer, &$full, $onDelta): int {
                $buffer .= $chunk;
                // SSE frames are separated by a blank line.
                while (($cut = strpos($buffer, "\n\n")) !== false) {
                    $frame  = substr($buffer, 0, $cut);
                    $buffer = substr($buffer, $cut + 2);
                    foreach (explode("\n", $frame) as $line) {
                        if (!str_starts_with($line, 'data:')) continue;
                        $payload = trim(substr($line, 5));
                        if ($payload === '' || $payload === '[DONE]') continue;
                        $obj   = json_decode($payload, true);
                        $delta = $obj['choices'][0]['delta']['content'] ?? '';
                        if (is_string($delta) && $delta !== '') {
                            $full .= $delta;
                            $onDelta($delta);
                        }
                    }
                }
                return strlen($chunk);
            },
        ]);

        $ok      = curl_exec($ch);
        $err     = curl_error($ch);
        $status  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $latency = (int)round((microtime(true) - $started) * 1000);

        if ($ok === false || $status >= 400) {
            return ['ok' => false, 'content' => $full, 'latency_ms' => $latency, 'model' => $model,
                    'error' => $err !== '' ? $err : "Provider returned HTTP $status"];
        }
        return ['ok' => true, 'content' => $full, 'error' => null,
                'latency_ms' => $latency, 'model' => $model];
    }

    /** Raw POST with JSON in and out. */
    private static function post(string $path, array $body, int $timeout): array
    {
        if (!AI_ENABLED) {
            return ['ok' => false, 'error' => 'AI is disabled or no API key is configured',
                    'retryable' => false, 'data' => []];
        }

        $ch = curl_init(AI_BASE_URL . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => self::headers(),
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => AI_CONNECT_TIMEOUT,
        ]);
        $raw    = curl_exec($ch);
        $errNo  = curl_errno($ch);
        $err    = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($raw === false) {
            // Timeouts and dropped connections are worth another go.
            $retryable = in_array($errNo, [CURLE_OPERATION_TIMEOUTED, CURLE_COULDNT_CONNECT,
                                           CURLE_GOT_NOTHING, CURLE_RECV_ERROR, CURLE_SEND_ERROR], true);
            return ['ok' => false, 'error' => $err ?: 'Connection to Featherless failed',
                    'retryable' => $retryable, 'data' => []];
        }

        $data = json_decode($raw, true);
        if ($status >= 400 || !is_array($data)) {
            $msg = is_array($data) ? (string)($data['error']['message'] ?? $data['error'] ?? '') : '';
            if ($msg === '') $msg = "Provider returned HTTP $status";
            // 429 and 5xx are transient: rate limit, cold start, or a busy pool.
            return ['ok' => false, 'error' => mb_substr($msg, 0, 400),
                    'retryable' => $status === 429 || $status >= 500, 'data' => []];
        }
        return ['ok' => true, 'error' => null, 'retryable' => false, 'data' => $data];
    }

    private static function headers(): array
    {
        return ['Authorization: Bearer ' . AI_KEY, 'Content-Type: application/json'];
    }

    private static function fail(string $error, int $latency, string $model, bool $retryable,
                                 string $finish = ''): array
    {
        return ['ok' => false, 'content' => '', 'error' => $error, 'latency_ms' => $latency,
                'prompt_tokens' => 0, 'completion_tokens' => 0, 'model' => $model,
                'retryable' => $retryable, 'finish_reason' => $finish];
    }
}
