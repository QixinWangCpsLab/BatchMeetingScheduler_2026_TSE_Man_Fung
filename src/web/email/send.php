<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function students_without_delivery(string $examId): array
{
    return db_all(
        'SELECT s.student_id, s.display_name, s.email
         FROM student_account s
         WHERE s.exam_id = ?
           AND NOT EXISTS (
                SELECT 1 FROM credential_delivery d
                WHERE d.exam_id = s.exam_id
                  AND d.student_id = s.student_id
                  AND d.status IN ("sent", "downloaded")
           )
         ORDER BY s.display_name ASC, s.student_id ASC',
        [$examId]
    );
}

function student_has_delivery(string $examId, string $studentId): bool
{
    return (int) db_value(
        'SELECT COUNT(*) FROM credential_delivery
         WHERE exam_id = ? AND student_id = ? AND status IN ("sent", "downloaded", "failed", "pending")',
        [$examId, $studentId]
    ) > 0;
}

function issue_email_credential(array $exam, array $student, string $adminUsername, bool $again): array
{
    if (!mail_is_configured()) {
        return ['ok' => false, 'message' => 'Email is not configured. Download the spreadsheet instead.'];
    }
    $password = generate_student_password();
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $now = hk_now()->format('Y-m-d H:i:s');
    $deliveryId = uuid_v7();
    db_tx(static function () use ($exam, $student, $adminUsername, $hash, $now, $deliveryId): void {
        db_exec(
            'UPDATE student_account SET password_hash = ?, updated_at = ? WHERE student_id = ? AND exam_id = ?',
            [$hash, $now, $student['student_id'], $exam['exam_id']]
        );
        db_exec(
            'INSERT INTO credential_delivery
                (delivery_id, student_id, exam_id, requested_by_admin_username, status, requested_at)
             VALUES (?, ?, ?, ?, "pending", ?)',
            [$deliveryId, $student['student_id'], $exam['exam_id'], $adminUsername, $now]
        );
    });
    $error = send_entry_mail(
        (string) $student['email'],
        (string) $student['display_name'],
        'Your entry code for ' . $exam['title'],
        get_email_plain($exam, (string) $student['student_id'], $password),
        get_email_html($exam, (string) $student['student_id'], $password)
    );
    $finished = hk_now()->format('Y-m-d H:i:s');
    if ($error === null) {
        db_exec(
            'UPDATE credential_delivery SET status = "sent", completed_at = ?, error_message = NULL WHERE delivery_id = ?',
            [$finished, $deliveryId]
        );
        audit_write(
            (string) $exam['exam_id'],
            null,
            null,
            $adminUsername,
            $again ? 'credential_resent' : 'credential_sent',
            ($again ? 'Sent a new entry password to ' : 'Sent an entry code to ')
                . $student['display_name'] . ' (' . $student['student_id'] . ').'
        );
        return ['ok' => true, 'status' => 'sent'];
    }
    db_exec(
        'UPDATE credential_delivery SET status = "failed", completed_at = ?, error_message = ? WHERE delivery_id = ?',
        [$finished, $error, $deliveryId]
    );
    audit_write(
        (string) $exam['exam_id'],
        null,
        null,
        $adminUsername,
        $again ? 'credential_resent' : 'credential_sent',
        'Could not email ' . $student['display_name'] . ' (' . $student['student_id'] . ').'
    );
    return ['ok' => false, 'status' => 'failed', 'message' => 'The email could not be sent.'];
}

function send_entry_batch(array $exam, array $students, string $adminUsername, bool $again): array
{
    $sent = 0;
    $failed = 0;
    foreach ($students as $student) {
        $result = issue_email_credential($exam, $student, $adminUsername, $again || student_has_delivery((string) $exam['exam_id'], (string) $student['student_id']));
        if (($result['status'] ?? '') === 'sent') {
            $sent++;
        } else {
            $failed++;
            if (!mail_is_configured()) {
                return ['ok' => false, 'sent' => $sent, 'failed' => $failed, 'message' => 'Email is not configured. Download the spreadsheet instead.'];
            }
        }
    }
    return ['ok' => $failed === 0, 'sent' => $sent, 'failed' => $failed];
}
