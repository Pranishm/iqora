<?php
/**
 * HexMind - leaderboards.
 *
 * Ranking rule, applied everywhere: most marks first; on a tie the faster
 * attempt wins; on a further tie whoever submitted first. Only a student's
 * BEST attempt at a quiz counts, so retaking cannot push someone down the board
 * and a bad second run never erases a good first one.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

final class Leaderboard
{
    /**
     * Top performers on a single quiz.
     *
     * @return array<int,array> ranked rows, each with 'rank' and 'is_tied'
     */
    public static function forQuiz(int $quizId, int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));

        // One row per student: their best attempt at this quiz.
        $rows = q(
            'SELECT qa.user_id, u.name, u.roll_no, u.avatar_seed, u.year_level,
                    qa.score, qa.total_marks, qa.accuracy, qa.time_taken_sec, qa.submitted_at,
                    qa.id AS attempt_id
               FROM quiz_attempts qa
               JOIN users u ON u.id = qa.user_id AND u.role = "student" AND u.is_active = 1
              WHERE qa.quiz_id = ? AND qa.status = "submitted"
                AND qa.id = (
                    SELECT b.id FROM quiz_attempts b
                     WHERE b.user_id = qa.user_id AND b.quiz_id = qa.quiz_id AND b.status = "submitted"
                     ORDER BY b.score DESC, b.time_taken_sec ASC, b.submitted_at ASC
                     LIMIT 1)
              ORDER BY qa.score DESC, qa.time_taken_sec ASC, qa.submitted_at ASC
              LIMIT ' . $limit,
            [$quizId]
        );

        return self::rank($rows);
    }

    /**
     * Standings for a year group over a cadence ("weekly", "monthly") or all
     * quizzes when cadence is null. Ranked on total marks earned.
     */
    public static function forYear(?int $yearLevel = null, ?string $cadence = null, int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $where = ['qa.status = "submitted"', 'u.role = "student"', 'u.is_active = 1'];
        $args  = [];
        if ($yearLevel) { $where[] = 'u.year_level = ?';  $args[] = $yearLevel; }
        if ($cadence)   { $where[] = 'qz.cadence = ?';    $args[] = $cadence; }
        $w = implode(' AND ', $where);

        $rows = q(
            "SELECT u.id AS user_id, u.name, u.roll_no, u.avatar_seed, u.year_level,
                    COUNT(DISTINCT qa.quiz_id)                 AS quizzes,
                    SUM(qa.score)                              AS score,
                    SUM(qa.total_marks)                        AS total_marks,
                    ROUND(AVG(qa.accuracy),1)                  AS accuracy,
                    SUM(qa.time_taken_sec)                     AS time_taken_sec,
                    MAX(qa.submitted_at)                       AS submitted_at
               FROM quiz_attempts qa
               JOIN users u    ON u.id = qa.user_id
               JOIN quizzes qz ON qz.id = qa.quiz_id
              WHERE $w
                AND qa.id = (
                    SELECT b.id FROM quiz_attempts b
                     WHERE b.user_id = qa.user_id AND b.quiz_id = qa.quiz_id AND b.status = 'submitted'
                     ORDER BY b.score DESC, b.time_taken_sec ASC, b.submitted_at ASC
                     LIMIT 1)
              GROUP BY u.id, u.name, u.roll_no, u.avatar_seed, u.year_level
              ORDER BY score DESC, time_taken_sec ASC, submitted_at ASC
              LIMIT $limit", $args
        );

        return self::rank($rows);
    }

    /**
     * Quizzes that have results, newest first, with how many sat them.
     * Used to list the boards a student or teacher can open.
     */
    public static function quizzesWithResults(?int $yearLevel = null, ?string $cadence = null, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $where = ['qa.status = "submitted"'];
        $args  = [];
        if ($yearLevel) { $where[] = 's.year_level = ?'; $args[] = $yearLevel; }
        if ($cadence)   { $where[] = 'qz.cadence = ?';   $args[] = $cadence; }
        $w = implode(' AND ', $where);

        return q(
            "SELECT qz.id, qz.title, qz.cadence, qz.period_label, qz.closes_on,
                    s.code AS subject_code, s.name AS subject_name, s.year_level, s.semester,
                    t.name AS topic_name,
                    COUNT(DISTINCT qa.user_id)            AS sat,
                    ROUND(AVG(qa.accuracy),1)             AS avg_accuracy,
                    MAX(qa.submitted_at)                  AS last_attempt
               FROM quizzes qz
               JOIN subjects s ON s.id = qz.subject_id
               LEFT JOIN topics t ON t.id = qz.topic_id
               JOIN quiz_attempts qa ON qa.quiz_id = qz.id
              WHERE $w
              GROUP BY qz.id, qz.title, qz.cadence, qz.period_label, qz.closes_on,
                       s.code, s.name, s.year_level, s.semester, t.name
              ORDER BY last_attempt DESC
              LIMIT $limit", $args
        );
    }

    /** Where one student sits on a given quiz, or null if they never sat it. */
    public static function positionOf(int $userId, int $quizId): ?array
    {
        foreach (self::forQuiz($quizId, 100) as $row) {
            if ((int)$row['user_id'] === $userId) return $row;
        }
        return null;
    }

    /**
     * Attach 1-based ranks, sharing a rank between genuinely equal results.
     * Two students with the same marks AND the same time are both 1st, and the
     * next student is 3rd — the standard competition ranking.
     */
    private static function rank(array $rows): array
    {
        $out = [];
        $prevKey = null;
        $prevRank = 0;

        foreach (array_values($rows) as $i => $r) {
            $key = ((int)$r['score']) . ':' . ((int)$r['time_taken_sec']);
            if ($key === $prevKey) {
                $r['rank']    = $prevRank;
                $r['is_tied'] = true;
                // Mark the earlier row as tied too.
                if ($out) $out[count($out) - 1]['is_tied'] = true;
            } else {
                $r['rank']    = $i + 1;
                $r['is_tied'] = false;
                $prevRank     = $i + 1;
                $prevKey      = $key;
            }
            $out[] = $r;
        }
        return $out;
    }

    /** Medal styling for the top three places. */
    public static function medal(int $rank): array
    {
        return match ($rank) {
            1 => ['label' => '1st', 'class' => 'medal--gold',   'icon' => 'award'],
            2 => ['label' => '2nd', 'class' => 'medal--silver', 'icon' => 'award'],
            3 => ['label' => '3rd', 'class' => 'medal--bronze', 'icon' => 'award'],
            default => ['label' => (string)$rank, 'class' => '', 'icon' => ''],
        };
    }
}
