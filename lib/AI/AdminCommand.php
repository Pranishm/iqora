<?php
/**
 * Administration by instruction.
 *
 * An administrator types what they want in English. The model proposes a list
 * of operations as validated JSON; this class decides whether each one is
 * allowed and then performs it. The model never touches the database.
 *
 * That split is the whole security model here. A model that can write directly
 * can be talked into writing anything - by a syllabus document, by a student's
 * free-text answer, by a support question worded as an instruction. Keeping the
 * write in application code means the worst a poisoned instruction achieves is
 * a proposal an administrator can read and refuse.
 */
declare(strict_types=1);
require_once __DIR__ . '/AIService.php';
require_once __DIR__ . '/AIJobs.php';
require_once __DIR__ . '/../../includes/functions.php';

final class AdminCommand
{
    /** The complete set of operations an instruction may propose. */
    private const OPERATIONS = [
        'create_subject' => 'code, name, description, semester (1-6), year_level (1-3)',
        'create_unit'    => 'subject (code or name), unit_no, name (unit title), description',
        'create_topic'   => 'subject (code or name), name, description, difficulty, unit_no',
        'queue_questions'=> 'subject (code or name), name (topic name), count (1-20)',
        'queue_content'  => 'subject (code or name), name (topic name)',
    ];

    /** Ask the model what the instruction means. Nothing is written here. */
    public static function propose(string $instruction, int $adminId): array
    {
        $ops = [];
        foreach (self::OPERATIONS as $name => $fields) $ops[] = "$name: $fields";

        $subjects = implode(', ', array_map(
            static fn($s) => $s['code'] . ' (' . $s['name'] . ')',
            q('SELECT code, name FROM subjects ORDER BY code LIMIT 40')));

        $r = AIService::run('admin.command', [
            'instruction' => mb_substr($instruction, 0, 2000),
            'operations'  => implode("\n", $ops),
            'subjects'    => $subjects ?: 'none yet',
        ], ['user_id' => $adminId, 'context' => 'admin.command']);

        // Drop anything outside the whitelist before an administrator ever
        // sees it, so the confirmation screen cannot show an operation that
        // would be refused on execution anyway.
        $clean = [];
        foreach (($r['data']['operations'] ?? []) as $op) {
            if (!isset(self::OPERATIONS[(string)$op['op']])) continue;
            $clean[] = $op;
        }
        $r['data']['operations'] = $clean;
        $r['data']['rejected']   = count($r['data']['operations'] ?? []) !== count($clean);
        return $r;
    }

    /**
     * Perform an approved proposal. Returns one line per operation describing
     * what actually happened - including refusals.
     */
    public static function apply(array $operations, int $adminId): array
    {
        $log = [];
        foreach ($operations as $op) {
            $name = (string)($op['op'] ?? '');
            $data = (array)($op['data'] ?? []);
            try {
                $log[] = match ($name) {
                    'create_subject'  => self::createSubject($data, $adminId),
                    'create_unit'     => self::createUnit($data),
                    'create_topic'    => self::createTopic($data),
                    'queue_questions' => self::queueQuestions($data),
                    'queue_content'   => self::queueContent($data),
                    default           => "Refused: '$name' is not an allowed operation",
                };
            } catch (Throwable $e) {
                $log[] = 'Failed: ' . $e->getMessage();
            }
        }
        log_activity($adminId, 'admin_command', 'platform', null, implode(' | ', $log));
        return $log;
    }

    /* ------------------------------------------------------------------ */

    private static function createSubject(array $d, int $adminId): string
    {
        $code = strtoupper(trim((string)($d['code'] ?? '')));
        $name = trim((string)($d['name'] ?? ''));
        if ($code === '' || $name === '') return 'Refused: a subject needs both a code and a name';

        if (qv('SELECT 1 FROM subjects WHERE code=?', [$code])) return "Subject $code already exists";

        $semester = max(1, min(6, (int)($d['semester'] ?? 1)));
        $year     = (int)($d['year_level'] ?? 0) ?: (int)ceil($semester / 2);
        qx('INSERT INTO subjects (code, name, description, semester, year_level, created_by)
            VALUES (?,?,?,?,?,?)',
           [$code, $name, (string)($d['description'] ?? ''), $semester, max(1, min(3, $year)), $adminId]);
        return "Created subject $code - $name";
    }

