<?php
/**
 * HexMind - demo activity generator.
 *
 * Simulates realistic quiz attempts for the seeded students so the analysis
 * engine, learning paths, dashboards and the teacher heatmap all have data.
 * Also serves as an end-to-end exercise of the full pipeline.
 *
 * Run:  php sql/demo_activity.php
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';
require_once __DIR__ . '/../lib/PathGenerator.php';
require_once __DIR__ . '/../lib/Gamification.php';

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

mt_srand(20260902);   // deterministic runs

/**
 * Per-student skill profile: probability of answering a topic correctly.
 * Keyed by topic id; anything unlisted uses the student default.
 */
// 'pace' multiplies the expected time per question, so a value below 1 means
// this student answers faster than expected. Each profile is shaped to land on
// a different learning type, so the classifier's range is visible in the demo.
//
// Keys are user ids. Students only ever attempt quizzes from their own year,
// which the plan below derives from the enrollments table.
$profiles = [
    // ---- Year 3 (DIT-III) ----
    3  => ['default' => 0.90, 'pace' => 1.70, 'topics' => [2 => 0.45, 15 => 0.50]],   // Methodical
    4  => ['default' => 0.42, 'pace' => 0.45, 'topics' => [2 => 0.25, 4 => 0.30, 13 => 0.35]], // Rushing
    5  => ['default' => 0.62, 'pace' => 0.95, 'topics' => [10 => 0.34, 15 => 0.38, 5 => 0.45]], // Improving
    6  => ['default' => 0.48, 'pace' => 1.45, 'topics' => [2 => 0.28, 3 => 0.40, 8 => 0.38, 13 => 0.32]], // Needs Support
    7  => ['default' => 0.92, 'pace' => 0.70, 'topics' => [15 => 0.60]],              // Confident

    // ---- Year 2 (DIT-II) ----
    8  => ['default' => 0.88, 'pace' => 0.72, 'topics' => [29 => 0.55]],              // Confident
    9  => ['default' => 0.58, 'pace' => 1.05, 'topics' => [26 => 0.35, 29 => 0.30]],  // Developing
    10 => ['default' => 0.45, 'pace' => 0.48, 'topics' => [25 => 0.30, 29 => 0.25]],  // Rushing
    11 => ['default' => 0.86, 'pace' => 1.65, 'topics' => [26 => 0.50]],              // Methodical
    12 => ['default' => 0.46, 'pace' => 1.40, 'topics' => [26 => 0.28, 29 => 0.30, 30 => 0.35]], // Needs Support

    // ---- Year 1 (DIT-I) ----
    13 => ['default' => 0.91, 'pace' => 0.75, 'topics' => []],                        // Confident
    14 => ['default' => 0.60, 'pace' => 1.00, 'topics' => [17 => 0.35, 23 => 0.40]],  // Developing
    15 => ['default' => 0.84, 'pace' => 1.60, 'topics' => [17 => 0.48]],              // Methodical
    16 => ['default' => 0.44, 'pace' => 0.46, 'topics' => [17 => 0.28, 22 => 0.32]],  // Rushing
    17 => ['default' => 0.47, 'pace' => 1.42, 'topics' => [17 => 0.30, 18 => 0.35, 23 => 0.32]], // Needs Support
];

