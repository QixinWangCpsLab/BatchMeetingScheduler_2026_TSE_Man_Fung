<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

final class TimerHeap extends SplMinHeap
{
    protected function compare(mixed $value1, mixed $value2): int
    {
        $left = is_array($value1) ? (int) ($value1['at'] ?? 0) : 0;
        $right = is_array($value2) ? (int) ($value2['at'] ?? 0) : 0;
        return $right <=> $left;
    }
}
