<?php
/**
 * HexMind - global configuration.
 */
declare(strict_types=1);

// --- Database -------------------------------------------------------------
define('DB_HOST', getenv('DB_HOST') !== false ? getenv('DB_HOST') : '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') !== false ? getenv('DB_PORT') : '3306');
define('DB_NAME', getenv('DB_NAME') !== false ? getenv('DB_NAME') : 'hexmind');
define('DB_USER', getenv('DB_USER') !== false ? getenv('DB_USER') : 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');

// --- Application ----------------------------------------------------------
define('APP_NAME',    'IQORA');
define('APP_TAGLINE', 'AI-based Smart Adaptive Learning Platform');
define('APP_ORG',     'PSG Polytechnic College, Coimbatore');

/** Base URL path, auto-detected from the script location. */
function base_url(string $path = ''): string {
    static $root = null;
    if ($root === null) {
        $dir  = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
        // Walk up out of student/ teacher/ admin/ api/ so links resolve from any depth.
        foreach (['/student', '/teacher', '/admin', '/api'] as $sub) {
            if (str_ends_with($dir, $sub)) { $dir = substr($dir, 0, -strlen($sub)); break; }
        }
        $root = rtrim($dir, '/');
    }
    return $root . '/' . ltrim($path, '/');
}

// --- AI Analysis Engine tuning -------------------------------------------
// Mastery score = weighted blend of the four measured signals.
define('W_ACCURACY',    0.60);   // marks / correctness
define('W_SPEED',       0.20);   // time taken vs expected
define('W_CONSISTENCY', 0.10);   // variance across attempts
define('W_TREND',       0.10);   // improving vs declining

define('WEAK_THRESHOLD',   50);  // mastery < 50  => weak
define('STRONG_THRESHOLD', 75);  // mastery >= 75 => strong

// --- External AI model API (optional) ------------------------------------
// Optional Anthropic Messages-compatible endpoint. The local study assistant
// works without a model. Deployment must explicitly opt in and supply a real
// model identifier and key; credentials never belong in this file.
define('AI_API_URL', trim((string)(getenv('AI_API_URL') ?: 'https://api.anthropic.com/v1/messages')));
define('AI_API_KEY', trim((string)(getenv('AI_API_KEY') ?: '')));
define('AI_API_MODEL', trim((string)(getenv('AI_API_MODEL') ?: '')));
define('AI_API_ENABLED', filter_var(getenv('AI_API_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN)
    && AI_API_KEY !== '' && AI_API_MODEL !== ''
    && filter_var(AI_API_URL, FILTER_VALIDATE_URL) !== false
    && strtolower((string)parse_url(AI_API_URL, PHP_URL_SCHEME)) === 'https');

// --- Session --------------------------------------------------------------
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

date_default_timezone_set('Asia/Kolkata');
