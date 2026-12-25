<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function download_credentials(array $exam, string $adminUsername): array
{
    $students = db_all(
        'SELECT student_id, display_name, email FROM student_account WHERE exam_id = ? ORDER BY display_name ASC, student_id ASC',
        [$exam['exam_id']]
    );
    if ($students === []) {
        return ['ok' => false, 'message' => 'This exam has no students yet.'];
    }
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $passwords = [];
    $now = hk_now()->format('Y-m-d H:i:s');
    $sheetRows = [['Student ID', 'Student Name', 'Student Email', 'Password', 'Exam code']];
    foreach ($students as $student) {
        $password = generate_student_password();
        $passwords[] = [
            'student_id' => (string) $student['student_id'],
            'hash' => password_hash($password, PASSWORD_DEFAULT),
            'delivery_id' => uuid_v7(),
        ];
        $sheetRows[] = [
            (string) $student['student_id'],
            (string) $student['display_name'],
            (string) $student['email'],
            $password,
            (string) $exam['exam_code'],
        ];
    }
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $spreadsheet->getActiveSheet()->fromArray($sheetRows, null, 'A1');
    $temp = tempnam(sys_get_temp_dir(), 'bmscred');
    if ($temp === false) {
        return ['ok' => false, 'message' => 'Not saved. Check the connection and try again.'];
    }
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save($temp);
    try {
        db_tx(static function () use ($exam, $adminUsername, $passwords, $now): void {
            foreach ($passwords as $row) {
                db_exec(
                    'UPDATE student_account SET password_hash = ?, updated_at = ? WHERE student_id = ? AND exam_id = ?',
                    [$row['hash'], $now, $row['student_id'], $exam['exam_id']]
                );
                db_exec(
                    'INSERT INTO credential_delivery
                        (delivery_id, student_id, exam_id, requested_by_admin_username, status, requested_at, completed_at)
                     VALUES (?, ?, ?, ?, "downloaded", ?, ?)',
                    [$row['delivery_id'], $row['student_id'], $exam['exam_id'], $adminUsername, $now, $now]
                );
            }
        });
    } catch (Throwable $e) {
        @unlink($temp);
        throw $e;
    }
    audit_write(
        (string) $exam['exam_id'],
        null,
        null,
        $adminUsername,
        'credential_downloaded',
        'Downloaded credentials for ' . count($students) . ' students.'
    );
    touch_exam((string) $exam['exam_id']);
    $filename = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $exam['exam_code']) . '-credentials.xlsx';
    return ['ok' => true, 'path' => $temp, 'filename' => $filename, 'count' => count($students)];
}

function send_download(string $path, string $filename): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string) filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    @unlink($path);
    exit;
}
