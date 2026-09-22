<?php
/**
 * The unprompted half of the platform.
 *
 *   php cron/schedule.php          (hourly is plenty)
 *
 * Decides what work is due and queues it; run_jobs.php does the work. Nothing
 * here is triggered by a person: banks top themselves up, quarantined
 * questions get re-examined, stale notes get rewritten, mastery is rescored,
 * students are nudged (or deliberately not), reports write themselves, and the
 * platform reviews its own health and spend.
 *
 * Every push is deduplicated, so running this more often than needed queues
 * nothing twice.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/AI/AIJobs.php';
require_once __DIR__ . '/../lib/AI/AISettings.php';

$queued = 0;
$push = static function (string $type, array $payload, array $opts) use (&$queued): void {
    if (AIJobs::push($type, $payload, $opts) > 0) $queued++;
};

// ---- question banks running low ------------------------------------------
$min = (int)AISettings::get('bank_min_unused', 6);
foreach (q('SELECT t.id, COUNT(qn.id) approved
              FROM topics t
              LEFT JOIN questions qn ON qn.topic_id=t.id AND qn.is_approved=1
             GROUP BY t.id HAVING approved < ' . $min . '
             ORDER BY approved ASC LIMIT 10') as $t) {
    $push('bank_topup', ['topic_id' => (int)$t['id']],
          ['dedupe' => 'bank_topup:' . (int)$t['id'], 'priority' => 5]);
}

// ---- questions still held for review --------------------------------------
if ((int)qv('SELECT COUNT(*) FROM questions WHERE is_approved=0 AND source="ai"', [], 0) > 0) {
    $push('verify_questions', ['limit' => 5], ['dedupe' => 'verify_questions:batch', 'priority' => 5]);
}

// ---- mastery that has never been scored by the model ----------------------
foreach (q('SELECT user_id, topic_id FROM topic_performance
             WHERE questions_seen > 0 AND (ai_scored_at IS NULL OR ai_scored_at < updated_at)
             ORDER BY updated_at DESC LIMIT 20') as $tp) {
    $push('score_mastery', ['user_id' => (int)$tp['user_id'], 'topic_id' => (int)$tp['topic_id']],
          ['dedupe' => 'score_mastery:' . (int)$tp['user_id'] . ':' . (int)$tp['topic_id'], 'priority' => 3]);
}

// ---- topics with no written notes -----------------------------------------
foreach (q('SELECT DISTINCT tp.topic_id FROM topic_performance tp
             LEFT JOIN generated_content gc ON gc.topic_id=tp.topic_id AND gc.variant="default"
            WHERE tp.status="weak" AND gc.id IS NULL LIMIT 8') as $t) {
    $push('write_content', ['topic_id' => (int)$t['topic_id']],
          ['dedupe' => 'write_content:' . (int)$t['topic_id'], 'priority' => 4]);
}

// ---- resources never matched to their topic --------------------------------
foreach (q('SELECT DISTINCT r.topic_id FROM resources r
             LEFT JOIN resource_matches m ON m.topic_id=r.topic_id
            WHERE m.id IS NULL LIMIT 8') as $t) {
    $push('match_resources', ['topic_id' => (int)$t['topic_id']],
          ['dedupe' => 'match_resources:' . (int)$t['topic_id'], 'priority' => 6]);
}

// ---- students: revision plans and the decision whether to write at all -----
foreach (q('SELECT DISTINCT u.id FROM users u
              JOIN topic_performance tp ON tp.user_id=u.id
             WHERE u.role="student" AND u.is_active=1 LIMIT 40') as $u) {
    $push('write_reminders', ['user_id' => (int)$u['id']],
          ['dedupe' => 'write_reminders:' . (int)$u['id'] . ':' . date('oW'), 'priority' => 7]);
    $push('nudge', ['user_id' => (int)$u['id'], 'occasion' => 'weekly review'],
          ['dedupe' => 'nudge:' . (int)$u['id'] . ':' . date('o-W'), 'priority' => 8]);
}

// ---- weekly report per subject that has data -------------------------------
foreach (q('SELECT DISTINCT t.subject_id FROM topic_performance tp
              JOIN topics t ON t.id=tp.topic_id WHERE tp.questions_seen>0') as $s) {
    $push('class_report', ['subject_id' => (int)$s['subject_id'], 'period' => 'Week ' . date('W, Y')],
          ['dedupe' => 'class_report:' . (int)$s['subject_id'] . ':' . date('oW'), 'priority' => 7]);
}

// ---- platform looking after itself ------------------------------------------
$push('content_freshness', [], ['dedupe' => 'content_freshness:' . date('o-W'), 'priority' => 8]);
$push('calibrate_items',   [], ['dedupe' => 'calibrate_items:' . date('o-W'), 'priority' => 8]);
$push('tune_thresholds',   [], ['dedupe' => 'tune_thresholds:' . date('o-W'), 'priority' => 9]);
$push('self_monitor',      [], ['dedupe' => 'self_monitor:' . date('Y-m-d-H'), 'priority' => 9]);
$push('cost_review',       [], ['dedupe' => 'cost_review:' . date('Y-m-d'), 'priority' => 9]);

$stats = AIJobs::stats();
printf("%s queued %d new jobs. Queue now: %d waiting, %d running, %d failed.\n",
       date('H:i:s'), $queued, $stats['queued'], $stats['running'], $stats['failed']);
