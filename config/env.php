<?php
/**
 * .env loader.
 *
 * Credentials live in HexMind/.env, which is git-ignored and never served
 * (blocked by .htaccess and router.php). Anything already present in the real
 * environment wins, so a production host can set variables its own way and
 * never ship a file.
 */
declare(strict_types=1);

function env_load(?string $file = null): void
{
    static $loaded = false;
    if ($loaded) return;
    $loaded = true;

    $file ??= dirname(__DIR__) . '/.env';
    if (!is_readable($file)) return;

    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (!str_contains($line, '=')) continue;

        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);

        // Strip one layer of matching quotes; values with '#' inside quotes survive.
        if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        } elseif (str_contains($value, ' #')) {
            $value = trim(substr($value, 0, strpos($value, ' #')));
        }

        if ($key === '' || getenv($key) !== false) continue;   // real environment wins
        putenv("$key=$value");
        $_ENV[$key] = $value;
    }
}

/** Read a variable, with a default. */
function env(string $key, string $default = ''): string
{
    env_load();
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : trim((string)$v);
}

/** Read a boolean-ish variable. */
function env_bool(string $key, bool $default = false): bool
{
    $v = env($key, $default ? 'true' : 'false');
    return filter_var($v, FILTER_VALIDATE_BOOLEAN);
}

/** Read an integer variable. */
function env_int(string $key, int $default): int
{
    $v = env($key, (string)$default);
    return is_numeric($v) ? (int)$v : $default;
}
