<?php
/**
 * Marking, and the thing marking is for: naming the misconception.
 *
 * A letter comparison already tells us an answer was wrong. What a teacher
 * cannot get from marks alone is WHY - and that is what the model adds here,
 * per answer, stored against the student so the path generator and the tutor
 * can both use it.
 *
 * This runs after the attempt is committed, from the job queue, never inside
 * the submit transaction: marking three questions takes seconds, and no other
 * student should wait behind it.
 */
declare(strict_types=1);
require_once __DIR__ . '/AIService.php';
require_once __DIR__ . '/AIJobs.php';

final class Evaluator
{
    /**
     * Mark every answer in an attempt and record what went wrong.
     *
     * @return array{marked:int,misconceptions:int,changed:int}
     */
    public static function evaluate(int $attemptId): array
    {
        $attempt = q1('SELECT * FROM quiz_attempts WHERE id=? AND status="submitted"', [$attemptId]);
        if (!$attempt) return ['marked' => 0, 'misconceptions' => 0, 'changed' => 0];

        $rows = q('SELECT aa.id, aa.question_id, aa.topic_id, aa.selected_option, aa.answer_text,
                          aa.is_correct, aa.time_taken_sec,
                          qn.question_text, qn.option_a, qn.option_b, qn.option_c, qn.option_d,
                          qn.correct_option, qn.misconception AS authored_misconception,
                          t.name AS topic_name
                     FROM attempt_answers aa
                     JOIN questions qn ON qn.id = aa.question_id
                     JOIN topics    t  ON t.id  = aa.topic_id
                    WHERE aa.attempt_id = ? ORDER BY aa.id', [$attemptId]);
        if (!$rows) return ['marked' => 0, 'misconceptions' => 0, 'changed' => 0];

        $userId = (int)$attempt['user_id'];
        $r = AIService::run('eval.answers', [
            'answers' => self::describe($rows),
        ], ['user_id' => $userId, 'context' => 'attempt:' . $attemptId]);

        $byId = [];
        foreach (($r['data']['results'] ?? []) as $res) $byId[(int)$res['question_id']] = $res;

        $marked = $misconceptions = $changed = 0;
        foreach ($rows as $row) {
            $res = $byId[(int)$row['question_id']] ?? null;
            if ($res === null) continue;

            // Multiple choice has one right letter and the database already
            // knows it; the model's correctness verdict is only allowed to
            // decide free-text answers, where there is no key to compare.
            $isFreeText = (string)$row['selected_option'] === '' || $row['selected_option'] === null;
            $correct    = $isFreeText ? (bool)$res['correct'] : ((int)$row['is_correct'] === 1);
            if ($isFreeText && $correct !== ((int)$row['is_correct'] === 1)) $changed++;

            qx('UPDATE attempt_answers
                   SET is_correct=?, ai_score=?, ai_confidence=?, ai_misconception=?, ai_feedback=?
                 WHERE id=?',
               [$correct ? 1 : 0, (float)$res['score'], (float)$res['confidence'],
                mb_substr((string)$res['misconception'], 0, 300) ?: null,
                mb_substr((string)$res['feedback'], 0, 400) ?: null, (int)$row['id']]);
            $marked++;

            if (!$correct && trim((string)$res['misconception']) !== '') {
                self::recordMisconception($userId, (int)$row['topic_id'], (string)$res['misconception'],
                                          (string)$res['feedback'], (int)$row['id'], (float)$res['confidence']);
                $misconceptions++;
            }
        }

        // A student who answers a topic correctly has moved on from what they
        // used to get wrong there; leaving it open would keep steering their path.
        self::closeResolved($userId, $rows);

        return ['marked' => $marked, 'misconceptions' => $misconceptions, 'changed' => $changed];
    }

    /** One line per answer, in the order the student met them. */
    private static function describe(array $rows): string
    {
        $out = [];
        foreach ($rows as $i => $r) {
            $picked = $r['selected_option'] ?: ($r['answer_text'] ? '(written answer)' : '(no answer)');
            $out[] = sprintf(
                "Q%d [question_id=%d, topic=%s]\n%s\nA) %s\nB) %s\nC) %s\nD) %s\n"
                . "Correct key: %s\nStudent chose: %s%s\nTime taken: %ds",
                $i + 1, (int)$r['question_id'], $r['topic_name'], $r['question_text'],
                $r['option_a'], $r['option_b'], $r['option_c'], $r['option_d'],
                $r['correct_option'], $picked,
                $r['answer_text'] ? "\nStudent wrote: " . mb_substr((string)$r['answer_text'], 0, 600) : '',
                (int)$r['time_taken_sec']
            );
        }
        return implode("\n\n", $out);
    }

    /**
     * Keep one row per (student, topic, misconception) and count repeats, so a
     * belief a student holds four times reads as one stubborn problem rather
     * than four incidents.
     */
    private static function recordMisconception(int $userId, int $topicId, string $label,
                                                string $detail, int $answerId, float $confidence): void
    {
        $existing = q1('SELECT id, times_seen FROM misconceptions
                         WHERE user_id=? AND topic_id=? AND status="open"
                           AND LEFT(label, 120) = LEFT(?, 120)', [$userId, $topicId, $label]);
        if ($existing) {
            qx('UPDATE misconceptions SET times_seen=times_seen+1, last_seen=NOW(),
                       confidence=GREATEST(confidence, ?), answer_id=? WHERE id=?',
               [$confidence, $answerId, (int)$existing['id']]);
            return;
        }
        qx('INSERT INTO misconceptions (user_id, topic_id, label, detail, answer_id, confidence)
            VALUES (?,?,?,?,?,?)',
           [$userId, $topicId, mb_substr($label, 0, 300), $detail ?: null, $answerId, $confidence]);
    }

    /** Close open misconceptions on topics the student has just answered well. */
    private static function closeResolved(int $userId, array $rows): void
    {
        $byTopic = [];
        foreach ($rows as $r) {
            $tid = (int)$r['topic_id'];
            $byTopic[$tid] ??= ['n' => 0, 'c' => 0];
            $byTopic[$tid]['n']++;
            if ((int)$r['is_correct'] === 1) $byTopic[$tid]['c']++;
        }
        foreach ($byTopic as $tid => $s) {
            if ($s['n'] >= 2 && $s['c'] === $s['n']) {
                qx('UPDATE misconceptions SET status="resolved", resolved_at=NOW()
                     WHERE user_id=? AND topic_id=? AND status="open"', [$userId, $tid]);
            }
        }
    }

    /**
     * Integrity review of one attempt. Flags are advisory: they raise a teacher
     * notification, never an automatic penalty.
     */
    public static function integrity(int $attemptId): array
    {
        $attempt = q1('SELECT qa.*, u.name AS student FROM quiz_attempts qa
                        JOIN users u ON u.id=qa.user_id WHERE qa.id=?', [$attemptId]);
        if (!$attempt) return ['flag' => false];

        $rows = q('SELECT aa.time_taken_sec, aa.is_correct, qn.expected_sec
                     FROM attempt_answers aa JOIN questions qn ON qn.id=aa.question_id
                    WHERE aa.attempt_id=? ORDER BY aa.id', [$attemptId]);
        if (count($rows) < 3) return ['flag' => false];

        $lines = [];
        foreach ($rows as $i => $r) {
            $lines[] = sprintf('Q%d: %ds | expected %ds | %s', $i + 1, (int)$r['time_taken_sec'],
                               (int)$r['expected_sec'], (int)$r['is_correct'] ? 'correct' : 'wrong');
        }
        $usual = (float)qv('SELECT AVG(aa.time_taken_sec) FROM attempt_answers aa
                             JOIN quiz_attempts qa ON qa.id=aa.attempt_id
                            WHERE qa.user_id=? AND qa.id<>?', [(int)$attempt['user_id'], $attemptId], 0);

        $r = AIService::run('integrity.check', [
            'answered'   => count($rows),
            'total_time' => (int)$attempt['time_taken_sec'],
            'score'      => (int)$attempt['score'],
            'total'      => (int)$attempt['total_marks'],
            'timings'    => implode("\n", $lines),
            'usual_pace' => round($usual, 1),
        ], ['user_id' => (int)$attempt['user_id'], 'context' => 'attempt:' . $attemptId]);

        if (($r['data']['flag'] ?? false) && ($r['data']['severity'] ?? 'none') !== 'none') {
            foreach (q('SELECT DISTINCT e.user_id FROM enrollments e
                         JOIN quizzes qz ON qz.subject_id=e.subject_id
                        WHERE qz.id=? AND e.role_in="teacher"', [(int)$attempt['quiz_id']]) as $t) {
                notify((int)$t['user_id'], 'Attempt flagged for review',
                       $attempt['student'] . ': ' . $r['data']['reason'], 'warning',
                       'teacher/student_detail.php?id=' . (int)$attempt['user_id']);
            }
            log_activity((int)$attempt['user_id'], 'integrity_flag', 'quiz_attempt', $attemptId,
                         (string)$r['data']['reason']);
        }
        return $r['data'];
    }
}
