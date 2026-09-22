<?php
/** MySQL integration test. All writes use temporary tables on this connection. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once __DIR__ . '/../includes/auth.php';

function verify_registration(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$pdo = db();
// Finish creating every temporary table before calling production code.
// These names shadow real tables only on this connection and disappear on exit.
foreach (['users', 'subjects', 'user_points', 'enrollments', 'notifications', 'activity_logs'] as $table) {
    $definition = $pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
    $definition = preg_replace('/^  CONSTRAINT .*\n/m', '', $definition);
    $definition = preg_replace('/,\n\)/', "\n)", $definition);
    $pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $definition));
}
qx('INSERT INTO subjects (code,name,year_level) VALUES ("TEST1","Year One",1),("TEST2","Year Two",2),("TEST3","Year Three",3)');
$id = register_student('Test Student', 'year-two@example.invalid', 'testing-only-password', 'TEST', 'IT', 2);
verify_registration((int)qv('SELECT year_level FROM users WHERE id=?', [$id]) === 2, 'Student year was not saved.');
$enrolled = q('SELECT s.year_level FROM enrollments e JOIN subjects s ON s.id=e.subject_id WHERE e.user_id=?', [$id]);
verify_registration(count($enrolled) === 1 && (int)$enrolled[0]['year_level'] === 2, 'Registration enrolled a student in the wrong year.');
verify_registration((int)qv('SELECT COUNT(*) FROM user_points WHERE user_id=?', [$id]) === 1, 'Points record missing.');

$counts = [];
foreach (['users', 'user_points', 'enrollments', 'notifications'] as $table) {
    $counts[$table] = (int)qv('SELECT COUNT(*) FROM ' . $table);
}
// Make the last registration step fail, after all preceding inserts succeeded.
$pdo->exec('DROP TEMPORARY TABLE activity_logs');
$pdo->exec('CREATE TEMPORARY TABLE activity_logs (id INT) ENGINE=InnoDB');
$failed = false;
try {
    register_student('Rollback Student', 'rollback@example.invalid', 'testing-only-password', 'ROLLBACK', 'IT', 1);
} catch (PDOException $expected) {
    $failed = true;
}
verify_registration($failed && !$pdo->inTransaction(), 'Registration failure did not end its transaction.');
foreach ($counts as $table => $count) {
    verify_registration((int)qv('SELECT COUNT(*) FROM ' . $table) === $count,
        'Registration left a partial record in ' . $table . '.');
}
echo "Registration saves the selected year, enrolls only matching subjects and rolls back on failure. No permanent tables were changed.\n";