    private static function createUnit(array $d): string
    {
        $subjectId = self::subjectId((string)($d['subject'] ?? ''));
        if (!$subjectId) return 'Refused: no such subject for the unit';

        $no    = (int)($d['unit_no'] ?? 0) ?: (int)qv('SELECT COALESCE(MAX(unit_no),0)+1 FROM units WHERE subject_id=?', [$subjectId], 1);
        $title = trim((string)($d['name'] ?? '')) ?: "Unit $no";
        if (qv('SELECT 1 FROM units WHERE subject_id=? AND unit_no=?', [$subjectId, $no])) {
            return "Unit $no already exists in that subject";
        }
        qx('INSERT INTO units (subject_id, unit_no, title, description) VALUES (?,?,?,?)',
           [$subjectId, $no, $title, (string)($d['description'] ?? '')]);
        return "Created unit $no - $title";
    }

    private static function createTopic(array $d): string
    {
        $subjectId = self::subjectId((string)($d['subject'] ?? ''));
        $name = trim((string)($d['name'] ?? ''));
        if (!$subjectId || $name === '') return 'Refused: a topic needs an existing subject and a name';

        if (qv('SELECT 1 FROM topics WHERE subject_id=? AND name=?', [$subjectId, $name])) {
            return "Topic \"$name\" already exists in that subject";
        }
        $unitId = null;
        if (!empty($d['unit_no'])) {
            $unitId = qv('SELECT id FROM units WHERE subject_id=? AND unit_no=?', [$subjectId, (int)$d['unit_no']]);
            $unitId = $unitId ? (int)$unitId : null;
        }
        $seq = (int)qv('SELECT COALESCE(MAX(sequence),0)+1 FROM topics WHERE subject_id=?', [$subjectId], 1);
        qx('INSERT INTO topics (subject_id, unit_id, name, description, sequence, difficulty)
            VALUES (?,?,?,?,?,?)',
           [$subjectId, $unitId, $name, (string)($d['description'] ?? ''), $seq,
            in_array($d['difficulty'] ?? '', ['easy','medium','hard'], true) ? $d['difficulty'] : 'medium']);

        $topicId = (int)db()->lastInsertId();
        AIJobs::push('bank_topup', ['topic_id' => $topicId],
                     ['dedupe' => "bank_topup:$topicId", 'priority' => 4]);
        return "Created topic \"$name\" and queued a starter question bank";
    }

    private static function queueQuestions(array $d): string
    {
        $topicId = self::topicId($d);
        if (!$topicId) return 'Refused: no such topic to write questions for';

        $want = max(1, min(20, (int)($d['count'] ?? 6)));
        AIJobs::push('bank_topup', ['topic_id' => $topicId, 'want' => $want],
                     ['dedupe' => "bank_topup:$topicId", 'priority' => 4]);
        return "Queued $want questions for topic #$topicId";
    }

    private static function queueContent(array $d): string
    {
        $topicId = self::topicId($d);
        if (!$topicId) return 'Refused: no such topic to write notes for';

        AIJobs::push('write_content', ['topic_id' => $topicId],
                     ['dedupe' => "write_content:$topicId", 'priority' => 4]);
        return "Queued study notes for topic #$topicId";
    }

    private static function subjectId(string $ref): ?int
    {
        $ref = trim($ref);
        if ($ref === '') return null;
        $id = qv('SELECT id FROM subjects WHERE code=? OR name=? LIMIT 1', [strtoupper($ref), $ref]);
        return $id ? (int)$id : null;
    }

    private static function topicId(array $d): ?int
    {
        $subjectId = self::subjectId((string)($d['subject'] ?? ''));
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') return null;

        $id = $subjectId
            ? qv('SELECT id FROM topics WHERE subject_id=? AND name=? LIMIT 1', [$subjectId, $name])
            : qv('SELECT id FROM topics WHERE name=? LIMIT 1', [$name]);
        return $id ? (int)$id : null;
    }
}
