<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function fcfs_tie_key(string $submissionId, int $seed): string
{
    return hash('sha256', $seed . '|' . $submissionId);
}

function fcfs_plan(array $submissions, array $freeSlotIds, int $seed): array
{
    $free = [];
    foreach ($freeSlotIds as $id) {
        $free[(string) $id] = true;
    }
    $rows = array_values($submissions);
    usort($rows, static function (array $left, array $right) use ($seed): int {
        $time = strcmp((string) $left['submitted_at'], (string) $right['submitted_at']);
        if ($time !== 0) {
            return $time;
        }
        return strcmp(
            fcfs_tie_key((string) $left['submission_id'], $seed),
            fcfs_tie_key((string) $right['submission_id'], $seed)
        );
    });
    $assigned = [];
    $unsatisfied = [];
    $noChoice = [];
    foreach ($rows as $row) {
        $choices = $row['choices'] ?? [];
        usort($choices, static function (array $left, array $right): int {
            return ((int) $left['priority']) <=> ((int) $right['priority']);
        });
        if ($choices === []) {
            $noChoice[] = (string) $row['group_id'];
            continue;
        }
        $placed = false;
        foreach ($choices as $choice) {
            $slotId = (string) $choice['timeslot_id'];
            if (!empty($free[$slotId])) {
                unset($free[$slotId]);
                $assigned[] = [
                    'group_id' => (string) $row['group_id'],
                    'submission_id' => (string) $row['submission_id'],
                    'choice_id' => (string) $choice['choice_id'],
                    'timeslot_id' => $slotId,
                ];
                $placed = true;
                break;
            }
        }
        if (!$placed) {
            $unsatisfied[] = (string) $row['group_id'];
        }
    }
    return [
        'assigned' => $assigned,
        'unsatisfied' => $unsatisfied,
        'no_choice' => $noChoice,
        'seed' => $seed,
    ];
}

function fcfs_load_submissions(string $examId, string $roundId): array
{
    $groups = db_all(
        'SELECT g.group_id
         FROM project_group g
         WHERE g.exam_id = ?
           AND NOT EXISTS (SELECT 1 FROM assignment a WHERE a.group_id = g.group_id)
         ORDER BY g.group_id
         FOR UPDATE',
        [$examId]
    );
    if ($groups === []) {
        return [];
    }
    $ids = array_map(static fn (array $row): string => (string) $row['group_id'], $groups);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $submissions = db_all(
        'SELECT submission_id, group_id, submitted_at
         FROM preference_submission
         WHERE round_id = ? AND status = "current" AND group_id IN (' . $placeholders . ')
         ORDER BY submission_id
         FOR UPDATE',
        array_merge([$roundId], $ids)
    );
    $byId = [];
    foreach ($submissions as $submission) {
        $byId[(string) $submission['submission_id']] = [
            'submission_id' => (string) $submission['submission_id'],
            'group_id' => (string) $submission['group_id'],
            'submitted_at' => (string) $submission['submitted_at'],
            'choices' => [],
        ];
    }
    if ($byId !== []) {
        $submissionIds = array_keys($byId);
        $choicePlaceholders = implode(',', array_fill(0, count($submissionIds), '?'));
        $choices = db_all(
            'SELECT submission_id, choice_id, timeslot_id, priority
             FROM preference_choice
             WHERE submission_id IN (' . $choicePlaceholders . ')
             ORDER BY priority ASC',
            $submissionIds
        );
        foreach ($choices as $choice) {
            $byId[(string) $choice['submission_id']]['choices'][] = [
                'choice_id' => (string) $choice['choice_id'],
                'timeslot_id' => (string) $choice['timeslot_id'],
                'priority' => (int) $choice['priority'],
            ];
        }
    }
    $loaded = array_values($byId);
    $haveList = [];
    foreach ($loaded as $row) {
        $haveList[$row['group_id']] = true;
    }
    foreach ($ids as $groupId) {
        if (!isset($haveList[$groupId])) {
            $loaded[] = [
                'submission_id' => $groupId,
                'group_id' => $groupId,
                'submitted_at' => '9999-12-31 23:59:59',
                'choices' => [],
            ];
        }
    }
    return $loaded;
}

function fcfs_store_closed(string $roundId, string $startAt, string $now, string $status): string
{
    if (!in_array($status, ['closed', 'matched'], true)) {
        throw new InvalidArgumentException('Round status is not a closing status.');
    }
    // The table requires closed_at >= start_at. A round opened before its scheduled start can be closed earlier than that start.
    if ($now < $startAt) {
        db_exec(
            'UPDATE exam_round SET status = ?, start_at = ?, closed_at = ? WHERE round_id = ?',
            [$status, $now, $now, $roundId]
        );
        return $now;
    }
    db_exec(
        'UPDATE exam_round SET status = ?, closed_at = ? WHERE round_id = ?',
        [$status, $now, $roundId]
    );
    return $startAt;
}

