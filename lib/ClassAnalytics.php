<?php
/**
 * HexMind - class-wide analytics for teachers and admins.
 *
 * Answers the questions a teacher actually asks about a cohort:
 *   - How is the class doing overall, in marks and in mastery?
 *   - How many are actually taking the quizzes? (participation)
 *   - What kind of learners am I teaching? (learning-type mix)
 *   - Which topic should I re-teach next, and to whom?
 *
 * Participation is measured as quizzes attempted out of quizzes available.
 * The platform has no register, so this is engagement with the assessments
 * rather than physical attendance — the pages label it that way.
 */
declare(strict_types=1);
require_once __DIR__ . '/AnalysisEngine.php';
require_once __DIR__ . '/LearnerProfile.php';

final class ClassAnalytics
{
    /** Headline numbers for the cohort. */
    public static function overview(?int $subjectId = null): array
    {
        $students = (int) qv('SELECT COUNT(*) FROM users WHERE role="student" AND is_active=1', [], 0);

        $quizWhere = $subjectId ? 'WHERE subject_id = ? AND is_active = 1' : 'WHERE is_active = 1';
        $quizArgs  = $subjectId ? [$subjectId] : [];
        $quizzes   = (int) qv("SELECT COUNT(*) FROM quizzes $quizWhere", $quizArgs, 0);

        // Every (student, quiz) pair the enrollments actually make possible.
        // students x quizzes would count year-1 students against year-3 quizzes
        // they are not enrolled in and can never attempt.
        $possiblePairs = (int) qv(
            'SELECT COUNT(*)
               FROM quizzes qz
               JOIN enrollments e ON e.subject_id = qz.subject_id AND e.role_in = "student"
               JOIN users u       ON u.id = e.user_id AND u.role = "student" AND u.is_active = 1
              WHERE qz.is_active = 1'
              . ($subjectId ? ' AND qz.subject_id = ?' : ''), $quizArgs, 0);

        $join  = 'JOIN quizzes qz ON qz.id = qa.quiz_id';
        $where = 'WHERE qa.status = "submitted"' . ($subjectId ? ' AND qz.subject_id = ?' : '');
        $args  = $subjectId ? [$subjectId] : [];

        $att = q1(
            "SELECT COUNT(*)                                   AS attempts,
                    COUNT(DISTINCT qa.user_id)                 AS active_students,
                    COALESCE(SUM(qa.score),0)                  AS marks_scored,
                    COALESCE(SUM(qa.total_marks),0)            AS marks_possible,
                    COALESCE(ROUND(AVG(qa.accuracy),1),0)      AS avg_accuracy,
                    COALESCE(ROUND(AVG(qa.time_taken_sec),0),0) AS avg_time
               FROM quiz_attempts qa $join $where", $args
        ) ?? [];

        $tpWhere = 'WHERE tp.status <> "unassessed"' . ($subjectId ? ' AND t.subject_id = ?' : '');
        $mastery = q1(
            "SELECT COALESCE(ROUND(AVG(tp.mastery_score),1),0) AS avg_mastery,
                    COALESCE(SUM(tp.status='weak'),0)          AS weak,
                    COALESCE(SUM(tp.status='moderate'),0)      AS moderate,
                    COALESCE(SUM(tp.status='strong'),0)        AS strong
               FROM topic_performance tp
               JOIN topics t ON t.id = tp.topic_id $tpWhere", $args
        ) ?? [];

        $marksPossible = (int)($att['marks_possible'] ?? 0);

        return [
            'students'        => $students,
            'active_students' => (int)($att['active_students'] ?? 0),
            'quizzes'         => $quizzes,
            'attempts'        => (int)($att['attempts'] ?? 0),
            'possible_pairs'  => $possiblePairs,
            'participation'   => $possiblePairs > 0
                                    ? round(min(100, (int)($att['attempts'] ?? 0) / $possiblePairs * 100), 1)
                                    : 0.0,
            'marks_scored'    => (int)($att['marks_scored'] ?? 0),
            'marks_possible'  => $marksPossible,
            'avg_marks_pct'   => $marksPossible > 0 ? round((int)$att['marks_scored'] / $marksPossible * 100, 1) : 0.0,
            'avg_accuracy'    => (float)($att['avg_accuracy'] ?? 0),
            'avg_time'        => (int)($att['avg_time'] ?? 0),
            'avg_mastery'     => (float)($mastery['avg_mastery'] ?? 0),
            'weak'            => (int)($mastery['weak'] ?? 0),
            'moderate'        => (int)($mastery['moderate'] ?? 0),
            'strong'          => (int)($mastery['strong'] ?? 0),
        ];
    }

