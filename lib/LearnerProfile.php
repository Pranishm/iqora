<?php
/**
 * HexMind - Learner Profile.
 *
 * Turns the four measured signals (accuracy, pace, consistency, trend) into
 * two things a teacher can act on:
 *
 *   1. A LEARNING TYPE  - how this student goes wrong, not just how much.
 *      Two students can both average 45% and need completely different help:
 *      one is answering in half the expected time and guessing, the other is
 *      taking twice as long and still missing the fundamentals.
 *
 *   2. SUGGESTIONS - specific, data-backed next actions, each one quoting the
 *      numbers that produced it so a student or teacher can check the reasoning.
 *
 * Every rule here is deterministic and explainable. An optional LLM pass can
 * rewrite the suggestions into prose (see Chatbot::askModel for the pattern),
 * but the platform never depends on the network to produce them.
 */
declare(strict_types=1);
require_once __DIR__ . '/AnalysisEngine.php';
require_once __DIR__ . '/../includes/functions.php';

final class LearnerProfile
{
    /** Learning types, keyed by code. */
    public const TYPES = [
        'confident' => [
            'label'    => 'Confident',
            'icon'     => 'zap',
            'tone'     => 'strong',
            'summary'  => 'Answers correctly and comfortably within time.',
            'teaching' => 'Stretch this student with harder material. They are ready for the next difficulty level.',
        ],
        'methodical' => [
            'label'    => 'Methodical',
            'icon'     => 'clock',
            'tone'     => 'strong',
            'summary'  => 'Gets the right answer, but works slowly and carefully.',
            'teaching' => 'Accuracy is not the problem. Practise under timed conditions to build speed.',
        ],
        'improving' => [
            'label'    => 'Improving',
            'icon'     => 'progress',
            'tone'     => 'moderate',
            'summary'  => 'Middling scores, but climbing with each attempt.',
            'teaching' => 'The current approach is working. Keep the same material and pace.',
        ],
        'developing' => [
            'label'    => 'Developing',
            'icon'     => 'book',
            'tone'     => 'moderate',
            'summary'  => 'Around the middle on most topics, without a clear direction yet.',
            'teaching' => 'Target the two or three weakest topics rather than revising everything.',
        ],
        'inconsistent' => [
            'label'    => 'Inconsistent',
            'icon'     => 'alert',
            'tone'     => 'moderate',
            'summary'  => 'Results swing widely between attempts.',
            'teaching' => 'Scores vary too much to trust one result. Check for gaps in specific sub-topics rather than the topic as a whole.',
        ],
        'rushing' => [
            'label'    => 'Rushing',
            'icon'     => 'alert',
            'tone'     => 'weak',
            'summary'  => 'Finishing well inside the time but getting answers wrong.',
            'teaching' => 'Speed is not the issue — care is. Ask this student to re-read each question before answering.',
        ],
        'needs_support' => [
            'label'    => 'Needs Support',
            'icon'     => 'target',
            'tone'     => 'weak',
            'summary'  => 'Slow and frequently wrong, which usually means missing fundamentals.',
            'teaching' => 'Go back to the earliest weak topic in the subject. Later topics will not stick until it is solid.',
        ],
        'unassessed' => [
            'label'    => 'Not assessed',
            'icon'     => 'alert',
            'tone'     => 'none',
            'summary'  => 'Has not completed enough quizzes to profile yet.',
            'teaching' => 'Ask this student to complete at least one topic quiz.',
        ],
    ];

    /**
     * Aggregate signals for one student, plus the derived learning type.
     */
    public static function classify(int $userId): array
    {
        $agg = q1(
            'SELECT COUNT(*)                        AS topics,
                    COALESCE(AVG(accuracy),0)       AS accuracy,
                    COALESCE(AVG(speed_index),0)    AS pace,
                    COALESCE(AVG(consistency),0)    AS consistency,
                    COALESCE(AVG(mastery_score),0)  AS mastery,
                    COALESCE(SUM(attempts),0)       AS attempts,
                    COALESCE(SUM(trend="improving"),0) AS improving,
                    COALESCE(SUM(trend="declining"),0) AS declining
               FROM topic_performance
              WHERE user_id = ? AND status <> "unassessed"',
            [$userId]
        ) ?? [];

        $topics = (int)($agg['topics'] ?? 0);
        $signals = [
            'topics'      => $topics,
            'accuracy'    => round((float)($agg['accuracy'] ?? 0), 1),
            'pace'        => round((float)($agg['pace'] ?? 0), 1),
            'consistency' => round((float)($agg['consistency'] ?? 0), 1),
            'mastery'     => round((float)($agg['mastery'] ?? 0), 1),
            'attempts'    => (int)($agg['attempts'] ?? 0),
            'improving'   => (int)($agg['improving'] ?? 0),
            'declining'   => (int)($agg['declining'] ?? 0),
        ];

        $code = self::typeFor($signals);
        return ['code' => $code, 'signals' => $signals] + self::TYPES[$code];
    }

