<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function lockout_path(): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bms-login-lock.json';
}

function lockout_update(callable $work): mixed
{
    $handle = fopen(lockout_path(), 'c+');
    if ($handle === false) {
        $data = [];
        return $work($data);
    }
    flock($handle, LOCK_EX);
    $raw = stream_get_contents($handle);
    $data = json_decode($raw === false || $raw === '' ? '[]' : $raw, true);
    if (!is_array($data)) {
        $data = [];
    }
    $now = time();
    foreach ($data as $key => $row) {
        $lockedUntil = (int) ($row['locked_until'] ?? 0);
        $fails = (int) ($row['fails'] ?? 0);
        if ($lockedUntil > 0 && $lockedUntil < $now) {
            unset($data[$key]);
        } elseif ($lockedUntil === 0 && $fails === 0) {
            unset($data[$key]);
        }
    }
    $result = $work($data);
    rewind($handle);
    ftruncate($handle, 0);
    fwrite($handle, json_encode($data));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    return $result;
}

function lockout_key(string $kind, string $name): string
{
    return $kind . "\n" . $name;
}

function lockout_status(string $kind, string $name): ?int
{
    return lockout_update(static function (array &$data) use ($kind, $name): ?int {
        $row = $data[lockout_key($kind, $name)] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $until = (int) ($row['locked_until'] ?? 0);
        if ($until > time()) {
            return $until;
        }
        return null;
    });
}

function lockout_fail(string $kind, string $name): ?int
{
    return lockout_update(static function (array &$data) use ($kind, $name): ?int {
        $key = lockout_key($kind, $name);
        $row = $data[$key] ?? ['fails' => 0, 'locked_until' => 0];
        $until = (int) ($row['locked_until'] ?? 0);
        if ($until > time()) {
            return $until;
        }
        $fails = (int) ($row['fails'] ?? 0) + 1;
        $locked = 0;
        if ($fails >= 5) {
            $fails = 5;
            $locked = time() + 15 * 60;
        }
        $data[$key] = ['fails' => $fails, 'locked_until' => $locked];
        return $locked > 0 ? $locked : null;
    });
}

function lockout_clear(string $kind, string $name): void
{
    lockout_update(static function (array &$data) use ($kind, $name): null {
        unset($data[lockout_key($kind, $name)]);
        return null;
    });
}

function lockout_message(int $until): string
{
    $seconds = max(1, $until - time());
    $minutes = (int) ceil($seconds / 60);
    if ($minutes <= 1) {
        return 'Sign-in is paused for 1 minute.';
    }
    return 'Sign-in is paused for ' . $minutes . ' minutes.';
}

function end_invalid_session(): void
{
    logout_and_restart();
    flash('Sign in again.', 'danger');
}