    /**
     * One row per student: marks, participation, learning type and lead gap.
     * This is the table a teacher scans before a class.
     */
    public static function perStudent(?int $subjectId = null, ?int $yearLevel = null): array
    {
        $students = q('SELECT id, name, roll_no, avatar_seed, department, year_level
                         FROM users
                        WHERE role = "student" AND is_active = 1'
                      . ($yearLevel ? ' AND year_level = ?' : '')
                      . ' ORDER BY roll_no, name',
                      $yearLevel ? [$yearLevel] : []);

        $out = [];
        foreach ($students as $st) {
            $uid  = (int)$st['id'];
            $args = $subjectId ? [$uid, $subjectId] : [$uid];

            // Students are enrolled only in their own year's subjects, so the
            // denominator has to be the quizzes THIS student can take. Counting
            // every quiz on the platform made a first-year student who had done
            // all eight of their quizzes read as "8 of 31".
            $totalQuizzes = (int) qv(
                'SELECT COUNT(*) FROM quizzes qz
                   JOIN enrollments e ON e.subject_id = qz.subject_id
                                     AND e.user_id = ? AND e.role_in = "student"
                  WHERE qz.is_active = 1'
                  . ($subjectId ? ' AND qz.subject_id = ?' : ''), $args, 0);

            $att = q1(
                'SELECT COUNT(*) AS attempts, COUNT(DISTINCT qa.quiz_id) AS quizzes_done,
                        COALESCE(SUM(qa.score),0) AS scored, COALESCE(SUM(qa.total_marks),0) AS possible,
                        COALESCE(ROUND(AVG(qa.accuracy),1),0) AS avg_accuracy,
                        MAX(qa.submitted_at) AS last_active
                   FROM quiz_attempts qa JOIN quizzes qz ON qz.id = qa.quiz_id
                  WHERE qa.user_id = ? AND qa.status = "submitted"'
                  . ($subjectId ? ' AND qz.subject_id = ?' : ''), $args
            ) ?? [];

            $profile  = LearnerProfile::classify($uid);
            $possible = (int)($att['possible'] ?? 0);

            // The single most useful thing to tell this student to fix.
            $lead = q1(
                'SELECT t.name AS topic_name, s.code AS subject_code, tp.mastery_score
                   FROM topic_performance tp
                   JOIN topics t ON t.id = tp.topic_id
                   JOIN subjects s ON s.id = t.subject_id
                  WHERE tp.user_id = ? AND tp.status = "weak"'
                  . ($subjectId ? ' AND t.subject_id = ?' : '')
                  . ' ORDER BY t.subject_id, t.sequence LIMIT 1', $args
            );

            $mastery = q1(
                'SELECT COALESCE(ROUND(AVG(tp.mastery_score),1),0) AS m, COUNT(*) AS assessed
                   FROM topic_performance tp JOIN topics t ON t.id = tp.topic_id
                  WHERE tp.user_id = ? AND tp.status <> "unassessed"'
                  . ($subjectId ? ' AND t.subject_id = ?' : ''), $args
            ) ?? [];

            $out[] = [
                'id'            => $uid,
                'name'          => $st['name'],
                'roll_no'       => $st['roll_no'],
                'avatar_seed'   => $st['avatar_seed'],
                'year_level'    => (int)($st['year_level'] ?? 0),
                'department'    => $st['department'],
                'mastery'       => (float)($mastery['m'] ?? 0),
                'assessed'      => (int)($mastery['assessed'] ?? 0),
                'attempts'      => (int)($att['attempts'] ?? 0),
                'quizzes_done'  => (int)($att['quizzes_done'] ?? 0),
                'total_quizzes' => $totalQuizzes,
                'participation' => $totalQuizzes > 0
                                    ? round(min(100, (int)($att['quizzes_done'] ?? 0) / $totalQuizzes * 100))
                                    : 0,
                'marks_pct'     => $possible > 0 ? round((int)$att['scored'] / $possible * 100, 1) : 0.0,
                'scored'        => (int)($att['scored'] ?? 0),
                'possible'      => $possible,
                'avg_accuracy'  => (float)($att['avg_accuracy'] ?? 0),
                'last_active'   => $att['last_active'] ?? null,
                'profile'       => $profile,
                'weak_count'    => (int) qv(
                    'SELECT COUNT(*) FROM topic_performance tp JOIN topics t ON t.id=tp.topic_id
                      WHERE tp.user_id=? AND tp.status="weak"' . ($subjectId ? ' AND t.subject_id=?' : ''),
                    $args, 0),
                'lead_gap'      => $lead,
            ];
        }

        // Lowest marks first: the students who need a teacher's time.
        usort($out, static fn($a, $b) => $a['marks_pct'] <=> $b['marks_pct']);
        return $out;
    }

