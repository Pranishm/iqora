<?php
/**
 * HexMind - AI Analysis Engine.
 *
 * Consumes the raw signals captured by the Performance Checker
 * (marks, accuracy, time taken) and derives, per student per topic:
 *
 *   accuracy      correctness rate
 *   speed_index   observed pace against the per-question expected time
 *   consistency   stability of performance across separate attempts
 *   trend         improving / steady / declining
 *   mastery_score weighted blend of the four signals (0-100)
 *   status        weak | moderate | strong
 *
 * The mastery score is what every downstream module reads: the learning
 * path generator, the progress tracker, the teacher heatmap and the chatbot.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AI/AIService.php';
require_once __DIR__ . '/AI/AISettings.php';
require_once __DIR__ . '/AI/AIJobs.php';

final class AnalysisEngine
{
    /** Trend label -> contribution to the blended score. */
    private const TREND_SCORE = ['improving' => 100.0, 'steady' => 70.0, 'declining' => 35.0, 'new' => 60.0];

    /**
     * Recompute performance for one student across the given topics
     * (or every topic they have ever answered, when none are supplied).
     *
     * @return array<int,array> keyed by topic id
     */
    public static function analyseUser(int $userId, array $topicIds = []): array
    {
        if (!$topicIds) {
            $topicIds = array_column(
                q('SELECT DISTINCT aa.topic_id
                     FROM attempt_answers aa
                     JOIN quiz_attempts qa ON qa.id = aa.attempt_id
                    WHERE qa.user_id = ? AND qa.status = "submitted"', [$userId]),
                'topic_id'
            );
        }
        $out = [];
        foreach ($topicIds as $tid) {
            $out[(int)$tid] = self::analyseTopic($userId, (int)$tid);
        }
        return $out;
    }

    /**
     * Analyse a single (student, topic) pair and persist the result
     * to topic_performance.
     */
    public static function analyseTopic(int $userId, int $topicId): array
    {
        // Every answered question for this topic, newest attempt last.
        $rows = q(
            'SELECT aa.is_correct, aa.time_taken_sec, aa.attempt_id,
                    qn.expected_sec, qa.submitted_at
               FROM attempt_answers aa
               JOIN quiz_attempts  qa ON qa.id = aa.attempt_id
               JOIN questions      qn ON qn.id = aa.question_id
              WHERE qa.user_id = ? AND aa.topic_id = ? AND qa.status = "submitted"
              ORDER BY qa.submitted_at ASC, aa.id ASC',
            [$userId, $topicId]
        );

        if (!$rows) {
            $blank = [
                'attempts' => 0, 'questions_seen' => 0, 'correct_count' => 0,
                'accuracy' => 0.0, 'avg_time_sec' => 0.0, 'speed_index' => 0.0,
                'consistency' => 0.0, 'trend' => 'new', 'mastery_score' => 0.0,
                'status' => 'unassessed', 'last_attempt_at' => null,
            ];
            self::persist($userId, $topicId, $blank);
            return $blank;
        }

        $seen    = count($rows);
        $correct = 0;
        $timeSum = 0;
        $expSum  = 0;
        /** @var array<int,array{c:int,n:int}> $perAttempt */
        $perAttempt = [];
        $lastAt = null;

        foreach ($rows as $r) {
            $aid = (int)$r['attempt_id'];
            $perAttempt[$aid] ??= ['c' => 0, 'n' => 0];
            $perAttempt[$aid]['n']++;
            if ((int)$r['is_correct'] === 1) { $correct++; $perAttempt[$aid]['c']++; }
            $timeSum += (int)$r['time_taken_sec'];
            $expSum  += max(1, (int)$r['expected_sec']);
            $lastAt   = $r['submitted_at'];
        }

        // --- signal 1: accuracy ------------------------------------------
        $accuracy = ($correct / $seen) * 100.0;

        // --- signal 2: speed ---------------------------------------------
        // At or under the expected pace scores 100; twice the expected time scores 50.
        $avgTime = $timeSum / $seen;
        $speedIndex = $timeSum > 0 ? min(100.0, ($expSum / $timeSum) * 100.0) : 100.0;

        // --- signal 3: consistency ---------------------------------------
        // Spread of per-attempt accuracy. One attempt is treated as neutral.
        $attemptAcc = array_map(
            static fn(array $a): float => ($a['c'] / max(1, $a['n'])) * 100.0,
            array_values($perAttempt)
        );
        $consistency = self::consistencyOf($attemptAcc);

        // --- signal 4: trend ---------------------------------------------
        $trend = self::trendOf($attemptAcc);

        // --- blended mastery ---------------------------------------------
        // Accuracy anchors the score; the supporting signals can only discount
        // it. An additive blend would let a fast, consistent student float a
        // failing accuracy up into "moderate", which hides the very gap this
        // platform exists to find.
        $auxWeight = W_SPEED + W_CONSISTENCY + W_TREND;
        $aux = $auxWeight > 0
            ? (W_SPEED       * $speedIndex
             + W_CONSISTENCY * $consistency
             + W_TREND       * self::TREND_SCORE[$trend]) / $auxWeight
            : 100.0;

        // At aux = 100 mastery equals accuracy; at aux = 0 it is discounted to
        // W_ACCURACY of it. So the supporting signals move the score by at most
        // (1 - W_ACCURACY), and correctness always dominates.
        $mastery = $accuracy * (W_ACCURACY + (1.0 - W_ACCURACY) * ($aux / 100.0));
        $mastery = round(max(0.0, min(100.0, $mastery)), 2);

        // Thresholds are tuned from cohort data rather than fixed in code; the
        // shipped constants are only the value used before any tuning has run.
        $weakAt   = AISettings::get('weak_threshold', WEAK_THRESHOLD);
        $strongAt = AISettings::get('strong_threshold', STRONG_THRESHOLD);
        $status = $mastery < $weakAt ? 'weak' : ($mastery < $strongAt ? 'moderate' : 'strong');

        $result = [
            'attempts'        => count($perAttempt),
            'questions_seen'  => $seen,
            'correct_count'   => $correct,
            'accuracy'        => round($accuracy, 2),
            'avg_time_sec'    => round($avgTime, 2),
            'speed_index'     => round($speedIndex, 2),
            'consistency'     => round($consistency, 2),
            'trend'           => $trend,
            'mastery_score'   => $mastery,
            'status'          => $status,
            'last_attempt_at' => $lastAt,
        ];
        self::persist($userId, $topicId, $result);

        // The measured signals are ready now; the model's score, justification
        // and next step follow from the queue. Doing it inline would hold the
        // submit transaction open for the length of an HTTP call to the provider.
        AIJobs::push('score_mastery', ['user_id' => $userId, 'topic_id' => $topicId],
                     ['dedupe' => "score_mastery:$userId:$topicId", 'priority' => 2]);

        return $result;
    }

    /**
     * The model's own mastery judgement for one (student, topic).
     *
     * Stored beside the measured signals, never over them: ai_* keeps what the
     * model said, while mastery_score and status - what every dashboard, path
     * and heatmap reads - adopt the model's number once it exists.
     *
     * The verdict and the status are allowed to disagree in wording but not in
     * meaning: the stored status is always derived from the score against the
     * thresholds in force, so "weak" on a heatmap means the same thing
     * everywhere, whatever adjective the model reached for.
     */
    public static function aiScore(int $userId, int $topicId): array
    {
        $perf = q1('SELECT tp.*, t.name AS topic_name, s.name AS subject_name
                      FROM topic_performance tp
                      JOIN topics t   ON t.id = tp.topic_id
                      JOIN subjects s ON s.id = t.subject_id
                     WHERE tp.user_id=? AND tp.topic_id=?', [$userId, $topicId]);
        if (!$perf || (int)$perf['questions_seen'] === 0) return ['scored' => false];

        $recent = q('SELECT aa.is_correct, aa.ai_misconception
                       FROM attempt_answers aa JOIN quiz_attempts qa ON qa.id=aa.attempt_id
                      WHERE qa.user_id=? AND aa.topic_id=? AND qa.status="submitted"
                      ORDER BY qa.submitted_at DESC, aa.id DESC LIMIT 8', [$userId, $topicId]);
        $recentText = implode(', ', array_map(
            static fn($r) => (int)$r['is_correct'] ? 'correct' : 'wrong', $recent)) ?: 'none';

        $misc = q('SELECT label, times_seen FROM misconceptions
                    WHERE user_id=? AND topic_id=? AND status="open" ORDER BY times_seen DESC LIMIT 4',
                  [$userId, $topicId]);
        $miscText = implode('; ', array_map(
            static fn($m) => $m['label'] . ' (seen ' . (int)$m['times_seen'] . 'x)', $misc));

        $expected = (float)qv('SELECT AVG(qn.expected_sec) FROM questions qn WHERE qn.topic_id=?',
                              [$topicId], 45);
        $weakAt   = AISettings::get('weak_threshold', WEAK_THRESHOLD);
        $strongAt = AISettings::get('strong_threshold', STRONG_THRESHOLD);

        $r = AIService::run('mastery.score', [
            'topic'            => (string)$perf['topic_name'],
            'subject'          => (string)$perf['subject_name'],
            'seen'             => (int)$perf['questions_seen'],
            'correct'          => (int)$perf['correct_count'],
            'accuracy'         => (float)$perf['accuracy'],
            'avg_time'         => (float)$perf['avg_time_sec'],
            'expected_time'    => round($expected),
            'attempts'         => (int)$perf['attempts'],
            'trend'            => (string)$perf['trend'],
            'recent'           => $recentText,
            'misconceptions'   => $miscText,
            'weak_threshold'   => $weakAt,
            'strong_threshold' => $strongAt,
        ], ['user_id' => $userId, 'context' => 'topic:' . $topicId]);

        if (!$r['ok']) return ['scored' => false, 'reason' => 'model unavailable'];

        $d       = $r['data'];
        $mastery = (float)$d['mastery'];
        $status  = $mastery < $weakAt ? 'weak' : ($mastery < $strongAt ? 'moderate' : 'strong');

        qx('UPDATE topic_performance
               SET ai_mastery=?, ai_verdict=?, ai_confidence=?, ai_justification=?, ai_next_step=?,
                   ai_scored_at=NOW(), mastery_score=?, status=?
             WHERE user_id=? AND topic_id=?',
           [$mastery, $d['verdict'], $d['confidence'], mb_substr((string)$d['justification'], 0, 400),
            mb_substr((string)$d['next_step'], 0, 300), $mastery, $status, $userId, $topicId]);

        return ['scored' => true, 'mastery' => $mastery, 'verdict' => $d['verdict'],
                'status' => $status, 'justification' => $d['justification'],
                'next_step' => $d['next_step'], 'model' => $r['meta']['model']];
    }

    /** 100 = identical across attempts, falling off with standard deviation. */
    private static function consistencyOf(array $accuracies): float
    {
        $n = count($accuracies);
        if ($n < 2) return 70.0;                       // neutral until there is a spread to measure
        $mean = array_sum($accuracies) / $n;
        $var  = 0.0;
        foreach ($accuracies as $a) $var += ($a - $mean) ** 2;
        $sd = sqrt($var / $n);
        return max(0.0, 100.0 - ($sd * 2.0));          // 50-point swing wipes out the score
    }

    /** Compare the recent half of attempts against the earlier half. */
    private static function trendOf(array $accuracies): string
    {
        $n = count($accuracies);
        if ($n < 2) return 'new';
        $split  = intdiv($n, 2);
        $early  = array_slice($accuracies, 0, $split);
        $recent = array_slice($accuracies, $split);
        $delta  = (array_sum($recent) / count($recent)) - (array_sum($early) / count($early));
        if ($delta >  8.0) return 'improving';
        if ($delta < -8.0) return 'declining';
        return 'steady';
    }

    private static function persist(int $userId, int $topicId, array $r): void
    {
        qx(
            'INSERT INTO topic_performance
                (user_id, topic_id, attempts, questions_seen, correct_count, accuracy,
                 avg_time_sec, speed_index, consistency, trend, mastery_score, status, last_attempt_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
                attempts=VALUES(attempts), questions_seen=VALUES(questions_seen),
                correct_count=VALUES(correct_count), accuracy=VALUES(accuracy),
                avg_time_sec=VALUES(avg_time_sec), speed_index=VALUES(speed_index),
                consistency=VALUES(consistency), trend=VALUES(trend),
                mastery_score=VALUES(mastery_score), status=VALUES(status),
                last_attempt_at=VALUES(last_attempt_at)',
            [$userId, $topicId, $r['attempts'], $r['questions_seen'], $r['correct_count'],
             $r['accuracy'], $r['avg_time_sec'], $r['speed_index'], $r['consistency'],
             $r['trend'], $r['mastery_score'], $r['status'], $r['last_attempt_at']]
        );
    }

    // ---------------------------------------------------------------------
    //  Read models used by the dashboards, path generator and chatbot
    // ---------------------------------------------------------------------

    /** Full skill-gap report for one student, strongest gap first. */
    public static function skillGapReport(int $userId): array
    {
        return q(
            'SELECT tp.*, t.name AS topic_name, t.sequence, t.difficulty,
                    s.id AS subject_id, s.name AS subject_name, s.code AS subject_code
               FROM topic_performance tp
               JOIN topics   t ON t.id = tp.topic_id
               JOIN subjects s ON s.id = t.subject_id
              WHERE tp.user_id = ? AND tp.status <> "unassessed"
              ORDER BY FIELD(tp.status,"weak","moderate","strong"), tp.mastery_score ASC, t.sequence ASC',
            [$userId]
        );
    }

    /** Weak topics only - the input to the learning path generator. */
    public static function weakTopics(int $userId): array
    {
        return array_values(array_filter(
            self::skillGapReport($userId),
            static fn(array $r): bool => $r['status'] === 'weak'
        ));
    }

    /** Headline numbers for the student dashboard. */
    public static function summary(int $userId): array
    {
        $row = q1(
            'SELECT COUNT(*)                                        AS assessed,
                    SUM(status="weak")                              AS weak,
                    SUM(status="moderate")                          AS moderate,
                    SUM(status="strong")                            AS strong,
                    COALESCE(ROUND(AVG(mastery_score),1),0)         AS avg_mastery
               FROM topic_performance
              WHERE user_id = ? AND status <> "unassessed"',
            [$userId]
        ) ?? [];
        $att = q1(
            'SELECT COUNT(*) AS quizzes, COALESCE(ROUND(AVG(accuracy),1),0) AS avg_accuracy,
                    COALESCE(SUM(time_taken_sec),0) AS total_time
               FROM quiz_attempts WHERE user_id=? AND status="submitted"',
            [$userId]
        ) ?? [];
        return [
            'assessed'     => (int)($row['assessed']   ?? 0),
            'weak'         => (int)($row['weak']       ?? 0),
            'moderate'     => (int)($row['moderate']   ?? 0),
            'strong'       => (int)($row['strong']     ?? 0),
            'avg_mastery'  => (float)($row['avg_mastery'] ?? 0),
            'quizzes'      => (int)($att['quizzes']    ?? 0),
            'avg_accuracy' => (float)($att['avg_accuracy'] ?? 0),
            'total_time'   => (int)($att['total_time'] ?? 0),
            'total_topics' => (int) qv('SELECT COUNT(*) FROM topics t JOIN enrollments e ON e.subject_id=t.subject_id WHERE e.user_id=? AND e.role_in="student"', [$userId], 0),
        ];
    }

    /**
     * Class-wide weak-topic heatmap for the teacher dashboard.
     * One row per topic with the distribution across the cohort.
     */
    public static function classHeatmap(?int $subjectId = null): array
    {
        $where = $subjectId ? 'WHERE t.subject_id = ?' : '';
        $args  = $subjectId ? [$subjectId] : [];
        return q(
            "SELECT t.id AS topic_id, t.name AS topic_name, t.sequence,
                    s.name AS subject_name, s.code AS subject_code,
                    COUNT(tp.id)                              AS assessed_students,
                    COALESCE(SUM(tp.status='weak'),0)         AS weak_students,
                    COALESCE(SUM(tp.status='moderate'),0)     AS moderate_students,
                    COALESCE(SUM(tp.status='strong'),0)       AS strong_students,
                    COALESCE(ROUND(AVG(tp.mastery_score),1),0) AS avg_mastery,
                    COALESCE(ROUND(AVG(tp.accuracy),1),0)      AS avg_accuracy
               FROM topics t
               JOIN subjects s ON s.id = t.subject_id
               LEFT JOIN topic_performance tp
                      ON tp.topic_id = t.id AND tp.status <> 'unassessed'
               $where
              GROUP BY t.id, t.name, t.sequence, s.name, s.code
              ORDER BY s.code, t.sequence",
            $args
        );
    }
}
