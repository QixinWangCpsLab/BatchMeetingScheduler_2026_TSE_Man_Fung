<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/template/result.php';
require_once __DIR__ . '/template/time_change.php';
require_once __DIR__ . '/template/admin_account.php';

function mark_delivery_resent(string $deliveryId): void
{
    db_exec(
        'UPDATE credential_delivery SET status = "resent" WHERE delivery_id = ? AND status = "failed"',
        [$deliveryId]
    );
}

function complete_delivery(string $deliveryId, ?string $error): void
{
    $finished = hk_now()->format('Y-m-d H:i:s');
    if ($error === null) {
        db_exec(
            'UPDATE credential_delivery SET status = "sent", completed_at = ?, error_message = NULL WHERE delivery_id = ? AND status = "pending"',
            [$finished, $deliveryId]
        );
        return;
    }
    db_exec(
        'UPDATE credential_delivery SET status = "failed", completed_at = ?, error_message = ? WHERE delivery_id = ? AND status = "pending"',
        [$finished, mb_substr($error, 0, 1000), $deliveryId]
    );
}

function begin_student_delivery(
    string $emailType,
    string $studentId,
    string $examId,
    ?string $actor,
    ?string $passwordHash
): array {
    return db_tx(static function () use ($emailType, $studentId, $examId, $actor, $passwordHash): array {
        $student = db_one(
            'SELECT student_id FROM student_account WHERE student_id = ? AND exam_id = ? FOR UPDATE',
            [$studentId, $examId]
        );
        if ($student === null) {
            return ['ok' => false, 'message' => 'That student was not found.'];
        }
        $pending = db_one(
            'SELECT delivery_id, requested_at
             FROM credential_delivery
             WHERE student_id = ? AND exam_id = ? AND email_type = ? AND status = "pending"
             ORDER BY requested_at DESC
             LIMIT 1
             FOR UPDATE',
            [$studentId, $examId, $emailType]
        );
        $now = hk_now();
        if ($pending !== null) {
            $requested = hk_parse((string) $pending['requested_at']);
            if ($requested !== null && $requested > $now->modify('-60 seconds')) {
                return ['ok' => false, 'status' => 'pending', 'message' => 'A send for this student is already in progress.'];
            }
            db_exec(
                'UPDATE credential_delivery SET status = "failed", completed_at = ?, error_message = ? WHERE delivery_id = ? AND status = "pending"',
                [$now->format('Y-m-d H:i:s'), 'The previous send did not finish.', $pending['delivery_id']]
            );
        }
        if ($passwordHash !== null) {
            db_exec(
                'UPDATE student_account SET password_hash = ?, updated_at = ? WHERE student_id = ? AND exam_id = ?',
                [$passwordHash, $now->format('Y-m-d H:i:s'), $studentId, $examId]
            );
        }
        $deliveryId = uuid_v7();
        db_exec(
            'INSERT INTO credential_delivery
                (delivery_id, email_type, student_id, exam_id, recipient_admin_username, requested_by_admin_username, status, requested_at)
             VALUES (?, ?, ?, ?, NULL, ?, "pending", ?)',
            [$deliveryId, $emailType, $studentId, $examId, $actor, $now->format('Y-m-d H:i:s')]
        );
        return ['ok' => true, 'delivery_id' => $deliveryId];
    });
}

function deliver_student_message(
    string $emailType,
    array $exam,
    array $student,
    ?string $actor,
    string $subject,
    string $plain,
    string $html,
    ?string $passwordHash
): array {
    $begun = begin_student_delivery($emailType, (string) $student['student_id'], (string) $exam['exam_id'], $actor, $passwordHash);
    if (empty($begun['ok'])) {
        return $begun + ['status' => $begun['status'] ?? 'failed'];
    }
    $error = mail_is_configured()
        ? send_entry_mail((string) $student['email'], (string) $student['display_name'], $subject, $plain, $html)
        : 'Email is not configured.';
    complete_delivery((string) $begun['delivery_id'], $error);
    if ($error !== null) {
        return ['ok' => false, 'status' => 'failed', 'message' => 'The email could not be sent.'];
    }
    return ['ok' => true, 'status' => 'sent'];
}

function group_mail_students(string $groupId): array
{
    return db_all(
        'SELECT sa.student_id, sa.display_name, sa.email, sa.exam_id
         FROM group_member gm
         JOIN student_account sa ON sa.student_id = gm.student_id AND sa.exam_id = gm.exam_id
         WHERE gm.group_id = ?
         ORDER BY sa.display_name ASC, sa.student_id ASC',
        [$groupId]
    );
}

function slot_mail_label(string $examId, string $timeslotId): string
{
    $slot = db_one('SELECT start_at, end_at FROM exam_timeslot WHERE timeslot_id = ?', [$timeslotId]);
    if ($slot === null) {
        return 'a time slot';
    }
    $face = slot_face(slot_faces($examId), $timeslotId);
    return range_face((string) $slot['start_at'], (string) $slot['end_at'], $face);
}

