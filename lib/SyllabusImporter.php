<?php
/**
 * HexMind - syllabus importer.
 *
 * A faculty member pastes or uploads a subject syllabus once. This splits it
 * into units and topics, creates them, and hands each new topic to the question
 * generator to prepare draft quizzes for faculty review.
 *
 * The parser is deliberately tolerant, because real syllabus documents are not
 * consistent. It accepts:
 *
 *   UNIT I - Introduction to Databases        UNIT 1: Introduction
 *   Unit-II : Relational Model                UNIT – III
 *
 * and takes the lines under each heading as its topics, whether they are
 * bulleted, numbered, or a single comma-separated line.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/QuestionGenerator.php';
require_once __DIR__ . '/AIGenerator.php';

final class SyllabusImporter
{
    private const ROMAN = ['I'=>1,'II'=>2,'III'=>3,'IV'=>4,'V'=>5,'VI'=>6,'VII'=>7,'VIII'=>8,'IX'=>9,'X'=>10,
                           'XI'=>11,'XII'=>12];

    /**
     * Parse raw syllabus text into units, without touching the database.
     * Returned so the UI can show a preview before anything is committed.
     *
     * @return array<int,array{unit_no:int,title:string,topics:array<int,string>}>
     */
    public static function parse(string $raw): array
    {
        $raw   = str_replace(["\r\n", "\r"], "\n", $raw);
        $lines = preg_split('/\n/', $raw) ?: [];

        $units   = [];
        $current = null;

        foreach ($lines as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
            if ($line === '') continue;

            if ($head = self::matchUnitHeading($line)) {
                if ($current) $units[] = $current;
                $current = ['unit_no' => $head['no'], 'title' => $head['title'], 'topics' => []];
                continue;
            }

            // Content before the first UNIT heading still belongs somewhere.
            if ($current === null) {
                $current = ['unit_no' => 1, 'title' => 'Unit 1', 'topics' => []];
            }

            foreach (self::splitTopics($line) as $t) {
                $t = self::tidyTopic($t);
                if ($t !== '' && !in_array($t, $current['topics'], true)) $current['topics'][] = $t;
            }
        }
        if ($current) $units[] = $current;

        // Drop units that ended up with no topics at all.
        $units = array_values(array_filter($units, static fn($u) => $u['topics'] !== []));

        // Renumber so the result is always 1..n in document order.
        foreach ($units as $i => &$u) {
            $u['unit_no'] = $i + 1;
            if ($u['title'] === '' || preg_match('/^Unit \d+$/i', $u['title'])) {
                $u['title'] = 'Unit ' . ($i + 1);
            }
        }
        unset($u);
        return $units;
    }

    /** "UNIT III - Transactions" => ['no' => 3, 'title' => 'Transactions'] */
    private static function matchUnitHeading(string $line): ?array
    {
        if (!preg_match('/^unit\s*[-–—]?\s*([IVXLC]+|\d+)\s*[:.\-–—]?\s*(.*)$/i', $line, $m)) {
            return null;
        }
        $token = strtoupper(trim($m[1]));
        $no    = ctype_digit($token) ? (int)$token : (self::ROMAN[$token] ?? 0);
        if ($no <= 0) return null;

        return ['no' => $no, 'title' => trim($m[2]) !== '' ? trim($m[2]) : 'Unit ' . $no];
    }

    /**
     * One line may hold one topic or several. A line with two or more commas
     * and no sentence-ending punctuation is treated as a list.
     */
    private static function splitTopics(string $line): array
    {
        $line = preg_replace('/^\s*(?:[-*•·]|\(?\d+[.)]|[a-z][.)])\s*/iu', '', $line) ?? $line;
        if (substr_count($line, ',') >= 2 && !str_ends_with(rtrim($line), '.')) {
            return preg_split('/\s*[,;]\s*/', $line) ?: [$line];
        }
        return [$line];
    }

    private static function tidyTopic(string $t): string
    {
        $t = trim($t, " \t.:;-–—*•");
        if (mb_strlen($t) < 3 || mb_strlen($t) > 160) return '';
        // A line that is really a sentence is prose, not a topic name.
        if (str_word_count($t) > 14) return '';
        return mb_convert_case($t, MB_CASE_TITLE, 'UTF-8') === $t ? $t : ucfirst($t);
    }

    /**
     * Commit a parsed syllabus: create the units and topics, then generate
     * a quiz plus questions for every new topic.
     *
     * @return array{units:int,topics:int,questions:int,generator:string,import_id:int}
     */
    public static function import(int $subjectId, array $units, int $userId,
                                  string $sourceName, string $rawText,
                                  int $questionsPerTopic = 4): array
    {
        $subject = q1('SELECT * FROM subjects WHERE id=?', [$subjectId]);
        if (!$subject) throw new RuntimeException('Subject not found.');

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $seq = (int) qv('SELECT COALESCE(MAX(sequence),0) FROM topics WHERE subject_id=?', [$subjectId], 0);
            $unitCount = $topicCount = 0;
            $newTopicIds = [];

            foreach ($units as $u) {
                $unitNo = (int)$u['unit_no'];
                $title  = trim((string)$u['title']);

                // Re-importing the same unit number updates it rather than duplicating.
                $existing = qv('SELECT id FROM units WHERE subject_id=? AND unit_no=?', [$subjectId, $unitNo]);
                if ($existing) {
                    qx('UPDATE units SET title=? WHERE id=?', [$title, (int)$existing]);
                    $unitId = (int)$existing;
                } else {
                    qx('INSERT INTO units (subject_id, unit_no, title) VALUES (?,?,?)',
                       [$subjectId, $unitNo, $title]);
                    $unitId = (int)$pdo->lastInsertId();
                    $unitCount++;
                }

                foreach ($u['topics'] as $name) {
                    $name = trim((string)$name);
                    if ($name === '') continue;
                    // Skip a topic that already exists in this subject.
                    if (qv('SELECT id FROM topics WHERE subject_id=? AND name=?', [$subjectId, $name])) continue;

                    // Description is left NULL on purpose. A generic placeholder
                    // ("From Unit II of ...") is identical for every topic in a
                    // unit, which makes any generated question that quotes it
                    // ambiguous. Faculty can add real descriptions later.
                    qx('INSERT INTO topics (subject_id, unit_id, name, description, sequence, difficulty)
                        VALUES (?,?,?,NULL,?,?)',
                       [$subjectId, $unitId, $name, ++$seq, 'medium']);
                    $newTopicIds[] = (int)$pdo->lastInsertId();
                    $topicCount++;
                }
            }

            qx('INSERT INTO syllabus_imports
                  (subject_id, uploaded_by, source_name, raw_text, units_created, topics_created, generator)
                VALUES (?,?,?,?,?,?,?)',
               [$subjectId, $userId, $sourceName, mb_substr($rawText, 0, 200000),
                $unitCount, $topicCount, 'template']);
            $importId = (int)$pdo->lastInsertId();

            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }

        // Question generation runs outside the transaction: it can call an
        // external API, and a slow request should not hold table locks.
        $questions = 0;
        $generator = 'template';
        foreach ($newTopicIds as $tid) {
            // Generate standard practice diagnostic quiz
            $made = QuestionGenerator::buildQuizForTopic($tid, $userId, $questionsPerTopic);
            $questions += $made['questions'];
            if ($made['generator'] === 'ai') $generator = 'ai';
            
            // Also generate a weekly and monthly quiz for this topic
            foreach (['weekly', 'monthly'] as $cadence) {
                $scheduled = QuestionGenerator::buildQuizForTopicCadence($tid, $userId, $questionsPerTopic, $cadence);
                $questions += $scheduled['questions'];
                if ($scheduled['generator'] === 'ai') $generator = 'ai';
            }
        }

        qx('UPDATE syllabus_imports SET questions_created=?, generator=? WHERE id=?',
           [$questions, $generator, $importId]);

        log_activity($userId, 'syllabus_imported', 'subject', $subjectId,
                     sprintf('%d units, %d topics, %d questions', $unitCount, $topicCount, $questions));

        return ['units' => $unitCount, 'topics' => $topicCount, 'questions' => $questions,
                'generator' => $generator, 'import_id' => $importId];
    }

    /**
     * Imports an overall syllabus containing multiple subjects.
     */
    public static function importOverall(array $subjectsData, int $userId, string $sourceName, string $rawText, int $questionsPerTopic = 4): array
    {
        $totalUnits = 0;
        $totalTopics = 0;
        $totalQuestions = 0;

        foreach ($subjectsData as $subj) {
            $code = trim((string)$subj['subject_code']);
            $name = trim((string)$subj['subject_name']);
            $semester = (int)($subj['semester'] ?? 1);
            $year = (int)($subj['year_level'] ?? 1);

            // Find or create subject
            $existing = q1('SELECT id FROM subjects WHERE code=? OR name=?', [$code, $name]);
            if ($existing) {
                $subjectId = (int)$existing['id'];
            } else {
                qx('INSERT INTO subjects (code, name, semester, year_level) VALUES (?, ?, ?, ?)',
                   [$code, $name, $semester, $year]);
                $subjectId = (int)db()->lastInsertId();
            }

            // Call standard import for this subject
            $res = self::import($subjectId, $subj['units'], $userId, $sourceName, $rawText, $questionsPerTopic);
            
            $totalUnits += $res['units'];
            $totalTopics += $res['topics'];
            $totalQuestions += $res['questions'];
        }

        return ['units' => $totalUnits, 'topics' => $totalTopics, 'questions' => $totalQuestions, 'generator' => 'ai'];
    }

    /** Units of a subject with their topic counts, for display. */
    public static function unitsOf(int $subjectId): array
    {
        return q('SELECT u.*,
                         (SELECT COUNT(*) FROM topics t WHERE t.unit_id = u.id) AS topic_count,
                         (SELECT COUNT(*) FROM questions qn
                            JOIN topics t2 ON t2.id = qn.topic_id
                           WHERE t2.unit_id = u.id) AS question_count
                    FROM units u WHERE u.subject_id = ? ORDER BY u.unit_no', [$subjectId]);
    }
}
