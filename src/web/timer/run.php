<?php
declare(strict_types=1);

require_once __DIR__ . '/boot.php';

$once = in_array('--once', $argv, true);

try {
    if ($once) {
        catch_up_due_rounds();
        resume_accepted_jobs();
        exit(0);
    }
    $pool = new WorkerPool(5, PHP_BINARY, __DIR__ . DIRECTORY_SEPARATOR . 'worker.php');
    while (true) {
        $pool->reap();
        resume_accepted_jobs();
        $heap = new TimerHeap();
        $waiting = [];
        foreach (timer_jobs() as $job) {
            if ($pool->isRunning((string) $job['kind'], (string) $job['round_id'])) {
                continue;
            }
            $heap->insert($job);
        }
        $now = time();
        while (!$heap->isEmpty()) {
            $next = $heap->top();
            if ((int) $next['at'] > $now) {
                break;
            }
            $heap->extract();
            $waiting[] = $next;
        }
        foreach ($waiting as $job) {
            if (!$pool->hasRoom()) {
                break;
            }
            $pool->start((string) $job['kind'], (string) $job['round_id']);
        }
        $pause = 5;
        if (!$heap->isEmpty()) {
            $pause = max(1, min(5, (int) $heap->top()['at'] - time()));
        }
        if ($waiting !== [] && $pool->hasRoom()) {
            $pause = 1;
        }
        sleep($pause);
    }
} catch (Throwable $e) {
    error_log('Timer stopped: ' . $e->getMessage());
    fwrite(STDERR, "Timer stopped.\n");
    exit(1);
}
