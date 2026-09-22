<?php
/**
 * The work queue behind the self-running layer.
 *
 * Anything slow or unprompted - topping up question banks, verifying them,
 * rescoring mastery, rewriting paths, writing reports - is queued here and run
 * by cron/run_jobs.php. Failures back off exponentially rather than hammering
 * the provider, and a dedupe key stops the same work being queued twice while
 * it is still pending.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/database.php';

final class AIJobs
{
    public const MAX_ATTEMPTS = 4;

    /** Queue a job. Returns the id, or 0 when an identical one is already waiting. */
    public static function push(string $type, array $payload = [], array $opts = []): int
    {
        $dedupe = $opts['dedupe'] ?? ($type . ':' . md5(json_encode($payload) ?: ''));
        $delay  = max(0, (int)($opts['delay'] ?? 0));

        try {
            qx('INSERT INTO ai_jobs (job_type, payload, dedupe_key, priority, run_after)
                VALUES (?,?,?,?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
               [$type, json_encode($payload, JSON_UNESCAPED_UNICODE), $dedupe,
                (int)($opts['priority'] ?? 5), $delay]);
            return (int)db()->lastInsertId();
        } catch (PDOException $e) {
            // 23000 = the dedupe key is taken, i.e. this work is already queued.
            if (($e->errorInfo[0] ?? '') === '23000') return 0;
            throw $e;
        }
    }

    /**
     * Claim the next due job. The UPDATE ... WHERE status='queued' is the lock:
     * two workers racing for the same row, only one changes a line.
     */
    public static function claim(): ?array
    {
        $row = q1('SELECT * FROM ai_jobs WHERE status="queued" AND run_after <= NOW()
                    ORDER BY priority ASC, id ASC LIMIT 1');
        if (!$row) return null;

        $got = qx('UPDATE ai_jobs SET status="running", started_at=NOW(), attempts=attempts+1
                    WHERE id=? AND status="queued"', [(int)$row['id']]);
        if ($got !== 1) return self::claim();   // another worker took it

        $row['payload'] = json_decode((string)$row['payload'], true) ?: [];
        $row['attempts'] = (int)$row['attempts'] + 1;
        return $row;
    }

    public static function done(int $id, string $result = ''): void
    {
        qx('UPDATE ai_jobs SET status="done", finished_at=NOW(), result=?, dedupe_key=NULL WHERE id=?',
           [mb_substr($result, 0, 500), $id]);
    }

    /** Retry with backoff: 1, 4, 9 minutes, then give up and leave the trail. */
    public static function fail(int $id, string $error, int $attempts): void
    {
        if ($attempts >= self::MAX_ATTEMPTS) {
            qx('UPDATE ai_jobs SET status="failed", finished_at=NOW(), error=?, dedupe_key=NULL WHERE id=?',
               [mb_substr($error, 0, 500), $id]);
            return;
        }
        $minutes = $attempts * $attempts;
        qx('UPDATE ai_jobs SET status="queued", error=?, run_after=DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id=?',
           [mb_substr($error, 0, 500), $minutes, $id]);
    }

    /** Counts for the admin screen. */
    public static function stats(): array
    {
        $rows = q('SELECT status, COUNT(*) n FROM ai_jobs GROUP BY status');
        $out = ['queued' => 0, 'running' => 0, 'done' => 0, 'failed' => 0];
        foreach ($rows as $r) $out[$r['status']] = (int)$r['n'];
        return $out;
    }

    /** Release jobs a crashed worker left marked running. */
    public static function reapStale(int $minutes = 30): int
    {
        return qx('UPDATE ai_jobs SET status="queued", run_after=NOW()
                    WHERE status="running" AND started_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)', [$minutes]);
    }
}