    /**
     * The decision order matters and is deliberate.
     *
     * Inconsistency is checked before anything else once there is enough data:
     * a student whose scores swing from 20% to 90% is badly served by being
     * called "Developing" on the average of the two.
     */
    private static function typeFor(array $s): string
    {
        if ($s['topics'] === 0) return 'unassessed';

        if ($s['attempts'] >= 4 && $s['consistency'] < 55.0) return 'inconsistent';

        if ($s['accuracy'] >= STRONG_THRESHOLD) {
            return $s['pace'] >= 75.0 ? 'confident' : 'methodical';
        }

        if ($s['accuracy'] < WEAK_THRESHOLD) {
            // Fast and wrong is a different problem from slow and wrong.
            return $s['pace'] >= 80.0 ? 'rushing' : 'needs_support';
        }

        return $s['improving'] > $s['declining'] ? 'improving' : 'developing';
    }

    // ---------------------------------------------------------------------
    //  Weak topics, grouped subject by subject
    // ---------------------------------------------------------------------

    /**
     * The skill-gap report reorganised into subjects, each carrying its own
     * average and its weak topics in teaching order.
     */
    public static function subjectBreakdown(int $userId): array
    {
        $rows = q(
            'SELECT s.id AS subject_id, s.code AS subject_code, s.name AS subject_name,
                    t.id AS topic_id, t.name AS topic_name, t.sequence,
                    tp.accuracy, tp.speed_index, tp.consistency, tp.trend,
                    tp.mastery_score, tp.status, tp.attempts, tp.last_attempt_at
               FROM topic_performance tp
               JOIN topics   t ON t.id = tp.topic_id
               JOIN subjects s ON s.id = t.subject_id
              WHERE tp.user_id = ? AND tp.status <> "unassessed"
              ORDER BY s.code, t.sequence',
            [$userId]
        );

        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['subject_id'];
            $out[$sid] ??= [
                'subject_id'   => $sid,
                'subject_code' => $r['subject_code'],
                'subject_name' => $r['subject_name'],
                'topics'       => [],
                'weak'         => [],
                'total_topics' => (int) qv('SELECT COUNT(*) FROM topics WHERE subject_id=?', [$sid], 0),
            ];
            $out[$sid]['topics'][] = $r;
            if ($r['status'] === 'weak') $out[$sid]['weak'][] = $r;
        }

        foreach ($out as &$sub) {
            $scores = array_map(static fn($t) => (float)$t['mastery_score'], $sub['topics']);
            $sub['assessed']    = count($sub['topics']);
            $sub['avg_mastery'] = $scores ? round(array_sum($scores) / count($scores), 1) : 0.0;
            $sub['weak_count']  = count($sub['weak']);
            // The earliest weak topic in the teaching order is the one to fix first.
            $sub['start_with']  = $sub['weak'][0] ?? null;
        }
        unset($sub);

