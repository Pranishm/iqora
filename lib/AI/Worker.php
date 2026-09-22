<?php
/**
 * The self-running layer.
 *
 * Every job type the platform performs without being asked. Each handler takes
 * the job payload and returns a one-line result for the job log, or throws -
 * AIJobs::fail then backs it off and retries, and gives up after four attempts
 * leaving the error in place rather than silently dropping the work.
 *
 * Run by cron/run_jobs.php on a schedule, and drained opportunistically by
 * api/work.php so a machine without cron (a demo laptop) still keeps up.
 */
declare(strict_types=1);
require_once __DIR__ . '/AIService.php';
require_once __DIR__ . '/AIJobs.php';
require_once __DIR__ . '/AISettings.php';
require_once __DIR__ . '/Evaluator.php';
require_once __DIR__ . '/../AnalysisEngine.php';
require_once __DIR__ . '/../PathGenerator.php';
require_once __DIR__ . '/../QuestionGenerator.php';
require_once __DIR__ . '/../Gamification.php';

final class Worker
{
    /** Run up to $limit due jobs. Returns [done, failed]. */
    public static function drain(int $limit = 5, ?callable $log = null): array
    {
        $done = $failed = 0;
        for ($i = 0; $i < $limit; $i++) {
            $job = AIJobs::claim();
            if (!$job) break;

            $started = microtime(true);
            try {
                $result = self::run((string)$job['job_type'], (array)$job['payload']);
                AIJobs::done((int)$job['id'], $result);
                $done++;
                $log && $log(sprintf('  ok   #%d %-20s %5.1fs  %s', $job['id'], $job['job_type'],
                                     microtime(true) - $started, $result));
            } catch (Throwable $e) {
                AIJobs::fail((int)$job['id'], $e->getMessage(), (int)$job['attempts']);
                $failed++;
                $log && $log(sprintf('  FAIL #%d %-20s %5.1fs  %s', $job['id'], $job['job_type'],
                                     microtime(true) - $started, $e->getMessage()));
            }
        }
        return [$done, $failed];
    }

    /** Dispatch one job. */
    public static function run(string $type, array $p): string
    {
        return match ($type) {
            'evaluate_attempt'  => self::evaluateAttempt($p),
            'integrity_check'   => self::integrityCheck($p),
            'score_mastery'     => self::scoreMastery($p),
            'rewrite_path'      => self::rewritePath($p),
            'bank_topup'        => self::bankTopUp($p),
            'verify_questions'  => self::verifyQuestions($p),
            'match_resources'   => self::matchResources($p),
            'write_content'     => self::writeContent($p),
            'content_freshness' => self::contentFreshness($p),
            'write_reminders'   => self::writeReminders($p),
            'nudge'             => self::nudge($p),
            'award_badge'       => self::awardBadge($p),
            'class_report'      => self::classReport($p),
            'tune_thresholds'   => self::tuneThresholds($p),
            'calibrate_items'   => self::calibrateItems($p),
            'self_monitor'      => self::selfMonitor($p),
            'cost_review'       => self::costReview($p),
            default             => throw new InvalidArgumentException("Unknown job type: $type"),
        };
    }

    /* ---------------------------------------------------------------- */
    /*  Assessment follow-up                                             */
    /* ---------------------------------------------------------------- */

    private static function evaluateAttempt(array $p): string
    {
        $r = Evaluator::evaluate((int)($p['attempt_id'] ?? 0));
        if ($r['marked'] === 0) return 'Nothing to mark';

        // Marking may have changed correctness on written answers, so the
        // measured signals have to be recomputed before mastery is scored.
        $attempt = q1('SELECT user_id FROM quiz_attempts WHERE id=?', [(int)$p['attempt_id']]);
        if ($attempt && $r['changed'] > 0) {
            AnalysisEngine::analyseUser((int)$attempt['user_id']);
        }
        return sprintf('%d marked, %d misconceptions, %d regraded',
                       $r['marked'], $r['misconceptions'], $r['changed']);
    }

    private static function integrityCheck(array $p): string
    {
        $r = Evaluator::integrity((int)($p['attempt_id'] ?? 0));
        return ($r['flag'] ?? false) ? 'Flagged: ' . ($r['reason'] ?? '') : 'No integrity concern';
    }