// Fill in each student's name and build their quiz plan from the subjects their
// year actually studies. Roughly two thirds of available quizzes are attempted,
// so participation is realistic rather than perfect.
$plan = [];
foreach (array_keys($profiles) as $uid) {
    $u = q1('SELECT name, year_level FROM users WHERE id=?', [$uid]);
    if (!$u) { unset($profiles[$uid]); continue; }
    $profiles[$uid]['name'] = $u['name'];
    $profiles[$uid]['year'] = (int)$u['year_level'];

    $quizzes = array_column(q(
        'SELECT qz.id FROM quizzes qz
           JOIN enrollments e ON e.subject_id = qz.subject_id
                             AND e.user_id = ? AND e.role_in = "student"
          WHERE qz.is_active = 1
          ORDER BY qz.subject_id, qz.id', [$uid]), 'id');

    $take = max(1, (int) round(count($quizzes) * (mt_rand(60, 85) / 100)));
    shuffle($quizzes);
    $chosen = array_slice($quizzes, 0, $take);
    sort($chosen);

    $rounds = [];
    foreach ($chosen as $qid) {
        $topicId = (int) qv('SELECT topic_id FROM quizzes WHERE id=?', [$qid], 0);
        // Retake the topics this student is weak on, so a trend can form.
        $rounds[$qid] = isset($profiles[$uid]['topics'][$topicId]) ? 2 : 1;
    }
    $plan[$uid] = $rounds;
}

echo "HexMind demo activity generator\n";
echo str_repeat('=', 62), "\n";

// Clear any previous simulated history so the script is repeatable.
qx('DELETE FROM quiz_attempts');
qx('DELETE FROM topic_performance');
qx('DELETE FROM learning_paths');
qx('DELETE FROM reminders');
qx('DELETE FROM user_badges');
qx('DELETE FROM notifications');
qx('UPDATE user_points SET points=0, level=1, streak_days=0, last_activity=NULL');

$attemptCount = 0;

foreach ($plan as $uid => $quizPlan) {
    $profile = $profiles[$uid];
    $daysAgo = 21;

    foreach ($quizPlan as $quizId => $rounds) {
        $quiz = q1('SELECT * FROM quizzes WHERE id=?', [$quizId]);
        $questions = q('SELECT * FROM questions WHERE quiz_id=? ORDER BY id', [$quizId]);
        if (!$quiz || !$questions) continue;

        for ($round = 1; $round <= $rounds; $round++) {
            $daysAgo = max(0, $daysAgo - mt_rand(1, 3));
            // Place the attempt at a plausible hour on that day. Building the
            // string as "-0 days 14 hours" would ADD 14 hours and date the
            // attempt in the future, which then renders as "just now".
            $day = strtotime("-{$daysAgo} days");
            $ts  = mktime(mt_rand(9, 19), mt_rand(0, 59), 0,
                          (int)date('n', $day), (int)date('j', $day), (int)date('Y', $day));
            if ($ts > time()) $ts = time() - mt_rand(1800, 10800);
            $when = date('Y-m-d H:i:s', $ts);

            $topicId = (int)$quiz['topic_id'];
            $base    = $profile['topics'][$topicId] ?? $profile['default'];
            // Later rounds improve: revision is working.
            $pCorrect = min(0.97, $base + ($round - 1) * 0.18);

            $totalMarks = array_sum(array_map(static fn($q) => (int)$q['marks'], $questions));
            qx('INSERT INTO quiz_attempts (user_id, quiz_id, started_at, total_marks, status)
                VALUES (?,?,?,?,"in_progress")', [$uid, $quizId, $when, $totalMarks]);
            $attemptId = (int) db()->lastInsertId();

            $score = 0; $correct = 0; $elapsed = 0;
            foreach ($questions as $qn) {
                $isCorrect = (mt_rand(1, 1000) / 1000) <= $pCorrect ? 1 : 0;
                if ($isCorrect) { $score += (int)$qn['marks']; $correct++; }

                // Wrong answers and a slower pace both stretch the time taken.
                $factor = $profile['pace'] * ($isCorrect ? 1.0 : 1.45) * (mt_rand(75, 130) / 100);
                $spent  = max(4, (int) round((int)$qn['expected_sec'] * $factor));
                $elapsed += $spent;

                qx('INSERT INTO attempt_answers (attempt_id, question_id, topic_id, selected_option, is_correct, time_taken_sec)
                    VALUES (?,?,?,?,?,?)',
                   [$attemptId, (int)$qn['id'], $topicId,
                    $isCorrect ? strtoupper((string)$qn['correct_option']) : wrongOption((string)$qn['correct_option']),
                    $isCorrect, $spent]);
            }

            $elapsed  = min($elapsed, (int)$quiz['time_limit_sec']);
            $accuracy = round($correct / count($questions) * 100, 2);
            qx('UPDATE quiz_attempts SET submitted_at=?, score=?, total_marks=?, accuracy=?, time_taken_sec=?, status="submitted"
                 WHERE id=?', [$when, $score, $totalMarks, $accuracy, $elapsed, $attemptId]);

            Gamification::afterAttempt($uid, [
                'accuracy' => $accuracy, 'quiz_id' => $quizId, 'time_taken_sec' => $elapsed,
            ]);
            $attemptCount++;
        }
    }

    // Run the full analysis + path chain for this student.
    AnalysisEngine::analyseUser($uid);
    PathGenerator::generate($uid);

    $s = AnalysisEngine::summary($uid);
    printf("  Y%d  %-18s %2d quizzes | avg mastery %5.1f%% | weak %d, moderate %d, strong %d\n",
        $profile['year'], $profile['name'], $s['quizzes'], $s['avg_mastery'],
        $s['weak'], $s['moderate'], $s['strong']);
}

/** Pick any option other than the correct one. */
function wrongOption(string $correct): string
{
    $opts = array_values(array_diff(['A', 'B', 'C', 'D'], [strtoupper($correct)]));
    return $opts[array_rand($opts)];
}

echo str_repeat('-', 62), "\n";
printf("Attempts generated: %d\n", $attemptCount);
printf("topic_performance rows: %d\n", (int) qv('SELECT COUNT(*) FROM topic_performance'));
printf("learning paths: %d (active: %d)\n",
    (int) qv('SELECT COUNT(*) FROM learning_paths'),
    (int) qv('SELECT COUNT(*) FROM learning_paths WHERE status="active"'));
printf("path items: %d\n", (int) qv('SELECT COUNT(*) FROM learning_path_items'));
printf("reminders: %d\n", (int) qv('SELECT COUNT(*) FROM reminders'));
printf("badges awarded: %d\n", (int) qv('SELECT COUNT(*) FROM user_badges'));
echo "Done.\n";
