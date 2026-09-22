<?php
/**
 * Written interface: the paragraph at the top of a dashboard, the wording of
 * an empty state, the choice of what to chart.
 *
 * All of it is cached hard. A dashboard that called a model on every page load
 * would be slow, expensive, and would reword itself while the reader was still
 * reading it; the cache key is built from the facts, so the wording only
 * changes when the numbers do.
 */
declare(strict_types=1);
require_once __DIR__ . '/AIService.php';

final class Narrator
{
    /**
     * The opening paragraph of a dashboard. Returns '' rather than filler when
     * the model is unreachable - a silent dashboard beats an apologetic one.
     */
    public static function narrate(array $user, array $facts): string
    {
        if (!$facts) return '';

        $lines = [];
        foreach ($facts as $k => $v) {
            $lines[] = is_scalar($v) ? "$k: $v" : "$k: " . json_encode($v, JSON_UNESCAPED_UNICODE);
        }

        $r = AIService::run('narrate.dashboard', [
            'role'  => (string)$user['role'],
            'name'  => (string)$user['name'],
            'facts' => implode("\n", $lines),
        ], ['user_id' => (int)$user['id'], 'context' => 'dashboard']);

        return trim((string)($r['data']['text'] ?? ''));
    }

    /**
     * Interface copy for a screen.
     *
     * $keys maps a key to the intent behind it ('empty_quizzes' => 'shown when
     * a student has no quizzes available yet'). The model returns one string
     * per key; anything it omits falls back to the shipped wording, so a screen
     * can never render blank labels.
     */
    public static function strings(string $screen, array $keys, array $fallback = [],
                                   string $locale = 'en-IN', string $audience = 'polytechnic students'): array
    {
        if (!$keys) return [];

        $spec = [];
        foreach ($keys as $k => $intent) $spec[] = "$k: $intent";

        $r = AIService::run('ui.strings', [
            'locale'   => $locale,
            'audience' => $audience,
            'keys'     => implode("\n", $spec),
        ], ['context' => 'ui:' . $screen]);

        // ui.strings has no fixed schema - the key set is per screen - so the
        // shape is checked here instead.
        $out = [];
        $strings = $r['data']['strings'] ?? [];
        foreach ($keys as $k => $_) {
            $v = is_array($strings) && isset($strings[$k]) && is_string($strings[$k]) ? trim($strings[$k]) : '';
            $out[$k] = $v !== '' ? $v : (string)($fallback[$k] ?? '');
        }
        return $out;
    }

    /**
     * Which metrics to chart, and how. The caller renders only the metrics it
     * actually holds, so a chart the model invents simply does not appear.
     */
    public static function charts(string $role, array $metrics, string $situation): array
    {
        $r = AIService::run('chart.select', [
            'role'      => $role,
            'metrics'   => implode(', ', $metrics),
            'situation' => $situation,
        ], ['context' => 'charts:' . $role]);

        $out = [];
        foreach (($r['data']['charts'] ?? []) as $c) {
            if (!in_array((string)$c['metric'], $metrics, true)) continue;   // no invented series
            $out[] = $c;
        }
        return $out;
    }
}
