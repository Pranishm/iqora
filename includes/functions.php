<?php
/**
 * Shared helpers: escaping, CSRF, flash messages, logging, formatting.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';

/** HTML-escape. */
function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Redirect and stop. */
function redirect(string $path): never { header('Location: ' . base_url($path)); exit; }

// --- CSRF -----------------------------------------------------------------
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}
function csrf_check(): void {
    $sent = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf']) || !is_string($sent) || !hash_equals($_SESSION['csrf'], $sent)) {
        http_response_code(419);
        die('Session expired or invalid request token. Please go back and retry.');
    }
}

// --- Flash messages -------------------------------------------------------
function flash(string $msg, string $type = 'info'): void {
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
}
function take_flash(): array {
    $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f;
}

// --- Logging (the LOGS box in the architecture) --------------------------
function log_activity(?int $userId, string $action, ?string $entity = null, ?int $entityId = null, ?string $detail = null): void {
    qx('INSERT INTO activity_logs (user_id, action, entity, entity_id, detail, ip_address) VALUES (?,?,?,?,?,?)',
       [$userId, $action, $entity, $entityId, $detail, $_SERVER['REMOTE_ADDR'] ?? null]);
}

// --- Notifications --------------------------------------------------------
function notify(int $userId, string $title, string $message, string $type = 'info', ?string $link = null): void {
    qx('INSERT INTO notifications (user_id, title, message, type, link) VALUES (?,?,?,?,?)',
       [$userId, $title, $message, $type, $link]);
}
function unread_count(int $userId): int {
    return (int) qv('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0', [$userId], 0);
}

// --- Formatting -----------------------------------------------------------
function pct(float $v, int $dp = 0): string { return number_format($v, $dp) . '%'; }

function mmss(int $seconds): string {
    return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
}

function ago(?string $datetime): string {
    if (!$datetime) return 'never';
    $d = (new DateTime($datetime))->getTimestamp();
    $diff = time() - $d;
    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return intdiv($diff, 60) . 'm ago';
    if ($diff < 86400)  return intdiv($diff, 3600) . 'h ago';
    if ($diff < 604800) return intdiv($diff, 86400) . 'd ago';
    return date('d M Y', $d);
}

/**
 * Human wording for a trend enum.
 *
 * The raw values ("new", "steady") cannot go straight into a sentence —
 * "new across 1 attempt" is not English. Each context needs a different
 * grammatical shape, so ask for the one you need.
 *
 * $form: 'sentence' -> its own sentence ("Your scores are improving.")
 *        'label'    -> a table cell ("Improving")
 *
 * Trailing clauses were tried first and read badly: "over 2 attempts and
 * slipping" attaches the trend to the attempt count rather than to the
 * student. A separate short sentence is unambiguous.
 */
function trend_phrase(string $trend, string $form = 'sentence'): string
{
    return match ($form) {
        'label' => match ($trend) {
            'improving' => 'Improving',
            'declining' => 'Slipping',
            'steady'    => 'Steady',
            default     => 'First attempt',
        },
        default => match ($trend) {
            'improving' => 'Your scores are improving.',
            'declining' => 'Your scores are slipping.',
            'steady'    => 'Your scores are holding steady.',
            default     => '',              // a single attempt has no trend yet
        },
    };
}

/**
 * Display name for a mastery status.
 *
 * Deliberately the same three words the chips and the heatmap legend use.
 * An earlier version returned friendlier synonyms ("Needs work"), which just
 * meant a student saw a chip reading "Weak" beside prose reading "needs work"
 * for the same thing.
 */
function status_label(string $status): string
{
    return match ($status) {
        'weak'     => 'Weak',
        'moderate' => 'Moderate',
        'strong'   => 'Strong',
        default    => 'Not assessed',
    };
}

/**
 * "1 quiz" / "3 quizzes" — pass an explicit plural for irregular words.
 */
function count_phrase(int $n, string $singular, ?string $plural = null): string
{
    return $n . ' ' . ($n === 1 ? $singular : ($plural ?? $singular . 's'));
}

/** "1 attempt" / "3 attempts" */
function attempts_phrase(int $n): string
{
    return count_phrase($n, 'attempt');
}

/** Join a list the way a person writes one: "a, b and c". */
function list_phrase(array $items): string
{
    $items = array_values(array_filter($items, static fn($i) => (string)$i !== ''));
    $n = count($items);
    if ($n === 0) return '';
    if ($n === 1) return (string)$items[0];
    $last = array_pop($items);
    return implode(', ', $items) . ' and ' . $last;
}

/** Map a 0-100 mastery score to a CSS status class. */
function status_class(string $status): string {
    return match ($status) {
        'weak'     => 'is-weak',
        'moderate' => 'is-moderate',
        'strong'   => 'is-strong',
        default    => 'is-none',
    };
}

/** Initials for the avatar chip. */
function initials(string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $s = '';
    foreach (array_slice($parts, 0, 2) as $p) $s .= mb_strtoupper(mb_substr($p, 0, 1));
    return $s !== '' ? $s : '?';
}

/** Extracts plain text from a .docx file. */
function extract_docx_text(string $filePath): ?string {
    if (!class_exists('ZipArchive')) return null;
    $zip = new ZipArchive();
    if ($zip->open($filePath) === true) {
        if (($index = $zip->locateName('word/document.xml')) !== false) {
            $data = $zip->getFromIndex($index);
            $zip->close();
            // Preserve paragraphs by adding newlines
            $data = str_replace('</w:p>', "\n", $data);
            return trim(strip_tags($data));
        }
        $zip->close();
    }
    return null;
}

/** Extracts plain text from a PDF file. (Mock for prototype) */
function extract_pdf_text(string $filePath): ?string {
    // In a real environment, we'd use smalot/pdfparser or pdftotext.
    // For this prototype, we return a mock syllabus text string so the AI can parse it.
    return "MOCK PDF CONTENT: This is an overall syllabus containing multiple subjects.
    
Subject: Artificial Intelligence
Semester: 5
Year: 3
Code: CS501
UNIT I - Search Algorithms
Blind Search
Heuristic Search

Subject: Advanced Database Systems
Semester: 5
Year: 3
Code: CS502
UNIT I - Transaction Management
ACID Properties
Concurrency Control";
}