function fcfs_write_run(array $round, array $exam, ?string $actor, bool $close, ?string $existingRunId = null): array
{
    $roundId = (string) $round['round_id'];
    $examId = (string) $exam['exam_id'];
    $now = hk_now()->format('Y-m-d H:i:s');
    $mail = [];
    $ownedRun = null;
    if ($existingRunId !== null && $existingRunId !== '') {
        $owned = db_one(
            'SELECT run_id, completed_at FROM match_run WHERE run_id = ? AND round_id = ? FOR UPDATE',
            [$existingRunId, $roundId]
        );
        if ($owned === null || $owned['completed_at'] !== null) {
            return [
                'ok' => true,
                'mail' => [],
                'message' => 'This run is already finished.',
                'assigned' => 0,
                'round_id' => $roundId,
                'exam_id' => $examId,
                'finish_after_mail' => false,
            ];
        }
        $ownedRun = $existingRunId;
    }
    $completeOwned = static function () use ($ownedRun, $roundId, $now): void {
        if ($ownedRun === null) {
            return;
        }
        db_exec(
            'UPDATE match_run SET completed_at = ? WHERE run_id = ? AND round_id = ? AND completed_at IS NULL',
            [$now, $ownedRun, $roundId]
        );
    };
    if (($exam['status'] ?? '') === 'completed') {
        $completeOwned();
        return ['ok' => false, 'mail' => [], 'message' => 'This exam is completed.', 'assigned' => 0, 'finish_after_mail' => false];
    }
    // A second automatic close must not insert another match_run. Manual Run now passes $close false and may still assign whoever is left.
    if ($close && !in_array((string) $round['status'], ['pending', 'open'], true)) {
        $completeOwned();
        return [
            'ok' => true,
            'mail' => [],
            'message' => 'This round is already closed.',
            'assigned' => 0,
            'round_id' => $roundId,
            'exam_id' => $examId,
            'finish_after_mail' => false,
        ];
    }
    if ($close && in_array((string) $round['status'], ['pending', 'open'], true)) {
        $round['start_at'] = fcfs_store_closed($roundId, (string) $round['start_at'], $now, 'closed');
        $round['closed_at'] = $now;
        audit_write(
            $examId,
            $roundId,
            null,
            $actor,
            'round_closed',
            'Round ' . $round['round_index'] . ' closed.'
        );
        $round['status'] = 'closed';
    }
    if ((string) $exam['acceptance_mode'] !== 'fcfs') {
        $completeOwned();
        if ($close) {
            return ['ok' => true, 'mail' => [], 'message' => 'Round closed. Later acceptance is not available yet, so no time slots were assigned.', 'assigned' => 0, 'finish_after_mail' => false];
        }
        return ['ok' => false, 'mail' => [], 'message' => 'Later acceptance is not available yet.', 'assigned' => 0, 'finish_after_mail' => false];
    }
    $submissions = fcfs_load_submissions($examId, $roundId);
    $slotRows = db_all(
        'SELECT timeslot_id, status FROM exam_timeslot WHERE exam_id = ? ORDER BY timeslot_id FOR UPDATE',
        [$examId]
    );
    $free = [];
    foreach ($slotRows as $slot) {
        if ((string) $slot['status'] === 'available') {
            $free[] = (string) $slot['timeslot_id'];
        }
    }
    $waiting = 0;
    foreach ($submissions as $submission) {
        if ($submission['choices'] === [] && str_starts_with((string) $submission['submitted_at'], '9999')) {
            $waiting++;
        }
    }
    $withLists = array_values(array_filter(
        $submissions,
        static fn (array $row): bool => $row['choices'] !== [] || !str_starts_with((string) $row['submitted_at'], '9999')
    ));
    if ($withLists === [] && !$close) {
        $completeOwned();
        return ['ok' => true, 'mail' => [], 'message' => 'No list is waiting to be assigned.', 'assigned' => 0, 'round_id' => $roundId, 'exam_id' => $examId, 'finish_after_mail' => false];
    }
    $seed = random_seed();
    $plan = fcfs_plan($withLists, $free, $seed);
    $finishAfterMail = false;
    if ($ownedRun !== null) {
        // Leave completed_at empty until result mail finishes, so a second click cannot start another run.
        db_exec(
            'UPDATE match_run SET random_seed = ? WHERE run_id = ? AND round_id = ?',
            [$seed, $ownedRun, $roundId]
        );
        $runId = $ownedRun;
        $finishAfterMail = true;
    } else {
        $runId = uuid_v7();
        db_exec(
            'INSERT INTO match_run (run_id, round_id, algorithm, random_seed, started_at, completed_at)
             VALUES (?, ?, "fcfs", ?, ?, ?)',
            [$runId, $roundId, $seed, $now, $now]
        );
    }
    foreach ($plan['assigned'] as $item) {
        db_exec(
            'INSERT INTO assignment
                (assignment_id, round_id, group_id, timeslot_id, selected_choice_id, run_id, source, accepted_at, assigned_by_admin_username)
             VALUES (?, ?, ?, ?, ?, ?, "fcfs", ?, NULL)',
            [uuid_v7(), $roundId, $item['group_id'], $item['timeslot_id'], $item['choice_id'], $runId, $now]
        );
        db_exec('UPDATE exam_timeslot SET status = "occupied" WHERE timeslot_id = ?', [$item['timeslot_id']]);
        $mail[] = [
            'exam_id' => $examId,
            'group_id' => $item['group_id'],
            'timeslot_id' => $item['timeslot_id'],
            'actor' => $actor,
        ];
    }
    $stillWaiting = (int) db_value(
        'SELECT COUNT(*) FROM project_group g
         LEFT JOIN assignment a ON a.group_id = g.group_id
         WHERE g.exam_id = ? AND a.assignment_id IS NULL',
        [$examId]
    );
    $groupCount = (int) db_value('SELECT COUNT(*) FROM project_group WHERE exam_id = ?', [$examId]);
    if ($stillWaiting === 0 && $groupCount > 0) {
        if (($round['closed_at'] ?? null) === null || $round['closed_at'] === '') {
            $round['start_at'] = fcfs_store_closed($roundId, (string) $round['start_at'], $now, 'matched');
            $round['closed_at'] = $now;
        } else {
            db_exec('UPDATE exam_round SET status = "matched" WHERE round_id = ?', [$roundId]);
        }
    }
    touch_exam($examId);
    audit_write(
        $examId,
        $roundId,
        $runId,
        $actor,
        'fcfs_ran',
        'Assigned ' . count($plan['assigned']) . ' groups in submission order. '
            . count($plan['unsatisfied']) . ' groups could not be given a time slot on their list. '
            . $waiting . ' groups had no list.'
    );
    $message = 'Assigned ' . count($plan['assigned']) . ' groups. ' . count($plan['unsatisfied']) . ' groups could not be given a time slot.';
    if ($waiting > 0) {
        $message .= ' ' . $waiting . ' groups had no list.';
    }
    return [
        'ok' => true,
        'mail' => $mail,
        'message' => $message,
        'assigned' => count($plan['assigned']),
        'round_id' => $roundId,
        'exam_id' => $examId,
        'run_id' => $runId,
        'finish_after_mail' => $finishAfterMail,
    ];
}