function establish_teacher(array $admin): void
{
    session_regenerate_id(true);
    unset($_SESSION['student_id'], $_SESSION['exam_id'], $_SESSION['pending_student']);
    $_SESSION['actor'] = 'teacher';
    $_SESSION['admin_username'] = (string) $admin['username'];
    $_SESSION['signed_in_at'] = hk_now()->format('Y-m-d H:i:s');
    $_SESSION['credential_stamp'] = credential_stamp((string) $admin['password_hash']);
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

function establish_student(array $student): void
{
    $exams = $_SESSION['student_exams'] ?? null;
    session_regenerate_id(true);
    unset($_SESSION['admin_username'], $_SESSION['pending_student']);
    $_SESSION['actor'] = 'student';
    $_SESSION['student_id'] = (string) $student['student_id'];
    $_SESSION['exam_id'] = (string) $student['exam_id'];
    $_SESSION['signed_in_at'] = hk_now()->format('Y-m-d H:i:s');
    $_SESSION['credential_stamp'] = credential_stamp((string) $student['password_hash']);
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    if (is_array($exams)) {
        $_SESSION['student_exams'] = $exams;
    }
}

function remember_student_exams(array $matches): void
{
    $list = [];
    foreach ($matches as $row) {
        if (!is_array($row)) {
            continue;
        }
        $examId = (string) ($row['exam_id'] ?? '');
        $hash = (string) ($row['password_hash'] ?? '');
        if ($examId === '' || $hash === '') {
            continue;
        }
        $list[] = [
            'exam_id' => $examId,
            'stamp' => credential_stamp($hash),
        ];
    }
    $_SESSION['student_exams'] = $list;
}

function begin_student_picker(array $matches): void
{
    session_regenerate_id(true);
    unset(
        $_SESSION['admin_username'],
        $_SESSION['pending_student'],
        $_SESSION['exam_id'],
        $_SESSION['credential_stamp']
    );
    $_SESSION['actor'] = 'student';
    $_SESSION['student_id'] = (string) ($matches[0]['student_id'] ?? '');
    $_SESSION['signed_in_at'] = hk_now()->format('Y-m-d H:i:s');
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    remember_student_exams($matches);
}

function student_exam_catalog(): array
{
    if (($_SESSION['actor'] ?? '') !== 'student') {
        return [];
    }
    $studentId = (string) ($_SESSION['student_id'] ?? '');
    if ($studentId === '') {
        return [];
    }
    $saved = $_SESSION['student_exams'] ?? null;
    if (!is_array($saved) || $saved === []) {
        $current = (string) ($_SESSION['exam_id'] ?? '');
        $stamp = (string) ($_SESSION['credential_stamp'] ?? '');
        if ($current === '' || $stamp === '') {
            return [];
        }
        $saved = [['exam_id' => $current, 'stamp' => $stamp]];
    }
    $rows = [];
    foreach ($saved as $item) {
        if (!is_array($item)) {
            continue;
        }
        $examId = (string) ($item['exam_id'] ?? '');
        $stamp = (string) ($item['stamp'] ?? '');
        if ($examId === '' || $stamp === '') {
            continue;
        }
        $row = db_one(
            'SELECT s.student_id, s.exam_id, s.display_name, s.password_hash, s.is_active,
                    e.title, e.exam_code
             FROM student_account s
             JOIN exam e ON e.exam_id = s.exam_id
             WHERE s.student_id = ? AND s.exam_id = ?',
            [$studentId, $examId]
        );
        if (
            $row === null
            || (int) $row['is_active'] !== 1
            || !hash_equals($stamp, credential_stamp((string) $row['password_hash']))
        ) {
            continue;
        }
        $rows[] = $row;
    }
    usort($rows, static function (array $a, array $b): int {
        $byCode = strcmp((string) $a['exam_code'], (string) $b['exam_code']);
        if ($byCode !== 0) {
            return $byCode;
        }
        return strcmp((string) $a['title'], (string) $b['title']);
    });
    return $rows;
}

function current_admin(): ?array
{
    if (($_SESSION['actor'] ?? '') !== 'teacher') {
        return null;
    }
    $username = (string) ($_SESSION['admin_username'] ?? '');
    if ($username === '') {
        end_invalid_session();
        return null;
    }
    $admin = db_one('SELECT * FROM admin_user WHERE username = ?', [$username]);
    $stamp = (string) ($_SESSION['credential_stamp'] ?? '');
    if (
        $admin === null
        || (int) $admin['is_active'] !== 1
        || $stamp === ''
        || !hash_equals(credential_stamp((string) $admin['password_hash']), $stamp)
    ) {
        end_invalid_session();
        return null;
    }
    return $admin;
}

function current_student(): ?array
{
    if (($_SESSION['actor'] ?? '') !== 'student') {
        return null;
    }
    $examId = (string) ($_SESSION['exam_id'] ?? '');
    if ($examId === '') {
        return null;
    }
    $studentId = (string) ($_SESSION['student_id'] ?? '');
    $student = db_one(
        'SELECT s.*, e.title AS exam_title, e.exam_code, e.subject, e.status AS exam_status
         FROM student_account s
         JOIN exam e ON e.exam_id = s.exam_id
         WHERE s.student_id = ? AND s.exam_id = ?',
        [$studentId, $examId]
    );
    $stamp = (string) ($_SESSION['credential_stamp'] ?? '');
    if (
        $student === null
        || (int) $student['is_active'] !== 1
        || $stamp === ''
        || !hash_equals(credential_stamp((string) $student['password_hash']), $stamp)
    ) {
        end_invalid_session();
        return null;
    }
    return $student;
}

function require_admin_page(): array
{
    $admin = current_admin();
    if ($admin !== null) {
        return $admin;
    }
    if (current_student() !== null) {
        if (wants_json()) {
            json_out(['ok' => false, 'message' => 'Sign in again.'], 401);
        }
        redirect_to('student/exam.php');
    }
    if (($_SESSION['actor'] ?? '') === 'student') {
        if (wants_json()) {
            json_out(['ok' => false, 'message' => 'Sign in again.'], 401);
        }
        redirect_to('student/index.php');
    }
    if (wants_json()) {
        json_out(['ok' => false, 'message' => 'Sign in again.'], 401);
    }
    redirect_to('index.php');
}

function require_professor(array $admin): void
{
    if (($admin['role'] ?? '') === 'prof') {
        return;
    }
    flash('Only a professor can manage admin accounts.', 'danger');
    redirect_to('admin/index.php');
}

function managed_exam(array $admin, string $examId): ?array
{
    if (!is_uuid($examId)) {
        return null;
    }
    return db_one(
        'SELECT e.*
         FROM exam e
         JOIN exam_admin ea ON ea.exam_id = e.exam_id
         WHERE e.exam_id = ? AND ea.admin_username = ?',
        [$examId, $admin['username']]
    );
}

function require_exam(array $admin, string $examId): array
{
    $exam = managed_exam($admin, $examId);
    if ($exam === null) {
        if (wants_json()) {
            json_out(['ok' => false, 'message' => 'That exam is not available.'], 404);
        }
        flash('That exam is not available.', 'danger');
        redirect_to('admin/exams.php');
    }
    return $exam;
}

function can_grant_access(array $admin, array $exam): bool
{
    return ($admin['role'] ?? '') === 'prof';
}

function require_post_csrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        if (wants_json()) {
            json_out(['ok' => false, 'message' => 'This page has expired. Reload and try again.'], 405);
        }
        http_response_code(405);
        exit;
    }
    if (!csrf_ok($_POST['csrf'] ?? null)) {
        respond([
            'ok' => false,
            'message' => 'This page has expired. Reload and try again.',
            'redirect' => ltrim((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'), '/'),
        ]);
    }
}

function guard_completed(array $exam): ?string
{
    if (($exam['status'] ?? '') === 'completed') {
        return 'This exam is completed. You can still review it.';
    }
    return null;
}
