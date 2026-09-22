<?php
/** Regression checks that require neither a database nor an external model. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
putenv('AI_API_ENABLED=false');
ini_set('session.save_path', sys_get_temp_dir());
require_once __DIR__ . '/../lib/SyllabusImporter.php';
require_once __DIR__ . '/../includes/auth.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$syllabus = "UNIT I - Database foundations\nRelational model\nPrimary keys\n\nUNIT II - Queries\nSQL joins\nSubqueries";
$parsed = SyllabusImporter::parse($syllabus);
check(count($parsed) === 2, 'Syllabus must preserve the submitted unit count.');
check($parsed[0]['title'] === 'Database foundations', 'Submitted unit titles must be preserved.');
check($parsed[1]['topics'] === ['SQL joins', 'Subqueries'], 'Imported topics must come from the input.');
check(SyllabusImporter::parse('') === [], 'Empty input must not invent units or topics.');
$legacy = AIGenerator::parseSyllabus($syllabus);
check(count($legacy['topics']) === 4 && $legacy['topics'][0]['name'] === 'Relational model',
    'The legacy parser must use real syllabus text.');
check(AIGenerator::parseSyllabus('') === ['units' => [], 'topics' => []], 'Legacy parser must not fabricate content.');

$generated = QuestionGenerator::generate(['name' => 'SQL joins'], 4);
check($generated['questions'] === [] && $generated['generator'] !== 'ai',
    'Offline question generation must require manual authoring.');
check(AIGenerator::generateQuestionsForTopic('SQL joins') === [], 'Legacy generation must not fabricate questions.');
check(AIGenerator::suggestVideos('SQL joins') === [], 'Video suggestions must not contain unverified links.');

foreach ([0, 4, -1] as $year) {
    try {
        register_student('Test Student', 'test@example.invalid', 'unused-password', 'TEST', 'IT', $year);
        throw new RuntimeException('Registration accepted an invalid year.');
    } catch (InvalidArgumentException $expected) {
        // Rejected before attempting any database connection.
    }
}
echo "Offline parser, question fallback, resource fallback and registration validation checks passed.\n";
