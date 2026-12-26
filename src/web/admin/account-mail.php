<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/bootstrap.php';

try {
    $admin = require_admin_page();
    if (($admin['role'] ?? '') !== 'prof') {
        if (wants_json()) {
            json_out(['ok' => false, 'message' => 'Only a professor can manage admin accounts.'], 403);
        }
        flash('Only a professor can manage admin accounts.', 'danger');
        redirect_to('admin/index.php');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_post_csrf();
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'resend') {
            $username = post_str('username');
            $row = db_one('SELECT username, email, display_name, role FROM admin_user WHERE username = ?', [$username]);
            if ($row === null) {
                respond(['ok' => false, 'message' => 'That account was not found.']);
            }
            $password = generate_student_password();
            $deliveryId = post_str('delivery_id');
            $decidedAt = hk_now()->format('Y-m-d H:i:s');
            try {
                $mail = db_mutex('admin:' . $username, static function () use ($admin, $username, $row, $password, $deliveryId, $decidedAt): array {
                    $latest = db_one(
                        'SELECT delivery_id, status, requested_at
                         FROM credential_delivery
                         WHERE recipient_admin_username = ? AND email_type = "admin_account"
                         ORDER BY requested_at DESC, delivery_id DESC
                         LIMIT 1',
                        [$username]
                    );
                    if ($latest !== null
                        && (string) $latest['delivery_id'] !== $deliveryId
                        && (string) $latest['requested_at'] >= $decidedAt
                    ) {
                        if ((string) $latest['status'] === 'sent') {
                            return ['ok' => true, 'status' => 'sent', 'message' => 'A password email was just sent to ' . $row['email'] . '.'];
                        }
                        return ['ok' => false, 'status' => 'failed', 'message' => 'A send for this account just finished. Reload and try again.'];
                    }
                    $now = hk_now()->format('Y-m-d H:i:s');
                    db_tx(static function () use ($username, $password, $now, $deliveryId): void {
                        $locked = db_one('SELECT username FROM admin_user WHERE username = ? FOR UPDATE', [$username]);
                        if ($locked === null) {
                            throw new RuntimeException('missing-admin');
                        }
                        if ($deliveryId !== '') {
                            $owned = db_one(
                                'SELECT status FROM credential_delivery
                                 WHERE delivery_id = ? AND recipient_admin_username = ? AND email_type = "admin_account"
                                 FOR UPDATE',
                                [$deliveryId, $username]
                            );
                            if ($owned === null) {
                                throw new RuntimeException('missing-delivery');
                            }
                            if ((string) $owned['status'] === 'resent') {
                                throw new RuntimeException('already-resent');
                            }
                            if ((string) $owned['status'] === 'failed') {
                                db_exec(
                                    'UPDATE credential_delivery SET status = "resent"
                                     WHERE delivery_id = ? AND recipient_admin_username = ? AND email_type = "admin_account" AND status = "failed"',
                                    [$deliveryId, $username]
                                );
                            }
                        }
                        db_exec(
                            'UPDATE admin_user SET password_hash = ?, updated_at = ? WHERE username = ?',
                            [password_hash($password, PASSWORD_DEFAULT), $now, $username]
                        );
                    });
                    audit_write(null, null, null, (string) $admin['username'], 'password_resent', 'Resent the password email for ' . $username . '.');
                    return send_admin_account_mail((string) $admin['username'], $row, $password);
                });
            } catch (Throwable $e) {
                if ($e->getMessage() === 'missing-admin') {
                    respond(['ok' => false, 'message' => 'That account was not found.']);
                }
                if ($e->getMessage() === 'missing-delivery') {
                    respond(['ok' => false, 'message' => 'That email was not found.']);
                }
                if ($e->getMessage() === 'already-resent') {
                    respond(['ok' => false, 'message' => 'That email was already resent.']);
                }
                $lockedOut = exam_lock_failure($e);
                if ($lockedOut !== null) {
                    respond(['ok' => false, 'message' => $lockedOut]);
                }
                throw $e;
            }
            respond([
                'ok' => !empty($mail['ok']),
                'message' => (string) $mail['message'],
                'redirect' => 'admin/account-mail.php',
            ]);
        }
        respond(['ok' => false, 'message' => 'That action is not available.']);
    }

    $rows = db_all(
        'SELECT d.delivery_id, d.status, d.requested_at, d.completed_at, d.error_message, d.recipient_admin_username,
                u.display_name, u.email, r.display_name AS requester_name
         FROM credential_delivery d
         JOIN admin_user u ON u.username = d.recipient_admin_username
         LEFT JOIN admin_user r ON r.username = d.requested_by_admin_username
         WHERE d.email_type = "admin_account"
         ORDER BY d.requested_at DESC, d.delivery_id DESC'
    );
    $body = '<p>Each resend creates a new password and a new row. A failed row becomes Resent and no longer has a button. The password is not shown on this page.</p>';
    if ($rows === []) {
        $body .= empty_state('No admin password email has been sent yet.', 'New admin', app_url('admin/admins.php'));
    } else {
        $body .= '<table id="account-mail-table" data-client-table data-sort-name="when" data-sort-order="desc">';
        $body .= '<thead><tr><th data-field="when" data-sortable="true">Time</th><th data-field="name" data-sortable="true">Account</th><th data-field="email" data-sortable="true">Email</th><th data-field="status" data-sortable="true">Status</th><th data-field="by" data-sortable="true">Requested by</th><th>Action</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr>';
            $body .= '<td>' . e(hk_full((string) $row['requested_at'])) . '</td>';
            $body .= '<td>' . e($row['display_name']) . ' (' . e($row['recipient_admin_username']) . ')</td>';
            $body .= '<td>' . e($row['email']) . '</td>';
            $body .= '<td>' . delivery_badge((string) $row['status']) . '</td>';
            $body .= '<td>' . e($row['requester_name'] ?: '—') . '</td>';
            $body .= '<td>';
            if ((string) $row['status'] !== 'resent') {
                $body .= '<button type="button" class="btn btn-link resend-admin" data-id="' . e((string) $row['delivery_id']) . '" data-username="' . e($row['recipient_admin_username']) . '" data-name="' . e($row['display_name']) . '">Resend</button>';
            }
            $body .= '</td>';
            $body .= '</tr>';
        }
        $body .= '</tbody></table>';
    }
    $body .= modal_start('resend-modal', 'Resend password', 'resend');
    $body .= '<input type="hidden" name="delivery_id" id="resend-id" value="">';
    $body .= '<input type="hidden" name="username" id="resend-username" value="">';
    $body .= '<p id="resend-text"></p>';
    $body .= modal_end('Send a new password', false, 'Sending');
    $body .= '<script>
    document.addEventListener("click", function (event) {
        const button = event.target.closest(".resend-admin");
        if (!button) { return; }
        const form = document.querySelector("#resend-modal form");
        form.querySelector("#resend-id").value = button.dataset.id || "";
        form.querySelector("#resend-username").value = button.dataset.username || "";
        document.getElementById("resend-text").textContent = "Send a new password to " + (button.dataset.name || "this account") + ". The password stays hidden. The old password stops working.";
        bootstrap.Modal.getOrCreateInstance(document.getElementById("resend-modal")).show();
    });
    </script>';
    render_admin($admin, [
        'title' => 'Password emails',
        'subtitle' => 'Admin account passwords that were emailed.',
        'nav' => 'account-mail',
    ], $body);
} catch (Throwable $e) {
    error_log($e->__toString());
    if (wants_json()) {
        json_out(['ok' => false, 'message' => friendly_exception($e)], 500);
    }
    render_error_page('The service is not available right now. Try again later.');
}