    /** How many students fall into each learning type. */
    public static function learningTypes(?int $subjectId = null, ?int $yearLevel = null): array
    {
        $dist = [];
        foreach (LearnerProfile::TYPES as $code => $meta) {
            $dist[$code] = $meta + ['code' => $code, 'count' => 0, 'students' => []];
        }
        foreach (self::perStudent($subjectId, $yearLevel) as $row) {
            $code = $row['profile']['code'];
            $dist[$code]['count']++;
            $dist[$code]['students'][] = $row['name'];
        }
        return array_values(array_filter($dist, static fn($d) => $d['count'] > 0));
    }

    /**
     * Weak topics grouped by subject, across the whole class — the
     * "which topic do I re-teach on Monday" view.
     */
    public static function weakTopicsBySubject(?int $subjectId = null): array
    {
        $where = $subjectId ? 'WHERE t.subject_id = ?' : '';
        $args  = $subjectId ? [$subjectId] : [];

        $rows = q(
            "SELECT s.id AS subject_id, s.code AS subject_code, s.name AS subject_name,
                    t.id AS topic_id, t.name AS topic_name, t.sequence,
                    COUNT(tp.id)                                AS assessed,
                    COALESCE(SUM(tp.status='weak'),0)           AS weak,
                    COALESCE(SUM(tp.status='moderate'),0)       AS moderate,
                    COALESCE(SUM(tp.status='strong'),0)         AS strong,
                    COALESCE(ROUND(AVG(tp.mastery_score),1),0)  AS avg_mastery,
                    COALESCE(ROUND(AVG(tp.accuracy),1),0)       AS avg_accuracy
               FROM topics t
               JOIN subjects s ON s.id = t.subject_id
               LEFT JOIN topic_performance tp
                      ON tp.topic_id = t.id AND tp.status <> 'unassessed'
               $where
              GROUP BY s.id, s.code, s.name, t.id, t.name, t.sequence
              ORDER BY s.code, t.sequence", $args
        );

        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['subject_id'];
            $out[$sid] ??= [
                'subject_id' => $sid, 'subject_code' => $r['subject_code'],
                'subject_name' => $r['subject_name'], 'topics' => [],
            ];
            $out[$sid]['topics'][] = $r;
        }

        foreach ($out as &$sub) {
            $withData = array_filter($sub['topics'], static fn($t) => (int)$t['assessed'] > 0);
            $sub['avg_mastery'] = $withData
                ? round(array_sum(array_map(static fn($t) => (float)$t['avg_mastery'], $withData)) / count($withData), 1)
                : 0.0;
            $sub['weak_topics'] = array_values(array_filter(
                $sub['topics'], static fn($t) => (int)$t['weak'] > 0));
            usort($sub['weak_topics'], static fn($a, $b) =>
                [-(int)$b['weak'], (int)$a['sequence']] <=> [-(int)$a['weak'], (int)$b['sequence']]);
        }
        unset($sub);

