<?php
/**
 * HexMind - Personalized Learning Path generator.
 *
 * Takes the skill-gap report produced by the AI Analysis Engine and builds an
 * ordered, actionable plan: for each weak topic, the easiest resources first,
 * then progressively harder material, closed off with a practice quiz that
 * re-measures the topic.
 *
 * Ordering respects the prerequisite chain (topics.sequence) so a student is
 * never pushed into a later topic while an earlier one is still weak.
 */
declare(strict_types=1);
require_once __DIR__ . '/AnalysisEngine.php';
require_once __DIR__ . '/AI/AIService.php';
require_once __DIR__ . '/AI/AISettings.php';
require_once __DIR__ . '/../includes/functions.php';  // log_activity, notify, phrasing helpers

final class PathGenerator
{
    private const MAX_TOPICS          = 6;   // keep a plan achievable
    private const RESOURCES_PER_TOPIC = 3;

    /**
     * Build and store a fresh learning path. Any previous active path is
     * marked superseded so history is preserved.
     */
    public static function generate(int $userId): ?int
    {
        $pdo = db();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) $pdo->beginTransaction();
        try {
            q1('SELECT id FROM users WHERE id=? FOR UPDATE', [$userId]);
            $report = AnalysisEngine::skillGapReport($userId);
            // A previous year's subject must not remain on a current study plan.
            $enrolled = array_map('intval', array_column(q(
                'SELECT subject_id FROM enrollments WHERE user_id=? AND role_in="student"', [$userId]), 'subject_id'));
            $report = array_values(array_filter($report,
                static fn($r) => in_array((int)$r['subject_id'], $enrolled, true)));
            $targets = array_values(array_filter($report, static fn($r) => $r['status'] === 'weak'));
            if (!$targets) {
                $targets = array_values(array_filter($report, static fn($r) => $r['status'] === 'moderate'));
            }

            // Keep completed study resources when an unrelated quiz updates the
            // plan. Quiz steps require a fresh, successful retest in each plan.
            $previous = q1('SELECT id FROM learning_paths WHERE user_id=?
                            AND status IN ("active","completed") ORDER BY id DESC LIMIT 1', [$userId]);
            $completed = [];
            if ($previous) {
                foreach (q('SELECT resource_id, completed_at FROM learning_path_items
                            WHERE path_id=? AND resource_id IS NOT NULL AND status="done"', [$previous['id']]) as $item) {
                    $completed[(int)$item['resource_id']] = $item['completed_at'];
                }
            }
            qx('UPDATE learning_paths SET status="superseded" WHERE user_id=? AND status="active"', [$userId]);
            if (!$targets) {
                // The assessment goal is met (or no current subjects have been
                // assessed). Never leave an obsolete weak-topic plan active.
                if ($ownsTransaction) $pdo->commit();
                return null;
            }

            usort($targets, static function (array $a, array $b): int {
                return [$a['subject_id'], $a['sequence'], $a['mastery_score']]
                   <=> [$b['subject_id'], $b['sequence'], $b['mastery_score']];
            });
            $targets = array_slice($targets, 0, self::MAX_TOPICS);
            $weakCount = count(array_filter($report, static fn($r) => $r['status'] === 'weak'));
            $summary = self::summarise($targets, $weakCount);
            qx('INSERT INTO learning_paths (user_id, summary, weak_count) VALUES (?,?,?)',
               [$userId, $summary, $weakCount]);
            $pathId = (int)$pdo->lastInsertId();
            $seq = 1;
            foreach ($targets as $priority => $t) {
                $topicId = (int)$t['topic_id'];
                $resources = q(
                    'SELECT id, type, difficulty, title FROM resources WHERE topic_id=?
                      AND (NULLIF(TRIM(body),"") IS NOT NULL OR NULLIF(TRIM(url),"") IS NOT NULL)
                      ORDER BY FIELD(difficulty,"easy","medium","hard"), est_minutes ASC, id ASC
                      LIMIT ' . self::RESOURCES_PER_TOPIC, [$topicId]);
                foreach ($resources as $r) {
                    $done = array_key_exists((int)$r['id'], $completed);
                    qx('INSERT INTO learning_path_items
                          (path_id, topic_id, resource_id, action_type, reason, priority, sequence, status, completed_at)
                        VALUES (?,?,?,?,?,?,?,?,?)',
                       [$pathId, $topicId, (int)$r['id'], self::actionFor($r['type']),
                        self::reasonFor($t), $priority + 1, $seq++, $done ? 'done' : 'pending',
                        $done ? $completed[(int)$r['id']] : null]);
                }
                $quizId = qv('SELECT qz.id FROM quizzes qz WHERE qz.topic_id=? AND qz.is_active=1
                               AND (qz.opens_on IS NULL OR qz.opens_on<=CURDATE())
                               AND (qz.closes_on IS NULL OR qz.closes_on>=CURDATE())
                               AND EXISTS(SELECT 1 FROM questions qn WHERE qn.quiz_id=qz.id)
                               ORDER BY qz.is_diagnostic DESC, qz.id LIMIT 1', [$topicId]);
                if ($quizId) {
                    qx('INSERT INTO learning_path_items
                          (path_id, topic_id, quiz_id, action_type, reason, priority, sequence)
                        VALUES (?,?,?,?,?,?,?)',
                       [$pathId, $topicId, (int)$quizId, 'practice',
                        'Score at least ' . STRONG_THRESHOLD . '% on a new retest to complete this step.',
                        $priority + 1, $seq++]);
                }
                self::scheduleRevision($userId, $topicId, (string)$t['topic_name'], $priority);
            }
            log_activity($userId, 'path_generated', 'learning_path', $pathId, count($targets) . ' topics');
            notify($userId, 'Your learning path is ready', $summary, 'success', 'student/learning_path.php');
            if ($ownsTransaction) $pdo->commit();
            return $pathId;
        } catch (Throwable $ex) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
    }


    /**
     * The model's version of the plan: what to study, in what order, why, and
     * for how long.
     *
     * generate() above still runs the moment a quiz is submitted, so a student
     * never waits on a model to see a plan. This rewrites that plan properly
     * from the queue - ordering by prerequisite and by the misconceptions the
     * evaluator actually found, with a reason per step written to the student.
     *
     * The model proposes topic ids; this method only accepts ones the student
     * is genuinely enrolled in and weak at. A proposal for anything else is
     * dropped rather than trusted.
     */
    public static function generateWithAI(int $userId): ?int
    {
        $user = q1('SELECT id, name, year_level FROM users WHERE id=? AND role="student"', [$userId]);
        if (!$user) return null;

        $report = AnalysisEngine::skillGapReport($userId);
        $enrolled = array_map('intval', array_column(q(
            'SELECT subject_id FROM enrollments WHERE user_id=? AND role_in="student"', [$userId]), 'subject_id'));
        $report = array_values(array_filter($report,
            static fn($r) => in_array((int)$r['subject_id'], $enrolled, true)));
        if (!$report) return null;

        $byStatus = ['weak' => [], 'moderate' => [], 'strong' => []];
        foreach ($report as $r) {
            if (isset($byStatus[$r['status']])) $byStatus[$r['status']][] = $r;
        }
        $candidates = $byStatus['weak'] ?: $byStatus['moderate'];
        if (!$candidates) return null;

        // Only these topics may appear in the finished plan.
        $allowed = [];
        foreach ($candidates as $r) $allowed[(int)$r['topic_id']] = $r;

        $misc = q('SELECT m.label, m.times_seen, t.name AS topic
                     FROM misconceptions m JOIN topics t ON t.id=m.topic_id
                    WHERE m.user_id=? AND m.status="open"
                    ORDER BY m.times_seen DESC LIMIT 8', [$userId]);

        $previous = q1('SELECT id FROM learning_paths WHERE user_id=?
                         AND status IN ("active","superseded","completed") ORDER BY id DESC LIMIT 1', [$userId]);
        $prevText = '';
        if ($previous) {
            foreach (q('SELECT li.status, li.title, t.name AS topic FROM learning_path_items li
                         JOIN topics t ON t.id=li.topic_id WHERE li.path_id=? ORDER BY li.sequence LIMIT 12',
                       [(int)$previous['id']]) as $i) {
                $prevText .= sprintf("- %s (%s): %s\n", $i['topic'], $i['status'], $i['title'] ?: '');
            }
        }

        $r = AIService::run('path.generate', [
            'name'           => (string)$user['name'],
            'year'           => (int)$user['year_level'],
            'weak'           => self::describeTopics($byStatus['weak']),
            'moderate'       => self::describeTopics($byStatus['moderate']),
            'strong'         => implode(', ', array_map(
                                  static fn($t) => (string)$t['topic_name'], array_slice($byStatus['strong'], 0, 10))),
            'misconceptions' => implode('; ', array_map(
                                  static fn($m) => $m['topic'] . ': ' . $m['label'], $misc)),
            'previous'       => $prevText,
            'weekly_minutes' => 180,
        ], ['user_id' => $userId, 'context' => 'path']);

        $items = array_values(array_filter($r['data']['items'] ?? [],
            static fn($i) => isset($allowed[(int)$i['topic_id']])));
        if (!$r['ok'] || !$items) return null;   // the deterministic plan stands

        $pdo = db();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) $pdo->beginTransaction();
        try {
            q1('SELECT id FROM users WHERE id=? FOR UPDATE', [$userId]);

            // Carry over finished study steps so a rewrite never asks a student
            // to redo reading they have already done this week.
            $completed = [];
            if ($previous) {
                foreach (q('SELECT resource_id, completed_at FROM learning_path_items
                             WHERE path_id=? AND resource_id IS NOT NULL AND status="done"',
                           [(int)$previous['id']]) as $i) {
                    $completed[(int)$i['resource_id']] = $i['completed_at'];
                }
            }

            qx('UPDATE learning_paths SET status="superseded" WHERE user_id=? AND status="active"', [$userId]);
            qx('INSERT INTO learning_paths (user_id, summary, generated_by, model, prompt_version, weak_count)
                VALUES (?,?,"ai",?,?,?)',
               [$userId, mb_substr((string)$r['data']['summary'], 0, 1000), $r['meta']['model'],
                $r['meta']['prompt_version'], count($byStatus['weak'])]);
            $pathId = (int)$pdo->lastInsertId();

            $seq = 1;
            foreach ($items as $i) {
                $topicId = (int)$i['topic_id'];
                $action  = (string)$i['action'];

                // A practice step points at a real quiz; a study step at the
                // best-matched resource. Neither is invented by the model.
                $resourceId = $quizId = null;
                if ($action === 'practice') {
                    $quizId = qv('SELECT qz.id FROM quizzes qz WHERE qz.topic_id=? AND qz.is_active=1
                                   AND (qz.opens_on IS NULL OR qz.opens_on<=CURDATE())
                                   AND (qz.closes_on IS NULL OR qz.closes_on>=CURDATE())
                                   AND EXISTS(SELECT 1 FROM questions qn
                                               WHERE qn.quiz_id=qz.id AND qn.is_approved=1)
                                   ORDER BY qz.is_diagnostic DESC, qz.id LIMIT 1', [$topicId]);
                    $quizId = $quizId ? (int)$quizId : null;
                } else {
                    $resourceId = qv('SELECT r.id FROM resources r
                                       LEFT JOIN resource_matches m ON m.resource_id=r.id AND m.topic_id=r.topic_id
                                      WHERE r.topic_id=?
                                        AND (NULLIF(TRIM(r.body),"") IS NOT NULL OR NULLIF(TRIM(r.url),"") IS NOT NULL)
                                      ORDER BY COALESCE(m.score,0) DESC,
                                               FIELD(r.difficulty,"easy","medium","hard"), r.id LIMIT 1',
                                     [$topicId]);
                    $resourceId = $resourceId ? (int)$resourceId : null;
                }

                $done = $resourceId !== null && array_key_exists($resourceId, $completed);
                qx('INSERT INTO learning_path_items
                      (path_id, topic_id, resource_id, quiz_id, action_type, title, reason, minutes,
                       priority, sequence, status, completed_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                   [$pathId, $topicId, $resourceId, $quizId, $action,
                    mb_substr((string)$i['title'], 0, 200), mb_substr((string)$i['reason'], 0, 300),
                    (int)$i['minutes'], (int)$i['priority'], $seq++,
                    $done ? 'done' : 'pending', $done ? $completed[$resourceId] : null]);
            }

            log_activity($userId, 'path_generated_ai', 'learning_path', $pathId,
                         count($items) . ' steps by ' . $r['meta']['model']);
            if ($ownsTransaction) $pdo->commit();
            return $pathId;
        } catch (Throwable $ex) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
    }

    /** Topic lines for the path prompt: id, name, subject, mastery and why. */
    private static function describeTopics(array $rows): string
    {
        $out = [];
        foreach (array_slice($rows, 0, 12) as $r) {
            $out[] = sprintf('%d | %s | %s | %s%% | %s', (int)$r['topic_id'], $r['topic_name'],
                             $r['subject_name'], round((float)$r['mastery_score']),
                             $r['ai_justification'] ?: 'no written judgement yet');
        }
        return implode("\n", $out);
    }

    /** Only a saved, successful retest can complete a quiz step. */
    public static function recordAttempt(int $userId, array $attempt): void
    {
        // Re-read the persisted result so a caller cannot manufacture a pass.
        $saved = q1('SELECT * FROM quiz_attempts WHERE id=? AND user_id=? AND status="submitted"',
                    [(int)$attempt['id'], $userId]);
        if (!$saved || (float)$saved['accuracy'] < STRONG_THRESHOLD) return;
        qx('UPDATE learning_path_items li JOIN learning_paths lp ON lp.id=li.path_id
               SET li.status="done", li.completed_at=?
             WHERE lp.user_id=? AND lp.status="active" AND li.quiz_id=? AND li.status<>"done"
               AND lp.generated_at<=?',
           [$saved['submitted_at'], $userId, (int)$saved['quiz_id'], $saved['started_at']]);
        $path = q1('SELECT id FROM learning_paths WHERE user_id=? AND status="active" ORDER BY id DESC LIMIT 1', [$userId]);
        if ($path) self::finishIfComplete($userId, (int)$path['id']);
    }

    /** The active path plus its items, joined for display. */
    public static function activePath(int $userId): ?array
    {
        $path = q1('SELECT * FROM learning_paths WHERE user_id=? AND status="active" ORDER BY id DESC LIMIT 1', [$userId]);
        if (!$path) return null;

        $path['items'] = q(
            'SELECT li.*, t.name AS topic_name, s.name AS subject_name, s.code AS subject_code,
                    r.title AS resource_title, r.type AS resource_type, r.url AS resource_url,
                    r.est_minutes, r.difficulty AS resource_difficulty, r.description AS resource_desc,
                    qz.title AS quiz_title, tp.mastery_score, tp.status AS topic_status
               FROM learning_path_items li
               JOIN topics   t  ON t.id = li.topic_id
               JOIN subjects s  ON s.id = t.subject_id
               LEFT JOIN resources r  ON r.id = li.resource_id
               LEFT JOIN quizzes   qz ON qz.id = li.quiz_id
               LEFT JOIN topic_performance tp ON tp.topic_id = li.topic_id AND tp.user_id = ?
              WHERE li.path_id = ?
              ORDER BY li.sequence',
            [$userId, (int)$path['id']]
        );

        $total = count($path['items']);
        $done  = count(array_filter($path['items'], static fn($i) => $i['status'] === 'done'));
        $path['total_items']  = $total;
        $path['done_items']   = $done;
        $path['progress_pct'] = $total ? round($done / $total * 100) : 0;
        return $path;
    }

    /** Mark one step complete; returns true when that finishes the whole path. */
    public static function completeItem(int $userId, int $itemId): bool
    {
        $pdo = db();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) $pdo->beginTransaction();
        try {
            q1('SELECT id FROM users WHERE id=? FOR UPDATE', [$userId]);
            $item = q1('SELECT li.* FROM learning_path_items li
                         JOIN learning_paths lp ON lp.id=li.path_id
                        WHERE li.id=? AND lp.user_id=? AND lp.status="active" FOR UPDATE', [$itemId, $userId]);
            if (!$item || $item['quiz_id'] !== null || $item['resource_id'] === null) {
                throw new DomainException('Only study resources on your current path can be marked complete. Quiz steps update after a successful retest.');
            }
            if ($item['status'] !== 'done') {
                qx('UPDATE learning_path_items SET status="done", completed_at=NOW() WHERE id=?', [$itemId]);
                log_activity($userId, 'path_item_done', 'learning_path_item', $itemId);
            }
            $finished = self::finishIfComplete($userId, (int)$item['path_id']);
            if ($ownsTransaction) $pdo->commit();
            return $finished;
        } catch (Throwable $ex) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
    }

    private static function finishIfComplete(int $userId, int $pathId): bool
    {
        $remaining = (int)qv('SELECT COUNT(*) FROM learning_path_items WHERE path_id=? AND status<>"done"', [$pathId], 0);
        if ($remaining !== 0) return false;
        $changed = qx('UPDATE learning_paths SET status="completed" WHERE id=? AND user_id=? AND status="active"',
                      [$pathId, $userId]);
        if ($changed) {
            notify($userId, 'Learning path complete',
                   'You have completed the study steps and passed your retests. Your next plan uses your latest topic analysis.',
                   'success', 'student/learning_path.php');
        }
        return $changed > 0;
    }

    // ------------------------------------------------------------------ //

    private static function actionFor(string $resourceType): string
    {
        return match ($resourceType) {
            'video'    => 'watch',
            'pdf'      => 'read',
            'practice' => 'practice',
            default    => 'study',
        };
    }

    /** One plain sentence explaining why this topic is on the path. */
    private static function reasonFor(array $t): string
    {
        $accuracy = number_format((float)$t['accuracy'], 0);
        $mastery  = number_format((float)$t['mastery_score'], 0);
        $attempts = (int)$t['attempts'];
        $trend    = trend_phrase((string)$t['trend']);

        $out = $attempts === 1
            ? sprintf('You answered %s%% correctly on your first attempt.', $accuracy)
            : sprintf('You answered %s%% correctly over %s.', $accuracy, attempts_phrase($attempts));

        if ($trend !== '') $out .= ' ' . $trend;

        return $out . sprintf(' Your mastery of this topic is %s%%.', $mastery);
    }

    /** One plain sentence describing the path as a whole. */
    private static function summarise(array $targets, int $weakCount): string
    {
        $names = array_map(static fn($t) => (string)$t['topic_name'], array_slice($targets, 0, 3));
        $extra = count($targets) - count($names);
        $start = list_phrase($names) . ($extra > 0 ? sprintf(', then %d more', $extra) : '');

        return $weakCount > 0
            ? sprintf('%d of your topics %s weak. This plan starts with %s.',
                      $weakCount, $weakCount === 1 ? 'is' : 'are', $start)
            : sprintf('None of your topics are weak right now, so this plan strengthens the ones you are closest to mastering, starting with %s.',
                      $start);
    }

    /** Revision Reminder module - spaced follow-up on each weak topic. */
    private static function scheduleRevision(int $userId, int $topicId, string $topicName, int $offsetIndex): void
    {
        $due = (new DateTime())->modify('+' . (3 + $offsetIndex * 2) . ' days')->format('Y-m-d');
        $exists = qv('SELECT id FROM reminders WHERE user_id=? AND topic_id=? AND status="pending"', [$userId, $topicId]);
        if ($exists) return;
        qx('INSERT INTO reminders (user_id, topic_id, message, due_date) VALUES (?,?,?,?)',
           [$userId, $topicId, 'Go back over ' . $topicName . ', then retake the quiz to lock it in.', $due]);
    }
}