    private static function scoreMastery(array $p): string
    {
        $r = AnalysisEngine::aiScore((int)($p['user_id'] ?? 0), (int)($p['topic_id'] ?? 0));
        if (empty($r['scored'])) return 'Not scored: ' . ($r['reason'] ?? 'no data');

        // A topic that has just been judged weak is worth more questions than
        // the bank may hold, and the student will need something to read.
        if ($r['status'] === 'weak') {
            AIJobs::push('bank_topup', ['topic_id' => (int)$p['topic_id']],
                         ['dedupe' => 'bank_topup:' . (int)$p['topic_id'], 'priority' => 5]);
            AIJobs::push('write_content', ['topic_id' => (int)$p['topic_id'], 'user_id' => (int)$p['user_id']],
                         ['dedupe' => 'write_content:' . (int)$p['topic_id'], 'priority' => 4]);
        }
        return sprintf('%s %d/100 - %s', $r['verdict'], $r['mastery'], $r['justification']);
    }

    private static function rewritePath(array $p): string
    {
        $id = PathGenerator::generateWithAI((int)($p['user_id'] ?? 0));
        return $id ? "Path #$id written" : 'No path needed, or the model declined';
    }

    /* ---------------------------------------------------------------- */
    /*  Content                                                          */
    /* ---------------------------------------------------------------- */

    private static function bankTopUp(array $p): string
    {
        $r = QuestionGenerator::topUp((int)($p['topic_id'] ?? 0), (int)($p['want'] ?? 6));
        return $r['reason'];
    }