        // Weakest subject first — that is where attention should go.
        uasort($out, static fn($a, $b) => $a['avg_mastery'] <=> $b['avg_mastery']);
        return $out;
    }

    /**
     * Videos worth watching next: the ones tagged to this student's weakest
     * topics, weakest topic first, easiest video first within a topic.
     *
     * Only weak and moderate topics are drawn from — recommending a video for
     * something already mastered wastes the slot.
     */
    public static function suggestedVideos(int $userId, int $limit = 6): array
    {
        $limit = max(1, min(30, $limit));
        
        $fetch_videos = function() use ($userId, $limit) {
            return q(
                'SELECT r.id, r.title, r.url, r.description, r.difficulty, r.est_minutes,
                        t.id AS topic_id, t.name AS topic_name,
                        s.code AS subject_code, s.name AS subject_name,
                        tp.mastery_score, tp.status
                   FROM resources r
                   JOIN topics   t  ON t.id = r.topic_id
                   JOIN subjects s  ON s.id = t.subject_id
                   JOIN topic_performance tp ON tp.topic_id = t.id AND tp.user_id = ?
                  WHERE r.type = "video" AND tp.status IN ("weak","moderate")
                  ORDER BY FIELD(tp.status,"weak","moderate"),
                           tp.mastery_score ASC,
                           FIELD(r.difficulty,"easy","medium","hard")
                  LIMIT ' . $limit,
                [$userId]
            );
        };

        $videos = $fetch_videos();
        
        return $videos;
    }

    // ---------------------------------------------------------------------
    //  Suggestions
    // ---------------------------------------------------------------------

    /**
     * Data-backed recommendations for one student.
     * Each entry: ['priority','icon','title','detail'] — highest priority first.
     */
    public static function suggestions(int $userId): array
    {
        $profile = self::classify($userId);
        $s       = $profile['signals'];
        $out     = [];

        if ($s['topics'] === 0) {
            return [[
                'priority' => 1, 'icon' => 'play',
                'title'    => 'Take your first quiz',
                'detail'   => 'There are no results to analyse yet. Complete any topic quiz and a full breakdown will appear here.',
            ]];
        }

        // 1. The learning type itself is the headline recommendation.
        $out[] = [
            'priority' => 1, 'icon' => $profile['icon'],
            // Labels are nouns ("Needs Support"), so they cannot be dropped into
            // "you learn like a ... student" — that reads as broken English.
            'title'    => 'Your learning type: ' . $profile['label'],
            'detail'   => $profile['summary'] . ' ' . $profile['teaching'],
        ];

        // 2. Prerequisite order: fix the earliest weak topic in a subject first.
        foreach (self::subjectBreakdown($userId) as $sub) {
            if (!$sub['start_with']) continue;
            $t = $sub['start_with'];
            $out[] = [
                'priority' => 2, 'icon' => 'target',
                'title'    => 'In ' . $sub['subject_name'] . ', start with ' . $t['topic_name'],
                'detail'   => sprintf(
                    'It is the earliest topic you are weak in for this subject (%s%% correct, mastery %s%%). '
                  . 'Later topics build on it, so fixing this one first makes the rest easier.',
                    number_format((float)$t['accuracy'], 0),
                    number_format((float)$t['mastery_score'], 0)
                ),
            ];
            break;   // one lead recommendation, not one per subject
        }

        // 3. Pace problems, in whichever direction they run.
        if ($s['accuracy'] < WEAK_THRESHOLD && $s['pace'] >= 80.0) {
            $out[] = [
                'priority' => 2, 'icon' => 'clock',
                'title'    => 'Slow down before you answer',
                'detail'   => sprintf(
                    'You finish questions faster than expected (pace %s%%) but only answer %s%% correctly. '
                  . 'Re-read each question and check the options before choosing.',
                    number_format($s['pace'], 0), number_format($s['accuracy'], 0)
                ),
            ];
        } elseif ($s['accuracy'] >= STRONG_THRESHOLD && $s['pace'] < 70.0) {
            $out[] = [
                'priority' => 3, 'icon' => 'zap',
                'title'    => 'Work on your speed',
                'detail'   => sprintf(
                    'Your answers are usually right (%s%% correct) but you take longer than expected (pace %s%%). '
                  . 'Practise with the timer visible to build exam pace.',
                    number_format($s['accuracy'], 0), number_format($s['pace'], 0)
                ),
            ];
        }

        // 4. Direction of travel.
        if ($s['declining'] > 0 && $s['declining'] >= $s['improving']) {
            $names = array_column(q(
                'SELECT t.name FROM topic_performance tp JOIN topics t ON t.id=tp.topic_id
                  WHERE tp.user_id=? AND tp.trend="declining" ORDER BY tp.mastery_score LIMIT 3', [$userId]), 'name');
            $out[] = [
                'priority' => 2, 'icon' => 'alert',
                'title'    => 'Your scores are dropping in ' . count($names) . ' topic' . (count($names) === 1 ? '' : 's'),
                'detail'   => 'Recent attempts scored lower than earlier ones in ' . list_phrase($names)
                            . '. Revise these before taking another quiz on them.',
            ];
        } elseif ($s['improving'] >= 2) {
            $out[] = [
                'priority' => 4, 'icon' => 'progress',
                'title'    => 'Keep going — ' . $s['improving'] . ' topics are improving',
                'detail'   => 'Your recent attempts scored better than your earlier ones. Whatever you changed is working.',
            ];
        }

        // 5. Consistency.
        if ($s['attempts'] >= 4 && $s['consistency'] < 60.0) {
            $out[] = [
                'priority' => 3, 'icon' => 'alert',
                'title'    => 'Your results are uneven',
                'detail'   => sprintf(
                    'Your consistency score is %s%%, meaning scores on the same topic swing a lot between attempts. '
                  . 'That usually points to a gap in one part of a topic rather than the whole topic.',
                    number_format($s['consistency'], 0)
                ),
            ];
        }

        // 6. Coverage — you cannot be helped on topics you never attempt.
        $total = (int) qv('SELECT COUNT(*) FROM topics', [], 0);
        if ($total > 0 && $s['topics'] < $total) {
            $missing = $total - $s['topics'];
            $out[] = [
                'priority' => 5, 'icon' => 'grid',
                'title'    => $missing . ' topic' . ($missing === 1 ? '' : 's') . ' still untested',
                'detail'   => 'Your analysis only covers what you have attempted. Take a quiz on the remaining '
                            . $missing . ' topic' . ($missing === 1 ? '' : 's') . ' for a complete picture.',
            ];
        }

        usort($out, static fn($a, $b) => $a['priority'] <=> $b['priority']);
        return $out;
    }
}