        uasort($out, static fn($a, $b) => $a['avg_mastery'] <=> $b['avg_mastery']);
        return $out;
    }

    /**
     * Content health per subject — the admin's question is not "who is weak"
     * but "can we even measure this?". A topic with no quiz produces no data,
     * so it can never appear as a gap however badly students would do on it.
     */
    public static function contentHealth(): array
    {
        $rows = q(
            "SELECT s.id AS subject_id, s.code AS subject_code, s.name AS subject_name,
                    t.id AS topic_id, t.name AS topic_name, t.sequence,
                    (SELECT COUNT(*) FROM quizzes qz
                      WHERE qz.topic_id = t.id AND qz.is_active = 1)          AS quizzes,
                    (SELECT COUNT(*) FROM questions qn
                      JOIN quizzes qz2 ON qz2.id = qn.quiz_id
                     WHERE qz2.topic_id = t.id)                              AS questions,
                    (SELECT COUNT(*) FROM resources r WHERE r.topic_id = t.id) AS resources,
                    (SELECT COUNT(*) FROM topic_performance tp
                      WHERE tp.topic_id = t.id AND tp.status <> 'unassessed') AS assessed,
                    (SELECT COALESCE(ROUND(AVG(tp.mastery_score),1),0) FROM topic_performance tp
                      WHERE tp.topic_id = t.id AND tp.status <> 'unassessed') AS avg_mastery
               FROM topics t
               JOIN subjects s ON s.id = t.subject_id
              ORDER BY s.code, t.sequence"
        );

        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['subject_id'];
            $out[$sid] ??= [
                'subject_id' => $sid, 'subject_code' => $r['subject_code'],
                'subject_name' => $r['subject_name'], 'topics' => [],
            ];
            $r['ready'] = (int)$r['quizzes'] > 0 && (int)$r['questions'] > 0;
            $out[$sid]['topics'][] = $r;
        }

        foreach ($out as &$sub) {
            $t = $sub['topics'];
            $sub['topic_count']   = count($t);
            $sub['with_quiz']     = count(array_filter($t, static fn($x) => (int)$x['quizzes'] > 0));
            $sub['with_resource'] = count(array_filter($t, static fn($x) => (int)$x['resources'] > 0));
            $sub['assessed']      = count(array_filter($t, static fn($x) => (int)$x['assessed'] > 0));
            $sub['questions']     = array_sum(array_map(static fn($x) => (int)$x['questions'], $t));
            $withData             = array_filter($t, static fn($x) => (int)$x['assessed'] > 0);
            $sub['avg_mastery']   = $withData
                ? round(array_sum(array_map(static fn($x) => (float)$x['avg_mastery'], $withData)) / count($withData), 1)
                : 0.0;
            $sub['gaps']          = array_values(array_filter($t,
                static fn($x) => !$x['ready'] || (int)$x['resources'] === 0));
        }
        unset($sub);
        return $out;
    }

    /** Who is actually using the platform. */
    public static function engagement(): array
    {
        $rows = q('SELECT u.id, u.name, u.roll_no, u.avatar_seed, u.last_login,
                          (SELECT COUNT(*) FROM quiz_attempts qa
                            WHERE qa.user_id = u.id AND qa.status = "submitted") AS attempts,
                          (SELECT MAX(qa.submitted_at) FROM quiz_attempts qa
                            WHERE qa.user_id = u.id AND qa.status = "submitted") AS last_attempt
                     FROM users u
                    WHERE u.role = "student" AND u.is_active = 1
                    ORDER BY attempts ASC, u.name');

        $never  = array_values(array_filter($rows, static fn($r) => (int)$r['attempts'] === 0));
        $stale  = array_values(array_filter($rows, static fn($r) =>
            (int)$r['attempts'] > 0 && $r['last_attempt'] !== null
            && strtotime((string)$r['last_attempt']) < strtotime('-14 days')));

        return ['students' => $rows, 'never_attempted' => $never, 'inactive_14d' => $stale];
    }

    /**
     * Platform-level recommendations for an administrator. These are about the
     * system being able to do its job, not about individual students.
     */
    public static function systemRecommendations(): array
    {
        $out    = [];
        $health = self::contentHealth();
        $eng    = self::engagement();
        $o      = self::overview();

        $noQuiz = [];
        $noRes  = [];
        foreach ($health as $sub) {
            foreach ($sub['topics'] as $t) {
                if ((int)$t['quizzes'] === 0 || (int)$t['questions'] === 0) $noQuiz[] = $t['topic_name'];
                if ((int)$t['resources'] === 0) $noRes[] = $t['topic_name'];
            }
        }

        if ($noQuiz) {
            $out[] = [
                'priority' => 1, 'icon' => 'alert',
                'title'    => count($noQuiz) . ' topic' . (count($noQuiz) === 1 ? ' has' : 's have') . ' no usable quiz',
                'detail'   => 'Students cannot be assessed on ' . list_phrase(array_slice($noQuiz, 0, 5))
                            . (count($noQuiz) > 5 ? ' and others' : '')
                            . '. Until a quiz with questions exists, these topics can never show up as a gap.',
            ];
        }
        if ($noRes) {
            $out[] = [
                'priority' => 2, 'icon' => 'book',
                'title'    => count($noRes) . ' topic' . (count($noRes) === 1 ? ' has' : 's have') . ' no study material',
                'detail'   => 'Learning paths for ' . list_phrase(array_slice($noRes, 0, 5))
                            . (count($noRes) > 5 ? ' and others' : '')
                            . ' can only offer a re-test, with nothing to study in between.',
            ];
        }
        if ($eng['never_attempted']) {
            $out[] = [
                'priority' => 2, 'icon' => 'users',
                'title'    => count($eng['never_attempted']) . ' student'
                            . (count($eng['never_attempted']) === 1 ? ' has' : 's have') . ' never taken a quiz',
                'detail'   => list_phrase(array_column($eng['never_attempted'], 'name'))
                            . ' have no results, so no analysis or learning path can be generated for them.',
            ];
        }
        if ($eng['inactive_14d']) {
            $out[] = [
                'priority' => 3, 'icon' => 'clock',
                'title'    => count($eng['inactive_14d']) . ' student'
                            . (count($eng['inactive_14d']) === 1 ? ' has' : 's have') . ' been inactive for two weeks',
                'detail'   => list_phrase(array_column($eng['inactive_14d'], 'name'))
                            . '. Their analysis is going stale — the trend signal needs recent attempts to mean anything.',
            ];
        }
        if ($o['participation'] < 60.0 && $o['attempts'] > 0) {
            $out[] = [
                'priority' => 3, 'icon' => 'grid',
                'title'    => 'Overall quiz participation is ' . number_format($o['participation'], 0) . '%',
                'detail'   => sprintf('%d attempts against a possible %d. Coverage this low means the reported gaps are incomplete.',
                    $o['attempts'], $o['possible_pairs']),
            ];
        }
        if (!$out) {
            $out[] = [
                'priority' => 5, 'icon' => 'check',
                'title'    => 'No content or engagement problems found',
                'detail'   => 'Every topic has a quiz and study material, and every student has attempted at least one quiz.',
            ];
        }

        usort($out, static fn($a, $b) => $a['priority'] <=> $b['priority']);
        return $out;
    }

    /**
     * Teacher-facing recommendations, each backed by the numbers that produced it.
     */
    public static function recommendations(?int $subjectId = null): array
    {
        $o    = self::overview($subjectId);
        $out  = [];

        if ($o['attempts'] === 0) {
            return [[
                'priority' => 1, 'icon' => 'alert',
                'title'    => 'No quiz data yet',
                'detail'   => 'No student has submitted a quiz, so there is nothing to analyse. Publish a topic quiz and ask the class to attempt it.',
            ]];
        }

        // 1. The topic most of the class is failing.
        $worst = null;
        foreach (self::weakTopicsBySubject($subjectId) as $sub) {
            foreach ($sub['weak_topics'] as $t) {
                if (!$worst || (int)$t['weak'] > (int)$worst['weak']) {
                    $worst = $t + ['subject_name' => $sub['subject_name']];
                }
            }
        }
        if ($worst && (int)$worst['weak'] >= 2) {
            $out[] = [
                'priority' => 1, 'icon' => 'target',
                'title'    => 'Re-teach ' . $worst['topic_name'],
                'detail'   => sprintf(
                    '%d of %d assessed students are weak on this topic in %s, averaging %s%% mastery. '
                  . 'That is a whole-class gap rather than a few individuals, so it is worth a lesson.',
                    (int)$worst['weak'], (int)$worst['assessed'], $worst['subject_name'],
                    number_format((float)$worst['avg_mastery'], 0)
                ),
            ];
        }

        // 2. Participation — analysis is only as good as its coverage.
        if ($o['participation'] < 60.0) {
            $out[] = [
                'priority' => 2, 'icon' => 'grid',
                'title'    => 'Quiz participation is only ' . number_format($o['participation'], 0) . '%',
                'detail'   => sprintf(
                    'The class has attempted %d of a possible %d quizzes. Topics nobody attempts stay invisible '
                  . 'in the analysis, so gaps may be larger than they look here.',
                    $o['attempts'], $o['possible_pairs']
                ),
            ];
        }

        // 3. Learning-type concentrations that change how you should teach.
        foreach (self::learningTypes($subjectId) as $type) {
            if ($type['count'] < 2) continue;
            if (!in_array($type['code'], ['rushing', 'needs_support', 'inconsistent'], true)) continue;
            $out[] = [
                'priority' => 2, 'icon' => $type['icon'],
                'title'    => $type['count'] . ' students are ' . strtolower($type['label']) . ' learners',
                'detail'   => $type['summary'] . ' ' . $type['teaching']
                            . ' Affected: ' . list_phrase($type['students']) . '.',
            ];
        }

        // 4. Students who have effectively dropped out of the assessments.
        $inactive = array_values(array_filter(self::perStudent($subjectId),
            static fn($s) => $s['attempts'] === 0));
        if ($inactive) {
            $out[] = [
                'priority' => 2, 'icon' => 'users',
                'title'    => count($inactive) . ' student' . (count($inactive) === 1 ? ' has' : 's have') . ' not attempted any quiz',
                'detail'   => list_phrase(array_column($inactive, 'name'))
                            . ' have no results at all, so HexMind cannot build them a learning path.',
            ];
        }

        // 5. Individual outliers well below the class.
        $rows = self::perStudent($subjectId);
        $behind = array_values(array_filter($rows,
            static fn($s) => $s['attempts'] > 0 && $s['marks_pct'] < max(35.0, $o['avg_marks_pct'] - 20.0)));
        if ($behind) {
            $names = array_map(static fn($s) => sprintf('%s (%s%%)', $s['name'], number_format($s['marks_pct'], 0)),
                               array_slice($behind, 0, 4));
            $out[] = [
                'priority' => 3, 'icon' => 'alert',
                'title'    => count($behind) . ' student' . (count($behind) === 1 ? ' is' : 's are') . ' well below the class average',
                'detail'   => sprintf('The class averages %s%% of marks. %s. Consider one-to-one support.',
                    number_format($o['avg_marks_pct'], 0), list_phrase($names)),
            ];
        }

        // 6. Something is going right.
        if ($o['avg_mastery'] >= STRONG_THRESHOLD) {
            $out[] = [
                'priority' => 5, 'icon' => 'award',
                'title'    => 'The class is performing well overall',
                'detail'   => sprintf('Average mastery is %s%% across %d assessed topic records. Consider introducing harder material.',
                    number_format($o['avg_mastery'], 0), $o['weak'] + $o['moderate'] + $o['strong']),
            ];
        }

        usort($out, static fn($a, $b) => $a['priority'] <=> $b['priority']);
        return $out;
    }
}