    /** Give quarantined questions a second, independent hearing. */
    private static function verifyQuestions(array $p): string
    {
        $limit = max(1, min(20, (int)($p['limit'] ?? 5)));
        $rows = q('SELECT * FROM questions WHERE is_approved=0 AND source="ai"
                    ORDER BY id LIMIT ' . $limit);
        if (!$rows) return 'Nothing quarantined';

        $cleared = 0;
        foreach ($rows as $qn) {
            $v = QuestionGenerator::verify([
                'question' => $qn['question_text'], 'option_a' => $qn['option_a'],
                'option_b' => $qn['option_b'], 'option_c' => $qn['option_c'],
                'option_d' => $qn['option_d'], 'correct_option' => $qn['correct_option'],
            ]);
            if ($v['approved']) {
                qx('UPDATE questions SET is_approved=1 WHERE id=?', [(int)$qn['id']]);
                $cleared++;
            }
        }
        return sprintf('%d of %d cleared on review', $cleared, count($rows));
    }

    private static function matchResources(array $p): string
    {
        $topicId = (int)($p['topic_id'] ?? 0);
        $topic = q1('SELECT t.id, t.name, s.name AS subject FROM topics t
                      JOIN subjects s ON s.id=t.subject_id WHERE t.id=?', [$topicId]);
        if (!$topic) return 'Topic gone';

        // Candidates come from the whole subject, so a resource filed under a
        // sibling topic can still be matched where it genuinely helps.
        $cands = q('SELECT r.id, r.title, r.type, r.description, r.difficulty, r.est_minutes
                      FROM resources r JOIN topics t2 ON t2.id=r.topic_id
                     WHERE t2.subject_id=(SELECT subject_id FROM topics WHERE id=?)
                     ORDER BY r.topic_id=? DESC, r.id LIMIT 30', [$topicId, $topicId]);
        if (!$cands) return 'No resources to match';

        $lines = array_map(static fn($c) => sprintf('%d | %s | %s | %s | %dmin', (int)$c['id'],
            $c['title'], $c['type'], mb_substr((string)$c['description'], 0, 120), (int)$c['est_minutes']), $cands);

        $r = AIService::run('resource.match', [
            'topic' => $topic['name'], 'subject' => $topic['subject'],
            'candidates' => implode("\n", $lines),
        ], ['context' => 'topic:' . $topicId]);

        $valid = array_column($cands, 'id');
        $n = 0;
        foreach (($r['data']['matches'] ?? []) as $m) {
            if (!in_array((string)$m['resource_id'], array_map('strval', $valid), true)) continue;
            qx('INSERT INTO resource_matches (topic_id, resource_id, score, reason) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE score=VALUES(score), reason=VALUES(reason)',
               [$topicId, (int)$m['resource_id'], (int)$m['score'], mb_substr((string)$m['reason'], 0, 300)]);
            $n++;
        }
        return "$n resources matched";
    }

    private static function writeContent(array $p): string
    {
        $topicId = (int)($p['topic_id'] ?? 0);
        $variant = (string)($p['variant'] ?? 'default');
        $topic = q1('SELECT t.*, s.name AS subject FROM topics t JOIN subjects s ON s.id=t.subject_id
                      WHERE t.id=?', [$topicId]);
        if (!$topic) return 'Topic gone';

        $misc = '';
        if (!empty($p['user_id'])) {
            $misc = (string)qv('SELECT label FROM misconceptions WHERE user_id=? AND topic_id=?
                                 AND status="open" ORDER BY times_seen DESC LIMIT 1',
                               [(int)$p['user_id'], $topicId], '');
        }

        $r = AIService::run('content.remedial', [
            'subject' => $topic['subject'], 'topic' => $topic['name'],
            'level' => $variant === 'simple' ? 'first-year, plain language' : 'polytechnic diploma',
            'misconception' => $misc,
        ], ['context' => 'topic:' . $topicId]);
        if (!$r['ok']) return 'Model declined; nothing stored';

        qx('INSERT INTO generated_content (topic_id, variant, payload, model, prompt_version, read_minutes, is_stale)
            VALUES (?,?,?,?,?,?,0)
            ON DUPLICATE KEY UPDATE payload=VALUES(payload), model=VALUES(model),
                                    prompt_version=VALUES(prompt_version),
                                    read_minutes=VALUES(read_minutes), is_stale=0',
           [$topicId, $variant, json_encode($r['data'], JSON_UNESCAPED_UNICODE), $r['meta']['model'],
            $r['meta']['prompt_version'], (int)$r['data']['read_minutes']]);

        AIJobs::push('match_resources', ['topic_id' => $topicId],
                     ['dedupe' => 'match_resources:' . $topicId, 'priority' => 6]);
        return 'Notes written for ' . $topic['name'];
    }

    private static function contentFreshness(array $p): string
    {
        $staleDays = (int)AISettings::get('content_stale_days', 45);
        $rows = q('SELECT gc.*, t.name AS topic FROM generated_content gc
                    JOIN topics t ON t.id=gc.topic_id
                   WHERE gc.is_stale=0 AND gc.updated_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                   ORDER BY gc.updated_at LIMIT 5', [$staleDays]);
        if (!$rows) return 'All content is current';

        $marked = 0;
        foreach ($rows as $c) {
            $readers = (int)qv('SELECT COUNT(DISTINCT tp.user_id) FROM topic_performance tp
                                 WHERE tp.topic_id=?', [(int)$c['topic_id']], 0);
            $weak = (int)qv('SELECT COUNT(*) FROM topic_performance WHERE topic_id=? AND status="weak"',
                            [(int)$c['topic_id']], 0);
            $r = AIService::run('content.freshness', [
                'topic' => $c['topic'],
                'age_days' => (int)((time() - strtotime((string)$c['updated_at'])) / 86400),
                'views' => (int)$c['views'], 'still_weak' => $weak, 'readers' => $readers,
            ], ['context' => 'topic:' . (int)$c['topic_id']]);

            if ($r['data']['regenerate'] ?? false) {
                qx('UPDATE generated_content SET is_stale=1 WHERE id=?', [(int)$c['id']]);
                AIJobs::push('write_content', ['topic_id' => (int)$c['topic_id'], 'variant' => $c['variant']],
                             ['dedupe' => 'write_content:' . (int)$c['topic_id'], 'priority' => 6]);
                $marked++;
            }
        }
        return "$marked of " . count($rows) . ' marked for rewriting';
    }

    /* ---------------------------------------------------------------- */
    /*  Student contact                                                  */
    /* ---------------------------------------------------------------- */

    private static function writeReminders(array $p): string
    {
        $userId = (int)($p['user_id'] ?? 0);
        $user = q1('SELECT name FROM users WHERE id=? AND role="student"', [$userId]);
        if (!$user) return 'No such student';

        $rows = q('SELECT tp.topic_id, t.name AS topic, tp.mastery_score, tp.trend,
                          DATEDIFF(NOW(), tp.last_attempt_at) AS days_since
                     FROM topic_performance tp JOIN topics t ON t.id=tp.topic_id
                    WHERE tp.user_id=? AND tp.questions_seen>0
                    ORDER BY tp.last_attempt_at DESC LIMIT 12', [$userId]);
        if (!$rows) return 'No history to schedule from';

        $lines = array_map(static fn($r) => sprintf('%d | %s | %d%% | %s days ago | %s',
            (int)$r['topic_id'], $r['topic'], round((float)$r['mastery_score']),
            $r['days_since'] ?? '?', $r['trend']), $rows);

        $r = AIService::run('revision.schedule', [
            'name' => $user['name'], 'history' => implode("\n", $lines),
        ], ['user_id' => $userId, 'context' => 'revision']);

        $valid = array_map('intval', array_column($rows, 'topic_id'));
        $n = 0;
        foreach (($r['data']['reminders'] ?? []) as $rem) {
            if (!in_array((int)$rem['topic_id'], $valid, true)) continue;
            $due = date('Y-m-d', strtotime('+' . (int)$rem['days_from_now'] . ' days'));
            if (qv('SELECT 1 FROM reminders WHERE user_id=? AND topic_id=? AND due_date=? AND status="pending"',
                   [$userId, (int)$rem['topic_id'], $due])) continue;
            qx('INSERT INTO reminders (user_id, topic_id, title, message, due_date, written_by)
                VALUES (?,?,?,?,?,"ai")',
               [$userId, (int)$rem['topic_id'], mb_substr((string)$rem['title'], 0, 160),
                mb_substr((string)$rem['message'], 0, 300), $due]);
            $n++;
        }
        return "$n revisions scheduled";
    }

    /**
     * Decide whether to contact a student at all. Most runs correctly send
     * nothing: the model is asked to justify silence as readily as a message.
     */
    private static function nudge(array $p): string
    {
        $userId = (int)($p['user_id'] ?? 0);
        $user = q1('SELECT u.name, up.streak_days, up.last_activity
                      FROM users u LEFT JOIN user_points up ON up.user_id=u.id
                     WHERE u.id=? AND u.role="student" AND u.is_active=1', [$userId]);
        if (!$user) return 'No such student';

        $weak    = (int)qv('SELECT COUNT(*) FROM topic_performance WHERE user_id=? AND status="weak"', [$userId], 0);
        $pending = (int)qv('SELECT COUNT(*) FROM learning_path_items li
                              JOIN learning_paths lp ON lp.id=li.path_id
                             WHERE lp.user_id=? AND lp.status="active" AND li.status="pending"', [$userId], 0);
        $recent  = (int)qv('SELECT COUNT(*) FROM notifications WHERE user_id=?
                             AND created_at > DATE_SUB(NOW(), INTERVAL 7 DAY)', [$userId], 0);

        $r = AIService::run('nudge.write', [
            'name' => $user['name'],
            'last_active' => $user['last_activity'] ?: 'never',
            'streak' => (int)($user['streak_days'] ?? 0),
            'weak_count' => $weak, 'pending' => $pending, 'recent_messages' => $recent,
            'occasion' => (string)($p['occasion'] ?? 'routine weekly check'),
        ], ['user_id' => $userId, 'context' => 'nudge']);

        if (!($r['data']['send'] ?? false) || trim((string)$r['data']['message']) === '') {
            return 'Stayed quiet: ' . ($r['data']['reason'] ?? '');
        }
        notify($userId, mb_substr((string)$r['data']['title'], 0, 160),
               mb_substr((string)$r['data']['message'], 0, 400), (string)$r['data']['type'],
               'student/learning_path.php');
        return 'Sent: ' . $r['data']['title'];
    }

    private static function awardBadge(array $p): string
    {
        $userId  = (int)($p['user_id'] ?? 0);
        $attempt = q1('SELECT qa.*, qz.title FROM quiz_attempts qa JOIN quizzes qz ON qz.id=qa.quiz_id
                        WHERE qa.id=?', [(int)($p['attempt_id'] ?? 0)]);
        $user = q1('SELECT name FROM users WHERE id=?', [$userId]);
        if (!$attempt || !$user) return 'Nothing to award for';

        $existing = implode(', ', array_column(
            q('SELECT b.name FROM user_badges ub JOIN badges b ON b.id=ub.badge_id WHERE ub.user_id=?',
              [$userId]), 'name')) ?: 'none';

        $r = AIService::run('gamify.award', [
            'name' => $user['name'],
            'event' => sprintf('Scored %d/%d (%.0f%%) on "%s" in %d seconds',
                (int)$attempt['score'], (int)$attempt['total_marks'], (float)$attempt['accuracy'],
                $attempt['title'], (int)$attempt['time_taken_sec']),
            'existing' => $existing,
        ], ['user_id' => $userId, 'context' => 'badge']);

        $d = $r['data'];
        if (!($d['award'] ?? false) || trim((string)$d['code']) === '') return 'No badge earned';

        $code = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$d['code'])) ?: 'earned';
        $badgeId = qv('SELECT id FROM badges WHERE code=?', [$code]);
        if (!$badgeId) {
            qx('INSERT INTO badges (code, name, description, icon) VALUES (?,?,?,?)',
               [$code, mb_substr((string)$d['name'], 0, 100), mb_substr((string)$d['description'], 0, 255),
                mb_substr((string)$d['icon'], 0, 20)]);
            $badgeId = db()->lastInsertId();
        }
        if (qv('SELECT 1 FROM user_badges WHERE user_id=? AND badge_id=?', [$userId, (int)$badgeId])) {
            return 'Already held';
        }
        qx('INSERT INTO user_badges (user_id, badge_id) VALUES (?,?)', [$userId, (int)$badgeId]);
        Gamification::addPoints($userId, (int)$d['points']);
        notify($userId, 'Badge earned: ' . $d['name'], (string)($d['reason'] ?: $d['description']),
               'success', 'student/achievements.php');
        return 'Awarded ' . $d['name'];
    }

    /* ---------------------------------------------------------------- */
    /*  Teaching and platform                                            */
    /* ---------------------------------------------------------------- */

    private static function classReport(array $p): string
    {
        $subjectId = isset($p['subject_id']) ? (int)$p['subject_id'] : null;
        $period    = (string)($p['period'] ?? date('\WW, Y'));

        $where  = $subjectId ? 'AND t.subject_id = ?' : '';
        $params = $subjectId ? [$subjectId] : [];

        $topics = q("SELECT t.name AS topic, s.name AS subject,
                            ROUND(AVG(tp.mastery_score)) avg_mastery,
                            SUM(tp.status='weak') weak_students, COUNT(*) scored
                       FROM topic_performance tp
                       JOIN topics t   ON t.id = tp.topic_id
                       JOIN subjects s ON s.id = t.subject_id
                      WHERE tp.questions_seen > 0 $where
                      GROUP BY t.id ORDER BY avg_mastery ASC LIMIT 15", $params);
        if (!$topics) return 'No mastery data to report on';

        $lines = array_map(static fn($t) => sprintf('%s (%s) | %d%% | %d weak | %d scored',
            $t['topic'], $t['subject'], (int)$t['avg_mastery'], (int)$t['weak_students'],
            (int)$t['scored']), $topics);

        $students = (int)qv('SELECT COUNT(DISTINCT user_id) FROM topic_performance', [], 0);
        $attempts = (int)qv('SELECT COUNT(*) FROM quiz_attempts WHERE status="submitted"
                              AND submitted_at > DATE_SUB(NOW(), INTERVAL 7 DAY)', [], 0);

        $r = AIService::run('report.class', [
            'scope'    => $subjectId ? (string)qv('SELECT name FROM subjects WHERE id=?', [$subjectId], '') : 'All subjects',
            'period'   => $period,
            'students' => $students, 'attempts' => $attempts,
            'topics'   => implode("\n", $lines),
            'movement' => 'Not enough history yet for a period-on-period comparison.',
        ], ['context' => 'report']);
        if (!$r['ok']) return 'Report not written';

        qx('INSERT INTO ai_reports (scope, subject_id, period, headline, body, meta, cohort)
            VALUES ("class", ?, ?, ?, ?, ?, ?)',
           [$subjectId, $period, mb_substr((string)$r['data']['headline'], 0, 250),
            (string)$r['data']['body'],
            json_encode(['watchlist' => $r['data']['watchlist'], 'model' => $r['meta']['model'],
                         'prompt_version' => $r['meta']['prompt_version']], JSON_UNESCAPED_UNICODE),
            $students]);

        foreach (q('SELECT id FROM users WHERE role IN ("teacher","admin") AND is_active=1') as $t) {
            notify((int)$t['id'], 'New class report', (string)$r['data']['headline'], 'info', 'teacher/reports.php');
        }
        return 'Report written: ' . $r['data']['headline'];
    }

    private static function tuneThresholds(array $p): string
    {
        $dist = q('SELECT CASE
                            WHEN mastery_score < 20 THEN "0-19"  WHEN mastery_score < 40 THEN "20-39"
                            WHEN mastery_score < 60 THEN "40-59" WHEN mastery_score < 80 THEN "60-79"
                            ELSE "80-100" END AS band, COUNT(*) n
                     FROM topic_performance WHERE questions_seen > 0 GROUP BY band ORDER BY band');
        $scored = (int)qv('SELECT COUNT(*) FROM topic_performance WHERE questions_seen>0', [], 0);
        if ($scored < 10) return "Only $scored scored topics - too little to tune on";

        $weakShare   = round(100 * (int)qv('SELECT COUNT(*) FROM topic_performance WHERE status="weak"', [], 0) / $scored);
        $strongShare = round(100 * (int)qv('SELECT COUNT(*) FROM topic_performance WHERE status="strong"', [], 0) / $scored);

        $r = AIService::run('threshold.tune', [
            'weak' => AISettings::weakThreshold(), 'strong' => AISettings::strongThreshold(),
            'distribution' => implode(', ', array_map(
                static fn($d) => $d['band'] . ': ' . (int)$d['n'], $dist)),
            'students' => (int)qv('SELECT COUNT(DISTINCT user_id) FROM topic_performance', [], 0),
            'scored' => $scored, 'weak_share' => $weakShare, 'strong_share' => $strongShare,
        ], ['context' => 'tuning']);

        if (!$r['ok'] || !($r['data']['changed'] ?? false)) return 'Thresholds left as they are';

        AISettings::set('weak_threshold', (string)(int)$r['data']['weak_threshold'], 'model', (string)$r['data']['reason']);
        AISettings::set('strong_threshold', (string)(int)$r['data']['strong_threshold'], 'model', (string)$r['data']['reason']);
        return sprintf('Thresholds now %d/%d - %s', (int)$r['data']['weak_threshold'],
                       (int)$r['data']['strong_threshold'], $r['data']['reason']);
    }

    private static function calibrateItems(array $p): string
    {
        $rows = q('SELECT qn.id, qn.difficulty, qn.expected_sec, COUNT(aa.id) served,
                          ROUND(100*AVG(aa.is_correct)) correct_pct, ROUND(AVG(aa.time_taken_sec)) avg_sec
                     FROM questions qn JOIN attempt_answers aa ON aa.question_id=qn.id
                    GROUP BY qn.id HAVING served >= 5 ORDER BY served DESC LIMIT 40');
        if (!$rows) return 'No item has enough attempts yet';

        $lines = array_map(static fn($r) => sprintf('%d | %s | %d served | %d%% correct | %ds',
            (int)$r['id'], $r['difficulty'], (int)$r['served'], (int)$r['correct_pct'], (int)$r['avg_sec']), $rows);

        $r = AIService::run('difficulty.calibrate', ['items' => implode("\n", $lines)], ['context' => 'calibrate']);
        $valid = array_map('intval', array_column($rows, 'id'));
        $n = 0;
        foreach (($r['data']['updates'] ?? []) as $u) {
            if (!in_array((int)$u['question_id'], $valid, true)) continue;
            qx('UPDATE questions SET difficulty=?, expected_sec=? WHERE id=?',
               [$u['difficulty'], (int)$u['expected_sec'], (int)$u['question_id']]);
            $n++;
        }
        return "$n items recalibrated";
    }

    private static function selfMonitor(array $p): string
    {
        $stats = q('SELECT task, COUNT(*) calls,
                           ROUND(100*SUM(status IN ("ok","ok_retry","cache_hit"))/COUNT(*)) ok_pct,
                           ROUND(100*SUM(status="fallback")/COUNT(*)) fallback_pct,
                           ROUND(AVG(NULLIF(latency_ms,0))) avg_ms, ROUND(SUM(cost_usd),4) spend
                      FROM ai_calls WHERE created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)
                     GROUP BY task ORDER BY calls DESC');
        if (!$stats) return 'No calls in the last 24 hours';

        $errors = q('SELECT task, error, COUNT(*) n FROM ai_calls
                      WHERE error IS NOT NULL AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)
                      GROUP BY task, error ORDER BY n DESC LIMIT 10');

        $r = AIService::run('selfmonitor.report', [
            'window' => 'last 24 hours',
            'stats'  => implode("\n", array_map(static fn($s) => sprintf('%s | %d | %d%% | %d%% | %dms | $%s',
                $s['task'], (int)$s['calls'], (int)$s['ok_pct'], (int)$s['fallback_pct'],
                (int)$s['avg_ms'], $s['spend']), $stats)),
            'errors' => implode("\n", array_map(static fn($e) => sprintf('%s (%dx): %s',
                $e['task'], (int)$e['n'], mb_substr((string)$e['error'], 0, 120)), $errors)) ?: 'none',
        ], ['context' => 'selfmonitor']);

        qx('INSERT INTO ai_reports (scope, period, headline, body, meta) VALUES ("class", ?, ?, ?, ?)',
           [date('Y-m-d H:i'), 'System health: ' . ($r['data']['status'] ?? 'unknown'),
            (string)$r['data']['summary'],
            json_encode(['kind' => 'selfmonitor', 'findings' => $r['data']['findings'] ?? []], JSON_UNESCAPED_UNICODE)]);

        if (($r['data']['status'] ?? '') === 'failing') {
            foreach (q('SELECT id FROM users WHERE role="admin" AND is_active=1') as $a) {
                notify((int)$a['id'], 'HexMind AI needs attention',
                       mb_substr((string)$r['data']['summary'], 0, 400), 'warning', 'admin/ai.php');
            }
        }
        return 'Health: ' . ($r['data']['status'] ?? 'unknown');
    }

    private static function costReview(array $p): string
    {
        $stats = q('SELECT task, model, COUNT(*) calls, ROUND(SUM(cost_usd),4) spend,
                           ROUND(100*SUM(status IN ("ok","ok_retry"))/COUNT(*)) ok_pct,
                           ROUND(AVG(NULLIF(latency_ms,0))) avg_ms,
                           ROUND(100*SUM(status="cache_hit")/COUNT(*)) cache_pct
                      FROM ai_calls WHERE created_at > DATE_SUB(NOW(), INTERVAL 7 DAY)
                     GROUP BY task, model ORDER BY spend DESC LIMIT 20');
        if (!$stats) return 'No spend to review';

        $spent = (float)qv('SELECT COALESCE(SUM(cost_usd),0) FROM ai_calls WHERE created_at >= CURDATE()', [], 0);
        $r = AIService::run('cost.govern', [
            'budget' => AI_DAILY_BUDGET, 'spent' => round($spent, 4),
            'stats' => implode("\n", array_map(static fn($s) => sprintf('%s | %s | %d | $%s | %d%% | %dms | %d%%',
                $s['task'], $s['model'], (int)$s['calls'], $s['spend'], (int)$s['ok_pct'],
                (int)$s['avg_ms'], (int)$s['cache_pct']), $stats)),
        ], ['context' => 'cost']);

        $recs = $r['data']['recommendations'] ?? [];
        qx('INSERT INTO ai_reports (scope, period, headline, body, meta) VALUES ("class", ?, ?, ?, ?)',
           [date('Y-m-d'), sprintf('Spend review: $%.4f today against a $%.2f budget', $spent, AI_DAILY_BUDGET),
            implode("\n", array_map(static fn($x) => sprintf('- %s: %s (%s) - %s', $x['task'], $x['action'],
                $x['saving_estimate'], $x['reason']), $recs)) ?: 'No changes recommended.',
            json_encode(['kind' => 'cost', 'recommendations' => $recs], JSON_UNESCAPED_UNICODE)]);

        return count($recs) . ' recommendations, $' . number_format($spent, 4) . ' spent today';
    }
}
