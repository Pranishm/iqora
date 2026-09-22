<?php
/**
 * Featherless AI configuration: tiers, limits and per-model quirks.
 *
 * Three tiers, chosen per task:
 *   reason  - judgement and long-form writing (question banks, paths, reports)
 *   fast    - high-volume short work (scoring, classification, interface copy)
 *   judge   - independent verification; a DIFFERENT model family from reason,
 *             otherwise verification just agrees with its own mistakes.
 */
declare(strict_types=1);
require_once __DIR__ . '/env.php';

define('AI_BASE_URL',   rtrim(env('FEATHERLESS_BASE_URL', 'https://api.featherless.ai/v1'), '/'));
define('AI_KEY',        env('FEATHERLESS_API_KEY'));
define('AI_MODEL',      env('FEATHERLESS_MODEL',       'zai-org/GLM-5.3'));
define('AI_MODEL_FAST', env('FEATHERLESS_MODEL_FAST',  'Qwen/Qwen2.5-7B-Instruct'));
define('AI_MODEL_JUDGE',env('FEATHERLESS_MODEL_JUDGE', 'Qwen/Qwen2.5-32B-Instruct'));

define('AI_ENABLED', env_bool('AI_ENABLED', true) && AI_KEY !== ''
    && filter_var(AI_BASE_URL, FILTER_VALIDATE_URL) !== false
    && str_starts_with(AI_BASE_URL, 'https://'));

define('AI_TIMEOUT',         env_int('AI_TIMEOUT_SEC', 75));
define('AI_TIMEOUT_FAST',    env_int('AI_TIMEOUT_FAST_SEC', 45));
define('AI_CONNECT_TIMEOUT', env_int('AI_CONNECT_TIMEOUT_SEC', 10));
define('AI_MAX_RETRIES',     env_int('AI_MAX_RETRIES', 2));
define('AI_DAILY_BUDGET',    (float)env('AI_DAILY_BUDGET_USD', '5.00'));

/** Resolve a tier name to a model id. */
function ai_model(string $tier): string
{
    return match ($tier) {
        'fast'  => AI_MODEL_FAST,
        'judge' => AI_MODEL_JUDGE,
        default => AI_MODEL,
    };
}

/** Wall-clock ceiling for a tier. */
function ai_timeout(string $tier): int
{
    return $tier === 'fast' ? AI_TIMEOUT_FAST : AI_TIMEOUT;
}

/**
 * How much token budget to add for models that think before answering.
 *
 * GLM-5.3 returns its reasoning in a separate `reasoning` field and its answer
 * in `content`, but both are drawn from the same max_tokens. Asking for 2,600
 * tokens of study notes therefore buys about 2,600 tokens of thinking and an
 * empty reply - which is exactly what the call log showed before this existed.
 * Non-reasoning models get no headroom, because for them it is pure waste.
 */
function ai_token_headroom(string $model): float
{
    return ai_family($model) === 'glm' ? 3.0 : 1.0;
}

/**
 * Rough family of a model id, used to prove the judge is independent.
 * "zai-org/GLM-5.3" -> glm, "Qwen/Qwen2.5-32B-Instruct" -> qwen.
 */
function ai_family(string $model): string
{
    $m = strtolower($model);
    foreach (['glm', 'qwen', 'llama', 'mistral', 'gemma', 'phi', 'deepseek', 'yi', 'command'] as $fam) {
        if (str_contains($m, $fam)) return $fam;
    }
    return explode('/', $m)[0] ?: $m;
}

/** True when verification is genuinely independent of generation. */
function ai_judge_is_independent(): bool
{
    return ai_family(AI_MODEL_JUDGE) !== ai_family(AI_MODEL);
}

/**
 * Some models swallow their answer when asked for JSON mode.
 *
 * GLM-5.3 with response_format=json_object returns an empty `content` and puts
 * everything in a separate `reasoning` field, so the parse always fails. Qwen
 * honours it properly and is markedly more reliable with it on. Measured, not
 * assumed - see docs/AI_LAYER.md.
 */
function ai_supports_json_mode(string $model): bool
{
    return ai_family($model) !== 'glm';
}

/**
 * Published Featherless price per 1M tokens, for the spend log. Unknown models
 * fall back to a mid-range estimate; the figure drives reporting, not billing.
 */
function ai_price(string $model): array
{
    static $table = [
        'zai-org/GLM-5.3'              => [1.40, 4.40],
        'Qwen/Qwen2.5-7B-Instruct'     => [0.17, 0.20],
        'Qwen/Qwen2.5-32B-Instruct'    => [0.68, 1.20],
        'Qwen/Qwen3-32B'               => [0.10, 0.49],
        'mistralai/Mistral-Small-24B-Instruct-2501' => [0.175, 0.29],
    ];
    return $table[$model] ?? [0.50, 1.00];
}

/** Cost of one call in USD. */
function ai_cost(string $model, int $promptTokens, int $completionTokens): float
{
    [$in, $out] = ai_price($model);
    return ($promptTokens / 1_000_000) * $in + ($completionTokens / 1_000_000) * $out;
}
