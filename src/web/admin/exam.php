<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/bootstrap.php';

try {
    $admin = require_admin_page();
    $exam = require_exam($admin, (string) ($_GET['exam'] ?? $_POST['exam_id'] ?? ''));
    $examId = (string) $exam['exam_id'];

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_post_csrf();
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'export_roster') {
            send_roster_export($exam, (string) $admin['username'], exam_href('exam.php', $examId));
        }
        $result = ['ok' => false, 'message' => 'That action is not available.'];
        if ($action === 'open_round') {
            $result = open_round_action($admin, post_str('round_id'));
        } elseif ($action === 'close_round') {
            $result = close_round_action($admin, post_str('round_id'));
        } elseif ($action === 'add_round') {
            $result = add_round_action($admin, $examId, post_str('start_at'), post_str('deadline'));
        } elseif ($action === 'save_labels') {
            $result = save_exam_labels($admin, $examId, $_POST);
        } elseif ($action === 'complete') {
            $result = complete_exam_action($admin, $examId, post_str('confirm_code'));
        } elseif ($action === 'delete_draft') {
            $result = delete_draft_action($admin, $examId, post_str('confirm_code'));
        }
        $result['redirect'] = $result['redirect'] ?? ('admin/exam.php?exam=' . rawurlencode($examId));
        respond($result);
    }

    $round = latest_round($examId);
    $groupCount = (int) db_value('SELECT COUNT(*) FROM project_group WHERE exam_id = ?', [$examId]);
    $assigned = (int) db_value('SELECT COUNT(*) FROM assignment a JOIN project_group g ON g.group_id = a.group_id WHERE g.exam_id = ?', [$examId]);
    $available = (int) db_value('SELECT COUNT(*) FROM exam_timeslot WHERE exam_id = ? AND status = "available"', [$examId]);
    $failed = (int) db_value('SELECT COUNT(*) FROM credential_delivery WHERE exam_id = ? AND email_type = "entry" AND status = "failed"', [$examId]);
    $submitted = 0;
    if ($round !== null) {
        $submitted = (int) db_value('SELECT COUNT(*) FROM preference_submission WHERE round_id = ? AND status = "current"', [$round['round_id']]);
    }
    $openRound = db_one('SELECT * FROM exam_round WHERE exam_id = ? AND status = "open" ORDER BY round_index DESC LIMIT 1', [$examId]);
    $allocating = allocation_in_progress($examId);
    $completing = exam_job_unfinished($examId, 'complete_accepted', 'complete_finished');
    $waitTitle = allocation_wait_message();
    $completeTitle = complete_accepted_message();
    $actions = roster_export_form($examId);
    if ($exam['status'] === 'draft') {
        $actions .= '<a class="btn btn-poly" href="' . e(app_url(continue_setup_href($examId))) . '">Continue setup</a>';
        if ($round !== null && in_array($round['status'], ['pending', 'open'], true)) {
            $openTarget = ($openRound !== null && (string) $openRound['round_id'] !== (string) $round['round_id']) || $allocating ? '#open-blocked' : '#open-round';
            $actions .= '<button class="btn btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="' . e($openTarget) . '">Open round</button>';
        }
    }
    if ($exam['status'] === 'active' && $exam['acceptance_mode'] === 'fcfs' && $openRound !== null) {
        if ($allocating) {
            $actions .= '<button class="btn btn-outline-secondary" type="button" disabled title="' . e($waitTitle) . '">Run now</button>';
            $actions .= '<button class="btn btn-outline-secondary" type="button" disabled title="' . e($waitTitle) . '">Close round</button>';
        } else {
            $actions .= '<a class="btn btn-outline-secondary" href="' . e(app_url('admin/exam-rounds.php?exam=' . rawurlencode($examId) . '&run=' . rawurlencode((string) $openRound['round_id']))) . '">Run now</a>';
            $actions .= '<button class="btn btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#close-round">Close round</button>';
        }
    }
    if ($exam['status'] === 'active') {
        $actions .= '<button class="btn btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#add-round">Add next round</button>';
    }
    if ($exam['status'] !== 'completed') {
        if ($allocating || $completing) {
            $actions .= '<button class="btn btn-outline-danger" type="button" disabled title="' . e($allocating ? $waitTitle : $completeTitle) . '">Mark completed</button>';
        } else {
            $actions .= '<button class="btn btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#complete-exam">Mark completed</button>';
        }
    }
    if ($exam['status'] === 'draft' && draft_can_delete($examId)) {
        $actions .= '<button class="btn btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#delete-draft">Delete draft</button>';
    }

    $body = '<div class="exam-mast"><p class="exam-subject">' . e($exam['subject']) . '</p><p class="exam-code">' . e($exam['exam_code']) . '</p><p class="exam-badges">'
        . exam_badge((string) $exam['status']) . mode_badge((string) $exam['acceptance_mode']) . '</p></div>';
    $body .= '<p class="mode-line">' . e(mode_sentence((string) $exam['acceptance_mode'])) . '</p>';
    $body .= chair_warning_html($examId);
    if ($exam['status'] === 'active') {
        $body .= '<section class="panel mb-4"><form class="js-form" method="post">';
        $body .= csrf_input();
        $body .= '<input type="hidden" name="action" value="save_labels"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
        $body .= text_field('title', 'Title', (string) $exam['title'], ['required' => true]);
        $body .= text_field('subject', 'Subject', (string) $exam['subject'], ['required' => true]);
        $body .= '<p class="form-text">The entry code, time slot length, and choice limit stay as they were set up.</p>';
        $body .= '<button class="btn btn-outline-secondary" type="submit">Save title and subject</button></form></section>';
    }
    $body .= count_strip([
        ['count' => $groupCount, 'label' => 'Groups', 'href' => app_url('admin/exam-groups.php?exam=' . rawurlencode($examId))],
        ['count' => $assigned, 'label' => 'Assigned', 'href' => app_url('admin/exam-assignments.php?exam=' . rawurlencode($examId))],
        ['count' => $available, 'label' => 'Times still free', 'href' => app_url('admin/exam-timeslots.php?exam=' . rawurlencode($examId) . '&filter=empty')],
        ['count' => $failed, 'label' => 'Entry emails that failed', 'href' => app_url('admin/exam-deliveries.php?exam=' . rawurlencode($examId) . '&filter=failed')],
    ]);
    $body .= '<div class="dashboard-grid"><section class="panel"><h2 class="h5">This round</h2>';
    if ($round === null) {
        $body .= '<p>Not started.</p>';
    } else {
        $body .= '<p>Round ' . e((string) $round['round_index']) . ' ' . round_badge((string) $round['status']) . '</p>';
        $body .= '<p>Opens ' . e(hk_full((string) $round['start_at'])) . '. Deadline ' . e(hk_full((string) $round['deadline'])) . '.</p>';
        $body .= '<p>' . e((string) $submitted) . ' groups have saved their times. ' . e((string) max(0, $groupCount - $submitted)) . ' have not.</p>';
        $waitingGroups = max(0, $groupCount - $assigned);
        if ($waitingGroups > 0) {
            $body .= '<p><a href="' . e(app_url('admin/exam-assignments.php?exam=' . rawurlencode($examId))) . '">'
                . e((string) $waitingGroups) . ($waitingGroups === 1 ? ' group does not have a time yet.' : ' groups do not have a time yet.')
                . '</a></p>';
        }
    }
    $body .= '<a class="btn btn-outline-secondary" href="' . e(app_url('admin/exam-rounds.php?exam=' . rawurlencode($examId))) . '">View rounds</a></section>';
    $activity = db_all(
        'SELECT a.event_at, a.detail, e.title, u.display_name AS actor_name
         FROM audit_event a
         JOIN exam e ON e.exam_id = a.exam_id
         LEFT JOIN admin_user u ON u.username = a.actor_admin_username
         WHERE a.exam_id = ?
         ORDER BY a.event_at DESC LIMIT 5',
        [$examId]
    );
    $body .= '<section class="panel"><h2 class="h5">Latest activity</h2>';
    if ($activity === []) {
        $body .= '<p>Nothing has been recorded for this exam yet.</p>';
    } else {
        $body .= '<table id="exam-activity-table" data-client-table data-ignore-filter="true" data-search="false" data-pagination="false" data-show-columns="false"><thead><tr><th data-sortable="true">Time</th><th data-sortable="true">Exam</th><th data-sortable="true">Event</th><th data-sortable="true">User</th></tr></thead><tbody>';
        foreach ($activity as $row) {
            $body .= '<tr><td>' . e(hk_full((string) $row['event_at'])) . '</td><td>' . e($row['title']) . '</td><td>' . e(first_sentence((string) $row['detail'])) . '</td><td>' . e($row['actor_name'] ?: 'System') . '</td></tr>';
        }
        $body .= '</tbody></table>';
    }
    $body .= '<a href="' . e(app_url('admin/exam-audit.php?exam=' . rawurlencode($examId))) . '">Open activity</a></section></div>';

    $body .= modal_notice('open-blocked', 'Close the open round first', open_round_blocked_message());
    if ($allocating) {
        $body .= '<div class="alert alert-warning" role="status">' . e($waitTitle) . ' You can leave this page and come back.</div>';
    } elseif ($completing) {
        $body .= '<div class="alert alert-warning" role="status">' . e($completeTitle) . ' You can leave this page and come back.</div>';
    }
    if ($round !== null) {
        $blockedOpen = ($openRound !== null && (string) $openRound['round_id'] !== (string) $round['round_id']) || $allocating;
        if (!$blockedOpen) {
            $body .= modal_start('open-round', 'Open Round ' . $round['round_index'], 'open_round', ['exam_id' => $examId, 'round_id' => $round['round_id']]);
            $body .= '<p>Students can choose times while this round is open.</p>';
            $body .= modal_end('Open Round ' . $round['round_index']);
        }
        if ($openRound !== null && !$allocating) {
            $body .= modal_start('close-round', 'Close Round ' . $openRound['round_index'], 'close_round', ['exam_id' => $examId, 'round_id' => $openRound['round_id']]);
            $body .= '<p>Closing this round assigns times from the choices students saved, earliest choice first. Groups that already have a time stay where they are. You can leave this page after the request is accepted.</p>';
            $body .= modal_end('Close Round ' . $openRound['round_index']);
        }
    }
    $nextIndex = $round === null ? 1 : ((int) $round['round_index'] + 1);
    $body .= modal_start('add-round', 'Add Round ' . $nextIndex, 'add_round', ['exam_id' => $examId]);
    $body .= '<p>Only groups still waiting will choose again. Groups that already have a time slot stay where they are.</p>';
    $body .= text_field('start_at', 'Opens', '', ['type' => 'datetime-local', 'help' => 'Hong Kong time.']);
    $body .= text_field('deadline', 'Deadline', '', ['type' => 'datetime-local', 'help' => 'Hong Kong time.']);
    $body .= modal_end('Add Round ' . $nextIndex);
    $body .= modal_start('complete-exam', 'Mark ' . $exam['title'] . ' completed', 'complete', ['exam_id' => $examId]);
    $body .= '<p>Students will not be able to submit preferences. You can still review results and activity. Open rounds are assigned in the background, then the exam is marked completed. You can leave this page after the request is accepted.</p>';
    $body .= text_field('confirm_code', 'Exam code', '', ['match' => $exam['exam_code'], 'help' => 'Type ' . $exam['exam_code'] . ' to confirm.']);
    $body .= modal_end('Mark completed', true, 'Saving', true);
    if ($exam['status'] === 'draft' && draft_can_delete($examId)) {
        $body .= modal_start('delete-draft', 'Delete draft ' . $exam['title'], 'delete_draft', ['exam_id' => $examId]);
        $body .= '<p>This draft has no students, assignments, or email records.</p>';
        $body .= text_field('confirm_code', 'Exam code', '', ['id' => 'delete_code', 'match' => $exam['exam_code'], 'help' => 'Type ' . $exam['exam_code'] . ' to confirm.']);
        $body .= modal_end('Delete draft', true, 'Saving', true);
    }

    render_admin($admin, [
        'title' => (string) $exam['title'],
        'subtitle' => 'Where this exam stands right now.',
        'nav' => 'exams',
        'exam' => $exam,
        'exam_nav' => 'overview',
        'crumbs' => exam_crumbs($exam, 'Overview'),
        'actions' => $actions,
    ], $body);
} catch (Throwable $e) {
    error_log($e->__toString());
    if (wants_json()) {
        json_out(['ok' => false, 'message' => friendly_exception($e)], 500);
    }
    render_error_page('The service is not available right now. Try again later.');
}
