<?php
/** Persist the assessment and its adaptive follow-up as one atomic operation. */
declare(strict_types=1);
require_once __DIR__ . '/AnalysisEngine.php';
require_once __DIR__ . '/PathGenerator.php';
require_once __DIR__ . '/Gamification.php';
require_once __DIR__ . '/AI/AIJobs.php';

final class QuizService
{
    /**
     * A locked attempt can only be graded and rewarded once, even when two
     * browser tabs submit together. The caller may own a transaction in tests.
     * @return array{attempt:array,analysis:array,reward:array,already_submitted:bool}
     */
    public static function submit(int $userId, int $attemptId, array $answers, array $times): array
    {
        $pdo = db();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) $pdo->beginTransaction();
        try {
            // Serialize all adaptive updates for this student, including path
            // regeneration from a different quiz in another browser tab.
            q1('SELECT id FROM users WHERE id=? FOR UPDATE', [$userId]);
            $attempt = q1('SELECT qa.*, qz.time_limit_sec, qz.is_active, qz.opens_on, qz.closes_on,
                                 EXISTS(SELECT 1 FROM enrollments e WHERE e.user_id=qa.user_id
                                        AND e.subject_id=qz.subject_id AND e.role_in="student") AS enrolled
                            FROM quiz_attempts qa JOIN quizzes qz ON qz.id=qa.quiz_id
                           WHERE qa.id=? AND qa.user_id=? FOR UPDATE', [$attemptId, $userId]);
            if (!$attempt || !(bool)$attempt['enrolled']) {
                throw new DomainException('That quiz is not available in your enrolled subjects.');
            }
            if ($attempt['status'] === 'submitted') {
                if ($ownsTransaction) $pdo->commit();
                return ['attempt' => $attempt, 'analysis' => [], 'reward' => ['points' => 0, 'badges' => []],
                        'already_submitted' => true];
            }
            if ($attempt['status'] !== 'in_progress' || !(bool)$attempt['is_active']) {
                throw new DomainException('That quiz attempt is no longer active. Start an available quiz again.');
            }

            $today = date('Y-m-d');
            if ((!empty($attempt['opens_on']) && $attempt['opens_on'] > $today)
                || (!empty($attempt['closes_on']) && $attempt['closes_on'] < $today)) {
                throw new DomainException('That quiz is outside its published assessment dates.');
            }

            $questions = q('SELECT id, topic_id, correct_option, marks, expected_sec FROM questions
                             WHERE quiz_id=? ORDER BY id FOR UPDATE', [(int)$attempt['quiz_id']]);
            if (!$questions) throw new DomainException('That quiz has no questions. Please choose another quiz.');

            // Use the database clock rather than the editable browser elapsed
            // field. An expired tab can still submit the answers it has saved.
            $elapsed = (int)qv('SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, NOW()))
                                 FROM quiz_attempts WHERE id=?', [$attemptId], 0);
            $limit = max(0, (int)$attempt['time_limit_sec']);
            if ($limit > 0 && $elapsed > $limit + 30) {
                throw new DomainException('The time limit for that attempt has passed. Start a new quiz to try again.');
            }
            $timeTaken = $limit > 0 ? min($elapsed, $limit) : $elapsed;
            $boundedTimes = self::questionTimes($questions, $times, $timeTaken);
            $score = 0;
            $totalMarks = 0;
            $correctCount = 0;
            $topicIds = [];
            qx('DELETE FROM attempt_answers WHERE attempt_id=?', [$attemptId]);
            foreach ($questions as $qn) {
                $qid = (int)$qn['id'];
                $marks = max(0, (int)$qn['marks']);
                $totalMarks += $marks;
                $topicIds[(int)$qn['topic_id']] = true;
                $raw = $answers[$qid] ?? null;
                $picked = is_string($raw) ? strtoupper(trim($raw)) : null;
                if (!in_array($picked, ['A', 'B', 'C', 'D'], true)) $picked = null;
                $correct = $picked !== null && $picked === strtoupper((string)$qn['correct_option']) ? 1 : 0;
                if ($correct) { $score += $marks; $correctCount++; }
                qx('INSERT INTO attempt_answers
                       (attempt_id, question_id, topic_id, selected_option, is_correct, time_taken_sec)
                     VALUES (?,?,?,?,?,?)',
                   [$attemptId, $qid, (int)$qn['topic_id'], $picked, $correct, $boundedTimes[$qid]]);
            }
            $accuracy = round($correctCount / count($questions) * 100, 2);
            qx('UPDATE quiz_attempts SET submitted_at=NOW(), score=?, total_marks=?, accuracy=?,
                        time_taken_sec=?, status="submitted" WHERE id=?',
               [$score, $totalMarks, $accuracy, $timeTaken, $attemptId]);
            $fresh = q1('SELECT * FROM quiz_attempts WHERE id=?', [$attemptId]);
            $analysis = AnalysisEngine::analyseUser($userId, array_keys($topicIds));
            PathGenerator::recordAttempt($userId, $fresh);
            PathGenerator::generate($userId);
            $reward = Gamification::afterAttempt($userId, $fresh);

            // The student sees their marks and a plan immediately. What the
            // model adds - why each wrong answer was wrong, a scored mastery
            // judgement, a rewritten path, a timing review - is queued: it
            // takes seconds per call, and nobody should watch a spinner for it.
            AIJobs::push('evaluate_attempt', ['attempt_id' => $attemptId],
                         ['dedupe' => "evaluate_attempt:$attemptId", 'priority' => 1]);
            AIJobs::push('integrity_check', ['attempt_id' => $attemptId],
                         ['dedupe' => "integrity_check:$attemptId", 'priority' => 6]);
            AIJobs::push('rewrite_path', ['user_id' => $userId],
                         ['dedupe' => "rewrite_path:$userId", 'priority' => 3, 'delay' => 20]);
            AIJobs::push('award_badge', ['user_id' => $userId, 'attempt_id' => $attemptId],
                         ['dedupe' => "award_badge:$attemptId", 'priority' => 7]);

            log_activity($userId, 'quiz_submitted', 'quiz_attempt', $attemptId,
                         sprintf('%d/%d (%.0f%%) in %ds', $score, $totalMarks, $accuracy, $timeTaken));
            if ($ownsTransaction) $pdo->commit();
            return ['attempt' => $fresh, 'analysis' => $analysis, 'reward' => $reward, 'already_submitted' => false];
        } catch (Throwable $ex) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
    }

    /** Browser timing gives relative attention, bounded by the server duration. */
    private static function questionTimes(array $questions, array $times, int $duration): array
    {
        $weights = [];
        foreach ($questions as $qn) {
            $raw = $times[(int)$qn['id']] ?? 0;
            $weights[(int)$qn['id']] = is_scalar($raw) ? max(0, min(3600, (int)$raw)) : 0;
        }
        $sum = array_sum($weights);
        if ($sum === 0) { $weights = array_fill_keys(array_keys($weights), 1); $sum = count($weights); }
        $result = [];
        $remaining = $duration;
        $last = array_key_last($weights);
        foreach ($weights as $id => $weight) {
            $result[$id] = $id === $last ? $remaining : (int)floor($duration * $weight / $sum);
            $remaining -= $result[$id];
        }
        return $result;
    }
}
