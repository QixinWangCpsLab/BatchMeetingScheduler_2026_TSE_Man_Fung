<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function save_email_message_action(array $admin, string $examId, string $raw): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        return ['ok' => false, 'message' => 'That exam is not available.'];
    }
    $message = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if (mb_strlen($message) > 4000) {
        return [
            'ok' => false,
            'errors' => ['email_message' => 'Use 4000 characters or fewer.'],
            'message' => 'Check the highlighted fields.',
        ];
    }
    try {
        db_tx(static function () use ($admin, $examId, $message): void {
            $locked = lock_exam_for_change($examId, $admin, true);
            $previous = trim(str_replace(["\r\n", "\r"], "\n", (string) ($locked['email_message'] ?? '')));
            if ($message === $previous) {
                return;
            }
            db_exec(
                'UPDATE exam SET email_message = ?, updated_at = ? WHERE exam_id = ?',
                [$message, hk_now()->format('Y-m-d H:i:s'), $examId]
            );
            audit_write($examId, null, null, (string) $admin['username'], 'exam_updated', 'Updated the message included in entry emails.');
        });
    } catch (Throwable $e) {
        $lockedOut = exam_lock_failure($e);
        if ($lockedOut !== null) {
            return ['ok' => false, 'message' => $lockedOut];
        }
        throw $e;
    }
    return ['ok' => true, 'message' => 'Message saved.', 'email_message' => $message];
}
