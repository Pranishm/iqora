<?php
/**
 * HexMind - Gamification (points, levels, streaks, badges).
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

final class Gamification
{
    private const POINTS_PER_LEVEL = 250;

    /** Award points for a submitted attempt and refresh streak + badges. */
    public static function afterAttempt(int $userId, array $attempt): array
    {
        $accuracy = (float)$attempt['accuracy'];
        $points   = 10                                   // showing up
                  + (int) round($accuracy / 5)           // up to 20 for accuracy
                  + ($accuracy >= 100 ? 25 : 0);         // perfect-score bonus

        self::addPoints($userId, $points);
        self::touchStreak($userId);
        $newBadges = self::evaluateBadges($userId, $attempt);

        return ['points' => $points, 'badges' => $newBadges];
    }

    public static function addPoints(int $userId, int $points): void
    {
        qx('INSERT INTO user_points (user_id, points) VALUES (?,?)
            ON DUPLICATE KEY UPDATE points = points + VALUES(points)', [$userId, $points]);
        qx('UPDATE user_points SET level = GREATEST(1, FLOOR(points / ?) + 1) WHERE user_id = ?',
           [self::POINTS_PER_LEVEL, $userId]);
    }

    /** Increment the streak when the student practises on a new consecutive day. */
    public static function touchStreak(int $userId): void
    {
        $row = q1('SELECT streak_days, last_activity FROM user_points WHERE user_id=?', [$userId]);
        $today = date('Y-m-d');
        if (!$row) {
            qx('INSERT INTO user_points (user_id, streak_days, last_activity) VALUES (?,1,?)', [$userId, $today]);
            return;
        }
        $last = $row['last_activity'];
        if ($last === $today) return;                                  // already counted today

        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $streak = ($last === $yesterday) ? ((int)$row['streak_days'] + 1) : 1;
        qx('UPDATE user_points SET streak_days=?, last_activity=? WHERE user_id=?', [$streak, $today, $userId]);
    }

    public static function stats(int $userId): array
    {
        $p = q1('SELECT * FROM user_points WHERE user_id=?', [$userId])
             ?? ['points' => 0, 'level' => 1, 'streak_days' => 0, 'last_activity' => null];
        $p['points'] = (int)$p['points'];
        $p['level']  = (int)$p['level'];
        $p['streak_days'] = (int)$p['streak_days'];
        $p['next_level_at'] = $p['level'] * self::POINTS_PER_LEVEL;
        $p['level_progress'] = self::POINTS_PER_LEVEL > 0
            ? round(($p['points'] % self::POINTS_PER_LEVEL) / self::POINTS_PER_LEVEL * 100)
            : 0;
        return $p;
    }

    public static function badgesOf(int $userId): array
    {
        return q('SELECT b.*, ub.awarded_at
                    FROM badges b
                    LEFT JOIN user_badges ub ON ub.badge_id = b.id AND ub.user_id = ?
                   ORDER BY (ub.awarded_at IS NULL), b.id', [$userId]);
    }

    public static function leaderboard(int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        return q('SELECT u.id, u.name, u.roll_no, u.avatar_seed,
                         COALESCE(up.points,0) AS points, COALESCE(up.level,1) AS level,
                         COALESCE(up.streak_days,0) AS streak_days,
                         (SELECT COUNT(*) FROM user_badges ub WHERE ub.user_id=u.id) AS badge_count
                    FROM users u
                    LEFT JOIN user_points up ON up.user_id = u.id
                   WHERE u.role = "student" AND u.is_active = 1
                   ORDER BY points DESC, badge_count DESC, u.name ASC
                   LIMIT ' . $limit);
    }

    // ------------------------------------------------------------------ //

    /** Check every badge rule and award any newly earned ones. */
    private static function evaluateBadges(int $userId, array $attempt): array
    {
        $earned = [];
        $quizzes = (int) qv('SELECT COUNT(*) FROM quiz_attempts WHERE user_id=? AND status="submitted"', [$userId], 0);
        $stats   = self::stats($userId);

        if ($quizzes >= 1)  $earned[] = 'first_steps';
        if ($quizzes >= 10) $earned[] = 'quiz_master';
        if ((float)$attempt['accuracy'] >= 100.0) $earned[] = 'perfect_score';
        if ($stats['streak_days'] >= 3) $earned[] = 'streak_3';
        if ($stats['streak_days'] >= 7) $earned[] = 'streak_7';

        if (qv('SELECT COUNT(*) FROM topic_performance WHERE user_id=? AND status="strong"', [$userId], 0) > 0) {
            $earned[] = 'topic_mastery';
        }
        if (qv('SELECT COUNT(*) FROM topic_performance WHERE user_id=? AND status="strong" AND trend="improving"', [$userId], 0) > 0) {
            $earned[] = 'comeback';
        }
        if (qv('SELECT COUNT(*) FROM learning_paths WHERE user_id=? AND status="completed"', [$userId], 0) > 0) {
            $earned[] = 'path_finisher';
        }
        // Quick Thinker: finished well inside the limit with a solid score.
        $limit = (int) qv('SELECT time_limit_sec FROM quizzes WHERE id=?', [(int)$attempt['quiz_id']], 0);
        if ($limit > 0 && (int)$attempt['time_taken_sec'] <= intdiv($limit, 2) && (float)$attempt['accuracy'] >= 80.0) {
            $earned[] = 'speed_demon';
        }
        $subjectsTried = (int) qv(
            'SELECT COUNT(DISTINCT qz.subject_id) FROM quiz_attempts qa
               JOIN quizzes qz ON qz.id = qa.quiz_id
              WHERE qa.user_id=? AND qa.status="submitted"', [$userId], 0);
        if ($subjectsTried >= 3) $earned[] = 'explorer';

        return self::award($userId, $earned);
    }

    /** Insert only badges the student does not already hold. */
    private static function award(int $userId, array $codes): array
    {
        if (!$codes) return [];
        $codes = array_values(array_unique($codes));
        $in    = implode(',', array_fill(0, count($codes), '?'));

        $new = q("SELECT b.id, b.code, b.name, b.description, b.icon
                    FROM badges b
                   WHERE b.code IN ($in)
                     AND NOT EXISTS (SELECT 1 FROM user_badges ub
                                      WHERE ub.user_id = ? AND ub.badge_id = b.id)",
                 [...$codes, $userId]);

        foreach ($new as $b) {
            qx('INSERT IGNORE INTO user_badges (user_id, badge_id) VALUES (?,?)', [$userId, (int)$b['id']]);
            notify($userId, 'New badge: ' . $b['name'], $b['description'], 'success', 'student/achievements.php');
            log_activity($userId, 'badge_awarded', 'badge', (int)$b['id'], $b['code']);
        }
        return $new;
    }
}
