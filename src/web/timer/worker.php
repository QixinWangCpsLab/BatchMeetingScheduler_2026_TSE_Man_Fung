<?php
declare(strict_types=1);

require_once __DIR__ . '/boot.php';

$kind = (string) ($argv[1] ?? '');
$roundId = (string) ($argv[2] ?? '');
if (!is_uuid($roundId)) {
    fwrite(STDERR, "Missing round.\n");
    exit(1);
}

try {
    if ($kind === 'open') {
        system_open_round($roundId);
    } elseif ($kind === 'close') {
        system_close_round($roundId);
    } else {
        fwrite(STDERR, "Unknown job.\n");
        exit(1);
    }
} catch (Throwable $e) {
    error_log('Timer worker failed: ' . $e->getMessage());
    exit(1);
}
