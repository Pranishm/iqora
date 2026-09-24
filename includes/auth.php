<?php
/**
 * Authentication service - the AUTHENTICATION box in the backend tier.
 */
declare(strict_types=1);
require_once __DIR__ . '/functions.php';

function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    static $cached = null;
    if ($cached === null) {
        $cached = q1('SELECT * FROM users WHERE id=? AND is_active=1', [(int)$_SESSION['uid']]) ?? false;
    }
    return $cached ?: null;
}

function is_logged_in(): bool { return current_user() !== null; }

function attempt_login(string $email, string $password): ?array {
    $u = q1('SELECT * FROM users WHERE email=?', [strtolower(trim($email))]);
    if (!$u || !$u['is_active'] || !password_verify($password, $u['password_hash'])) {
        log_activity($u['id'] ?? null, 'login_failed', 'user', $u['id'] ?? null, $email);
        return null;
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    qx('UPDATE users SET last_login=NOW() WHERE id=?', [$u['id']]);
    log_activity((int)$u['id'], 'login', 'user', (int)$u['id']);
    return $u;
}

function register_student(string $name, string $email, string $password, string $roll, string $dept, int $yearLevel): int {
    if (!in_array($yearLevel, [1, 2, 3], true)) {
        throw new InvalidArgumentException('Choose a valid year of study.');
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        qx('INSERT INTO users (name,email,password_hash,role,roll_no,department,avatar_seed,year_level) VALUES (?,?,?,?,?,?,?,?)',
           [$name, strtolower(trim($email)), $hash, 'student', $roll, $dept, initials($name), $yearLevel]);
        $id = (int)$pdo->lastInsertId();
        qx('INSERT INTO user_points (user_id) VALUES (?)', [$id]);
        qx('INSERT INTO enrollments (user_id, subject_id, role_in)
            SELECT ?, id, "student" FROM subjects WHERE year_level=?', [$id, $yearLevel]);
        notify($id, 'Welcome to IQORA',
               'Take any topic quiz to get your first study plan.', 'success', 'student/quizzes.php');
        log_activity($id, 'register', 'user', $id);
        $pdo->commit();
        return $id;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

function logout(): void {
    log_activity($_SESSION['uid'] ?? null, 'logout');
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/** Guard: require a logged-in user, optionally of specific roles. */
function require_login(string ...$roles): array {
    $u = current_user();
    if (!$u) { 
        $_SESSION['intended'] = $_SERVER['REQUEST_URI'] ?? null; 
        $frontend = getenv('FRONTEND_URL') ?: 'https://iqora-seven.vercel.app';
        redirect(rtrim($frontend, '/') . '/login.html'); 
    }
    if ($roles && !in_array($u['role'], $roles, true)) {
        http_response_code(403);
        die('<h2 style="font-family:system-ui;padding:2rem">403 - Not authorised for this area.</h2>');
    }
    return $u;
}

/** Landing page for a role. */
function home_for(string $role): string {
    return match ($role) {
        'admin'   => 'admin/dashboard.php',
        'teacher' => 'teacher/dashboard.php',
        default   => 'student/dashboard.php',
    };
}
