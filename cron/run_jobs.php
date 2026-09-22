<?php
/**
 * Background worker.
 *
 *   php cron/run_jobs.php [jobs] [--loop]
 *
 * Runs queued work once and exits (suitable for * * * * * in crontab), or
 * stays up with --loop for a demo machine with no cron.
 *
 * A model call takes seconds, so the default batch is small: a minute-ly cron
 * that always finishes inside its minute never overlaps with itself.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/AI/Worker.php';

$limit = 5;
$loop  = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--loop') { $loop = true; continue; }
    if (ctype_digit($arg)) $limit = max(1, min(50, (int)$arg));
}

$say = static fn(string $line) => print(date('H:i:s') . ' ' . $line . PHP_EOL);

$say(sprintf('HexMind worker: %s, batch %d%s', AI_ENABLED ? 'AI enabled' : 'AI DISABLED', $limit,
             $loop ? ', looping' : ''));

do {
    AIJobs::reapStale();
    [$done, $failed] = Worker::drain($limit, $say);

    if ($done === 0 && $failed === 0) {
        $say('  nothing due');
        if ($loop) sleep(15);
    } else {
        $stats = AIJobs::stats();
        $say(sprintf('%d done, %d failed. Queue: %d waiting, %d failed overall',
                     $done, $failed, $stats['queued'], $stats['failed']));
    }
} while ($loop);
