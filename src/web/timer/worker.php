<?php
declare(strict_types=1);

require_once __DIR__ . '/boot.php';

$kind = (string) ($argv[1] ?? '');
$targetId = (string) ($argv[2] ?? '');
if (!is_uuid($targetId)) {
    fwrite(STDERR, "Missing id.\n");
    exit(1);
}

try {
    if ($kind === 'open') {
        system_open_round($targetId);
    } elseif ($kind === 'close') {
        system_close_round($targetId);
    } elseif ($kind === 'run') {
        $runId = (string) ($argv[3] ?? '');
        if (!is_uuid($runId)) {
            fwrite(STDERR, "Missing run.\n");
            exit(1);
        }
        set_time_limit(0);
        background_matching_run($targetId, $runId);
    } elseif ($kind === 'entry') {
        set_time_limit(0);
        background_entry_batch($targetId);
    } elseif ($kind === 'complete') {
        set_time_limit(0);
        background_complete_exam($targetId);
    } else {
        fwrite(STDERR, "Unknown job.\n");
        exit(1);
    }
} catch (Throwable $e) {
    error_log('Timer worker failed: ' . $e->getMessage());
    exit(1);
}