function group_still_in_slot(string $groupId, string $timeslotId): bool
{
    $seat = db_one('SELECT timeslot_id FROM assignment WHERE group_id = ?', [$groupId]);
    return $seat !== null && (string) $seat['timeslot_id'] === $timeslotId;
}

function notify_result(array $exam, string $groupId, string $timeslotId, ?string $actor): array
{
    if (!group_still_in_slot($groupId, $timeslotId)) {
        return ['sent' => 0, 'failed' => 0];
    }
    $group = db_one('SELECT display_name FROM project_group WHERE group_id = ?', [$groupId]);
    $name = (string) ($group['display_name'] ?? 'Your group');
    $when = slot_mail_label((string) $exam['exam_id'], $timeslotId);
    $sent = 0;
    $failed = 0;
    foreach (group_mail_students($groupId) as $student) {
        $result = deliver_student_message(
            'result',
            $exam,
            $student,
            $actor,
            'Your time slot for ' . $exam['title'],
            \EmailTemplate\Result\get_email_plain($exam, (string) $student['display_name'], $name, $when),
            \EmailTemplate\Result\get_email_html($exam, (string) $student['display_name'], $name, $when),
            null
        );
        if (($result['status'] ?? '') === 'sent') {
            $sent++;
        } else {
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed];
}

function notify_result_batch(array $items): array
{
    $sent = 0;
    $failed = 0;
    foreach ($items as $item) {
        $exam = db_one('SELECT * FROM exam WHERE exam_id = ?', [$item['exam_id']]);
        if ($exam === null) {
            continue;
        }
        $part = notify_result($exam, (string) $item['group_id'], (string) $item['timeslot_id'], $item['actor'] ?? null);
        $sent += $part['sent'];
        $failed += $part['failed'];
    }
    return ['sent' => $sent, 'failed' => $failed];
}

function notify_time_change(array $exam, string $groupId, string $before, string $timeslotId, string $actor): array
{
    if (!group_still_in_slot($groupId, $timeslotId)) {
        return ['sent' => 0, 'failed' => 0];
    }
    $group = db_one('SELECT display_name FROM project_group WHERE group_id = ?', [$groupId]);
    $name = (string) ($group['display_name'] ?? 'Your group');
    $after = slot_mail_label((string) $exam['exam_id'], $timeslotId);
    $sent = 0;
    $failed = 0;
    foreach (group_mail_students($groupId) as $student) {
        $result = deliver_student_message(
            'time_change',
            $exam,
            $student,
            $actor,
            'Your time slot changed for ' . $exam['title'],
            \EmailTemplate\TimeChange\get_email_plain($exam, (string) $student['display_name'], $name, $before, $after),
            \EmailTemplate\TimeChange\get_email_html($exam, (string) $student['display_name'], $name, $before, $after),
            null
        );
        if (($result['status'] ?? '') === 'sent') {
            $sent++;
        } else {
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed];
}

function mail_outcome_sentence(array $part): string
{
    if (($part['failed'] ?? 0) > 0 && ($part['sent'] ?? 0) === 0) {
        return ' The email could not be sent.';
    }
    if (($part['failed'] ?? 0) > 0) {
        return ' Some emails could not be sent.';
    }
    if (($part['sent'] ?? 0) > 0) {
        return ' The students were emailed.';
    }
    return '';
}

function send_admin_account_mail(string $requestedBy, array $account, string $password): array
{
    // Caller must already hold admin:{username} across the password write and this send.
    return db_mutex('admin:' . $account['username'], static function () use ($requestedBy, $account, $password): array {
        $now = hk_now()->format('Y-m-d H:i:s');
        $deliveryId = uuid_v7();
        db_exec(
            'INSERT INTO credential_delivery
                (delivery_id, email_type, student_id, exam_id, recipient_admin_username, requested_by_admin_username, status, requested_at)
             VALUES (?, "admin_account", NULL, NULL, ?, ?, "pending", ?)',
            [$deliveryId, $account['username'], $requestedBy, $now]
        );
        $error = mail_is_configured()
            ? send_entry_mail(
                (string) $account['email'],
                (string) $account['display_name'],
                'Your admin account for Batch Meeting Scheduler',
                \EmailTemplate\AdminAccount\get_email_plain(
                    (string) $account['display_name'],
                    (string) $account['username'],
                    role_label((string) $account['role']),
                    $password
                ),
                \EmailTemplate\AdminAccount\get_email_html(
                    (string) $account['display_name'],
                    (string) $account['username'],
                    role_label((string) $account['role']),
                    $password
                )
            )
            : 'Email is not configured.';
        complete_delivery($deliveryId, $error);
        if ($error !== null) {
            return ['ok' => false, 'status' => 'failed', 'message' => 'The account was saved, but the password email could not be sent. Resend it from Password emails.'];
        }
        return ['ok' => true, 'status' => 'sent', 'message' => 'A password email was sent to ' . $account['email'] . '.'];
    });
}
