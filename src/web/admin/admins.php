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

    if (($_GET['ajax'] ?? '') === 'check') {
        $field = (string) ($_GET['field'] ?? 'username');
        $value = trim((string) ($_GET['value'] ?? ''));
        if ($field === 'email') {
            if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                json_out(['ok' => false, 'message' => 'Enter a valid email address.']);
            }
            $clash = db_one('SELECT username FROM admin_user WHERE email = ?', [$value]);
            json_out(['ok' => $clash === null, 'message' => $clash === null ? 'This email is available.' : 'That email is already used.']);
        }
        if ($value === '' || $value !== normalize_teacher_username($value) || !username_is_valid($value)) {
            json_out(['ok' => false, 'message' => username_rule_message()]);
        }
        $clash = db_one('SELECT username FROM admin_user WHERE username = ?', [$value]);
        json_out(['ok' => $clash === null, 'message' => $clash === null ? 'This username is available.' : 'That username is already used.']);
    }

    if (($_GET['ajax'] ?? '') === 'detail') {
        $row = db_one(
            'SELECT u.*, c.display_name AS creator_name
             FROM admin_user u
             LEFT JOIN admin_user c ON c.username = u.created_by_admin_username
             WHERE u.username = ?',
            [(string) ($_GET['id'] ?? '')]
        );
        if ($row === null) {
            json_out(['ok' => false, 'message' => 'That account was not found.'], 404);
        }
        $html = '<dl>'
            . '<dt>Name</dt><dd>' . e($row['display_name']) . '</dd>'
            . '<dt>Username</dt><dd>' . e($row['username']) . '</dd>'
            . '<dt>Email</dt><dd>' . e($row['email']) . '</dd>'
            . '<dt>Role</dt><dd>' . e(role_label((string) $row['role'])) . '</dd>'
            . '<dt>Status</dt><dd>' . account_badge($row['is_active']) . '</dd>'
            . '<dt>Last sign-in</dt><dd>' . e($row['last_login_at'] ? hk_full((string) $row['last_login_at']) : 'Has not signed in') . '</dd>'
            . '<dt>Created</dt><dd>' . e(hk_full((string) $row['created_at'])) . '</dd>'
            . '<dt>Created by</dt><dd>' . e($row['creator_name'] ?: '—') . '</dd>'
            . '</dl>';
        json_out(['ok' => true, 'title' => (string) $row['display_name'], 'html' => $html]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_post_csrf();
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'create') {
            $name = post_str('display_name');
            $username = post_str('username');
            $email = post_str('email');
            $role = post_str('role');
            $errors = [];
            if ($name === '' || mb_strlen($name) > 248) {
                $errors['display_name'] = 'Enter a name.';
            }
            if ($username === '' || $username !== normalize_teacher_username($username) || !username_is_valid($username)) {
                $errors['username'] = username_rule_message();
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $errors['email'] = 'Enter a valid email address.';
            }
            if (!in_array($role, ['ta', 'prof'], true)) {
                $errors['role'] = 'Choose a role.';
            }
            if ($errors !== []) {
                respond(['ok' => false, 'errors' => $errors, 'message' => 'Check the highlighted fields.']);
            }
            $password = generate_student_password();
            $now = hk_now()->format('Y-m-d H:i:s');
            try {
                $mail = db_mutex('admin:' . $username, static function () use ($username, $email, $password, $name, $role, $now, $admin): array {
                    db_tx(static function () use ($username, $email, $password, $name, $role, $now, $admin): void {
                        $taken = db_one(
                            'SELECT username, email FROM admin_user WHERE username = ? OR email = ? FOR UPDATE',
                            [$username, $email]
                        );
                        if ($taken !== null) {
                            throw new RuntimeException((string) $taken['username'] === $username ? 'name-used' : 'email-used');
                        }
                        db_exec(
                            'INSERT INTO admin_user
                                (username, email, password_hash, display_name, role, is_active, created_at, updated_at, created_by_admin_username)
                             VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)',
                            [$username, $email, password_hash($password, PASSWORD_DEFAULT), $name, $role, $now, $now, $admin['username']]
                        );
                    });
                    audit_write(null, null, null, (string) $admin['username'], 'account_created', 'Created admin account ' . $username . '.');
                    return send_admin_account_mail((string) $admin['username'], [
                        'username' => $username,
                        'email' => $email,
                        'display_name' => $name,
                        'role' => $role,
                    ], $password);
                });
            } catch (Throwable $e) {
                $text = $e->getMessage();
                if ($text === 'name-used' || str_contains($text, 'PRIMARY')) {
                    respond(['ok' => false, 'errors' => ['username' => 'That username is already used.'], 'message' => 'That username is already used.']);
                }
                if ($text === 'email-used' || str_contains($text, 'uq_admin_email')) {
                    respond(['ok' => false, 'errors' => ['email' => 'That email is already used.'], 'message' => 'That email is already used.']);
                }
                $lockedOut = exam_lock_failure($e);
                if ($lockedOut !== null) {
                    respond(['ok' => false, 'message' => $lockedOut]);
                }
                throw $e;
            }
            $message = (string) $mail['message'];
            if (!empty($mail['ok'])) {
                $message = 'Admin account created. ' . $message;
            }
            respond([
                'ok' => true,
                'message' => $message,
                'redirect' => 'admin/admins.php',
            ]);
        }
        respond(['ok' => false, 'message' => 'That action is not available.']);
    }

    $rows = db_all(
        'SELECT u.*, c.display_name AS creator_name
         FROM admin_user u
         LEFT JOIN admin_user c ON c.username = u.created_by_admin_username
         ORDER BY u.display_name ASC'
    );
    $body = '<p class="form-text">A new account gets a random password by email. The password is not shown here. Disabling an account is a database change.</p>';
    $body .= '<table id="admin-table" data-client-table data-detail-url="' . e(request_path()) . '" data-sort-name="name" data-sort-order="asc">';
    $body .= '<thead><tr><th data-field="name" data-sortable="true">Name</th><th data-field="username" data-sortable="true">Username</th><th data-field="email" data-sortable="true">Email</th><th data-field="role" data-sortable="true">Role</th><th data-field="status" data-sortable="true">Status</th><th data-field="last" data-sortable="true">Last sign-in</th><th data-field="created" data-sortable="true">Created</th><th data-field="creator" data-sortable="true">Created by</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $body .= '<tr data-id="' . e($row['username']) . '">';
        $body .= '<td>' . e($row['display_name']) . '</td>';
        $body .= '<td>' . e($row['username']) . '</td>';
        $body .= '<td>' . e($row['email']) . '</td>';
        $body .= '<td>' . e(role_label((string) $row['role'])) . '</td>';
        $body .= '<td>' . account_badge($row['is_active']) . '</td>';
        $body .= '<td>' . e($row['last_login_at'] ? hk_full((string) $row['last_login_at']) : 'Has not signed in') . '</td>';
        $body .= '<td>' . e(hk_full((string) $row['created_at'])) . '</td>';
        $body .= '<td>' . e($row['creator_name'] ?: '—') . '</td>';
        $body .= '</tr>';
    }
    $body .= '</tbody></table>';
    $body .= '<div class="offcanvas offcanvas-end" tabindex="-1" id="detail-canvas" aria-labelledby="detail-title"><div class="offcanvas-header"><h2 class="offcanvas-title h5" id="detail-title">Details</h2><button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button></div><div class="offcanvas-body"></div></div>';

    $body .= modal_start('create-admin', 'New admin', 'create');
    $body .= text_field('display_name', 'Name', '', ['required' => true]);
    $body .= text_field('username', 'Username', '', ['required' => true, 'help' => username_rule_message()]);
    $body .= text_field('email', 'Email', '', ['type' => 'email', 'required' => true]);
    $body .= select_field('role', 'Role', 'ta', ['ta' => 'TA', 'prof' => 'Professor']);
    $body .= '<p class="form-text">A random password is emailed to this person. It is not shown on this page.</p>';
    $body .= modal_end('Create admin');

    $body .= '<script>
    document.querySelector("#username")?.setAttribute("data-live-check", location.pathname);
    document.querySelector("#username")?.setAttribute("data-live-ajax", "check");
    document.querySelector("#email")?.setAttribute("data-live-check", location.pathname + "?field=email");
    document.querySelector("#email")?.setAttribute("data-live-ajax", "check");
    </script>';

    render_admin($admin, [
        'title' => 'Admins',
        'subtitle' => 'Create an admin account. The password is emailed, not shown here.',
        'nav' => 'admins',
        'actions' => '<button class="btn btn-poly" type="button" data-bs-toggle="modal" data-bs-target="#create-admin">New admin</button>',
    ], $body);
} catch (Throwable $e) {
    error_log($e->__toString());
    if (wants_json()) {
        json_out(['ok' => false, 'message' => friendly_exception($e)], 500);
    }
    render_error_page('The service is not available right now. Try again later.');
}
