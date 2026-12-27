<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function db(): mysqli
{
    static $ready = false;
    global $conn;
    if ($ready && $conn instanceof mysqli) {
        return $conn;
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require __DIR__ . '/../conn/conn.php';
    if (!($conn instanceof mysqli)) {
        throw new RuntimeException('Database connection failed');
    }
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone = '+08:00'");
    $conn->query("SET lc_time_names = 'en_US'");
    $ready = true;
    return $conn;
}

function db_stmt(string $sql, array $params = []): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    if ($params !== []) {
        $types = '';
        foreach ($params as $param) {
            if (is_int($param)) {
                $types .= 'i';
            } elseif (is_float($param)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
        }
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt;
}

function db_all(string $sql, array $params = []): array
{
    $stmt = db_stmt($sql, $params);
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function db_one(string $sql, array $params = []): ?array
{
    $rows = db_all($sql, $params);
    return $rows[0] ?? null;
}

function db_value(string $sql, array $params = []): mixed
{
    $stmt = db_stmt($sql, $params);
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_row() : null;
    $stmt->close();
    return $row[0] ?? null;
}

function db_exec(string $sql, array $params = []): int
{
    $stmt = db_stmt($sql, $params);
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected;
}

function db_tx_depth(int $delta = 0): int
{
    static $depth = 0;
    $depth += $delta;
    return $depth;
}

function db_tx(callable $work): mixed
{
    $conn = db();
    $conn->begin_transaction();
    db_tx_depth(1);
    try {
        $result = $work();
        $conn->commit();
        return $result;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    } finally {
        db_tx_depth(-1);
    }
}

function lock_exam(string $examId): ?array
{
    // Inside the current transaction, take this row before any other row of the same exam.
    return db_one('SELECT * FROM exam WHERE exam_id = ? FOR UPDATE', [$examId]);
}

function lock_exam_work_rows(string $examId): void
{
    // Caller already holds the exam row. Lock the rows an allocation reads, in a fixed order.
    db_all('SELECT round_id FROM exam_round WHERE exam_id = ? ORDER BY round_id FOR UPDATE', [$examId]);
    db_all('SELECT group_id FROM project_group WHERE exam_id = ? ORDER BY group_id FOR UPDATE', [$examId]);
    db_all('SELECT timeslot_id FROM exam_timeslot WHERE exam_id = ? ORDER BY timeslot_id FOR UPDATE', [$examId]);
    db_all(
        'SELECT a.assignment_id
         FROM assignment a
         JOIN exam_round r ON r.round_id = a.round_id
         WHERE r.exam_id = ?
         ORDER BY a.assignment_id
         FOR UPDATE',
        [$examId]
    );
    db_all(
        'SELECT ps.submission_id
         FROM preference_submission ps
         JOIN exam_round r ON r.round_id = ps.round_id
         WHERE r.exam_id = ? AND ps.status = "current"
         ORDER BY ps.submission_id
         FOR UPDATE',
        [$examId]
    );
}

function lock_exam_for_change(string $examId, ?array $admin, bool $allowCompleted = false): array
{
    $exam = lock_exam($examId);
    if ($exam === null) {
        throw new RuntimeException('missing-exam');
    }
    if (!$allowCompleted && (string) $exam['status'] === 'completed') {
        throw new RuntimeException('exam-completed');
    }
    if ($admin !== null) {
        $grant = db_one(
            'SELECT admin_username FROM exam_admin WHERE exam_id = ? AND admin_username = ?',
            [$examId, (string) $admin['username']]
        );
        if ($grant === null) {
            throw new RuntimeException('exam-revoked');
        }
    }
    return $exam;
}

function db_is_conflict(Throwable $error): bool
{
    $text = $error->getMessage();
    return str_contains($text, 'Deadlock') || str_contains($text, 'Lock wait timeout');
}

function exam_lock_failure(Throwable $error): ?string
{
    $text = $error->getMessage();
    if ($text === 'missing-exam') {
        return 'That exam is not available.';
    }
    if ($text === 'exam-completed') {
        return 'This exam is completed.';
    }
    if ($text === 'exam-revoked') {
        return 'You can no longer manage this exam.';
    }
    if ($text === 'allocation-busy') {
        return 'Allocation for this round is currently in progress. Please wait.';
    }
    if ($text === 'lock-timeout' || db_is_conflict($error)) {
        return 'Someone else just changed this. Reload and try again.';
    }
    return null;
}

function db_lock_name(string $key): string
{
    return 'bms-' . substr(hash('sha256', $key), 0, 32);
}

function exam_mail_lock_free(string $examId): bool
{
    $free = db_value('SELECT IS_FREE_LOCK(?)', [db_lock_name('exam-mail:' . $examId)]);
    return (string) $free === '1';
}

function db_mutex(string $key, callable $work, int $waitSeconds = 20): mixed
{
    if (db_tx_depth() > 0) {
        throw new LogicException('Take the named lock before the database transaction.');
    }
    static $depth = [];
    $name = db_lock_name($key);
    $held = ($depth[$name] ?? 0) > 0;
    if (!$held) {
        $got = db_value('SELECT GET_LOCK(?, ?)', [$name, $waitSeconds]);
        if ((string) $got !== '1') {
            throw new RuntimeException('lock-timeout');
        }
    }
    $depth[$name] = ($depth[$name] ?? 0) + 1;
    try {
        return $work();
    } finally {
        $depth[$name]--;
        if ($depth[$name] <= 0) {
            unset($depth[$name]);
            db_value('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
