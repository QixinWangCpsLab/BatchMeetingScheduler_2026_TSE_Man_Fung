<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function allocation_wait_message(): string
{
    return 'Allocation for this round is currently in progress. Please wait.';
}

function allocation_in_progress(string $examId): bool
{
    return db_one(
        'SELECT m.run_id
         FROM match_run m
         JOIN exam_round r ON r.round_id = m.round_id
         WHERE r.exam_id = ? AND m.completed_at IS NULL
         LIMIT 1',
        [$examId]
    ) !== null;
}

function exam_has_other_open_round(string $examId, string $exceptRoundId): bool
{
    return db_one(
        'SELECT round_id FROM exam_round WHERE exam_id = ? AND status = "open" AND round_id <> ? LIMIT 1',
        [$examId, $exceptRoundId]
    ) !== null;
}

function open_round_blocked_message(): string
{
    return 'Close the open round first, and wait until its allocation has finished, before opening another round.';
}

function exam_job_unfinished(string $examId, string $accepted, string $finished): bool
{
    $row = db_one(
        'SELECT event_type FROM audit_event
         WHERE exam_id = ? AND event_type IN (?, ?)
         ORDER BY audit_id DESC
         LIMIT 1',
        [$examId, $accepted, $finished]
    );
    return $row !== null && (string) $row['event_type'] === $accepted;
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
        return db_tx(static function () use ($roundId): array {
            $fresh = db_one('SELECT exam_id FROM exam_round WHERE round_id = ?', [$roundId]);
            if ($fresh === null) {
                return ['ok' => true, 'mail' => [], 'message' => 'Round was not waiting to open.'];
            }
            $examId = (string) $fresh['exam_id'];
            $exam = lock_exam($examId);
            if ($exam === null || (string) $exam['status'] === 'completed') {
                return ['ok' => false, 'mail' => [], 'message' => 'That exam is not available.'];
            }
            lock_exam_work_rows($examId);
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
            if (allocation_in_progress($examId) || exam_has_other_open_round($examId, $roundId)) {
                return ['ok' => true, 'mail' => [], 'message' => 'Another round is still open.'];
            }
            $stamp = $now->format('Y-m-d H:i:s');
            db_exec('UPDATE exam_round SET status = "open" WHERE round_id = ?', [$roundId]);
            if ((string) $exam['status'] === 'draft') {
                db_exec('UPDATE exam SET status = "active", updated_at = ? WHERE exam_id = ?', [$stamp, $examId]);
            } else {
                touch_exam($examId);
            }
            audit_write(
                $examId,
                $roundId,
                null,
                null,
                'round_opened',
                'Round ' . $round['round_index'] . ' opened on schedule.'
            );
            return ['ok' => true, 'mail' => [], 'message' => 'Round ' . $round['round_index'] . ' is open.', 'exam_id' => $examId];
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
    // Already inside the timer worker. Run here so this process stays busy until the allocation finishes.
    return queue_matching_run(null, $roundId, true, 'Scheduled close.', true);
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

function php_cli_binary(): string
{
    if (PHP_SAPI === 'cli' && is_file(PHP_BINARY)) {
        return PHP_BINARY;
    }
    $candidate = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
    if (is_file($candidate)) {
        return $candidate;
    }
    return PHP_BINARY;
}

function spawn_cli_worker(array $arguments): bool
{
    foreach ($arguments as $argument) {
        if (!is_string($argument) || $argument === '') {
            return false;
        }
    }
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    $php = php_cli_binary();
    $worker = __DIR__ . DIRECTORY_SEPARATOR . 'worker.php';
    $command = array_map('escapeshellarg', array_merge([$php, $worker], $arguments));
    $line = implode(' ', $command);
    if (DIRECTORY_SEPARATOR === '\\') {
        if (in_array('popen', $disabled, true) || !function_exists('popen')) {
            return false;
        }
        $handle = @popen('start /B "" ' . $line . ' > NUL 2>&1', 'r');
        if (!is_resource($handle)) {
            return false;
        }
        pclose($handle);
        return true;
    }
    if (in_array('exec', $disabled, true) || !function_exists('exec')) {
        return false;
    }
    // Detach from this Apache request. The child keeps the exam lock and can outlive the browser.
    $script = $line . ' > /dev/null 2>&1 < /dev/null &';
    exec('setsid ' . $script, $unused, $code);
    if ($code !== 0) {
        exec($script, $unused, $code);
    }
    return $code === 0;
}

function spawn_matching_worker(string $roundId, string $runId): bool
{
    if (!is_uuid($roundId) || !is_uuid($runId)) {
        return false;
    }
    return spawn_cli_worker(['run', $roundId, $runId]);
}

function spawn_exam_worker(string $kind, string $examId): bool
{
    if (!in_array($kind, ['entry', 'complete'], true) || !is_uuid($examId)) {
        return false;
    }
    return spawn_cli_worker([$kind, $examId]);
}

function exams_with_unfinished_job(string $accepted, string $finished): array
{
    $rows = db_all(
        'SELECT a.exam_id
         FROM audit_event a
         WHERE a.exam_id IS NOT NULL
           AND a.event_type = ?
           AND a.audit_id = (
                SELECT MAX(b.audit_id)
                FROM audit_event b
                WHERE b.exam_id = a.exam_id
                  AND b.event_type IN (?, ?)
           )',
        [$accepted, $accepted, $finished]
    );
    $ids = [];
    foreach ($rows as $row) {
        $id = (string) ($row['exam_id'] ?? '');
        if ($id !== '') {
            $ids[] = $id;
        }
    }
    return $ids;
}

function resume_accepted_jobs(): void
{
    // The round buttons stay disabled while a run is unfinished, so a dead worker is restarted here.
    // A second start within 20 seconds is skipped. Once the mail lock is seen held, the next free lock may start again.
    static $spawnedAt = [];
    $now = time();
    $launch = static function (string $key, string $examId, callable $start) use (&$spawnedAt, $now): void {
        if (!exam_mail_lock_free($examId)) {
            unset($spawnedAt[$key]);
            return;
        }
        $at = $spawnedAt[$key] ?? 0;
        if ($at !== 0 && ($now - $at) < 20) {
            return;
        }
        if ($start()) {
            $spawnedAt[$key] = $now;
        }
    };
    $completeIds = exams_with_unfinished_job('complete_accepted', 'complete_finished');
    $completeSet = array_fill_keys($completeIds, true);
    $runs = db_all(
        'SELECT m.run_id, m.round_id, r.exam_id
         FROM match_run m
         JOIN exam_round r ON r.round_id = m.round_id
         WHERE m.completed_at IS NULL
         ORDER BY m.started_at, m.run_id'
    );
    $seen = [];
    foreach ($runs as $run) {
        $examId = (string) $run['exam_id'];
        if ($examId === '' || isset($seen[$examId]) || isset($completeSet[$examId])) {
            continue;
        }
        $seen[$examId] = true;
        $roundId = (string) $run['round_id'];
        $runId = (string) $run['run_id'];
        $launch('run:' . $examId, $examId, static function () use ($roundId, $runId): bool {
            return spawn_matching_worker($roundId, $runId);
        });
    }
    foreach ($completeIds as $examId) {
        $launch('complete:' . $examId, $examId, static function () use ($examId): bool {
            return spawn_exam_worker('complete', $examId);
        });
    }
    foreach (exams_with_unfinished_job('entry_batch_accepted', 'entry_batch_finished') as $examId) {
        $launch('entry:' . $examId, $examId, static function () use ($examId): bool {
            return spawn_exam_worker('entry', $examId);
        });
    }
}

function finish_matching_run(string $runId): void
{
    db_exec(
        'UPDATE match_run SET completed_at = ? WHERE run_id = ? AND completed_at IS NULL',
        [hk_now()->format('Y-m-d H:i:s'), $runId]
    );
}

function background_matching_run(string $roundId, string $runId): void
{
    set_time_limit(0);
    $peek = db_one(
        'SELECT r.exam_id
         FROM match_run m
         JOIN exam_round r ON r.round_id = m.round_id
         WHERE m.run_id = ? AND m.round_id = ?',
        [$runId, $roundId]
    );
    if ($peek === null) {
        return;
    }
    $examId = (string) $peek['exam_id'];
    db_mutex('exam-mail:' . $examId, static function () use ($examId): void {
        $seen = [];
        while (true) {
            $job = db_one(
                'SELECT m.run_id, m.round_id
                 FROM match_run m
                 JOIN exam_round r ON r.round_id = m.round_id
                 WHERE r.exam_id = ? AND m.completed_at IS NULL
                 ORDER BY m.started_at
                 LIMIT 1',
                [$examId]
            );
            if ($job === null) {
                return;
            }
            $jobRun = (string) $job['run_id'];
            $jobRound = (string) $job['round_id'];
            if (isset($seen[$jobRun])) {
                finish_matching_run($jobRun);
                continue;
            }
            $seen[$jobRun] = true;
            $note = db_one(
                'SELECT detail, actor_admin_username
                 FROM audit_event
                 WHERE run_id = ? AND event_type = "run_accepted"
                 ORDER BY event_at DESC
                 LIMIT 1',
                [$jobRun]
            );
            $close = str_contains((string) ($note['detail'] ?? ''), 'close=1');
            $actor = $note['actor_admin_username'] ?? null;
            if ($actor === '') {
                $actor = null;
            }
            $result = null;
            $committed = false;
            try {
                $result = db_tx(static function () use ($jobRound, $jobRun, $actor, $close): array {
                    $fresh = db_one('SELECT exam_id FROM exam_round WHERE round_id = ?', [$jobRound]);
                    if ($fresh === null) {
                        finish_matching_run($jobRun);
                        return ['ok' => false, 'mail' => [], 'finish_after_mail' => false];
                    }
                    $exam = lock_exam((string) $fresh['exam_id']);
                    if ($exam === null) {
                        finish_matching_run($jobRun);
                        return ['ok' => false, 'mail' => [], 'finish_after_mail' => false];
                    }
                    lock_exam_work_rows((string) $exam['exam_id']);
                    if ($actor !== null) {
                        $grant = db_one(
                            'SELECT admin_username FROM exam_admin WHERE exam_id = ? AND admin_username = ?',
                            [(string) $exam['exam_id'], $actor]
                        );
                        if ($grant === null) {
                            finish_matching_run($jobRun);
                            return ['ok' => false, 'mail' => [], 'finish_after_mail' => false, 'message' => 'You can no longer manage this exam.'];
                        }
                    }
                    $round = db_one('SELECT * FROM exam_round WHERE round_id = ? FOR UPDATE', [$jobRound]);
                    if ($round === null) {
                        finish_matching_run($jobRun);
                        return ['ok' => false, 'mail' => [], 'finish_after_mail' => false];
                    }
                    return fcfs_write_run($round, $exam, $actor, $close, $jobRun);
                });
                $committed = true;
                if (!empty($result['mail'])) {
                    $sent = notify_result_batch($result['mail']);
                    if (($sent['failed'] ?? 0) > 0) {
                        $result['message'] = (string) ($result['message'] ?? '') . ' ' . (int) $sent['failed'] . ' result emails could not be sent.';
                    }
                }
            } finally {
                if ($committed && !empty($result['finish_after_mail'])) {
                    finish_matching_run($jobRun);
                }
            }
        }
    }, 3600);
}

function queue_matching_run(?array $admin, string $roundId, bool $closeRound, string $detailLead, bool $inline = false): array
{
    $accepted = 'Your request has been accepted. It may take some time to obtain the results.';
    $peek = db_one('SELECT exam_id FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($peek === null) {
        return ['ok' => false, 'message' => 'That round was not found.'];
    }
    $examId = (string) $peek['exam_id'];
    try {
        $queued = db_tx(static function () use ($admin, $roundId, $closeRound, $detailLead, $examId): array {
            if ($admin === null) {
                $exam = lock_exam($examId);
                if ($exam === null || (string) $exam['status'] === 'completed') {
                    return ['ok' => false, 'message' => 'That exam is not available.', 'spawn' => false, 'resume' => false];
                }
            } else {
                $exam = lock_exam_for_change($examId, $admin);
            }
            lock_exam_work_rows($examId);
            $locked = db_one(
                'SELECT * FROM exam_round WHERE round_id = ? AND exam_id = ? FOR UPDATE',
                [$roundId, $examId]
            );
            if ($locked === null) {
                return ['ok' => false, 'message' => 'That round was not found.', 'spawn' => false, 'resume' => false];
            }
            if ((string) $exam['acceptance_mode'] !== 'fcfs') {
                if ($detailLead === 'Scheduled close.') {
                    $deadline = hk_parse((string) $locked['deadline']);
                    $due = $deadline !== null && $deadline <= hk_now();
                    $openEnough = in_array((string) $locked['status'], ['pending', 'open'], true);
                    if ($due && $openEnough) {
                        fcfs_write_run($locked, $exam, null, true);
                        return ['ok' => true, 'message' => 'Round closed.', 'spawn' => false, 'resume' => false];
                    }
                    return ['ok' => true, 'message' => 'This round is already closed.', 'spawn' => false, 'resume' => false];
                }
                return ['ok' => false, 'message' => 'Later acceptance is not available yet.', 'spawn' => false, 'resume' => false];
            }
            if ($detailLead === 'Scheduled close.') {
                $deadline = hk_parse((string) $locked['deadline']);
                if ($deadline === null || $deadline > hk_now()) {
                    return ['ok' => true, 'message' => 'This round is still open.', 'spawn' => false, 'resume' => false];
                }
                if (!in_array((string) $locked['status'], ['pending', 'open'], true)) {
                    return ['ok' => true, 'message' => 'This round is already closed.', 'spawn' => false, 'resume' => false];
                }
            } elseif ($closeRound && $detailLead === 'Close accepted.' && (string) $locked['status'] !== 'open') {
                return ['ok' => false, 'message' => 'Only an open round can be closed.', 'spawn' => false, 'resume' => false];
            }
            if ($detailLead === 'Run now accepted.') {
                if ((string) $locked['status'] === 'pending') {
                    return ['ok' => false, 'message' => 'Open the round before running it.', 'spawn' => false, 'resume' => false];
                }
                if ((string) $locked['status'] === 'matched') {
                    return ['ok' => true, 'message' => 'Every group already has a time slot.', 'spawn' => false, 'resume' => false];
                }
                if (!in_array((string) $locked['status'], ['open', 'closed'], true)) {
                    return ['ok' => false, 'message' => 'That round cannot be run.', 'spawn' => false, 'resume' => false];
                }
            }
            $busy = db_one(
                'SELECT m.run_id, m.round_id
                 FROM match_run m
                 JOIN exam_round r ON r.round_id = m.round_id
                 WHERE r.exam_id = ? AND m.completed_at IS NULL
                 ORDER BY m.started_at, m.run_id
                 LIMIT 1
                 FOR UPDATE',
                [$examId]
            );
            if ($busy !== null) {
                return [
                    'ok' => true,
                    'spawn' => false,
                    'resume' => true,
                    'run_id' => (string) $busy['run_id'],
                    'round_id' => (string) $busy['round_id'],
                ];
            }
            $runId = uuid_v7();
            $actor = $admin === null ? null : (string) $admin['username'];
            db_exec(
                'INSERT INTO match_run (run_id, round_id, algorithm, random_seed, started_at, completed_at)
                 VALUES (?, ?, "fcfs", NULL, ?, NULL)',
                [$runId, $roundId, hk_now()->format('Y-m-d H:i:s')]
            );
            audit_write(
                $examId,
                $roundId,
                $runId,
                $actor,
                'run_accepted',
                $detailLead . ' close=' . ($closeRound ? '1' : '0')
            );
            return [
                'ok' => true,
                'spawn' => true,
                'resume' => false,
                'run_id' => $runId,
                'round_id' => $roundId,
            ];
        });
    } catch (Throwable $error) {
        $lockedOut = exam_lock_failure($error);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $error;
    }
    if (empty($queued['ok'])) {
        return $queued;
    }
    $queued['exam_id'] = $examId;
    $queued['row'] = $roundId;
    if (empty($queued['spawn']) && empty($queued['resume'])) {
        return $queued;
    }
    $shouldRun = !empty($queued['spawn']) || exam_mail_lock_free($examId);
    if ($shouldRun) {
        if ($inline) {
            background_matching_run((string) $queued['round_id'], (string) $queued['run_id']);
        } elseif (!spawn_matching_worker((string) $queued['round_id'], (string) $queued['run_id'])) {
            return [
                'ok' => false,
                'message' => 'The results could not be started. Try again.',
                'exam_id' => $examId,
                'row' => $roundId,
            ];
        }
    }
    if (empty($queued['spawn'])) {
        return [
            'ok' => true,
            'message' => allocation_wait_message(),
            'exam_id' => $examId,
            'row' => $roundId,
        ];
    }
    return [
        'ok' => true,
        'message' => $accepted,
        'exam_id' => $examId,
        'row' => $roundId,
    ];
}

function background_entry_batch(string $examId): void
{
    set_time_limit(0);
    if (!is_uuid($examId) || !exam_job_unfinished($examId, 'entry_batch_accepted', 'entry_batch_finished')) {
        return;
    }
    db_mutex('exam-mail:' . $examId, static function () use ($examId): void {
        if (!exam_job_unfinished($examId, 'entry_batch_accepted', 'entry_batch_finished')) {
            return;
        }
        $note = db_one(
            'SELECT actor_admin_username FROM audit_event
             WHERE exam_id = ? AND event_type = "entry_batch_accepted"
             ORDER BY audit_id DESC
             LIMIT 1',
            [$examId]
        );
        $actor = (string) ($note['actor_admin_username'] ?? '');
        $exam = db_one('SELECT * FROM exam WHERE exam_id = ?', [$examId]);
        $grant = $actor === '' ? null : db_one(
            'SELECT admin_username FROM exam_admin WHERE exam_id = ? AND admin_username = ?',
            [$examId, $actor]
        );
        if ($exam !== null && $grant !== null) {
            $students = students_without_delivery($examId);
            if ($students !== []) {
                send_entry_batch($exam, $students, $actor, false);
            }
        }
        audit_write(
            $examId,
            null,
            null,
            $actor !== '' ? $actor : null,
            'entry_batch_finished',
            'Entry codes finished.'
        );
    }, 3600);
}

function background_complete_exam(string $examId): void
{
    set_time_limit(0);
    if (!is_uuid($examId) || !exam_job_unfinished($examId, 'complete_accepted', 'complete_finished')) {
        return;
    }
    db_mutex('exam-mail:' . $examId, static function () use ($examId): void {
        if (!exam_job_unfinished($examId, 'complete_accepted', 'complete_finished')) {
            return;
        }
        $note = db_one(
            'SELECT actor_admin_username FROM audit_event
             WHERE exam_id = ? AND event_type = "complete_accepted"
             ORDER BY audit_id DESC
             LIMIT 1',
            [$examId]
        );
        $actor = $note['actor_admin_username'] ?? null;
        if ($actor === '') {
            $actor = null;
        }
        $pending = db_one(
            'SELECT m.run_id, m.round_id
             FROM match_run m
             JOIN exam_round r ON r.round_id = m.round_id
             WHERE r.exam_id = ? AND m.completed_at IS NULL
             ORDER BY m.started_at, m.run_id
             LIMIT 1',
            [$examId]
        );
        if ($pending !== null) {
            background_matching_run((string) $pending['round_id'], (string) $pending['run_id']);
        }
        $mail = [];
        db_tx(static function () use ($examId, $actor, &$mail): void {
            $exam = lock_exam($examId);
            if ($exam === null || (string) $exam['status'] === 'completed') {
                return;
            }
            if ($actor !== null) {
                $grant = db_one(
                    'SELECT admin_username FROM exam_admin WHERE exam_id = ? AND admin_username = ?',
                    [$examId, $actor]
                );
                if ($grant === null) {
                    return;
                }
            }
            lock_exam_work_rows($examId);
            $open = db_all(
                'SELECT * FROM exam_round WHERE exam_id = ? AND status = "open" ORDER BY round_id FOR UPDATE',
                [$examId]
            );
            foreach ($open as $round) {
                $part = fcfs_write_run($round, $exam, $actor, true);
                foreach ($part['mail'] ?? [] as $item) {
                    $mail[] = $item;
                }
            }
            $now = hk_now()->format('Y-m-d H:i:s');
            db_exec(
                'UPDATE exam SET status = "completed", updated_at = ? WHERE exam_id = ? AND status <> "completed"',
                [$now, $examId]
            );
            audit_write(
                $examId,
                null,
                null,
                $actor,
                'exam_completed',
                $exam['title'] . ' was marked completed. Students can no longer choose times.'
            );
        });
        if ($mail !== []) {
            notify_result_batch($mail);
        }
        audit_write($examId, null, null, $actor, 'complete_finished', 'Mark completed finished.');
    }, 3600);
}
