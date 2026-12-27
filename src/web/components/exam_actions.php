<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function latest_round(string $examId): ?array
{
    return db_one(
        'SELECT * FROM exam_round WHERE exam_id = ? ORDER BY round_index DESC LIMIT 1',
        [$examId]
    );
}

function sealed_accept_round(string $examId): ?array
{
    return db_one(
        'SELECT * FROM exam_round
         WHERE exam_id = ? AND deadline <= ? AND status <> "matched"
         ORDER BY round_index DESC
         LIMIT 1',
        [$examId, hk_now()->format('Y-m-d H:i:s')]
    );
}

function continue_setup_step(string $examId): int
{
    if ((int) db_value('SELECT COUNT(*) FROM exam_round WHERE exam_id = ?', [$examId]) < 1) {
        return 2;
    }
    if ((int) db_value('SELECT COUNT(*) FROM exam_timeslot WHERE exam_id = ?', [$examId]) < 1) {
        return 3;
    }
    if ((int) db_value('SELECT COUNT(*) FROM student_account WHERE exam_id = ?', [$examId]) < 1) {
        return 4;
    }
    return 5;
}

function continue_setup_href(string $examId): string
{
    return 'admin/exam-new.php?exam=' . rawurlencode($examId) . '&step=' . continue_setup_step($examId);
}

function unassigned_groups(string $examId): array
{
    return db_all(
        'SELECT g.group_id, g.display_name
         FROM project_group g
         LEFT JOIN assignment a ON a.group_id = g.group_id
         WHERE g.exam_id = ? AND a.assignment_id IS NULL
         ORDER BY g.display_name ASC',
        [$examId]
    );
}

function refuse_allocation(string $examId): void
{
    if (allocation_in_progress($examId)) {
        throw new RuntimeException('allocation-busy');
    }
}

