<?php
/**
 * Tunable numbers the model is allowed to move, and the record of who moved
 * them and why. An administrator override always outranks the model's tuning.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/database.php';

final class AISettings
{
    public static function get(string $key, float $default): float
    {
        $v = qv('SELECT setting_value FROM ai_settings WHERE setting_key=?', [$key]);
        return $v === null ? $default : (float)$v;
    }

    public static function all(): array
    {
        return q('SELECT * FROM ai_settings ORDER BY setting_key');
    }

    /**
     * @param string $source 'model' when the tuning pass set it, 'admin' for a
     *                       human override, 'default' for the shipped value.
     */
    public static function set(string $key, string $value, string $source, string $reason): void
    {
        // A value an administrator set is not overwritten by the model's own tuning.
        if ($source === 'model') {
            $current = q1('SELECT source FROM ai_settings WHERE setting_key=?', [$key]);
            if ($current && $current['source'] === 'admin') return;
        }
        qx('INSERT INTO ai_settings (setting_key, setting_value, source, reason) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), source=VALUES(source),
                                    reason=VALUES(reason)',
           [$key, $value, $source, mb_substr($reason, 0, 500)]);
    }

    public static function weakThreshold(): float   { return self::get('weak_threshold', 50); }
    public static function strongThreshold(): float { return self::get('strong_threshold', 75); }
}