function fcfs_execute(string $roundId, ?string $actor, bool $close): array
{
    $peek = db_one('SELECT exam_id FROM exam_round WHERE round_id = ?', [$roundId]);
    if ($peek === null) {
        return ['ok' => false, 'mail' => [], 'message' => 'That round was not found.', 'assigned' => 0];
    }
    try {
        return db_mutex('exam-mail:' . $peek['exam_id'], static function () use ($roundId, $actor, $close): array {
            $result = db_tx(static function () use ($roundId, $actor, $close): array {
                $fresh = db_one('SELECT exam_id FROM exam_round WHERE round_id = ?', [$roundId]);
                if ($fresh === null) {
                    return ['ok' => false, 'mail' => [], 'message' => 'That round was not found.', 'assigned' => 0];
                }
                $exam = lock_exam((string) $fresh['exam_id']);
                if ($exam === null) {
                    return ['ok' => false, 'mail' => [], 'message' => 'That exam is not available.', 'assigned' => 0];
                }
                lock_exam_work_rows((string) $exam['exam_id']);
                if ($actor !== null && $actor !== '') {
                    $grant = db_one(
                        'SELECT admin_username FROM exam_admin WHERE exam_id = ? AND admin_username = ?',
                        [(string) $exam['exam_id'], $actor]
                    );
                    if ($grant === null) {
                        return ['ok' => false, 'mail' => [], 'message' => 'You can no longer manage this exam.', 'assigned' => 0];
                    }
                }
                $round = db_one('SELECT * FROM exam_round WHERE round_id = ? FOR UPDATE', [$roundId]);
                if ($round === null) {
                    return ['ok' => false, 'mail' => [], 'message' => 'That round was not found.', 'assigned' => 0];
                }
                return fcfs_write_run($round, $exam, $actor, $close);
            });
            if (!empty($result['mail']) && function_exists('notify_result_batch')) {
                $sent = notify_result_batch($result['mail']);
                if (($sent['failed'] ?? 0) > 0) {
                    $result['message'] .= ' ' . (int) $sent['failed'] . ' result emails could not be sent.';
                }
            }
            return $result;
        });
    } catch (Throwable $error) {
        $lockedOut = exam_lock_failure($error);
        if ($lockedOut !== null) {
            return ['ok' => false, 'mail' => [], 'message' => $lockedOut, 'assigned' => 0];
        }
        throw $error;
    }
}