function open_round_action(array $admin, string $roundId): array
{
    $round = db_one('SELECT * FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($round === null) {
        return ['ok' => false, 'message' => 'That round was not found.'];
    }
    $exam = managed_exam($admin, (string) $round['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    if (!in_array($round['status'], ['pending', 'open'], true)) {
        return ['ok' => false, 'message' => 'This round cannot be opened.'];
    }
    if ($round['status'] === 'open') {
        return ['ok' => true, 'message' => 'Round ' . $round['round_index'] . ' is already open.', 'exam_id' => $exam['exam_id']];
    }
    try {
        $result = db_tx(static function () use ($admin, $round, $exam): array {
            $lockedExam = lock_exam_for_change((string) $exam['exam_id'], $admin);
            lock_exam_work_rows((string) $exam['exam_id']);
            $locked = db_one('SELECT * FROM exam_round WHERE round_id = ? FOR UPDATE', [$round['round_id']]);
            if ($locked === null || (string) $locked['status'] !== 'pending') {
                return ['ok' => true, 'message' => 'Round ' . $round['round_index'] . ' is already open.'];
            }
            if (allocation_in_progress((string) $exam['exam_id']) || exam_has_other_open_round((string) $exam['exam_id'], (string) $round['round_id'])) {
                return ['ok' => false, 'message' => open_round_blocked_message()];
            }
            $now = hk_now()->format('Y-m-d H:i:s');
            db_exec('UPDATE exam_round SET status = "open" WHERE round_id = ?', [$round['round_id']]);
            if ($lockedExam['status'] === 'draft') {
                db_exec('UPDATE exam SET status = "active", updated_at = ? WHERE exam_id = ?', [$now, $exam['exam_id']]);
            } else {
                touch_exam((string) $exam['exam_id']);
            }
            audit_write(
                (string) $exam['exam_id'],
                (string) $round['round_id'],
                null,
                (string) $admin['username'],
                'round_opened',
                'Round ' . $round['round_index'] . ' opened.'
            );
            return ['ok' => true, 'message' => 'Round ' . $round['round_index'] . ' is open.'];
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    return [
        'ok' => !empty($result['ok']),
        'message' => (string) ($result['message'] ?? 'Round opened.'),
        'exam_id' => $exam['exam_id'],
        'row' => $round['round_id'],
    ];
}

function close_round_action(array $admin, string $roundId): array
{
    $round = db_one('SELECT * FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($round === null) {
        return ['ok' => false, 'message' => 'That round was not found.'];
    }
    $exam = managed_exam($admin, (string) $round['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($round['status'] !== 'open') {
        return ['ok' => false, 'message' => 'Only an open round can be closed.'];
    }
    if ((string) $exam['acceptance_mode'] !== 'fcfs') {
        $result = fcfs_execute($roundId, (string) $admin['username'], true);
        $result['exam_id'] = $exam['exam_id'];
        $result['row'] = $roundId;
        if (empty($result['message'])) {
            $result['message'] = 'Round ' . $round['round_index'] . ' is closed.';
        }
        return $result;
    }
    return queue_matching_run($admin, $roundId, true, 'Close accepted.');
}

function round_is_future(array $round): bool
{
    if ((string) ($round['status'] ?? '') !== 'pending') {
        return false;
    }
    $start = hk_parse((string) ($round['start_at'] ?? ''));
    return $start !== null && $start > hk_now();
}

function run_now_action(array $admin, string $roundId): array
{
    $round = db_one('SELECT * FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($round === null) {
        return ['ok' => false, 'message' => 'That round was not found.'];
    }
    $exam = managed_exam($admin, (string) $round['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    if ((string) $exam['acceptance_mode'] !== 'fcfs') {
        return ['ok' => false, 'message' => 'Later acceptance is not available yet.'];
    }
    if ((string) $round['status'] === 'pending') {
        return ['ok' => false, 'message' => 'Open the round before running it.'];
    }
    if ((string) $round['status'] === 'matched') {
        return ['ok' => true, 'message' => 'Every group already has a time slot.', 'exam_id' => $exam['exam_id'], 'row' => $roundId];
    }
    $deadline = hk_parse((string) $round['deadline']);
    $close = (string) $round['status'] === 'open' && $deadline !== null && hk_now() >= $deadline;
    return queue_matching_run($admin, $roundId, $close, 'Run now accepted.');
}

function save_round_time(array $admin, string $roundId, string $startRaw, string $deadlineRaw): array
{
    $round = db_one('SELECT * FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($round === null) {
        return ['ok' => false, 'message' => 'That round was not found.'];
    }
    $exam = managed_exam($admin, (string) $round['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if (!round_is_future($round)) {
        return ['ok' => false, 'message' => 'Only a round that has not started can change its times.'];
    }
    $preferences = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ?', [$roundId]);
    if ($preferences > 0) {
        return ['ok' => false, 'message' => 'Groups have already submitted choices, so this round stays.'];
    }
    $start = hk_store($startRaw);
    $deadline = hk_store($deadlineRaw);
    $errors = [];
    if ($start === null) {
        $errors['start_at'] = 'Choose when the round opens.';
    }
    if ($deadline === null) {
        $errors['deadline'] = 'Choose a deadline.';
    }
    if ($start !== null && $deadline !== null && $start >= $deadline) {
        $errors['deadline'] = 'The deadline must be after the opening time.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the times and try again.'];
    }
    try {
        db_tx(static function () use ($admin, $exam, $round, $roundId, $start, $deadline): void {
            lock_exam_for_change((string) $exam['exam_id'], $admin);
            refuse_allocation((string) $exam['exam_id']);
            $locked = db_one('SELECT * FROM exam_round WHERE round_id = ? FOR UPDATE', [$roundId]);
            if ($locked === null || !round_is_future($locked)) {
                throw new RuntimeException('not-future');
            }
            $preferences = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ?', [$roundId]);
            if ($preferences > 0) {
                throw new RuntimeException('has-lists');
            }
            db_exec('UPDATE exam_round SET start_at = ?, deadline = ? WHERE round_id = ?', [$start, $deadline, $roundId]);
            touch_exam((string) $exam['exam_id']);
            audit_write(
                (string) $exam['exam_id'],
                $roundId,
                null,
                (string) $admin['username'],
                'round_time_changed',
                'Round ' . $round['round_index'] . ' now opens ' . hk_full($start) . ' and closes ' . hk_full($deadline) . '.'
            );
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'not-future') {
            return ['ok' => false, 'message' => 'Only a round that has not started can change its times.'];
        }
        if ($e->getMessage() === 'has-lists') {
            return ['ok' => false, 'message' => 'Groups have already submitted choices, so this round stays.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Round time updated.', 'exam_id' => $exam['exam_id'], 'row' => $roundId];
}

function add_round_action(array $admin, string $examId, string $startRaw, string $deadlineRaw): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    $start = hk_store($startRaw);
    $deadline = hk_store($deadlineRaw);
    $errors = [];
    if ($start === null) {
        $errors['start_at'] = 'Choose when the round opens.';
    }
    if ($deadline === null) {
        $errors['deadline'] = 'Choose a deadline.';
    }
    if ($start !== null && $deadline !== null && $start >= $deadline) {
        $errors['deadline'] = 'The deadline must be after the opening time.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the times and try again.'];
    }
    $roundId = uuid_v7();
    try {
        $saved = db_tx(static function () use ($admin, $examId, $roundId, $start, $deadline): array {
            lock_exam_for_change($examId, $admin);
            $latest = db_one(
                'SELECT round_id, round_index, start_at, deadline, status
                 FROM exam_round WHERE exam_id = ? ORDER BY round_index DESC LIMIT 1 FOR UPDATE',
                [$examId]
            );
            if ($latest !== null
                && (string) $latest['status'] === 'pending'
                && (string) $latest['start_at'] === $start
                && (string) $latest['deadline'] === $deadline
            ) {
                $same = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ?', [$latest['round_id']]);
                if ($same === 0) {
                    return [
                        'index' => (int) $latest['round_index'],
                        'round_id' => (string) $latest['round_id'],
                        'created' => false,
                    ];
                }
            }
            $max = (int) db_value('SELECT COALESCE(MAX(round_index), 0) FROM exam_round WHERE exam_id = ?', [$examId]);
            $index = $max + 1;
            $waiting = count(unassigned_groups($examId));
            db_exec(
                'INSERT INTO exam_round
                    (round_id, exam_id, round_index, start_at, deadline, status, created_by_admin_username)
                 VALUES (?, ?, ?, ?, ?, "pending", ?)',
                [$roundId, $examId, $index, $start, $deadline, $admin['username']]
            );
            touch_exam($examId);
            audit_write(
                $examId,
                $roundId,
                null,
                (string) $admin['username'],
                'round_created',
                'Round ' . $index . ' added. ' . $waiting . ' groups are still waiting and can choose again. Groups that already have a time slot stay where they are.'
            );
            return ['index' => $index, 'round_id' => $roundId, 'created' => true];
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if (str_contains($e->getMessage(), 'uq_exam_round')) {
            return ['ok' => false, 'message' => 'Someone else just added a round. Reload and try again.'];
        }
        throw $e;
    }
    $message = !empty($saved['created'])
        ? 'Round ' . $saved['index'] . ' added.'
        : 'Round ' . $saved['index'] . ' is already scheduled for that time.';
    return ['ok' => true, 'message' => $message, 'exam_id' => $examId, 'row' => $saved['round_id']];
}

function save_first_round_action(array $admin, string $examId, string $startRaw, string $deadlineRaw): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    $start = hk_store($startRaw);
    $deadline = hk_store($deadlineRaw);
    $errors = [];
    if ($start === null) {
        $errors['start_at'] = 'Choose when the round opens.';
    }
    if ($deadline === null) {
        $errors['deadline'] = 'Choose a deadline.';
    }
    if ($start !== null && $deadline !== null && $start >= $deadline) {
        $errors['deadline'] = 'The deadline must be after the opening time.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the times and try again.'];
    }
    $roundId = uuid_v7();
    try {
        $saved = db_tx(static function () use ($admin, $examId, $roundId, $start, $deadline): array {
            lock_exam_for_change($examId, $admin);
            $existing = db_one(
                'SELECT * FROM exam_round WHERE exam_id = ? AND round_index = 1 FOR UPDATE',
                [$examId]
            );
            if ($existing === null) {
                $waiting = count(unassigned_groups($examId));
                db_exec(
                    'INSERT INTO exam_round
                        (round_id, exam_id, round_index, start_at, deadline, status, created_by_admin_username)
                     VALUES (?, ?, 1, ?, ?, "pending", ?)',
                    [$roundId, $examId, $start, $deadline, $admin['username']]
                );
                touch_exam($examId);
                audit_write(
                    $examId,
                    $roundId,
                    null,
                    (string) $admin['username'],
                    'round_created',
                    'Round 1 added. ' . $waiting . ' groups are still waiting and can choose again. Groups that already have a time slot stay where they are.'
                );
                return ['round_id' => $roundId, 'created' => true];
            }
            if ((string) $existing['status'] !== 'pending') {
                throw new RuntimeException('not-future');
            }
            $preferences = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ?', [$existing['round_id']]);
            if ($preferences > 0) {
                throw new RuntimeException('has-lists');
            }
            db_exec(
                'UPDATE exam_round SET start_at = ?, deadline = ? WHERE round_id = ?',
                [$start, $deadline, $existing['round_id']]
            );
            touch_exam($examId);
            audit_write(
                $examId,
                (string) $existing['round_id'],
                null,
                (string) $admin['username'],
                'round_time_changed',
                'Round 1 now opens ' . hk_full($start) . ' and closes ' . hk_full($deadline) . '.'
            );
            return ['round_id' => (string) $existing['round_id'], 'created' => false];
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'not-future') {
            return ['ok' => false, 'message' => 'Only a round that has not started can change its times.'];
        }
        if ($e->getMessage() === 'has-lists') {
            return ['ok' => false, 'message' => 'Groups have already submitted choices, so this round stays.'];
        }
        if (str_contains($e->getMessage(), 'uq_exam_round')) {
            return ['ok' => false, 'message' => 'Someone else just added a round. Reload and try again.'];
        }
        throw $e;
    }
    return [
        'ok' => true,
        'message' => !empty($saved['created']) ? 'Round 1 added.' : 'Round time updated.',
        'exam_id' => $examId,
        'row' => $saved['round_id'],
    ];
}

function save_wizard_rounds_action(array $admin, string $examId, array $rows): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    $count = count($rows);
    if ($count < 1) {
        return ['ok' => false, 'message' => 'Add at least one round.'];
    }
    if ($count > 20) {
        return ['ok' => false, 'message' => 'Enter 20 rounds or fewer.'];
    }
    $stored = [];
    $errors = [];
    foreach ($rows as $index => $row) {
        $start = hk_store((string) ($row['start'] ?? ''));
        $deadline = hk_store((string) ($row['deadline'] ?? ''));
        $number = $index + 1;
        if ($start === null) {
            $errors['rounds[' . $index . '][start_at]'] = 'Choose when round ' . $number . ' opens.';
        }
        if ($deadline === null) {
            $errors['rounds[' . $index . '][deadline]'] = 'Choose a deadline for round ' . $number . '.';
        }
        if ($start !== null && $deadline !== null && $start >= $deadline) {
            $errors['rounds[' . $index . '][deadline]'] = 'The deadline must be after the opening time.';
        }
        $stored[] = ['start' => $start, 'deadline' => $deadline];
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the times and try again.'];
    }
    try {
        $saved = db_tx(static function () use ($admin, $examId, $stored): array {
            lock_exam_for_change($examId, $admin);
            $existing = db_all(
                'SELECT * FROM exam_round WHERE exam_id = ? ORDER BY round_index ASC FOR UPDATE',
                [$examId]
            );
            $byIndex = [];
            $maxIndex = 0;
            foreach ($existing as $round) {
                $index = (int) $round['round_index'];
                $byIndex[$index] = $round;
                if ($index > $maxIndex) {
                    $maxIndex = $index;
                }
            }
            $created = 0;
            $updated = 0;
            $removed = 0;
            $firstId = '';
            $waiting = count(unassigned_groups($examId));
            foreach ($stored as $index => $times) {
                $number = $index + 1;
                $start = (string) $times['start'];
                $deadline = (string) $times['deadline'];
                if (!isset($byIndex[$number])) {
                    $roundId = uuid_v7();
                    db_exec(
                        'INSERT INTO exam_round
                            (round_id, exam_id, round_index, start_at, deadline, status, created_by_admin_username)
                         VALUES (?, ?, ?, ?, ?, "pending", ?)',
                        [$roundId, $examId, $number, $start, $deadline, $admin['username']]
                    );
                    audit_write(
                        $examId,
                        $roundId,
                        null,
                        (string) $admin['username'],
                        'round_created',
                        'Round ' . $number . ' added. ' . $waiting . ' groups are still waiting and can choose again. Groups that already have a time slot stay where they are.'
                    );
                    if ($number === 1) {
                        $firstId = $roundId;
                    }
                    $created++;
                    continue;
                }
                $round = $byIndex[$number];
                if ($number === 1) {
                    $firstId = (string) $round['round_id'];
                }
                if ((string) $round['start_at'] === $start && (string) $round['deadline'] === $deadline) {
                    continue;
                }
                if ((string) $round['status'] !== 'pending') {
                    throw new RuntimeException('not-future:' . $number);
                }
                $lists = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ?', [$round['round_id']]);
                if ($lists > 0) {
                    throw new RuntimeException('has-lists:' . $number);
                }
                db_exec(
                    'UPDATE exam_round SET start_at = ?, deadline = ? WHERE round_id = ?',
                    [$start, $deadline, $round['round_id']]
                );
                audit_write(
                    $examId,
                    (string) $round['round_id'],
                    null,
                    (string) $admin['username'],
                    'round_time_changed',
                    'Round ' . $number . ' now opens ' . hk_full($start) . ' and closes ' . hk_full($deadline) . '.'
                );
                $updated++;
            }
            $keep = count($stored);
            for ($number = $maxIndex; $number > $keep; $number--) {
                if (!isset($byIndex[$number])) {
                    continue;
                }
                $round = $byIndex[$number];
                if ((string) $round['status'] !== 'pending') {
                    throw new RuntimeException('not-removable:' . $number);
                }
                $lists = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ?', [$round['round_id']]);
                if ($lists > 0) {
                    throw new RuntimeException('has-lists:' . $number);
                }
                $seats = (int) db_value('SELECT COUNT(*) FROM assignment WHERE round_id = ?', [$round['round_id']]);
                if ($seats > 0) {
                    throw new RuntimeException('has-seats:' . $number);
                }
                audit_write(
                    $examId,
                    (string) $round['round_id'],
                    null,
                    (string) $admin['username'],
                    'round_removed',
                    'Removed Round ' . $number . ', which was going to open ' . hk_full((string) $round['start_at']) . '.'
                );
                db_exec('DELETE FROM exam_round WHERE round_id = ?', [$round['round_id']]);
                $removed++;
            }
            if ($created > 0 || $updated > 0 || $removed > 0) {
                touch_exam($examId);
            }
            return [
                'created' => $created,
                'updated' => $updated,
                'removed' => $removed,
                'count' => $keep,
                'round_id' => $firstId,
            ];
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if (preg_match('/^(not-future|has-lists|has-seats|not-removable):(\d+)$/', $e->getMessage(), $match) === 1) {
            $number = (int) $match[2];
            $message = match ($match[1]) {
                'not-future' => 'Round ' . $number . ' has already started, so its times stay.',
                'has-lists' => 'Groups have already submitted choices for round ' . $number . ', so it stays.',
                'has-seats' => 'Clear the assigned time slots on round ' . $number . ' before removing it.',
                default => 'Only a round that has not started can be removed.',
            };
            return ['ok' => false, 'message' => $message];
        }
        if (str_contains($e->getMessage(), 'uq_exam_round')) {
            return ['ok' => false, 'message' => 'Someone else just added a round. Reload and try again.'];
        }
        throw $e;
    }
    $count = (int) $saved['count'];
    if ($count === 1) {
        $message = (int) $saved['created'] === 1 ? 'Round 1 added.' : 'Round time updated.';
    } elseif ((int) $saved['created'] === $count && (int) $saved['updated'] === 0 && (int) $saved['removed'] === 0) {
        $message = $count . ' rounds added.';
    } else {
        $message = 'Saved ' . $count . ' rounds.';
    }
    return ['ok' => true, 'message' => $message, 'exam_id' => $examId, 'row' => $saved['round_id']];
}

function remove_round_action(array $admin, string $roundId): array
{
    $round = db_one('SELECT * FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($round === null) {
        return ['ok' => false, 'message' => 'That round was not found.'];
    }
    $exam = managed_exam($admin, (string) $round['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    try {
        db_tx(static function () use ($admin, $round, $exam): void {
            lock_exam_for_change((string) $exam['exam_id'], $admin);
            refuse_allocation((string) $exam['exam_id']);
            $locked = db_one('SELECT * FROM exam_round WHERE round_id = ? FOR UPDATE', [$round['round_id']]);
            if ($locked === null || !round_is_future($locked)) {
                throw new RuntimeException('not-future');
            }
            $preferences = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ?', [$round['round_id']]);
            if ($preferences > 0) {
                throw new RuntimeException('has-lists');
            }
            $seats = (int) db_value('SELECT COUNT(*) FROM assignment WHERE round_id = ?', [$round['round_id']]);
            if ($seats > 0) {
                throw new RuntimeException('has-seats');
            }
            audit_write(
                (string) $exam['exam_id'],
                (string) $round['round_id'],
                null,
                (string) $admin['username'],
                'round_removed',
                'Removed Round ' . $round['round_index'] . ', which was going to open ' . hk_full((string) $round['start_at']) . '.'
            );
            db_exec('DELETE FROM exam_round WHERE round_id = ?', [$round['round_id']]);
            touch_exam((string) $exam['exam_id']);
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'not-future') {
            return ['ok' => false, 'message' => 'Only a round that has not started can be removed.'];
        }
        if ($e->getMessage() === 'has-lists') {
            return ['ok' => false, 'message' => 'Groups have already submitted choices, so this round stays.'];
        }
        if ($e->getMessage() === 'has-seats') {
            return ['ok' => false, 'message' => 'Clear the assigned time slots on this round before removing it.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Round ' . $round['round_index'] . ' was removed.', 'exam_id' => $exam['exam_id']];
}

function sealed_preview(string $roundId, int $seed): array
{
    $round = db_one('SELECT * FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($round === null) {
        return ['ok' => false, 'message' => 'That round was not found.'];
    }
    $built = sealed_inputs((string) $round['exam_id'], $roundId);
    $plan = sealed_plan($built['group_ids'], $built['choices'], $built['free'], $seed);
    return [
        'ok' => true,
        'seed' => $seed,
        'assigned' => count($plan['assigned']),
        'unsatisfied' => count($plan['unsatisfied']),
        'no_choice' => count($plan['no_choice']),
        'round_index' => (int) $round['round_index'],
        'will_close' => $round['status'] === 'open',
    ];
}

function sealed_inputs(string $examId, string $roundId): array
{
    $groups = unassigned_groups($examId);
    $groupIds = array_map(static fn (array $row): string => (string) $row['group_id'], $groups);
    $choices = [];
    if ($groupIds !== []) {
        $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
        $choiceRows = db_all(
            'SELECT ps.group_id, pc.choice_id, pc.timeslot_id, pc.priority
             FROM preference_submission ps
             JOIN preference_choice pc ON pc.submission_id = ps.submission_id
             WHERE ps.round_id = ? AND ps.status = "current" AND ps.group_id IN (' . $placeholders . ')
             ORDER BY pc.priority ASC',
            array_merge([$roundId], $groupIds)
        );
        foreach ($choiceRows as $row) {
            $choices[(string) $row['group_id']][] = [
                'choice_id' => (string) $row['choice_id'],
                'timeslot_id' => (string) $row['timeslot_id'],
                'priority' => (int) $row['priority'],
            ];
        }
    }
    $free = [];
    foreach (db_all('SELECT timeslot_id FROM exam_timeslot WHERE exam_id = ? AND status = "available"', [$examId]) as $slot) {
        $free[(string) $slot['timeslot_id']] = true;
    }
    return ['group_ids' => $groupIds, 'choices' => $choices, 'free' => $free];
}

function accept_sealed_action(array $admin, string $roundId, int $seed): array
{
    unset($admin, $roundId, $seed);
    return ['ok' => false, 'message' => 'Later acceptance is not available yet.'];
}

function entry_accepted_message(): string
{
    return 'Your request has been accepted. It may take some time to send the entry codes.';
}

function complete_accepted_message(): string
{
    return 'Your request has been accepted. It may take some time to complete this exam.';
}

function queue_entry_batch(array $admin, string $examId): array
{
    if (!mail_is_configured()) {
        return ['ok' => false, 'message' => 'Email is not configured.'];
    }
    $accepted = entry_accepted_message();
    try {
        $queued = db_tx(static function () use ($admin, $examId): array {
            lock_exam_for_change($examId, $admin);
            if (exam_job_unfinished($examId, 'entry_batch_accepted', 'entry_batch_finished')) {
                return ['ok' => true, 'spawn' => false, 'resume' => true];
            }
            if (students_without_delivery($examId) === []) {
                return ['ok' => true, 'spawn' => false, 'resume' => false, 'message' => 'Every student has already received an entry code.'];
            }
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'entry_batch_accepted',
                'Entry codes accepted.'
            );
            return ['ok' => true, 'spawn' => true, 'resume' => false];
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
    if (empty($queued['spawn']) && empty($queued['resume'])) {
        $queued['exam_id'] = $examId;
        return $queued;
    }
    $shouldSpawn = !empty($queued['spawn']) || exam_mail_lock_free($examId);
    if ($shouldSpawn && !spawn_exam_worker('entry', $examId)) {
        return ['ok' => false, 'message' => 'The entry codes could not be started. Try again.', 'exam_id' => $examId];
    }
    return ['ok' => true, 'message' => $accepted, 'exam_id' => $examId];
}

function complete_exam_action(array $admin, string $examId, string $typedCode): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is already completed.'];
    }
    if ($typedCode !== (string) $exam['exam_code']) {
        return ['ok' => false, 'errors' => ['confirm_code' => 'Type the exam code to confirm.'], 'message' => 'Type the exam code to confirm.'];
    }
    $accepted = complete_accepted_message();
    try {
        $queued = db_tx(static function () use ($admin, $examId, $typedCode): array {
            $lockedExam = lock_exam_for_change($examId, $admin, true);
            lock_exam_work_rows($examId);
            if ((string) $lockedExam['status'] === 'completed') {
                return ['ok' => false, 'spawn' => false, 'resume' => false, 'message' => 'This exam is already completed.'];
            }
            if ($typedCode !== (string) $lockedExam['exam_code']) {
                throw new RuntimeException('bad-code');
            }
            if (allocation_in_progress($examId) && !exam_job_unfinished($examId, 'complete_accepted', 'complete_finished')) {
                return ['ok' => false, 'spawn' => false, 'resume' => false, 'message' => allocation_wait_message()];
            }
            if (exam_job_unfinished($examId, 'complete_accepted', 'complete_finished')) {
                return ['ok' => true, 'spawn' => false, 'resume' => true];
            }
            $open = db_all(
                'SELECT * FROM exam_round WHERE exam_id = ? AND status = "open" ORDER BY round_id FOR UPDATE',
                [$examId]
            );
            $stamp = hk_now()->format('Y-m-d H:i:s');
            foreach ($open as $round) {
                $runId = uuid_v7();
                db_exec(
                    'INSERT INTO match_run (run_id, round_id, algorithm, random_seed, started_at, completed_at)
                     VALUES (?, ?, "fcfs", NULL, ?, NULL)',
                    [$runId, $round['round_id'], $stamp]
                );
                audit_write(
                    $examId,
                    (string) $round['round_id'],
                    $runId,
                    (string) $admin['username'],
                    'run_accepted',
                    'Complete accepted. close=1'
                );
            }
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'complete_accepted',
                'Mark completed accepted.'
            );
            return ['ok' => true, 'spawn' => true, 'resume' => false];
        });
    } catch (Throwable $e) {
        if ($e->getMessage() === 'bad-code') {
            return ['ok' => false, 'errors' => ['confirm_code' => 'Type the exam code to confirm.'], 'message' => 'Type the exam code to confirm.'];
        }
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    if (empty($queued['ok'])) {
        return $queued;
    }
    if (empty($queued['spawn']) && empty($queued['resume'])) {
        $queued['exam_id'] = $examId;
        return $queued;
    }
    $shouldSpawn = !empty($queued['spawn']) || exam_mail_lock_free($examId);
    if ($shouldSpawn && !spawn_exam_worker('complete', $examId)) {
        return ['ok' => false, 'message' => 'The exam could not be completed. Try again.', 'exam_id' => $examId];
    }
    return ['ok' => true, 'message' => $accepted, 'exam_id' => $examId];
}

function delete_draft_action(array $admin, string $examId, string $typedCode): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] !== 'draft') {
        return ['ok' => false, 'message' => 'Only a draft with no students can be deleted.'];
    }
    if ($typedCode !== (string) $exam['exam_code']) {
        return ['ok' => false, 'errors' => ['confirm_code' => 'Type the exam code to confirm.'], 'message' => 'Type the exam code to confirm.'];
    }
    $students = (int) db_value('SELECT COUNT(*) FROM student_account WHERE exam_id = ?', [$examId]);
    $assignments = (int) db_value(
        'SELECT COUNT(*) FROM assignment a JOIN exam_round r ON r.round_id = a.round_id WHERE r.exam_id = ?',
        [$examId]
    );
    $deliveries = (int) db_value('SELECT COUNT(*) FROM credential_delivery WHERE exam_id = ?', [$examId]);
    if ($students > 0 || $assignments > 0 || $deliveries > 0) {
        return ['ok' => false, 'message' => 'This draft already has students, time slots that were used, or email records.'];
    }
    try {
        db_tx(static function () use ($admin, $exam, $examId): void {
            $locked = lock_exam_for_change($examId, $admin, true);
            if ((string) $locked['status'] !== 'draft') {
                throw new RuntimeException('not-draft');
            }
            $studentsNow = (int) db_value('SELECT COUNT(*) FROM student_account WHERE exam_id = ?', [$examId]);
            $assignmentsNow = (int) db_value(
                'SELECT COUNT(*) FROM assignment a JOIN exam_round r ON r.round_id = a.round_id WHERE r.exam_id = ?',
                [$examId]
            );
            $deliveriesNow = (int) db_value('SELECT COUNT(*) FROM credential_delivery WHERE exam_id = ?', [$examId]);
            if ($studentsNow > 0 || $assignmentsNow > 0 || $deliveriesNow > 0) {
                throw new RuntimeException('has-rows');
            }
            audit_write(
                null,
                null,
                null,
                (string) $admin['username'],
                'exam_deleted',
                'Deleted draft ' . $exam['title'] . ' (' . $exam['exam_code'] . ').'
            );
            db_exec('DELETE FROM exam WHERE exam_id = ?', [$examId]);
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'not-draft') {
            return ['ok' => false, 'message' => 'Only a draft with no students can be deleted.'];
        }
        if ($e->getMessage() === 'has-rows') {
            return ['ok' => false, 'message' => 'This draft already has students, time slots that were used, or email records.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Draft deleted.', 'redirect' => 'admin/exams.php'];
}

function draft_can_delete(string $examId): bool
{
    $students = (int) db_value('SELECT COUNT(*) FROM student_account WHERE exam_id = ?', [$examId]);
    $assignments = (int) db_value(
        'SELECT COUNT(*) FROM assignment a JOIN exam_round r ON r.round_id = a.round_id WHERE r.exam_id = ?',
        [$examId]
    );
    $deliveries = (int) db_value('SELECT COUNT(*) FROM credential_delivery WHERE exam_id = ?', [$examId]);
    return $students === 0 && $assignments === 0 && $deliveries === 0;
}

function add_timeslots_action(array $admin, string $examId, array $input): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    $chairs = (int) ($input['chairs'] ?? 0);
    $named = session_labels_from_input($input, $chairs);
    if (!$named['ok']) {
        $message = $named['errors'][0] ?? 'Check the session names.';
        return ['ok' => false, 'message' => $message, 'errors' => ['labels' => $message]];
    }
    $plan = plan_timeslots(
        (string) ($input['start_date'] ?? ''),
        (string) ($input['end_date'] ?? ''),
        (string) ($input['daily_start'] ?? ''),
        (string) ($input['daily_end'] ?? ''),
        (int) $exam['slot_length_min'],
        $chairs,
        $named['labels']
    );
    if (!$plan['ok']) {
        return ['ok' => false, 'message' => $plan['errors'][0] ?? 'Check the time slot range.', 'errors' => ['plan' => $plan['errors'][0] ?? '']];
    }
    if ($plan['total'] < 1) {
        return ['ok' => false, 'message' => $plan['message']];
    }
    try {
        db_tx(static function () use ($admin, $examId, $plan): void {
            lock_exam_for_change($examId, $admin);
            refuse_allocation($examId);
            $clash = session_name_clash($examId, $plan['rows']);
            if ($clash !== null) {
                throw new RuntimeException('session-clash:' . $clash);
            }
            foreach ($plan['rows'] as $row) {
                db_exec(
                    'INSERT INTO exam_timeslot (timeslot_id, exam_id, start_at, end_at, label, status) VALUES (?, ?, ?, ?, ?, "available")',
                    [uuid_v7(), $examId, $row['start_at'], $row['end_at'], $row['label']]
                );
            }
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        $text = $e->getMessage();
        if (str_starts_with($text, 'session-clash:')) {
            return ['ok' => false, 'message' => substr($text, 14)];
        }
        if (str_contains($text, 'uq_slot_session')) {
            return ['ok' => false, 'message' => 'A session with that name already has a time slot at that time.'];
        }
        throw $e;
    }
    touch_exam($examId);
    audit_write(
        $examId,
        null,
        null,
        (string) $admin['username'],
        'timeslots_added',
        $plan['message']
    );
    return ['ok' => true, 'message' => 'Added ' . $plan['total'] . ' time slots.', 'exam_id' => $examId];
}

function delete_free_timeslots(array $admin, string $examId, array $timeslotIds, bool $draftOnly): array
{
    $ids = [];
    foreach ($timeslotIds as $timeslotId) {
        if (!is_string($timeslotId)) {
            continue;
        }
        $timeslotId = trim($timeslotId);
        if ($timeslotId !== '') {
            $ids[$timeslotId] = true;
        }
    }
    $ids = array_keys($ids);
    sort($ids, SORT_STRING);
    if ($ids === []) {
        return ['ok' => false, 'removed' => 0, 'blocked' => 0, 'message' => 'Select at least one time slot.'];
    }
    $removed = 0;
    $blocked = 0;
    $kept = [];
    try {
        db_tx(static function () use ($admin, $examId, $ids, $draftOnly, &$removed, &$blocked, &$kept): void {
            $locked = lock_exam_for_change($examId, $admin);
            refuse_allocation($examId);
            if ($draftOnly && (string) $locked['status'] !== 'draft') {
                throw new RuntimeException('not-draft');
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $slots = db_all(
                'SELECT timeslot_id, start_at, end_at, label FROM exam_timeslot WHERE exam_id = ? AND timeslot_id IN (' . $placeholders . ') ORDER BY timeslot_id FOR UPDATE',
                array_merge([$examId], $ids)
            );
            foreach ($slots as $slot) {
                $timeslotId = (string) $slot['timeslot_id'];
                if (timeslot_is_used($timeslotId)) {
                    $blocked++;
                    continue;
                }
                db_exec('DELETE FROM exam_timeslot WHERE timeslot_id = ? AND exam_id = ?', [$timeslotId, $examId]);
                $kept[] = $slot;
                $removed++;
            }
        });
    } catch (Throwable $e) {
        if ($e->getMessage() === 'not-draft') {
            return ['ok' => false, 'removed' => 0, 'blocked' => 0, 'message' => 'Time slots can only be removed from the draft before the exam opens.'];
        }
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'removed' => 0, 'blocked' => 0, 'message' => $lockedOut];
        }
        $text = $e->getMessage();
        if (str_contains($text, 'foreign key constraint') || str_contains($text, 'Cannot delete or update a parent row')) {
            return ['ok' => false, 'removed' => 0, 'blocked' => 0, 'message' => 'A group has already used this time slot.'];
        }
        throw $e;
    }
    return ['ok' => true, 'removed' => $removed, 'blocked' => $blocked, 'slots' => $kept];
}

function remove_timeslot_action(array $admin, string $timeslotId, bool $draftOnly): array
{
    $slot = db_one('SELECT * FROM exam_timeslot WHERE timeslot_id = ?', [$timeslotId]);
    if ($slot === null) {
        return ['ok' => false, 'message' => 'That time slot was not found.'];
    }
    $exam = managed_exam($admin, (string) $slot['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($draftOnly && $exam['status'] !== 'draft') {
        return ['ok' => false, 'message' => 'Time slots can only be removed from the draft before the exam opens.'];
    }
    $deleted = delete_free_timeslots($admin, (string) $exam['exam_id'], [$timeslotId], $draftOnly);
    if (empty($deleted['ok'])) {
        return ['ok' => false, 'message' => (string) $deleted['message']];
    }
    if ((int) $deleted['removed'] < 1) {
        return ['ok' => false, 'message' => (int) $deleted['blocked'] > 0
            ? 'A group has already used this time slot.'
            : 'That time slot was not found.'];
    }
    $gone = $deleted['slots'][0] ?? $slot;
    touch_exam((string) $exam['exam_id']);
    audit_write(
        (string) $exam['exam_id'],
        null,
        null,
        (string) $admin['username'],
        'timeslot_removed',
        (trim((string) ($gone['label'] ?? '')) === ''
            ? 'Removed the time slot at ' . hk_range((string) $gone['start_at'], (string) $gone['end_at']) . '.'
            : 'Removed ' . trim((string) $gone['label']) . ' at ' . hk_range((string) $gone['start_at'], (string) $gone['end_at']) . '.')
    );
    return ['ok' => true, 'message' => 'Time slot removed.', 'exam_id' => $exam['exam_id']];
}

function remove_timeslots_action(array $admin, string $examId, array $timeslotIds, bool $draftOnly): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($draftOnly && $exam['status'] !== 'draft') {
        return ['ok' => false, 'message' => 'Time slots can only be removed from the draft before the exam opens.'];
    }
    $deleted = delete_free_timeslots($admin, $examId, $timeslotIds, $draftOnly);
    if (empty($deleted['ok'])) {
        return ['ok' => false, 'message' => (string) $deleted['message']];
    }
    $removed = (int) $deleted['removed'];
    $blocked = (int) $deleted['blocked'];
    if ($removed < 1) {
        return ['ok' => false, 'message' => $blocked > 0
            ? 'A group has already used the selected time slots.'
            : 'Those time slots were not found.'];
    }
    touch_exam($examId);
    audit_write(
        $examId,
        null,
        null,
        (string) $admin['username'],
        'timeslots_removed',
        'Removed ' . $removed . ' time slots.'
    );
    $message = $removed === 1 ? 'Removed 1 time slot.' : 'Removed ' . $removed . ' time slots.';
    if ($blocked > 0) {
        $message .= ' ' . $blocked . ' stayed because a group has already used them.';
    }
    return ['ok' => true, 'message' => $message, 'exam_id' => $examId];
}

function group_people_sentence(string $groupId): string
{
    $rows = db_all(
        'SELECT sa.display_name, sa.student_id
         FROM group_member gm
         JOIN student_account sa ON sa.student_id = gm.student_id AND sa.exam_id = gm.exam_id
         WHERE gm.group_id = ?
         ORDER BY sa.display_name ASC, sa.student_id ASC',
        [$groupId]
    );
    if ($rows === []) {
        return 'no members';
    }
    $parts = [];
    foreach ($rows as $row) {
        $parts[] = $row['display_name'] . ' (' . $row['student_id'] . ')';
    }
    return implode(', ', $parts);
}

function replace_timeslot_action(array $admin, string $timeslotId, string $startRaw, string $endRaw): array
{
    $slot = db_one('SELECT * FROM exam_timeslot WHERE timeslot_id = ?', [$timeslotId]);
    if ($slot === null) {
        return ['ok' => false, 'message' => 'That time slot was not found.'];
    }
    $exam = managed_exam($admin, (string) $slot['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    $start = hk_store($startRaw);
    $end = hk_store($endRaw);
    $errors = [];
    if ($start === null) {
        $errors['start_at'] = 'Enter a start time.';
    }
    if ($end === null) {
        $errors['end_at'] = 'Enter an end time.';
    }
    if ($start !== null && $end !== null && $end <= $start) {
        $errors['end_at'] = 'The end time must be after the start time.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the highlighted fields.'];
    }
    if ((string) $slot['start_at'] === $start && (string) $slot['end_at'] === $end) {
        return ['ok' => false, 'message' => 'That is already the time of this slot.'];
    }
    $newId = uuid_v7();
    try {
        db_tx(static function () use ($admin, $exam, $timeslotId, $start, $end, $newId): void {
            lock_exam_for_change((string) $exam['exam_id'], $admin);
            refuse_allocation((string) $exam['exam_id']);
            $locked = db_one('SELECT * FROM exam_timeslot WHERE timeslot_id = ? FOR UPDATE', [$timeslotId]);
            if ($locked === null || (string) $locked['exam_id'] !== (string) $exam['exam_id']) {
                throw new RuntimeException('slot-missing');
            }
            if ((string) $locked['start_at'] === $start && (string) $locked['end_at'] === $end) {
                throw new RuntimeException('same-time');
            }
            $seat = db_one('SELECT assignment_id FROM assignment WHERE timeslot_id = ? FOR UPDATE', [$timeslotId]);
            if ($seat !== null) {
                throw new RuntimeException('seated');
            }
            $label = (string) $locked['label'];
            $others = db_all(
                'SELECT label FROM exam_timeslot WHERE exam_id = ? AND start_at = ? AND end_at = ? AND timeslot_id <> ? FOR UPDATE',
                [$exam['exam_id'], $start, $end, $timeslotId]
            );
            if ($others !== []) {
                $name = trim($label);
                if ($name === '') {
                    throw new RuntimeException('session-clash:This clock time already has a time slot. Name the sessions so they can be told apart.');
                }
                foreach ($others as $other) {
                    if (mb_strtolower(trim((string) $other['label'])) === mb_strtolower($name)) {
                        throw new RuntimeException('session-clash:' . $name . ' already has a time slot at that time.');
                    }
                }
            }
            $who = trim($label) === '' ? 'a time slot' : trim($label);
            audit_write(
                (string) $exam['exam_id'],
                null,
                null,
                (string) $admin['username'],
                'timeslot_changed',
                'Changed ' . $who . ' from ' . hk_range((string) $locked['start_at'], (string) $locked['end_at']) . ' to ' . hk_range((string) $start, (string) $end) . '.'
            );
            db_exec(
                'INSERT INTO exam_timeslot (timeslot_id, exam_id, start_at, end_at, label, status) VALUES (?, ?, ?, ?, ?, "available")',
                [$newId, $exam['exam_id'], $start, $end, $label]
            );
            db_exec('UPDATE preference_choice SET timeslot_id = ? WHERE timeslot_id = ?', [$newId, $timeslotId]);
            db_exec('DELETE FROM exam_timeslot WHERE timeslot_id = ?', [$timeslotId]);
            touch_exam((string) $exam['exam_id']);
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        $text = $e->getMessage();
        if ($text === 'slot-missing') {
            return ['ok' => false, 'message' => 'That time slot was not found.'];
        }
        if ($text === 'same-time') {
            return ['ok' => false, 'message' => 'That is already the time of this slot.'];
        }
        if ($text === 'seated') {
            return ['ok' => false, 'message' => 'Clear the group from this time slot before changing the time.'];
        }
        if (str_starts_with($text, 'session-clash:')) {
            return ['ok' => false, 'message' => substr($text, 14)];
        }
        if (str_contains($text, 'uq_slot_session')) {
            return ['ok' => false, 'message' => 'A session with that name already has a time slot at that time.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Time slot changed.', 'exam_id' => $exam['exam_id']];
}

function rename_session_action(array $admin, string $timeslotId, string $rawLabel): array
{
    $slot = db_one('SELECT * FROM exam_timeslot WHERE timeslot_id = ?', [$timeslotId]);
    if ($slot === null) {
        return ['ok' => false, 'message' => 'That time slot was not found.'];
    }
    $exam = managed_exam($admin, (string) $slot['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    $newLabel = trim($rawLabel);
    if (mb_strlen($newLabel) > 64) {
        return [
            'ok' => false,
            'errors' => ['label' => 'A session name must be 64 characters or fewer.'],
            'message' => 'A session name must be 64 characters or fewer.',
        ];
    }
    if ($newLabel === trim((string) $slot['label'])) {
        return ['ok' => false, 'message' => 'That is already the session name.'];
    }
    try {
        $result = db_tx(static function () use ($admin, $exam, $timeslotId, $newLabel): array {
            lock_exam_for_change((string) $exam['exam_id'], $admin);
            $locked = db_one('SELECT * FROM exam_timeslot WHERE timeslot_id = ? FOR UPDATE', [$timeslotId]);
            if ($locked === null || (string) $locked['exam_id'] !== (string) $exam['exam_id']) {
                throw new RuntimeException('slot-missing');
            }
            $old = (string) $locked['label'];
            if ($newLabel === trim($old)) {
                throw new RuntimeException('same-name');
            }
            $rows = db_all(
                'SELECT timeslot_id, start_at, end_at FROM exam_timeslot WHERE exam_id = ? AND label = ? FOR UPDATE',
                [$exam['exam_id'], $old]
            );
            if ($rows === []) {
                throw new RuntimeException('slot-missing');
            }
            $ids = [];
            $intervals = [];
            foreach ($rows as $row) {
                $ids[] = (string) $row['timeslot_id'];
                $intervals[(string) $row['start_at'] . '|' . (string) $row['end_at']] = true;
            }
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $others = db_all(
                'SELECT start_at, end_at, label FROM exam_timeslot WHERE exam_id = ? AND timeslot_id NOT IN (' . $placeholders . ') FOR UPDATE',
                array_merge([$exam['exam_id']], $ids)
            );
            $newKey = mb_strtolower($newLabel);
            foreach ($others as $other) {
                $key = (string) $other['start_at'] . '|' . (string) $other['end_at'];
                if (!isset($intervals[$key])) {
                    continue;
                }
                if (mb_strtolower(trim((string) $other['label'])) === $newKey) {
                    $shown = $newLabel === '' ? 'A time slot with no session name' : $newLabel;
                    throw new RuntimeException('session-clash:' . $shown . ' already has a time slot at that time.');
                }
            }
            $from = trim($old) === '' ? 'a session with no name' : trim($old);
            $to = $newLabel === '' ? 'no name' : $newLabel;
            $count = count($rows);
            $sentence = 'Renamed ' . $from . ' to ' . $to . ' on ' . $count . ' time slot' . ($count === 1 ? '' : 's') . '.';
            audit_write(
                (string) $exam['exam_id'],
                null,
                null,
                (string) $admin['username'],
                'session_renamed',
                $sentence
            );
            db_exec(
                'UPDATE exam_timeslot SET label = ? WHERE exam_id = ? AND label = ?',
                [$newLabel, $exam['exam_id'], $old]
            );
            touch_exam((string) $exam['exam_id']);
            return ['message' => $sentence];
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        $text = $e->getMessage();
        if ($text === 'slot-missing') {
            return ['ok' => false, 'message' => 'That time slot was not found.'];
        }
        if ($text === 'same-name') {
            return ['ok' => false, 'message' => 'That is already the session name.'];
        }
        if (str_starts_with($text, 'session-clash:')) {
            return ['ok' => false, 'message' => substr($text, 14)];
        }
        if (str_contains($text, 'uq_slot_session')) {
            return ['ok' => false, 'message' => 'A session with that name already has a time slot at that time.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => $result['message'], 'exam_id' => $exam['exam_id']];
}

function delete_group_action(array $admin, string $groupId, string $typed): array
{
    $context = editable_exam_group($admin, $groupId);
    if (!$context['ok']) {
        return $context;
    }
    $name = (string) $context['group']['display_name'];
    if ($typed !== $name) {
        return [
            'ok' => false,
            'errors' => ['confirm_code' => 'Type the group name to continue.'],
            'message' => 'Type the group name to continue.',
        ];
    }
    $examId = (string) $context['exam']['exam_id'];
    try {
        db_tx(static function () use ($admin, $examId, $groupId, $name): void {
            lock_exam_for_change($examId, $admin);
            $locked = db_one(
                'SELECT group_id FROM project_group WHERE group_id = ? AND exam_id = ? FOR UPDATE',
                [$groupId, $examId]
            );
            if ($locked === null) {
                throw new RuntimeException('missing');
            }
            $seat = db_one('SELECT assignment_id FROM assignment WHERE group_id = ? FOR UPDATE', [$groupId]);
            if ($seat !== null) {
                throw new RuntimeException('seated');
            }
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'group_deleted',
                'Deleted ' . $name . '. Members: ' . group_people_sentence($groupId) . '.'
            );
            db_exec('DELETE FROM project_group WHERE group_id = ? AND exam_id = ?', [$groupId, $examId]);
            touch_exam($examId);
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'seated') {
            return ['ok' => false, 'message' => 'Clear this group\'s time slot before deleting the group.'];
        }
        if ($e->getMessage() === 'missing') {
            return ['ok' => false, 'message' => 'That group was not found.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => $name . ' was deleted. The student accounts stay in this exam.', 'exam_id' => $examId];
}

function add_group_action(array $admin, string $examId, string $name, array $rawRows): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    $name = trim($name);
    $errors = [];
    if ($name === '') {
        $errors['display_name'] = 'Enter a group name.';
    } elseif (mb_strlen($name) > 248) {
        $errors['display_name'] = 'Use a group name of 248 characters or fewer.';
    }
    $rows = [];
    foreach ($rawRows as $raw) {
        if (!is_array($raw)) {
            continue;
        }
        $studentId = trim((string) ($raw['student_id'] ?? ''));
        $studentName = trim((string) ($raw['display_name'] ?? ''));
        $email = trim((string) ($raw['email'] ?? ''));
        if ($studentId === '' && $studentName === '' && $email === '') {
            continue;
        }
        $rows[] = ['student_id' => $studentId, 'display_name' => $studentName, 'email' => $email];
    }
    if (count($rows) > 30) {
        return ['ok' => false, 'message' => 'Add at most 30 students in one group.'];
    }
    if ($rows === []) {
        $errors['students'] = 'Enter at least one student.';
    }
    $seen = [];
    foreach ($rows as $index => $row) {
        if ($row['student_id'] === '' || mb_strlen($row['student_id']) > 32) {
            $errors['students[' . $index . '][student_id]'] = 'Enter a student ID of 32 characters or fewer.';
        } elseif (isset($seen[$row['student_id']])) {
            $errors['students[' . $index . '][student_id]'] = 'This student ID is repeated in the form.';
        } else {
            $seen[$row['student_id']] = true;
        }
        if ($row['display_name'] === '' || mb_strlen($row['display_name']) > 248) {
            $errors['students[' . $index . '][display_name]'] = 'Enter a name.';
        }
        if (filter_var($row['email'], FILTER_VALIDATE_EMAIL) === false || mb_strlen($row['email']) > 248) {
            $errors['students[' . $index . '][email]'] = 'Enter a valid email address.';
        }
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the highlighted fields.'];
    }
    $groupId = uuid_v7();
    $now = hk_now()->format('Y-m-d H:i:s');
    try {
        db_tx(static function () use ($admin, $examId, $name, $rows, $groupId, $now): void {
            lock_exam_for_change($examId, $admin);
            foreach ($rows as $row) {
                $exists = db_one(
                    'SELECT student_id FROM student_account WHERE exam_id = ? AND student_id = ? FOR UPDATE',
                    [$examId, $row['student_id']]
                );
                if ($exists !== null) {
                    throw new RuntimeException('dup:' . $row['student_id']);
                }
            }
            db_exec(
                'INSERT INTO project_group (group_id, exam_id, display_name) VALUES (?, ?, ?)',
                [$groupId, $examId, $name]
            );
            foreach ($rows as $row) {
                db_exec(
                    'INSERT INTO student_account
                        (student_id, exam_id, display_name, email, password_hash, is_active, created_at, updated_at, created_by_admin_username)
                     VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)',
                    [
                        $row['student_id'],
                        $examId,
                        $row['display_name'],
                        $row['email'],
                        unknown_password_hash(),
                        $now,
                        $now,
                        $admin['username'],
                    ]
                );
                db_exec(
                    'INSERT INTO group_member (group_id, exam_id, student_id, joined_at) VALUES (?, ?, ?, ?)',
                    [$groupId, $examId, $row['student_id'], $now]
                );
            }
            touch_exam($examId);
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'group_added',
                'Added ' . $name . ' with ' . count($rows) . ' ' . (count($rows) === 1 ? 'student' : 'students') . '.'
            );
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        $text = $e->getMessage();
        if (str_starts_with($text, 'dup:')) {
            return ['ok' => false, 'message' => substr($text, 4) . ' is already in this exam.'];
        }
        if (str_contains($text, 'Duplicate') || str_contains($text, 'PRIMARY')) {
            return ['ok' => false, 'message' => 'A student in this form is already in this exam.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => $name . ' was added. No entry email was sent.', 'exam_id' => $examId, 'row' => $groupId];
}

function move_group_action(array $admin, string $groupId, string $timeslotId, string $expectedTimeslotId): array
{
    $group = db_one('SELECT * FROM project_group WHERE group_id = ?', [$groupId]);
    if ($group === null) {
        return ['ok' => false, 'message' => 'That group was not found.'];
    }
    $exam = managed_exam($admin, (string) $group['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    try {
        return db_mutex('exam-mail:' . $exam['exam_id'], static function () use ($admin, $group, $exam, $timeslotId, $expectedTimeslotId): array {
            $message = db_tx(static function () use ($admin, $group, $exam, $timeslotId, $expectedTimeslotId): array {
                lock_exam_for_change((string) $exam['exam_id'], $admin);
                refuse_allocation((string) $exam['exam_id']);
                $round = db_one(
                    'SELECT * FROM exam_round WHERE exam_id = ? ORDER BY round_index DESC LIMIT 1 FOR UPDATE',
                    [$exam['exam_id']]
                );
                if ($round === null) {
                    throw new RuntimeException('no-round');
                }
                $slot = db_one('SELECT * FROM exam_timeslot WHERE timeslot_id = ? AND exam_id = ? FOR UPDATE', [$timeslotId, $exam['exam_id']]);
            if ($slot === null) {
                throw new RuntimeException('slot-missing');
            }
            $occupant = db_one(
                'SELECT a.group_id, g.display_name
                 FROM assignment a
                 JOIN project_group g ON g.group_id = a.group_id
                 WHERE a.timeslot_id = ? FOR UPDATE',
                [$timeslotId]
            );
            if ($occupant !== null && (string) $occupant['group_id'] !== (string) $group['group_id']) {
                throw new RuntimeException('taken:' . $occupant['display_name']);
            }
            $current = db_one('SELECT * FROM assignment WHERE group_id = ? FOR UPDATE', [$group['group_id']]);
            $currentId = $current === null ? '' : (string) $current['timeslot_id'];
            if ($currentId !== $expectedTimeslotId && $currentId !== $timeslotId) {
                throw new RuntimeException('stale-seat');
            }
            if ($current !== null && (string) $current['timeslot_id'] === $timeslotId) {
                return ['message' => 'That group is already in this time slot.', 'moved' => false, 'before' => '', 'same' => true];
            }
            $now = hk_now()->format('Y-m-d H:i:s');
            $before = '';
            if ($current !== null) {
                $before = slot_mail_label((string) $exam['exam_id'], (string) $current['timeslot_id']);
                db_exec('UPDATE exam_timeslot SET status = "available" WHERE timeslot_id = ?', [$current['timeslot_id']]);
                db_exec(
                    'UPDATE assignment
                     SET round_id = ?, timeslot_id = ?, selected_choice_id = NULL, run_id = NULL, source = "manual",
                         accepted_at = ?, assigned_by_admin_username = ?
                     WHERE assignment_id = ?',
                    [$round['round_id'], $timeslotId, $now, $admin['username'], $current['assignment_id']]
                );
            } else {
                db_exec(
                    'INSERT INTO assignment
                        (assignment_id, round_id, group_id, timeslot_id, selected_choice_id, run_id, source, accepted_at, assigned_by_admin_username)
                     VALUES (?, ?, ?, ?, NULL, NULL, "manual", ?, ?)',
                    [uuid_v7(), $round['round_id'], $group['group_id'], $timeslotId, $now, $admin['username']]
                );
            }
            db_exec('UPDATE exam_timeslot SET status = "occupied" WHERE timeslot_id = ?', [$timeslotId]);
            $face = slot_face(slot_faces((string) $exam['exam_id']), $timeslotId);
            $verb = $current === null ? 'Assigned' : 'Moved';
            $sentence = $verb . ' ' . $group['display_name'] . ' to ' . phrase_face((string) $slot['start_at'], $face) . '.';
            audit_write(
                (string) $exam['exam_id'],
                (string) $round['round_id'],
                null,
                (string) $admin['username'],
                'assignment_changed',
                $sentence
            );
                touch_exam((string) $exam['exam_id']);
                return ['message' => $sentence, 'moved' => $current !== null, 'before' => $before];
            });
            $mail = ['sent' => 0, 'failed' => 0];
            if (empty($message['same'])) {
                if (!empty($message['moved'])) {
                    $mail = notify_time_change($exam, (string) $group['group_id'], (string) $message['before'], $timeslotId, (string) $admin['username']);
                } else {
                    $mail = notify_result($exam, (string) $group['group_id'], $timeslotId, (string) $admin['username']);
                }
            }
            return [
                'ok' => true,
                'message' => (string) $message['message'] . mail_outcome_sentence($mail),
                'exam_id' => $exam['exam_id'],
                'row' => (string) $group['group_id'],
            ];
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        $text = $e->getMessage();
        if ($text === 'no-round') {
            return ['ok' => false, 'message' => 'Add a round before assigning a time slot.'];
        }
        if (str_starts_with($text, 'taken:')) {
            $name = substr($text, 6);
            return ['ok' => false, 'message' => $name . ' took this time slot a moment ago. Choose another time slot.', 'refresh' => true];
        }
        if (str_contains($text, 'uq_assignment_slot') || str_contains($text, 'uq_assignment_group')) {
            return ['ok' => false, 'message' => 'That time slot was just taken. Choose another time slot.', 'refresh' => true];
        }
        if ($text === 'slot-missing') {
            return ['ok' => false, 'message' => 'That time slot was not found.'];
        }
        if ($text === 'stale-seat') {
            return ['ok' => false, 'message' => 'Someone else just changed this. Reload and try again.', 'refresh' => true];
        }
        throw $e;
    }
}

function swap_groups_action(array $admin, string $leftId, string $rightId, string $expectedLeft, string $expectedRight): array
{
    if ($leftId === $rightId) {
        return ['ok' => false, 'message' => 'Choose two different groups.'];
    }
    $left = db_one('SELECT * FROM project_group WHERE group_id = ?', [$leftId]);
    $right = db_one('SELECT * FROM project_group WHERE group_id = ?', [$rightId]);
    if ($left === null || $right === null || (string) $left['exam_id'] !== (string) $right['exam_id']) {
        return ['ok' => false, 'message' => 'Those groups were not found.'];
    }
    $exam = managed_exam($admin, (string) $left['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    try {
        return db_mutex('exam-mail:' . $exam['exam_id'], static function () use ($admin, $exam, $left, $right, $leftId, $rightId, $expectedLeft, $expectedRight): array {
            $swapped = db_tx(static function () use ($admin, $exam, $left, $right, $expectedLeft, $expectedRight): array {
                lock_exam_for_change((string) $exam['exam_id'], $admin);
                refuse_allocation((string) $exam['exam_id']);
            $firstId = (string) $left['group_id'];
            $secondId = (string) $right['group_id'];
            if ($secondId < $firstId) {
                [$firstId, $secondId] = [$secondId, $firstId];
            }
            db_one('SELECT group_id FROM project_group WHERE group_id = ? FOR UPDATE', [$firstId]);
            db_one('SELECT group_id FROM project_group WHERE group_id = ? FOR UPDATE', [$secondId]);
            $first = db_one('SELECT * FROM assignment WHERE group_id = ? FOR UPDATE', [$left['group_id']]);
            $second = db_one('SELECT * FROM assignment WHERE group_id = ? FOR UPDATE', [$right['group_id']]);
            if ($first === null || $second === null) {
                throw new RuntimeException('missing-seat');
            }
            if ((string) $first['timeslot_id'] !== $expectedLeft || (string) $second['timeslot_id'] !== $expectedRight) {
                throw new RuntimeException('stale-seat');
            }
            db_one('SELECT timeslot_id FROM exam_timeslot WHERE timeslot_id = ? FOR UPDATE', [$first['timeslot_id']]);
            db_one('SELECT timeslot_id FROM exam_timeslot WHERE timeslot_id = ? FOR UPDATE', [$second['timeslot_id']]);
            $beforeLeft = slot_mail_label((string) $exam['exam_id'], (string) $first['timeslot_id']);
            $beforeRight = slot_mail_label((string) $exam['exam_id'], (string) $second['timeslot_id']);
            $now = hk_now()->format('Y-m-d H:i:s');
            db_exec('DELETE FROM assignment WHERE assignment_id IN (?, ?)', [$first['assignment_id'], $second['assignment_id']]);
            db_exec(
                'INSERT INTO assignment
                    (assignment_id, round_id, group_id, timeslot_id, selected_choice_id, run_id, source, accepted_at, assigned_by_admin_username)
                 VALUES (?, ?, ?, ?, NULL, NULL, "manual", ?, ?), (?, ?, ?, ?, NULL, NULL, "manual", ?, ?)',
                [
                    uuid_v7(), $first['round_id'], $left['group_id'], $second['timeslot_id'], $now, $admin['username'],
                    uuid_v7(), $second['round_id'], $right['group_id'], $first['timeslot_id'], $now, $admin['username'],
                ]
            );
            audit_write(
                (string) $exam['exam_id'],
                (string) $first['round_id'],
                null,
                (string) $admin['username'],
                'assignment_changed',
                'Swapped ' . $left['display_name'] . ' and ' . $right['display_name'] . '.'
            );
                touch_exam((string) $exam['exam_id']);
                return [
                    'left_before' => $beforeLeft,
                    'right_before' => $beforeRight,
                    'left_slot' => (string) $second['timeslot_id'],
                    'right_slot' => (string) $first['timeslot_id'],
                ];
            });
            $leftMail = notify_time_change($exam, $leftId, $swapped['left_before'], $swapped['left_slot'], (string) $admin['username']);
            $rightMail = notify_time_change($exam, $rightId, $swapped['right_before'], $swapped['right_slot'], (string) $admin['username']);
            $failed = (int) $leftMail['failed'] + (int) $rightMail['failed'];
            $message = 'Swapped ' . $left['display_name'] . ' and ' . $right['display_name'] . '.';
            if ($failed > 0) {
                $message .= ' Some emails could not be sent.';
            } elseif ((int) $leftMail['sent'] + (int) $rightMail['sent'] > 0) {
                $message .= ' Both groups were emailed.';
            }
            return ['ok' => true, 'message' => $message, 'exam_id' => $exam['exam_id'], 'row' => $leftId];
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'missing-seat') {
            return ['ok' => false, 'message' => 'Both groups need a time slot before they can swap.'];
        }
        if ($e->getMessage() === 'stale-seat') {
            return ['ok' => false, 'message' => 'Someone else just changed this. Reload and try again.', 'refresh' => true];
        }
        throw $e;
    }
}

function clear_group_action(array $admin, string $groupId): array
{
    $group = db_one('SELECT * FROM project_group WHERE group_id = ?', [$groupId]);
    if ($group === null) {
        return ['ok' => false, 'message' => 'That group was not found.'];
    }
    $exam = managed_exam($admin, (string) $group['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    try {
        db_mutex('exam-mail:' . $exam['exam_id'], static function () use ($admin, $group, $exam, $groupId): void {
            db_tx(static function () use ($admin, $group, $exam, $groupId): void {
                lock_exam_for_change((string) $exam['exam_id'], $admin);
                refuse_allocation((string) $exam['exam_id']);
            $lockedGroup = db_one(
                'SELECT group_id FROM project_group WHERE group_id = ? AND exam_id = ? FOR UPDATE',
                [$groupId, $exam['exam_id']]
            );
            if ($lockedGroup === null) {
                throw new RuntimeException('missing');
            }
            $assignment = db_one('SELECT * FROM assignment WHERE group_id = ? FOR UPDATE', [$groupId]);
            if ($assignment === null) {
                throw new RuntimeException('waiting');
            }
            db_one('SELECT timeslot_id FROM exam_timeslot WHERE timeslot_id = ? FOR UPDATE', [$assignment['timeslot_id']]);
            db_exec('DELETE FROM assignment WHERE assignment_id = ?', [$assignment['assignment_id']]);
            db_exec('UPDATE exam_timeslot SET status = "available" WHERE timeslot_id = ?', [$assignment['timeslot_id']]);
            touch_exam((string) $exam['exam_id']);
            audit_write(
                (string) $exam['exam_id'],
                (string) $assignment['round_id'],
                null,
                (string) $admin['username'],
                'assignment_cleared',
                    'Cleared the time slot for ' . $group['display_name'] . '.'
            );
            });
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'waiting') {
            return ['ok' => false, 'message' => 'That group is already waiting.'];
        }
        if ($e->getMessage() === 'missing') {
            return ['ok' => false, 'message' => 'That group was not found.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Time slot cleared for ' . $group['display_name'] . '.', 'exam_id' => $exam['exam_id'], 'row' => $groupId];
}

function sole_creator_titles(string $username): array
{
    return array_map(
        static fn (array $row): string => (string) $row['title'],
        db_all(
            'SELECT e.title
             FROM exam e
             WHERE e.created_by_admin_username = ?
               AND EXISTS (
                    SELECT 1 FROM exam_admin ea
                    JOIN admin_user u ON u.username = ea.admin_username
                    WHERE ea.exam_id = e.exam_id AND ea.admin_username = ? AND u.is_active = 1
               )
               AND NOT EXISTS (
                    SELECT 1 FROM exam_admin ea
                    JOIN admin_user u ON u.username = ea.admin_username
                    WHERE ea.exam_id = e.exam_id AND ea.admin_username <> ? AND u.is_active = 1
               )',
            [$username, $username, $username]
        )
    );
}

function save_exam_basics(array $admin, ?string $examId, array $input): array
{
    $title = trim((string) ($input['title'] ?? ''));
    $subject = trim((string) ($input['subject'] ?? ''));
    $code = trim((string) ($input['exam_code'] ?? ''));
    $slotLength = (int) ($input['slot_length_min'] ?? 0);
    $limit = (int) ($input['preference_limit'] ?? 0);
    $mode = (string) ($input['acceptance_mode'] ?? '');
    $errors = [];
    if ($title === '') {
        $errors['title'] = 'Enter a title.';
    } elseif (mb_strlen($title) > 248) {
        $errors['title'] = 'Use a title of 248 characters or fewer.';
    }
    if ($subject === '') {
        $errors['subject'] = 'Enter a subject.';
    } elseif (mb_strlen($subject) > 248) {
        $errors['subject'] = 'Use a subject of 248 characters or fewer.';
    }
    if ($code === '') {
        $errors['exam_code'] = 'Enter an entry code.';
    } elseif (preg_match('/\s/u', $code) === 1) {
        $errors['exam_code'] = 'The entry code cannot contain spaces.';
    } elseif (mb_strlen($code) > 64) {
        $errors['exam_code'] = 'Use an entry code of 64 characters or fewer.';
    }
    if ($slotLength < 1) {
        $errors['slot_length_min'] = 'Enter how many minutes one time slot lasts.';
    }
    if ($limit < 1) {
        $errors['preference_limit'] = 'A group must be able to list at least one choice.';
    }
    if (!in_array($mode, ['fcfs', 'sealed'], true)) {
        $errors['acceptance_mode'] = 'Choose how a time slot is taken.';
    } elseif ($mode === 'sealed') {
        $errors['acceptance_mode'] = 'Later acceptance is not available yet.';
    }
    if ($code !== '' && !isset($errors['exam_code'])) {
        $clash = db_one('SELECT exam_id FROM exam WHERE exam_code = ? AND exam_id <> ?', [$code, $examId ?? '']);
        if ($clash !== null) {
            $errors['exam_code'] = 'That entry code is already used.';
        }
    }
    $existing = null;
    if ($examId !== null) {
        $existing = managed_exam($admin, $examId);
        if ($existing === null) {
            return ['ok' => false, 'message' => 'That exam is not available.'];
        }
        if ($existing['status'] !== 'draft') {
            return ['ok' => false, 'message' => 'This exam is already set up.'];
        }
        if ((string) $existing['acceptance_mode'] === 'sealed' && $mode === 'sealed') {
            unset($errors['acceptance_mode']);
        }
        $submissions = (int) db_value(
            'SELECT COUNT(*) FROM preference_submission ps JOIN exam_round r ON r.round_id = ps.round_id WHERE r.exam_id = ?',
            [$examId]
        );
        if ($submissions > 0 && $mode !== (string) $existing['acceptance_mode']) {
            $errors['acceptance_mode'] = 'Groups have already submitted choices, so this cannot change.';
        }
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the highlighted fields.'];
    }
    if ($existing === null && ($admin['role'] ?? '') !== 'prof') {
        return ['ok' => false, 'message' => 'Only a professor can create an exam.'];
    }
    $now = hk_now()->format('Y-m-d H:i:s');
    if ($existing === null) {
        $examId = uuid_v7();
        db_tx(static function () use ($admin, $examId, $code, $title, $subject, $slotLength, $limit, $mode, $now): void {
            db_exec(
                'INSERT INTO exam
                    (exam_id, exam_code, title, subject, slot_length_min, preference_limit, acceptance_mode, status, created_by_admin_username, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, "draft", ?, ?)',
                [$examId, $code, $title, $subject, $slotLength, $limit, $mode, $admin['username'], $now]
            );
            db_exec(
                'INSERT INTO exam_admin (exam_id, admin_username, granted_by_admin_username, granted_at) VALUES (?, ?, ?, ?)',
                [$examId, $admin['username'], $admin['username'], $now]
            );
        });
        audit_write($examId, null, null, (string) $admin['username'], 'exam_created', 'Created ' . $title . ' (' . $code . ').');
        return ['ok' => true, 'message' => 'Draft saved.', 'exam_id' => $examId];
    }
    try {
        db_tx(static function () use ($admin, $examId, $code, $title, $subject, $slotLength, $limit, $mode, $now): void {
            $locked = lock_exam_for_change((string) $examId, $admin, true);
            if ((string) $locked['status'] !== 'draft') {
                throw new RuntimeException('not-draft');
            }
            if ($mode !== (string) $locked['acceptance_mode']) {
                $submissions = (int) db_value(
                    'SELECT COUNT(*) FROM preference_submission ps JOIN exam_round r ON r.round_id = ps.round_id WHERE r.exam_id = ?',
                    [$examId]
                );
                if ($submissions > 0) {
                    throw new RuntimeException('mode-frozen');
                }
            }
            db_exec(
                'UPDATE exam
                 SET exam_code = ?, title = ?, subject = ?, slot_length_min = ?, preference_limit = ?, acceptance_mode = ?, updated_at = ?
                 WHERE exam_id = ? AND status = "draft"',
                [$code, $title, $subject, $slotLength, $limit, $mode, $now, $examId]
            );
        });
    } catch (Throwable $e) {
        if ($e->getMessage() === 'not-draft') {
            return ['ok' => false, 'message' => 'This exam is already set up.'];
        }
        if ($e->getMessage() === 'mode-frozen') {
            return [
                'ok' => false,
                'errors' => ['acceptance_mode' => 'Groups have already submitted choices, so this cannot change.'],
                'message' => 'Groups have already submitted choices, so this cannot change.',
            ];
        }
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if (str_contains($e->getMessage(), 'uq_exam_code')) {
            return ['ok' => false, 'errors' => ['exam_code' => 'That entry code is already used.'], 'message' => 'That entry code is already used.'];
        }
        throw $e;
    }
    audit_write((string) $examId, null, null, (string) $admin['username'], 'exam_updated', 'Updated the details for ' . $title . '.');
    return ['ok' => true, 'message' => 'Draft saved.', 'exam_id' => $examId];
}

function save_exam_labels(array $admin, string $examId, array $input): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    if ($exam['status'] === 'draft') {
        return ['ok' => false, 'message' => 'Change the title and subject from the setup steps while this exam is a draft.'];
    }
    $title = trim((string) ($input['title'] ?? ''));
    $subject = trim((string) ($input['subject'] ?? ''));
    $errors = [];
    if ($title === '' || mb_strlen($title) > 248) {
        $errors['title'] = 'Enter a title.';
    }
    if ($subject === '' || mb_strlen($subject) > 248) {
        $errors['subject'] = 'Enter a subject.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'message' => 'Check the highlighted fields.'];
    }
    try {
        db_tx(static function () use ($admin, $examId, $title, $subject): void {
            $locked = lock_exam_for_change($examId, $admin, true);
            if ((string) $locked['status'] === 'draft') {
                throw new RuntimeException('still-draft');
            }
            if ((string) $locked['status'] === 'completed') {
                throw new RuntimeException('exam-completed');
            }
            db_exec(
                'UPDATE exam SET title = ?, subject = ?, updated_at = ? WHERE exam_id = ? AND status = "active"',
                [$title, $subject, hk_now()->format('Y-m-d H:i:s'), $examId]
            );
            audit_write($examId, null, null, (string) $admin['username'], 'exam_updated', 'Updated the title and subject for ' . $title . '.');
        });
    } catch (Throwable $e) {
        if ($e->getMessage() === 'still-draft') {
            return ['ok' => false, 'message' => 'Change the title and subject from the setup steps while this exam is a draft.'];
        }
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Title and subject saved.', 'exam_id' => $examId];
}

function grant_admin_action(array $admin, string $examId, string $username): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if (!can_grant_access($admin, $exam)) {
        return ['ok' => false, 'message' => 'Only a professor can add another admin.'];
    }
    $username = normalize_teacher_username($username);
    $target = db_one('SELECT * FROM admin_user WHERE username = ? AND is_active = 1', [$username]);
    if ($target === null) {
        return ['ok' => false, 'message' => 'No other active admin has that name.'];
    }
    $now = hk_now()->format('Y-m-d H:i:s');
    try {
        $already = db_tx(static function () use ($admin, $examId, $username, $target, $now): bool {
            lock_exam_for_change($examId, $admin, true);
            $exists = db_one('SELECT admin_username FROM exam_admin WHERE exam_id = ? AND admin_username = ?', [$examId, $username]);
            if ($exists !== null) {
                return true;
            }
            db_exec(
                'INSERT INTO exam_admin (exam_id, admin_username, granted_by_admin_username, granted_at) VALUES (?, ?, ?, ?)',
                [$examId, $username, $admin['username'], $now]
            );
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'admin_granted',
                $target['display_name'] . ' can manage this exam.'
            );
            return false;
        });
    } catch (Throwable $e) {
        $text = $e->getMessage();
        if (str_contains($text, 'Duplicate') || str_contains($text, 'PRIMARY')) {
            return ['ok' => true, 'message' => $target['display_name'] . ' can already manage this exam.', 'exam_id' => $examId];
        }
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    if ($already) {
        return ['ok' => true, 'message' => $target['display_name'] . ' can already manage this exam.', 'exam_id' => $examId];
    }
    return ['ok' => true, 'message' => $target['display_name'] . ' can manage this exam.', 'exam_id' => $examId, 'row' => $username];
}

function revoke_admin_action(array $admin, string $examId, string $username): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if (!can_grant_access($admin, $exam)) {
        return ['ok' => false, 'message' => 'Only a professor can remove an admin.'];
    }
    $target = db_one('SELECT display_name FROM admin_user WHERE username = ?', [$username]);
    try {
        $removed = db_tx(static function () use ($admin, $examId, $username, $target): bool {
            $locked = lock_exam_for_change($examId, $admin, true);
            if ($username === (string) $locked['created_by_admin_username']) {
                throw new RuntimeException('keep-creator');
            }
            $gone = db_exec('DELETE FROM exam_admin WHERE exam_id = ? AND admin_username = ?', [$examId, $username]);
            if ($gone < 1) {
                return false;
            }
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'admin_revoked',
                ($target['display_name'] ?? $username) . ' can no longer manage this exam.'
            );
            return true;
        });
    } catch (Throwable $e) {
        if ($e->getMessage() === 'keep-creator') {
            return ['ok' => false, 'message' => 'The person who created this exam must keep access.'];
        }
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    $redirect = $username === (string) $admin['username'] ? 'admin/exams.php' : null;
    return [
        'ok' => true,
        'message' => $removed
            ? ($target['display_name'] ?? $username) . ' will no longer see ' . $exam['title'] . '.'
            : ($target['display_name'] ?? $username) . ' is not managing this exam.',
        'exam_id' => $examId,
        'redirect' => $removed ? $redirect : null,
    ];
}

function editable_exam_group(array $admin, string $groupId): array
{
    if (!is_uuid($groupId)) {
        return ['ok' => false, 'message' => 'That group was not found.'];
    }
    $group = db_one('SELECT * FROM project_group WHERE group_id = ?', [$groupId]);
    if ($group === null) {
        return ['ok' => false, 'message' => 'That group was not found.'];
    }
    $exam = managed_exam($admin, (string) $group['exam_id']);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    if ($exam['status'] === 'completed') {
        return ['ok' => false, 'message' => 'This exam is completed.'];
    }
    return ['ok' => true, 'group' => $group, 'exam' => $exam];
}

function rename_group_action(array $admin, string $groupId, string $name): array
{
    $context = editable_exam_group($admin, $groupId);
    if (!$context['ok']) {
        return $context;
    }
    $name = trim($name);
    if ($name === '') {
        return ['ok' => false, 'errors' => ['display_name' => 'Enter a group name.'], 'message' => 'Enter a group name.'];
    }
    if (mb_strlen($name) > 248) {
        return ['ok' => false, 'errors' => ['display_name' => 'Use a group name of 248 characters or fewer.'], 'message' => 'Use a shorter group name.'];
    }
    $examId = (string) $context['exam']['exam_id'];
    try {
        db_tx(static function () use ($admin, $examId, $groupId, $name): void {
            lock_exam_for_change($examId, $admin);
            $locked = db_one('SELECT group_id FROM project_group WHERE group_id = ? AND exam_id = ? FOR UPDATE', [$groupId, $examId]);
            if ($locked === null) {
                throw new RuntimeException('missing-group');
            }
            db_exec('UPDATE project_group SET display_name = ? WHERE group_id = ? AND exam_id = ?', [$name, $groupId, $examId]);
            touch_exam($examId);
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'group_updated',
                'Renamed the group to ' . $name . '.'
            );
        });
    } catch (Throwable $e) {
        if ($e->getMessage() === 'missing-group') {
            return ['ok' => false, 'message' => 'That group was not found.'];
        }
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Group name saved.', 'row' => $groupId];
}

function add_member_action(array $admin, string $groupId, string $studentId): array
{
    $context = editable_exam_group($admin, $groupId);
    if (!$context['ok']) {
        return $context;
    }
    $studentId = trim($studentId);
    if ($studentId === '') {
        return ['ok' => false, 'errors' => ['student_id' => 'Choose a student.'], 'message' => 'Choose a student.'];
    }
    $examId = (string) $context['exam']['exam_id'];
    $student = db_one(
        'SELECT student_id, display_name FROM student_account WHERE student_id = ? AND exam_id = ?',
        [$studentId, $examId]
    );
    if ($student === null) {
        return ['ok' => false, 'message' => 'That student is not in this exam.'];
    }
    try {
        $message = db_tx(static function () use ($admin, $context, $examId, $groupId, $studentId, $student): string {
            lock_exam_for_change($examId, $admin);
            $lockedGroup = db_one('SELECT group_id FROM project_group WHERE group_id = ? AND exam_id = ? FOR UPDATE', [$groupId, $examId]);
            if ($lockedGroup === null) {
                throw new RuntimeException('missing-group');
            }
            $other = db_one(
                'SELECT g.group_id, g.display_name
                 FROM group_member gm
                 JOIN project_group g ON g.group_id = gm.group_id
                 WHERE gm.exam_id = ? AND gm.student_id = ?
                 FOR UPDATE',
                [$examId, $studentId]
            );
            if ($other !== null && (string) $other['group_id'] === $groupId) {
                return $student['display_name'] . ' is already in ' . $context['group']['display_name'] . '.';
            }
            if ($other !== null) {
                $oldId = (string) $other['group_id'];
                $count = (int) db_value('SELECT COUNT(*) FROM group_member WHERE group_id = ?', [$oldId]);
                $seat = db_one('SELECT assignment_id FROM assignment WHERE group_id = ? FOR UPDATE', [$oldId]);
                if ($count <= 1 && $seat !== null) {
                    throw new RuntimeException('seated:' . $other['display_name']);
                }
                $people = group_people_sentence($oldId);
                db_exec('DELETE FROM group_member WHERE group_id = ? AND student_id = ?', [$oldId, $studentId]);
                if ($count <= 1) {
                    audit_write(
                        $examId,
                        null,
                        null,
                        (string) $admin['username'],
                        'group_deleted',
                        'Deleted ' . $other['display_name'] . ' after moving the last member. Members: ' . $people . '.'
                    );
                    db_exec('DELETE FROM project_group WHERE group_id = ? AND exam_id = ?', [$oldId, $examId]);
                } else {
                    audit_write(
                        $examId,
                        null,
                        null,
                        (string) $admin['username'],
                        'group_updated',
                        'Removed ' . $student['display_name'] . ' from ' . $other['display_name'] . '.'
                    );
                }
            }
            db_exec(
                'INSERT INTO group_member (group_id, exam_id, student_id, joined_at) VALUES (?, ?, ?, ?)',
                [$groupId, $examId, $studentId, hk_now()->format('Y-m-d H:i:s')]
            );
            touch_exam($examId);
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'group_updated',
                'Added ' . $student['display_name'] . ' to ' . $context['group']['display_name'] . '.'
            );
            return $student['display_name'] . ' is now in ' . $context['group']['display_name'] . '.';
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        $text = $e->getMessage();
        if ($text === 'missing-group') {
            return ['ok' => false, 'message' => 'That group was not found.'];
        }
        if (str_starts_with($text, 'seated:')) {
            return ['ok' => false, 'message' => 'Clear ' . substr($text, 7) . '\'s time slot before moving the last member.'];
        }
        if (str_contains($text, 'uq_exam_student_group') || str_contains($text, 'Duplicate')) {
            return ['ok' => false, 'message' => $student['display_name'] . ' is already in another group.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => $message, 'row' => $groupId];
}

function remove_member_action(array $admin, string $groupId, string $studentId): array
{
    $context = editable_exam_group($admin, $groupId);
    if (!$context['ok']) {
        return $context;
    }
    $examId = (string) $context['exam']['exam_id'];
    $student = db_one(
        'SELECT sa.display_name
         FROM group_member gm
         JOIN student_account sa ON sa.student_id = gm.student_id AND sa.exam_id = gm.exam_id
         WHERE gm.group_id = ? AND gm.student_id = ?',
        [$groupId, $studentId]
    );
    if ($student === null) {
        return ['ok' => false, 'message' => 'That student is not in this group.'];
    }
    try {
        $message = db_tx(static function () use ($admin, $context, $examId, $groupId, $studentId, $student): string {
            lock_exam_for_change($examId, $admin);
            $lockedGroup = db_one(
                'SELECT group_id FROM project_group WHERE group_id = ? AND exam_id = ? FOR UPDATE',
                [$groupId, $examId]
            );
            if ($lockedGroup === null) {
                throw new RuntimeException('missing-group');
            }
            $still = db_one(
                'SELECT student_id FROM group_member WHERE group_id = ? AND student_id = ? FOR UPDATE',
                [$groupId, $studentId]
            );
            if ($still === null) {
                throw new RuntimeException('not-in-group');
            }
            $seat = db_one('SELECT assignment_id FROM assignment WHERE group_id = ? FOR UPDATE', [$groupId]);
            $count = (int) db_value('SELECT COUNT(*) FROM group_member WHERE group_id = ?', [$groupId]);
            if ($count <= 1) {
                if ($seat !== null) {
                    throw new RuntimeException('seated');
                }
                audit_write(
                    $examId,
                    null,
                    null,
                    (string) $admin['username'],
                    'group_deleted',
                    'Deleted ' . $context['group']['display_name'] . ' after removing the last member. Members: ' . $student['display_name'] . ' (' . $studentId . ').'
                );
                db_exec('DELETE FROM project_group WHERE group_id = ? AND exam_id = ?', [$groupId, $examId]);
                touch_exam($examId);
                return $context['group']['display_name'] . ' was deleted because it had no members left.';
            }
            db_exec('DELETE FROM group_member WHERE group_id = ? AND student_id = ?', [$groupId, $studentId]);
            touch_exam($examId);
            audit_write(
                $examId,
                null,
                null,
                (string) $admin['username'],
                'group_updated',
                'Removed ' . $student['display_name'] . ' from ' . $context['group']['display_name'] . '.'
            );
            return $student['display_name'] . ' was removed from ' . $context['group']['display_name'] . '.';
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        if ($e->getMessage() === 'seated') {
            return ['ok' => false, 'message' => 'Clear this group\'s time slot before removing the last member.'];
        }
        if ($e->getMessage() === 'missing-group') {
            return ['ok' => false, 'message' => 'That group was not found.'];
        }
        if ($e->getMessage() === 'not-in-group') {
            return ['ok' => false, 'message' => 'That student is not in this group.'];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => $message, 'row' => $groupId];
}

function set_student_active_action(array $admin, string $examId, string $studentId, bool $active, string $typed): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    $student = db_one(
        'SELECT student_id, display_name, is_active FROM student_account WHERE student_id = ? AND exam_id = ?',
        [$studentId, $examId]
    );
    if ($student === null) {
        return ['ok' => false, 'message' => 'That student is not in this exam.'];
    }
    if (!$active && $typed !== $studentId) {
        return [
            'ok' => false,
            'errors' => ['confirm_code' => 'Type the student ID to continue.'],
            'message' => 'Type the student ID to continue.',
        ];
    }
    $now = hk_now()->format('Y-m-d H:i:s');
    try {
        $saved = db_tx(static function () use ($admin, $examId, $studentId, $active, $now): ?array {
            lock_exam_for_change($examId, $admin, true);
            $locked = db_one(
            'SELECT student_id, display_name FROM student_account WHERE student_id = ? AND exam_id = ? FOR UPDATE',
            [$studentId, $examId]
        );
        if ($locked === null) {
            return null;
        }
        db_exec(
            'UPDATE student_account SET is_active = ?, updated_at = ? WHERE student_id = ? AND exam_id = ?',
            [$active ? 1 : 0, $now, $studentId, $examId]
        );
        touch_exam($examId);
        audit_write(
            $examId,
            null,
            null,
            (string) $admin['username'],
            $active ? 'account_enabled' : 'account_disabled',
            ($active ? 'Enabled ' : 'Disabled ') . $locked['display_name'] . ' (' . $studentId . ') for this exam.'
        );
            return $locked;
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    if ($saved === null) {
        return ['ok' => false, 'message' => 'That student is not in this exam.'];
    }
    $student = $saved;
    $message = $active
        ? $student['display_name'] . ' can sign in to this exam again.'
        : $student['display_name'] . ' can no longer sign in to this exam.';
    return ['ok' => true, 'message' => $message, 'row' => $studentId];
}
