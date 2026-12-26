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
                  AND d.email_type = "entry"
                  AND d.status = "sent"
           )
         ORDER BY s.display_name ASC, s.student_id ASC',
        [$examId]
    );
}

function student_has_delivery(string $examId, string $studentId): bool
{
    return (int) db_value(
        'SELECT COUNT(*) FROM credential_delivery
         WHERE exam_id = ? AND student_id = ? AND email_type = "entry"
           AND status IN ("sent", "resent", "failed", "pending")',
        [$examId, $studentId]
    ) > 0;
}

function issue_email_credential(array $exam, array $student, string $adminUsername, bool $again, ?string $failedDeliveryId = null): array
{
    if (!mail_is_configured()) {
        return ['ok' => false, 'message' => 'Email is not configured.'];
    }
    // Captured before the wait, so a send that finished while this request was queued is not done again.
    $decidedAt = hk_now()->format('Y-m-d H:i:s');
    try {
        return db_mutex(
            'student:' . $exam['exam_id'] . ':' . $student['student_id'],
            static function () use ($exam, $student, $adminUsername, $again, $decidedAt, $failedDeliveryId): array {
                $claimId = $failedDeliveryId ?? '';
                $latest = db_one(
                    'SELECT delivery_id, status, requested_at
                     FROM credential_delivery
                     WHERE exam_id = ? AND student_id = ? AND email_type = "entry"
                     ORDER BY requested_at DESC, delivery_id DESC
                     LIMIT 1',
                    [(string) $exam['exam_id'], (string) $student['student_id']]
                );
                if ($latest !== null
                    && (string) $latest['delivery_id'] !== $claimId
                    && (string) $latest['requested_at'] >= $decidedAt
                ) {
                    if ((string) $latest['status'] === 'sent') {
                        return ['ok' => true, 'status' => 'skipped', 'message' => 'A new entry password was just sent.', 'attempted' => false];
                    }
                    return ['ok' => false, 'status' => 'skipped', 'message' => 'A send for this student just finished. Reload and try again.', 'attempted' => false];
                }
                if ($claimId !== '') {
                    $claimed = db_exec(
                        'UPDATE credential_delivery SET status = "resent"
                         WHERE delivery_id = ? AND exam_id = ? AND student_id = ? AND email_type = "entry" AND status = "failed"',
                        [$claimId, (string) $exam['exam_id'], (string) $student['student_id']]
                    );
                    if ($claimed < 1) {
                        return ['ok' => false, 'status' => 'skipped', 'message' => 'Only a failed email can be retried.', 'attempted' => false];
                    }
                }
                $password = generate_student_password();
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $begun = begin_student_delivery('entry', (string) $student['student_id'], (string) $exam['exam_id'], $adminUsername, $hash);
                if (empty($begun['ok'])) {
                    return $begun + ['status' => $begun['status'] ?? 'failed'];
                }
                $deliveryId = (string) $begun['delivery_id'];
                $error = send_entry_mail(
                    (string) $student['email'],
                    (string) $student['display_name'],
                    'Your entry code for ' . $exam['title'],
                    \EmailTemplate\Entry\get_email_plain($exam, (string) $student['student_id'], $password),
                    \EmailTemplate\Entry\get_email_html($exam, (string) $student['student_id'], $password)
                );
                if ($error === null) {
                    complete_delivery($deliveryId, null);
                    audit_write(
                        (string) $exam['exam_id'],
                        null,
                        null,
                        $adminUsername,
                        $again ? 'credential_resent' : 'credential_sent',
                        ($again ? 'Sent a new entry password to ' : 'Sent an entry code to ')
                            . $student['display_name'] . ' (' . $student['student_id'] . ').'
                    );
                    return ['ok' => true, 'status' => 'sent', 'attempted' => true];
                }
                complete_delivery($deliveryId, $error);
                audit_write(
                    (string) $exam['exam_id'],
                    null,
                    null,
                    $adminUsername,
                    $again ? 'credential_resent' : 'credential_sent',
                    'Could not email ' . $student['display_name'] . ' (' . $student['student_id'] . ').'
                );
                return ['ok' => false, 'status' => 'failed', 'message' => 'The email could not be sent.', 'attempted' => true];
            }
        );
    } catch (Throwable $error) {
        $lockedOut = exam_lock_failure($error);
        if ($lockedOut !== null) {
            return ['ok' => false, 'status' => 'failed', 'message' => $lockedOut, 'attempted' => false];
        }
        throw $error;
    }
}

function send_entry_batch(array $exam, array $students, string $adminUsername, bool $again): array
{
    $sent = 0;
    $failed = 0;
    foreach ($students as $student) {
        $result = issue_email_credential($exam, $student, $adminUsername, $again || student_has_delivery((string) $exam['exam_id'], (string) $student['student_id']));
        $status = (string) ($result['status'] ?? '');
        if ($status === 'sent' || ($status === 'skipped' && !empty($result['ok']))) {
            $sent++;
        } else {
            $failed++;
            if (!mail_is_configured()) {
                return ['ok' => false, 'sent' => $sent, 'failed' => $failed, 'message' => 'Email is not configured.'];
            }
        }
    }
    return ['ok' => $failed === 0, 'sent' => $sent, 'failed' => $failed];
}
