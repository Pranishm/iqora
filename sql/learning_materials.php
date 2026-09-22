<?php
/** Attach revision notes from the supplied, manually authored question explanations.
 * Idempotent: existing nonempty teacher-authored material is never overwritten.
 * Run after importing schema.sql and seed.sql.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
$pdo = db();
$pdo->beginTransaction();
try {
    $count = 0;
    foreach (q('SELECT t.*, s.code FROM topics t JOIN subjects s ON s.id=t.subject_id ORDER BY t.id') as $topic) {
        $explanations = q('SELECT DISTINCT qn.explanation FROM questions qn JOIN quizzes qz ON qz.id=qn.quiz_id WHERE qn.topic_id=? AND qn.source="manual" AND qz.is_diagnostic=1 AND TRIM(COALESCE(qn.explanation,""))<>"" ORDER BY qn.id', [$topic['id']]);
        if (!$explanations) continue;
        $note = q1('SELECT id,body FROM resources WHERE topic_id=? AND type="note" ORDER BY id LIMIT 1', [$topic['id']]);
        if ($note && trim((string)$note['body']) !== '') continue;
        $body = $topic['name'] . "\n\nWHAT YOU WILL REVIEW\n" . $topic['description'] . "\n\nCORE CONCEPTS\n";
        foreach ($explanations as $i => $row) $body .= "\n" . ($i+1) . '. ' . trim($row['explanation']) . "\n";
        $body .= "\nPRACTISE WITHOUT YOUR NOTES\nExplain each concept aloud in your own words. Write a small example for two of the ideas, then identify one case where each would not apply. Re-read only the parts you could not explain.\n\nCHECK YOUR UNDERSTANDING\nTake the topic quiz after studying. Read the explanation for each missed question and practise again. Your learning plan updates from your saved results.\n\nABOUT THESE NOTES\nThis revision guide uses the supplied diagnostic question bank explanations. It is a starting point for practice, not a complete textbook or externally generated AI lesson.";
        if ($note) qx('UPDATE resources SET body=? WHERE id=?', [$body, $note['id']]);
        else qx('INSERT INTO resources (topic_id,title,type,body,description,difficulty,est_minutes) VALUES (?, ?, "note", ?, ?, "easy", 8)', [$topic['id'], $topic['name'] . ' — Guided Revision', $body, 'Review the key concepts, practise an example, then check your understanding.']);
        $count++;
    }
    $pdo->commit();
    echo "Attached revision notes for $count topics. Existing study material was preserved.\n";
} catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
