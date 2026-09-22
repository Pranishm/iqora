<?php
/**
 * The question bank.
 *
 * Questions are written by the reasoning model and then re-solved from scratch
 * by a judge model from a different family. Only questions both agree on are
 * approved; the rest stay quarantined (is_approved = 0) where no student can be
 * served them, until a third pass or a teacher settles it.
 *
 * Writing and verifying happen outside any database transaction: a model call
 * takes seconds, and holding row locks for that long blocks every other student
 * submitting a quiz.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/AI/AIService.php';
require_once __DIR__ . '/AI/AISettings.php';

final class QuestionGenerator
{
    /** @return array{quiz_id:int|null,questions:int,generator:string} */
    public static function buildQuizForTopic(int $topicId, int $userId, int $count = 4): array
    {
        return self::createDraft($topicId, $userId, $count, 'practice');
    }

    public static function buildQuizForTopicCadence(int $topicId, int $userId, int $count, string $cadence): array
    {
        if (!in_array($cadence, ['weekly', 'monthly'], true)) {
            throw new InvalidArgumentException('Invalid quiz cadence.');
        }
        return self::createDraft($topicId, $userId, $count, $cadence);
    }

    /**
     * Write questions for a topic, verify them, and store them.
     *
     * @return array{quiz_id:int|null,questions:int,approved:int,quarantined:int,generator:string}
     */
    private static function createDraft(int $topicId, ?int $userId, int $count, string $cadence): array
    {
        $topic = self::topic($topicId);
        if (!$topic) return ['quiz_id' => null, 'questions' => 0, 'approved' => 0,
                             'quarantined' => 0, 'generator' => 'none'];

        $made = self::generate($topic, $count);
        if (!$made['questions']) {
            return ['quiz_id' => null, 'questions' => 0, 'approved' => 0,
                    'quarantined' => 0, 'generator' => $made['generator']];
        }

        $suffix = match ($cadence) {
            'weekly'  => 'Weekly Quiz',
            'monthly' => 'Monthly Quiz',
            default   => 'Practice Quiz',
        };
        $approved = $quarantined = 0;

        $pdo = db();
        $pdo->beginTransaction();
        try {
            qx('INSERT INTO quizzes (subject_id, topic_id, title, description, difficulty,
                                     time_limit_sec, is_diagnostic, is_active, cadence, created_by)
                VALUES (?,?,?,?,?,?,?,1,?,?)',
               [(int)$topic['subject_id'], $topicId, $topic['name'] . ' - ' . $suffix,
                'Written and independently verified by HexMind.', (string)$topic['difficulty'],
                max(120, count($made['questions']) * 60), $cadence === 'practice' ? 1 : 0,
                $cadence, $userId]);
            $quizId = (int)$pdo->lastInsertId();

            foreach ($made['questions'] as $qn) {
                $ok = self::store($quizId, $topicId, $qn, $made['model']);
                if ($ok === null) continue;
                $ok ? $approved++ : $quarantined++;
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }

        log_activity($userId, 'bank_generated', 'topic', $topicId,
                     sprintf('%d written, %d approved, %d quarantined', count($made['questions']),
                             $approved, $quarantined));

        return ['quiz_id' => $quizId, 'questions' => $approved + $quarantined, 'approved' => $approved,
                'quarantined' => $quarantined, 'generator' => $made['generator']];
    }

    /**
     * Write and verify questions for a topic without storing them.
     *
     * @return array{questions:array,generator:string,model:string}
     */
    public static function generate(array $topic, int $count): array
    {
        $count = max(1, min(15, $count));

        $r = AIService::run('questions.generate', [
            'subject'     => (string)($topic['subject_name'] ?? ''),
            'topic'       => (string)$topic['name'],
            'description' => (string)($topic['description'] ?? ''),
            'difficulty'  => (string)($topic['difficulty'] ?? 'medium'),
            'count'       => $count,
            'avoid'       => self::existingStems((int)($topic['id'] ?? 0)),
        ], ['context' => 'topic:' . ($topic['id'] ?? '?')]);

        $written = $r['data']['questions'] ?? [];
        if (!$written) return ['questions' => [], 'generator' => 'none', 'model' => $r['meta']['model']];

        // Independent verification, one call per question.
        foreach ($written as $i => $qn) {
            $written[$i]['verification'] = self::verify($qn);
        }

        return ['questions' => $written, 'generator' => 'ai', 'model' => $r['meta']['model']];
    }

    /**
     * Re-solve one question with the judge model.
     *
     * @return array{approved:bool,issue:string,confidence:float,judge:string}
     */
    public static function verify(array $qn): array
    {
        $v = AIService::run('questions.verify', [
            'question' => (string)$qn['question'],
            'option_a' => (string)$qn['option_a'],
            'option_b' => (string)$qn['option_b'],
            'option_c' => (string)$qn['option_c'],
            'option_d' => (string)$qn['option_d'],
            'claimed'  => (string)$qn['correct_option'],
        ], ['context' => 'verify']);

        $d = $v['data'];
        // Both signals must line up: the judge's own answer matches the claim
        // AND it is willing to approve. Either alone is too easy to satisfy.
        $agrees   = ($d['my_answer'] ?? '') === ($qn['correct_option'] ?? '');
        $approved = $v['ok'] && $agrees && ($d['verdict'] ?? '') === 'approve';

        return [
            'approved'   => $approved,
            'issue'      => $approved ? '' : (string)($d['issue'] ?: 'The verifying model answered '
                            . ($d['my_answer'] ?: '?') . ', not ' . $qn['correct_option'] . '.'),
            'confidence' => (float)($d['confidence'] ?? 0),
            'judge'      => $v['meta']['model'],
        ];
    }

    /**
     * Insert one question. Returns true when approved, false when quarantined,
     * null when it duplicated something already in the bank.
     */
    private static function store(int $quizId, int $topicId, array $qn, string $model): ?bool
    {
        $hash = sha1(mb_strtolower(preg_replace('/\s+/', ' ', trim((string)$qn['question'])) ?? ''));
        if (qv('SELECT 1 FROM questions WHERE bank_hash=?', [$hash])) return null;

        $v = $qn['verification'] ?? ['approved' => false, 'issue' => 'Not verified', 'confidence' => 0.0];

        qx('INSERT INTO questions (quiz_id, topic_id, question_text, option_a, option_b, option_c, option_d,
                                   correct_option, explanation, misconception, difficulty, marks,
                                   expected_sec, source, bank_hash, is_approved, model)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,1,?,"ai",?,?,?)',
           [$quizId, $topicId, $qn['question'], $qn['option_a'], $qn['option_b'], $qn['option_c'],
            $qn['option_d'], $qn['correct_option'],
            // A quarantined question keeps the objection in view for whoever reviews it.
            $v['approved'] ? $qn['explanation'] : trim($qn['explanation'] . "\n\nHeld for review: " . $v['issue']),
            $qn['misconception'], $qn['difficulty'], $qn['expected_sec'], $hash,
            $v['approved'] ? 1 : 0, $model]);

        return (bool)$v['approved'];
    }

    /**
     * Top up a topic that is running low on unseen approved questions.
     * Called by the background worker, never by a page request.
     */
    public static function topUp(int $topicId, int $want = 6): array
    {
        $topic = self::topic($topicId);
        if (!$topic) return ['added' => 0, 'reason' => 'Topic no longer exists'];

        $have = (int)qv('SELECT COUNT(*) FROM questions WHERE topic_id=? AND is_approved=1', [$topicId], 0);
        $min  = (int)AISettings::get('bank_min_unused', 6);
        if ($have >= $min) return ['added' => 0, 'reason' => "Bank already holds $have approved questions"];

        $r = self::createDraft($topicId, self::systemUserId(), max(1, min($want, $min - $have + 2)), 'practice');
        return ['added' => $r['approved'], 'quarantined' => $r['quarantined'],
                'reason' => sprintf('%d approved, %d held for review', $r['approved'], $r['quarantined'])];
    }

    /** Existing question stems, so the writer does not repeat itself. */
    private static function existingStems(int $topicId): array
    {
        if ($topicId <= 0) return [];
        $rows = q('SELECT question_text FROM questions WHERE topic_id=? ORDER BY id DESC LIMIT 12', [$topicId]);
        return array_map(static fn($r) => mb_substr((string)$r['question_text'], 0, 160), $rows);
    }

    private static function topic(int $topicId): ?array
    {
        return q1('SELECT t.*, s.name AS subject_name, u.title AS unit_title
                     FROM topics t JOIN subjects s ON s.id=t.subject_id
                     LEFT JOIN units u ON u.id=t.unit_id WHERE t.id=?', [$topicId]);
    }

    /** Background work is attributed to an admin account, not to nobody. */
    private static function systemUserId(): ?int
    {
        $id = qv('SELECT id FROM users WHERE role="admin" AND is_active=1 ORDER BY id LIMIT 1');
        return $id === null ? null : (int)$id;
    }
}
