<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/bootstrap.php';

try {
    if (($_SESSION['actor'] ?? '') === 'teacher') {
        if (current_admin() !== null) {
            redirect_to('admin/index.php');
        }
        redirect_to('index.php');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'choose_exam') {
        require_post_csrf();
        $choice = (string) ($_POST['exam_id'] ?? '');
        $match = null;
        foreach (student_exam_catalog() as $row) {
            if ((string) $row['exam_id'] === $choice) {
                $match = $row;
                break;
            }
        }
        if ($match === null) {
            redirect_to('student/index.php');
        }
        db_exec(
            'UPDATE student_account SET last_login_at = ? WHERE student_id = ? AND exam_id = ?',
            [hk_now()->format('Y-m-d H:i:s'), $match['student_id'], $match['exam_id']]
        );
        establish_student($match);
        redirect_to('student/exam.php');
    }

    $choices = student_exam_catalog();
    if ($choices === []) {
        redirect_to('index.php');
    }
    if (count($choices) === 1) {
        $only = $choices[0];
        $current = current_student();
        if ($current === null || (string) $current['exam_id'] !== (string) $only['exam_id']) {
            establish_student($only);
        }
        redirect_to('student/exam.php');
    }

    $body = '<main class="login-wrap"><section class="card login-card"><div class="card-body">';
    $body .= '<h1 class="h4 mb-3">Batch Meeting Scheduler</h1>';
    $body .= '<h2 class="h5">Which exam?</h2>';
    $body .= '<form method="post" action="' . e(app_url('student/index.php')) . '">';
    $body .= csrf_input();
    $body .= '<input type="hidden" name="action" value="choose_exam">';
    foreach ($choices as $choice) {
        $body .= '<button class="btn btn-outline-secondary w-100 text-start mb-2" type="submit" name="exam_id" value="' . e((string) $choice['exam_id']) . '">'
            . '<span class="d-block fw-semibold">' . e((string) $choice['title']) . '</span>'
            . '<span class="text-muted">' . e((string) $choice['exam_code']) . '</span></button>';
    }
    $body .= '</form>';
    $body .= sign_out_form();
    $body .= '</div></section></main>';
    render_public_page('Which exam? · Batch Meeting Scheduler', $body);
} catch (Throwable $e) {
    page_fail($e);
}
