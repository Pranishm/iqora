<?php
/**
 * Subject questions are generated only by a configured external model.
 * Without a model, or if its response fails validation, create empty drafts
 * for faculty to author. All generated questions require faculty review.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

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

    private static function createDraft(int $topicId, int $userId, int $count, string $cadence): array
    {
        $topic = q1('SELECT t.*, s.name AS subject_name, u.title AS unit_title
                       FROM topics t JOIN subjects s ON s.id=t.subject_id
                       LEFT JOIN units u ON u.id=t.unit_id WHERE t.id=?', [$topicId]);
        if (!$topic) return ['quiz_id' => null, 'questions' => 0, 'generator' => 'template'];

        // Complete the external request before acquiring database locks.
        $made = self::generate($topic, $count);
        $suffix = match ($cadence) {
            'weekly' => 'Weekly Quiz', 'monthly' => 'Monthly Quiz', default => 'Diagnostic',
        };
        $description = $made['generator'] === 'ai'
            ? 'AI-generated draft. Faculty must verify every answer before publishing.'
            : 'Manual draft. Add subject questions and correct answers before publishing.';
        $pdo = db();
        $pdo->beginTransaction();
        try {
            qx('INSERT INTO quizzes (subject_id, topic_id, title, description, difficulty,
                                     time_limit_sec, is_diagnostic, is_active, cadence, created_by)
                VALUES (?,?,?,?,?,?,?,0,?,?)',
               [(int)$topic['subject_id'], $topicId, $topic['name'] . ' - ' . $suffix,
                $description, (string)$topic['difficulty'], max(120, count($made['questions']) * 60),
                $cadence === 'practice' ? 1 : 0, $cadence, $userId]);
            $quizId = (int)$pdo->lastInsertId();
            foreach ($made['questions'] as $question) {
                qx('INSERT INTO questions (quiz_id, topic_id, question_text, option_a, option_b, option_c, option_d,
                                           correct_option, explanation, difficulty, marks, expected_sec, source)
                    VALUES (?,?,?,?,?,?,?,?,?,?,1,?,"ai")',
                   [$quizId, $topicId, $question['question'], $question['a'], $question['b'], $question['c'], $question['d'],
                    $question['correct'], $question['explanation'], $question['difficulty'], $question['expected_sec']]);
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
        return ['quiz_id' => $quizId, 'questions' => count($made['questions']), 'generator' => $made['generator']];
    }

    /**
     * Empty fallback is intentional: syllabus headings cannot assess mastery.
     * "template" is the database's legacy name for a manual draft.
     * @return array{questions:array,generator:string}
     */
    public static function generate(array $topic, int $count): array
    {
        if (AI_API_ENABLED) {
            $questions = self::askModel($topic, max(1, min(10, $count)));
            if ($questions) return ['questions' => $questions, 'generator' => 'ai'];
        }
        return ['questions' => [], 'generator' => 'template'];
    }

    // ---------------------------------------------------------- model path --

    /** Ask the configured model for real questions. Null on any failure. */
    private static function askModel(array $topic, int $count): ?array
    {
        if (!function_exists('curl_init')) return null;

        $prompt = sprintf(
            "Write %d multiple-choice questions for a polytechnic diploma class.\n\n"
          . "Subject: %s\nUnit: %s\nTopic: %s\nSyllabus note: %s\n\n"
          . "Rules: exactly four options each; exactly one correct; plausible distractors; "
          . "a one-sentence explanation of why the answer is right; no trick questions.\n"
          . "Reply with ONLY a JSON array, each item: "
          . '{"question":"","a":"","b":"","c":"","d":"","correct":"A","explanation":"","difficulty":"easy|medium|hard","expected_sec":45}',
            $count, $topic['subject_name'], $topic['unit_title'] ?? 'n/a',
            $topic['name'], $topic['description'] ?? 'n/a'
        );

        $ch = curl_init(AI_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'model' => AI_API_MODEL, 'max_tokens' => 2000,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]),
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'x-api-key: ' . AI_API_KEY,
                'anthropic-version: 2023-06-01',
            ],
        ]);
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code !== 200) return null;

        $text = json_decode((string)$raw, true)['content'][0]['text'] ?? '';
        if (!preg_match('/\[.*\]/s', (string)$text, $m)) return null;

        $items = json_decode($m[0], true);
        if (!is_array($items)) return null;

        $out = [];
        foreach (array_slice($items, 0, $count) as $it) {
            if (!is_array($it)) continue;
            $correct = strtoupper(substr((string)($it['correct'] ?? ''), 0, 1));
            if (!in_array($correct, ['A','B','C','D'], true)) continue;
            foreach (['question','a','b','c','d'] as $f) {
                if (!is_string($it[$f] ?? null) || trim($it[$f]) === '') continue 2;
                if ($f !== 'question' && mb_strlen(trim($it[$f])) > 400) continue 2;
            }
            if (count(array_unique(array_map(static fn($key) => mb_strtolower(trim($it[$key])), ['a', 'b', 'c', 'd']))) !== 4) continue;
            $out[] = [
                'question'     => trim((string)$it['question']),
                'a' => trim((string)$it['a']), 'b' => trim((string)$it['b']),
                'c' => trim((string)$it['c']), 'd' => trim((string)$it['d']),
                'correct'      => $correct,
                'explanation'  => trim((string)($it['explanation'] ?? '')),
                'difficulty'   => in_array($it['difficulty'] ?? '', ['easy','medium','hard'], true)
                                    ? $it['difficulty'] : 'medium',
                'expected_sec' => max(10, min(300, (int)($it['expected_sec'] ?? 45))),
            ];
        }
        return $out ?: null;
    }
}
