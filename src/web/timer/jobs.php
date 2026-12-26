<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function timer_jobs(): array
{
    $rows = db_all(
        'SELECT round_id, start_at, deadline, status
         FROM exam_round
         WHERE status IN ("pending", "open")'
    );
    $jobs = [];
    foreach ($rows as $row) {
        $start = hk_parse((string) $row['start_at']);
        $deadline = hk_parse((string) $row['deadline']);
        if ((string) $row['status'] === 'pending' && $start !== null) {
            $jobs[] = ['at' => $start->getTimestamp(), 'kind' => 'open', 'round_id' => (string) $row['round_id']];
        }
        if ($deadline !== null && in_array((string) $row['status'], ['pending', 'open'], true)) {
            $jobs[] = ['at' => $deadline->getTimestamp(), 'kind' => 'close', 'round_id' => (string) $row['round_id']];
        }
    }
    return $jobs;
}

function dispatch_result_mail(array $result): array
{
    if (empty($result['mail'])) {
        return $result;
    }
    $sent = notify_result_batch($result['mail']);
    if (($sent['failed'] ?? 0) > 0) {
        $result['message'] = (string) ($result['message'] ?? '') . ' ' . (int) $sent['failed'] . ' result emails could not be sent.';
    }
    return $result;
}

function system_open_round(string $roundId): array
{
    $peek = db_one('SELECT exam_id FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($peek === null) {
        return ['ok' => true, 'mail' => [], 'message' => 'Round was not waiting to open.'];
    }
    try {
        return db_mutex('exam-mail:' . $peek['exam_id'], static function () use ($roundId): array {
            $result = db_tx(static function () use ($roundId): array {
                $fresh = db_one('SELECT exam_id FROM exam_round WHERE round_id = ?', [$roundId]);
                if ($fresh === null) {
                    return ['ok' => true, 'mail' => [], 'message' => 'Round was not waiting to open.'];
                }
                $exam = lock_exam((string) $fresh['exam_id']);
        if ($exam === null || (string) $exam['status'] === 'completed') {
            return ['ok' => false, 'mail' => [], 'message' => 'That exam is not available.'];
        }
        $round = db_one('SELECT * FROM exam_round WHERE round_id = ? FOR UPDATE', [$roundId]);
        if ($round === null || (string) $round['status'] !== 'pending') {
            return ['ok' => true, 'mail' => [], 'message' => 'Round was not waiting to open.'];
        }
        $now = hk_now();
        $start = hk_parse((string) $round['start_at']);
        $deadline = hk_parse((string) $round['deadline']);
        if ($start === null || $start > $now || ($deadline !== null && $deadline <= $now)) {
            return ['ok' => true, 'mail' => [], 'message' => 'This round is not ready to open.'];
        }
        $mail = [];
        $others = db_all(
            'SELECT * FROM exam_round WHERE exam_id = ? AND status = "open" AND round_id <> ? ORDER BY round_id FOR UPDATE',
            [$exam['exam_id'], $roundId]
        );
        foreach ($others as $other) {
            $part = fcfs_write_run($other, $exam, null, true);
            foreach ($part['mail'] ?? [] as $item) {
                $mail[] = $item;
            }
        }
        $stamp = $now->format('Y-m-d H:i:s');
        db_exec('UPDATE exam_round SET status = "open" WHERE round_id = ?', [$roundId]);
        if ((string) $exam['status'] === 'draft') {
            db_exec('UPDATE exam SET status = "active", updated_at = ? WHERE exam_id = ?', [$stamp, $exam['exam_id']]);
        } else {
            touch_exam((string) $exam['exam_id']);
        }
        audit_write(
            (string) $exam['exam_id'],
            $roundId,
            null,
            null,
            'round_opened',
            'Round ' . $round['round_index'] . ' opened on schedule.'
        );
                return ['ok' => true, 'mail' => $mail, 'message' => 'Round ' . $round['round_index'] . ' is open.', 'exam_id' => $exam['exam_id']];
            });
            return dispatch_result_mail($result);
        });
    } catch (Throwable $error) {
        $lockedOut = exam_lock_failure($error);
        if ($lockedOut !== null) {
            return ['ok' => false, 'mail' => [], 'message' => $lockedOut];
        }
        throw $error;
    }
}

function system_close_round(string $roundId): array
{
    $round = db_one('SELECT status, deadline FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($round === null) {
        return ['ok' => false, 'mail' => [], 'message' => 'That round was not found.'];
    }
    $deadline = hk_parse((string) $round['deadline']);
    if ($deadline === null || $deadline > hk_now()) {
        return ['ok' => true, 'mail' => [], 'message' => 'This round is still open.'];
    }
    if (!in_array((string) $round['status'], ['pending', 'open'], true)) {
        return ['ok' => true, 'mail' => [], 'message' => 'This round is already closed.'];
    }
    return fcfs_execute($roundId, null, true);
}

function catch_up_due_rounds(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $now = hk_now()->format('Y-m-d H:i:s');
        $closing = db_all(
            'SELECT round_id FROM exam_round
             WHERE status IN ("pending", "open") AND deadline <= ?
             ORDER BY deadline ASC',
            [$now]
        );
        foreach ($closing as $row) {
            system_close_round((string) $row['round_id']);
        }
        $opening = db_all(
            'SELECT round_id FROM exam_round
             WHERE status = "pending" AND start_at <= ? AND deadline > ?
             ORDER BY start_at ASC',
            [$now, $now]
        );
        foreach ($opening as $row) {
            system_open_round((string) $row['round_id']);
        }
    } catch (Throwable $e) {
        error_log('Round catch-up failed: ' . $e->getMessage());
    }
}
