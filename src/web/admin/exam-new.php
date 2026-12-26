<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/bootstrap.php';

function wizard_url(string $examId, int $step): string
{
    $path = 'admin/exam-new.php?step=' . $step;
    if ($examId !== '') {
        $path .= '&exam=' . rawurlencode($examId);
    }
    return $path;
}

function wizard_round_input(mixed $raw): array
{
    if (!is_array($raw) || $raw === []) {
        return ['ok' => false, 'message' => 'Add at least one round.'];
    }
    foreach (array_keys($raw) as $key) {
        if (!is_int($key) && !(is_string($key) && ctype_digit($key))) {
            return ['ok' => false, 'message' => 'Check the rounds and try again.'];
        }
    }
    ksort($raw, SORT_NUMERIC);
    $rows = [];
    $expected = 0;
    foreach ($raw as $key => $row) {
        if ((int) $key !== $expected || !is_array($row)) {
            return ['ok' => false, 'message' => 'Check the rounds and try again.'];
        }
        $expected++;
        $rows[] = [
            'start' => trim((string) ($row['start_at'] ?? '')),
            'deadline' => trim((string) ($row['deadline'] ?? '')),
        ];
    }
    if (count($rows) > 20) {
        return ['ok' => false, 'message' => 'Enter 20 rounds or fewer.'];
    }
    return ['ok' => true, 'rows' => $rows];
}

function wizard_round_control(int $index, string $field, string $label, string $value, bool $fixed, string $help): string
{
    $slug = $field === 'deadline' ? 'deadline' : 'start';
    $column = $field === 'deadline' ? 'deadline' : 'start_at';
    $id = 'round-' . $index . '-' . $slug;
    if ($fixed) {
        return '<input type="hidden" data-round-field="' . $slug . '" name="rounds[' . $index . '][' . $column . ']" value="' . e($value) . '">'
            . text_field('round_view_' . $slug . '_' . $index, $label, $value, [
                'id' => $id,
                'type' => 'datetime-local',
                'disabled' => true,
                'help' => $help,
            ]);
    }
    $html = text_field('rounds[' . $index . '][' . $column . ']', $label, $value, [
        'id' => $id,
        'type' => 'datetime-local',
        'required' => true,
        'help' => $help,
    ]);
    $needle = 'id="' . $id . '" value=';
    return str_replace($needle, 'id="' . $id . '" data-round-field="' . $slug . '" value=', $html);
}

function wizard_round_block(int $index, ?string $start, ?string $deadline, bool $fixed, bool $keep): string
{
    $html = '<div class="wizard-round" data-round-block' . ($keep ? ' data-round-keep="1"' : '') . '>';
    $html .= '<p class="form-label">Round <span data-round-label>' . ($index + 1) . '</span></p>';
    if ($keep && !$fixed) {
        $html .= '<p class="form-text">This round has a time slot, so it cannot be removed.</p>';
    }
    $startHelp = $fixed ? 'This round has already started or already has choices.' : 'Hong Kong time.';
    $deadlineHelp = $fixed ? 'This round has already started or already has choices.' : 'Hong Kong time. The deadline must be after the opening time.';
    $html .= wizard_round_control($index, 'start', 'Opens', hk_input($start), $fixed, $startHelp);
    $html .= wizard_round_control($index, 'deadline', 'Deadline', hk_input($deadline), $fixed, $deadlineHelp);
    $html .= '</div>';
    return $html;
}

try {
    $admin = require_admin_page();
    $step = (int) ($_GET['step'] ?? $_POST['step'] ?? 1);
    if ($step < 1 || $step > 5) {
        $step = 1;
    }
    $examId = (string) ($_GET['exam'] ?? $_POST['exam_id'] ?? '');
    $exam = null;
    if ($examId !== '') {
        $exam = require_exam($admin, $examId);
        if ($exam['status'] !== 'draft') {
            flash('This exam is already set up.', 'success');
            redirect_to('admin/exam.php?exam=' . rawurlencode($examId));
        }
    } else {
        if (($admin['role'] ?? '') !== 'prof') {
            if (wants_json()) {
                json_out(['ok' => false, 'message' => 'Only a professor can create an exam.'], 403);
            }
            flash('Only a professor can create an exam.', 'danger');
            redirect_to('admin/exams.php');
        }
        if ($step !== 1) {
            redirect_to('admin/exam-new.php?step=1');
        }
    }

    if (($_GET['ajax'] ?? '') === 'check') {
        $code = trim((string) ($_GET['value'] ?? ''));
        if ($code === '') {
            json_out(['ok' => false, 'message' => 'Enter an entry code.']);
        }
        if (preg_match('/\s/u', $code) === 1) {
            json_out(['ok' => false, 'message' => 'The entry code cannot contain spaces.']);
        }
        $clash = db_one('SELECT exam_id FROM exam WHERE exam_code = ? AND exam_id <> ?', [$code, $examId]);
        json_out(['ok' => $clash === null, 'message' => $clash === null ? 'Students can use this code.' : 'That entry code is already used.']);
    }
    if (($_GET['ajax'] ?? '') === 'admins') {
        if (!can_grant_access($admin, $exam ?? [])) {
            json_out(['ok' => false, 'message' => 'Only a professor can add another admin.'], 403);
        }
        if ($exam === null) {
            json_out(['ok' => true, 'rows' => []]);
        }
        $raw = trim((string) ($_GET['q'] ?? ''));
        $rows = [];
        if ($raw !== '') {
            $term = search_like($raw);
            $rows = db_all(
                'SELECT username, display_name, role FROM admin_user
                 WHERE is_active = 1
                   AND username NOT IN (SELECT admin_username FROM exam_admin WHERE exam_id = ?)
                   AND (username ' . sql_like() . ' OR display_name ' . sql_like() . ')
                 ORDER BY display_name ASC LIMIT 8',
                [$examId, $term, $term]
            );
        }
        json_out([
            'ok' => true,
            'rows' => $rows,
            'empty' => 'No other active admin has that name.',
            'canCreate' => ($admin['role'] ?? '') === 'prof',
            'adminsUrl' => app_url('admin/admins.php'),
        ]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_post_csrf();
        $action = (string) ($_POST['action'] ?? '');
        $go = post_str('go');
        if ($action === 'step1') {
            $result = save_exam_basics($admin, $examId !== '' ? $examId : null, $_POST);
            if (!$result['ok']) {
                respond($result + ['redirect' => wizard_url($examId, 1)]);
            }
            $next = $go === 'stay' ? 1 : 2;
            respond($result + ['redirect' => wizard_url((string) $result['exam_id'], $next)]);
        }
        if ($exam === null) {
            respond(['ok' => false, 'message' => 'Save the exam before this step.', 'redirect' => wizard_url('', 1)]);
        }
        if ($action === 'step2') {
            $parsed = wizard_round_input($_POST['rounds'] ?? null);
            if (empty($parsed['ok'])) {
                $parsed['redirect'] = wizard_url($examId, 2);
                respond($parsed);
            }
            $result = save_wizard_rounds_action($admin, $examId, $parsed['rows']);
            $result['redirect'] = wizard_url($examId, $go === 'stay' ? 2 : 3);
            respond($result);
        }
        if ($action === 'add_slots') {
            $result = add_timeslots_action($admin, $examId, $_POST);
            $result['redirect'] = wizard_url($examId, 3);
            respond($result);
        }
        if ($action === 'rename_session') {
            $result = rename_session_action($admin, post_str('timeslot_id'), post_str('label'));
            $result['redirect'] = wizard_url($examId, 3);
            respond($result);
        }
        if ($action === 'remove_slot') {
            $result = remove_timeslot_action($admin, post_str('timeslot_id'), true);
            $result['redirect'] = wizard_url($examId, 3);
            respond($result);
        }
        if ($action === 'remove_slots') {
            $rawIds = $_POST['timeslot_id'] ?? [];
            if (is_string($rawIds)) {
                $rawIds = [$rawIds];
            }
            $result = remove_timeslots_action($admin, $examId, is_array($rawIds) ? $rawIds : [], true);
            $result['redirect'] = wizard_url($examId, 3);
            respond($result);
        }
        if ($action === 'preview_import') {
            $file = $_FILES['import_file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                respond(['ok' => false, 'message' => 'Choose a spreadsheet first.', 'redirect' => wizard_url($examId, 4)]);
            }
            if (($file['size'] ?? 0) > 2_000_000) {
                respond(['ok' => false, 'message' => 'That file is too large.', 'redirect' => wizard_url($examId, 4)]);
            }
            try {
                $matrix = read_xlsx_matrix((string) $file['tmp_name']);
            } catch (Throwable $e) {
                error_log($e->__toString());
                respond(['ok' => false, 'message' => 'That file could not be read. Use one of the example spreadsheets.', 'redirect' => wizard_url($examId, 4)]);
            }
            [$ids, $groups] = existing_import_context($examId);
            $preview = classify_import($matrix, $ids, $groups);
            if (!$preview['ok']) {
                respond(['ok' => false, 'message' => $preview['message'], 'redirect' => wizard_url($examId, 4)]);
            }
            store_import_preview($examId, $preview);
            $ready = import_ready_count($preview['rows']);
            if (post_str('go') === 'next_import') {
                if ($ready < 1) {
                    respond(['ok' => true, 'message' => 'No rows can be imported. Check the results.', 'redirect' => wizard_url($examId, 4)]);
                }
                $result = commit_import($examId, (string) $admin['username'], $preview);
                clear_import_preview($examId);
                if (empty($result['ok'])) {
                    respond(['ok' => false, 'message' => (string) ($result['message'] ?? 'The students were not imported.'), 'redirect' => wizard_url($examId, 4)]);
                }
                $message = 'Imported ' . $result['imported'] . ' students.';
                if ($result['skipped'] > 0) {
                    $message .= ' ' . $result['skipped'] . ' rows were skipped.';
                }
                respond(['ok' => true, 'message' => $message, 'redirect' => wizard_url($examId, 5)]);
            }
            respond(['ok' => true, 'message' => 'Preview ready. ' . $ready . ' rows can be imported.', 'redirect' => wizard_url($examId, 4)]);
        }
        if ($action === 'commit_import') {
            $preview = take_import_preview($examId);
            if ($preview === null) {
                respond(['ok' => false, 'message' => 'Upload the spreadsheet again.', 'redirect' => wizard_url($examId, 4)]);
            }
            $result = commit_import($examId, (string) $admin['username'], $preview);
            clear_import_preview($examId);
            if (empty($result['ok'])) {
                respond(['ok' => false, 'message' => (string) ($result['message'] ?? 'The students were not imported.'), 'redirect' => wizard_url($examId, 4)]);
            }
            $message = 'Imported ' . $result['imported'] . ' students.';
            if ($result['skipped'] > 0) {
                $message .= ' ' . $result['skipped'] . ' rows were skipped.';
            }
            $nextStep = post_str('go') === 'next' ? 5 : 4;
            respond(['ok' => true, 'message' => $message, 'redirect' => wizard_url($examId, $nextStep)]);
        }
        if ($action === 'discard_import') {
            clear_import_preview($examId);
            respond(['ok' => true, 'message' => 'No students were imported.', 'redirect' => wizard_url($examId, 5)]);
        }
        if ($action === 'grant') {
            $result = grant_admin_action($admin, $examId, post_str('username'));
            $result['redirect'] = wizard_url($examId, 5);
            respond($result);
        }
        if ($action === 'revoke') {
            $result = revoke_admin_action($admin, $examId, post_str('username'));
            $result['redirect'] = wizard_url($examId, 5);
            respond($result);
        }
        if ($action === 'finish') {
            $saved = save_email_message_action($admin, $examId, (string) ($_POST['email_message'] ?? ''));
            if (!$saved['ok']) {
                $saved['redirect'] = wizard_url($examId, 5);
                respond($saved);
            }
            $exam['email_message'] = (string) $saved['email_message'];
            $send = post_str('send_now') === '1';
            $open = post_str('open_now') === '1';
            if ($send && !mail_is_configured()) {
                $send = false;
                flash('Email is not configured, so no messages were sent.', 'danger');
            }
            $round = db_one('SELECT * FROM exam_round WHERE exam_id = ? AND round_index = 1', [$examId]);
            if ($open && $round === null) {
                respond(['ok' => false, 'message' => 'Add the first round before opening it.', 'redirect' => wizard_url($examId, 5)]);
            }
            if ($open && $round !== null) {
                $opened = open_round_action($admin, (string) $round['round_id']);
                if (!$opened['ok']) {
                    $opened['redirect'] = wizard_url($examId, 5);
                    respond($opened);
                }
            }
            $sent = 0;
            $failed = 0;
            if ($send) {
                $batch = send_entry_batch($exam, students_without_delivery($examId), (string) $admin['username'], false);
                $sent = (int) ($batch['sent'] ?? 0);
                $failed = (int) ($batch['failed'] ?? 0);
            }
            $message = 'Exam saved.';
            if ($open) {
                $message = 'Round 1 is open.';
            }
            if ($send) {
                $message .= ' Sent ' . $sent . ' entry codes.';
                if ($failed > 0) {
                    $message .= ' ' . $failed . ' could not be sent.';
                }
            }
            respond(['ok' => true, 'message' => $message, 'redirect' => 'admin/exam.php?exam=' . rawurlencode($examId)]);
        }
        respond(['ok' => false, 'message' => 'That action is not available.', 'redirect' => wizard_url($examId, $step)]);
    }

    $round = $exam ? db_one('SELECT * FROM exam_round WHERE exam_id = ? AND round_index = 1', [$examId]) : null;
    $slotCount = $exam ? (int) db_value('SELECT COUNT(*) FROM exam_timeslot WHERE exam_id = ?', [$examId]) : 0;
    $studentCount = $exam ? (int) db_value('SELECT COUNT(*) FROM student_account WHERE exam_id = ?', [$examId]) : 0;
    $importPreview = null;
    $pendingReady = 0;
    if ($exam !== null && $step === 4) {
        $importPreview = take_import_preview($examId);
        if (is_array($importPreview) && is_array($importPreview['rows'] ?? null) && $importPreview['rows'] !== []) {
            $pendingReady = import_ready_count($importPreview['rows']);
        }
    }
    $steps = [
        1 => 'What is this exam',
        2 => 'Rounds',
        3 => 'Time slots',
        4 => 'Students and groups',
        5 => 'Access and finish',
    ];
    $done = [
        1 => $exam !== null,
        2 => $round !== null,
        3 => $slotCount > 0,
        4 => $studentCount > 0,
        5 => false,
    ];
    $body = '<ol class="wizard-steps">';
    foreach ($steps as $number => $label) {
        $classes = [];
        if ($number === $step) {
            $classes[] = 'is-current';
        } elseif (!empty($done[$number])) {
            $classes[] = 'is-done';
        }
        $class = $classes === [] ? '' : ' class="' . implode(' ', $classes) . '"';
        $body .= '<li' . $class . '>';
        if ($exam !== null || $number === 1) {
            $leave = '';
            if ($step === 4 && $number === 5) {
                $leave = ' data-import-next="1"';
            } elseif ($step === 3 && $slotCount === 0 && $number > 3) {
                $leave = ' data-slot-next="1"';
            }
            $body .= '<a href="' . e(app_url(wizard_url($examId, $number))) . '"' . $leave . '>' . e($number . '. ' . $label) . '</a>';
        } else {
            $body .= '<span>' . e($number . '. ' . $label) . '</span>';
        }
        $body .= '</li>';
    }
    $body .= '</ol>';

    if ($step === 1) {
        $mode = (string) ($exam['acceptance_mode'] ?? 'fcfs');
        $body .= '<form class="js-form" method="post" action="' . e(request_path()) . '">';
        $body .= csrf_input() . '<input type="hidden" name="action" value="step1"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
        $body .= text_field('title', 'Title', (string) ($exam['title'] ?? ''), ['required' => true]);
        $body .= text_field('subject', 'Subject', (string) ($exam['subject'] ?? ''), ['required' => true]);
        $body .= text_field('exam_code', 'Student entry code', (string) ($exam['exam_code'] ?? ''), ['required' => true, 'help' => 'Students use this code to enter. Every round shares it.']);
        $body .= text_field('slot_length_min', 'Length of one time slot', (string) ($exam['slot_length_min'] ?? '15'), ['type' => 'number', 'min' => '1', 'required' => true, 'help' => 'Minutes.']);
        $body .= '<p id="slot-length-note" class="plan-note">' . e(((int) ($exam['slot_length_min'] ?? 15)) > 0 ? 'Each group sits for ' . (int) ($exam['slot_length_min'] ?? 15) . ' minutes' : '') . '</p>';
        $body .= text_field('preference_limit', 'Choices a group can list', (string) ($exam['preference_limit'] ?? '3'), ['type' => 'number', 'min' => '1', 'required' => true]);
        if ($mode === 'sealed') {
            $body .= '<input type="hidden" name="acceptance_mode" value="sealed">';
            $body .= '<p class="form-text">Later acceptance is not available yet. This draft keeps that setting, and no time slots are assigned from the lists.</p>';
        } else {
            $body .= '<fieldset class="mb-3"><legend class="form-label">How a time slot is taken</legend><div class="choice-row">';
            $body .= '<label class="choice-card"><input type="radio" name="acceptance_mode" value="fcfs" checked> <span class="choice-title">First come, first served</span><p>Groups submit a list. Time slots are assigned when the round closes, earliest list first.</p></label>';
            $body .= '</div></fieldset>';
        }
        $body .= '<div class="d-flex gap-2"><button class="btn btn-outline-secondary" name="go" value="stay" type="submit">Save draft</button><button class="btn btn-poly" name="go" value="next" type="submit">Next</button></div></form>';
        $body .= '<script>document.getElementById("exam_code")?.setAttribute("data-live-check", location.pathname + location.search);</script>';
    }

    if ($step === 2 && $exam !== null) {
        $roundRows = db_all(
            'SELECT r.round_index, r.start_at, r.deadline, r.status,
                    (SELECT COUNT(*) FROM preference_submission p WHERE p.round_id = r.round_id) AS list_count,
                    (SELECT COUNT(*) FROM assignment a WHERE a.round_id = r.round_id) AS seat_count
             FROM exam_round r
             WHERE r.exam_id = ?
             ORDER BY r.round_index ASC',
            [$examId]
        );
        $byIndex = [];
        $maxIndex = 0;
        foreach ($roundRows as $roundRow) {
            $number = (int) $roundRow['round_index'];
            $byIndex[$number] = $roundRow;
            if ($number > $maxIndex) {
                $maxIndex = $number;
            }
        }
        if ($maxIndex < 1) {
            $maxIndex = 1;
        }
        $body .= '<form class="js-form" method="post" data-round-stepper><input type="hidden" name="csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="step2"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
        $body .= '<label class="form-label" for="round-count">Rounds</label>';
        $body .= '<div class="d-flex align-items-center gap-2 mb-2">';
        $body .= '<button class="btn btn-outline-secondary" type="button" data-round-less aria-label="Fewer rounds"><i class="fa-solid fa-minus" aria-hidden="true"></i></button>';
        $body .= '<input class="form-control round-count-input" id="round-count" data-round-count type="number" min="1" max="20" value="' . $maxIndex . '" inputmode="numeric">';
        $body .= '<button class="btn btn-outline-secondary" type="button" data-round-more aria-label="More rounds"><i class="fa-solid fa-plus" aria-hidden="true"></i></button>';
        $body .= '</div>';
        $body .= '<p class="form-text">Add a round for groups that still need a time slot. Each round has its own opening time and deadline. Finish opens round 1. Later rounds stay ready until you open them on the Rounds page. You can add up to 20.</p>';
        $body .= '<div data-round-list>';
        for ($number = 1; $number <= $maxIndex; $number++) {
            $roundRow = $byIndex[$number] ?? null;
            $fixed = $roundRow !== null && ((string) $roundRow['status'] !== 'pending' || (int) $roundRow['list_count'] > 0);
            $keep = $fixed || ($roundRow !== null && (int) $roundRow['seat_count'] > 0);
            $body .= wizard_round_block(
                $number - 1,
                $roundRow === null ? null : (string) $roundRow['start_at'],
                $roundRow === null ? null : (string) $roundRow['deadline'],
                $fixed,
                $keep
            );
        }
        $body .= '</div>';
        $body .= '<template id="wizard-round-template">' . wizard_round_block(0, null, null, false, false) . '</template>';
        $body .= '<div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="' . e(app_url(wizard_url($examId, 1))) . '">Back</a><button class="btn btn-outline-secondary" name="go" value="stay" type="submit">Save draft</button><button class="btn btn-poly" name="go" value="next" type="submit">Next</button></div></form>';
    }

    if ($step === 3 && $exam !== null) {
        $body .= '<form class="js-form" method="post" data-plan-form><input type="hidden" name="csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="add_slots"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
        $body .= '<div class="generator-grid">';
        $body .= text_field('start_date', 'Start date', '', ['id' => 'start_date', 'type' => 'date']);
        $body .= text_field('end_date', 'End date', '', ['id' => 'end_date', 'type' => 'date']);
        $body .= text_field('daily_start', 'Daily start', '09:00', ['id' => 'daily_start', 'type' => 'time']);
        $body .= text_field('daily_end', 'Daily end', '12:00', ['id' => 'daily_end', 'type' => 'time']);
        $body .= text_field('chairs', 'Parallel sessions', '1', ['id' => 'chairs', 'type' => 'number', 'min' => '1', 'max' => '20']);
        $body .= '</div>';
        $body .= '<p class="form-text" id="session-name-help">Name each session when more than one runs at the same time. Room A at 09:30 is a different seat from Room B at 09:30. The same name is used at every clock time.</p>';
        $body .= '<div id="session-names"></div><p id="plan-note" class="plan-note"></p>';
        $body .= '<button class="btn btn-poly" type="submit">Add time slots</button></form><br>';
        $slots = db_all('SELECT * FROM exam_timeslot WHERE exam_id = ? ORDER BY start_at ASC, label ASC, timeslot_id ASC', [$examId]);
        $faces = slot_faces($examId);
        $labelCounts = [];
        foreach ($faces as $face) {
            $key = mb_strtolower(trim((string) $face['label']));
            $labelCounts[$key] = ($labelCounts[$key] ?? 0) + 1;
        }
        if ($slots === []) {
            $body .= empty_state('This exam has no timeslots yet.');
        } else {
            $slotFilter = (string) ($_GET['filter'] ?? 'all');
            if (!in_array($slotFilter, ['all', 'available', 'occupied'], true)) {
                $slotFilter = 'all';
            }
            $body .= '<div class="slot-tools">';
            $body .= filter_bar('Status', ['all' => 'All', 'available' => 'Available', 'occupied' => 'Occupied'], $slotFilter);
            $body .= '<button type="button" class="btn btn-outline-danger" id="remove-selected" disabled>Remove selected</button>';
            $body .= '</div>';
            $body .= '<form id="remove-slots" class="js-form" method="post" hidden>' . csrf_input()
                . '<input type="hidden" name="action" value="remove_slots"><input type="hidden" name="exam_id" value="' . e($examId) . '"></form>';
            $body .= '<table id="slot-table" data-client-table data-maintain-meta-data="true" data-sort-name="time" data-sort-order="asc"><thead><tr>'
                . '<th data-checkbox="true" data-formatter="slotRemoveCheckbox"></th>'
                . '<th data-field="time" data-sortable="true" data-sorter="slotTimeSorter">Time</th>'
                . '<th data-field="number" data-sortable="true">Session</th>'
                . '<th data-field="status" data-sortable="true">Status</th>'
                . '<th>Action</th>'
                . '</tr></thead><tbody>';
            foreach ($slots as $slot) {
                $used = timeslot_is_used((string) $slot['timeslot_id']);
                $removable = !$used && $slot['status'] === 'available';
                $face = slot_face($faces, (string) $slot['timeslot_id']);
                $mark = slot_mark((string) $face['label'], (int) $face['number'], (int) $face['peers']);
                $body .= '<tr data-id="' . e((string) $slot['timeslot_id']) . '" data-filter="' . e((string) $slot['status']) . '" data-removable="' . ($removable ? '1' : '0') . '" data-start="' . e((string) $slot['start_at']) . '" data-number="' . e($mark) . '">';
                $body .= '<td></td>';
                $body .= '<td>' . e(hk_range((string) $slot['start_at'], (string) $slot['end_at'])) . '</td>';
                $body .= '<td>' . e($mark === '' ? '—' : $mark) . '</td>';
                $body .= '<td>' . slot_badge((string) $slot['status']) . '</td><td>';
                if ($exam['status'] !== 'completed') {
                    $rawLabel = trim((string) ($slot['label'] ?? ''));
                    $count = (int) ($labelCounts[mb_strtolower($rawLabel)] ?? 1);
                    $body .= '<button type="button" class="btn btn-link rename-session" data-id="'
                        . e((string) $slot['timeslot_id']) . '" data-name="' . e($rawLabel) . '" data-count="'
                        . e((string) $count) . '">Rename</button>';
                }
                if ($removable) {
                    $body .= '<form class="js-form" method="post"><input type="hidden" name="csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="remove_slot"><input type="hidden" name="exam_id" value="' . e($examId) . '"><input type="hidden" name="timeslot_id" value="' . e($slot['timeslot_id']) . '"><button class="btn btn-link text-danger" type="submit">Remove</button></form>';
                }
                $body .= '</td></tr>';
            }
            $body .= '</tbody></table>';
            if ($exam['status'] !== 'completed') {
                $body .= session_rename_modal($examId);
            }
        }
        $nextSlots = app_url(wizard_url($examId, 4));
        $body .= '<div class="d-flex gap-2 mt-3"><a class="btn btn-outline-secondary" href="' . e(app_url(wizard_url($examId, 2))) . '">Back</a>';
        if ($slots === []) {
            $body .= '<button type="button" class="btn btn-poly" id="step3-next" data-next="' . e($nextSlots) . '">Next</button></div>';
            $body .= '<div class="modal fade" id="slot-next-modal" tabindex="-1" aria-labelledby="slot-next-title" aria-hidden="true">';
            $body .= '<div class="modal-dialog"><div class="modal-content">';
            $body .= '<div class="modal-header"><h2 class="modal-title h5" id="slot-next-title">Time slots are not added yet</h2>';
            $body .= '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cancel"></button></div>';
            $body .= '<div class="modal-body"><p>This exam has no time slots yet. Students have no times to choose until you add some.</p>';
            $body .= '<p>Continue without time slots and the exam still has none.</p></div>';
            $body .= '<div class="modal-footer">';
            $body .= '<button type="button" class="btn btn-poly" data-bs-dismiss="modal">Add time slots</button>';
            $body .= '<button type="button" class="btn btn-outline-secondary" id="slot-next-continue">Continue without time slots</button>';
            $body .= '</div></div></div></div>';
            $body .= '<script>
            (function () {
                const modal = document.getElementById("slot-next-modal");
                const next = document.getElementById("step3-next");
                const go = document.getElementById("slot-next-continue");
                if (!modal || !go) { return; }
                let target = "";
                function open(url) {
                    target = url || "";
                    function show() {
                        if (!window.bootstrap) { window.setTimeout(show, 30); return; }
                        window.bootstrap.Modal.getOrCreateInstance(modal).show();
                    }
                    show();
                }
                if (next) {
                    next.addEventListener("click", function () {
                        open(next.getAttribute("data-next") || "");
                    });
                }
                document.querySelectorAll("[data-slot-next]").forEach(function (link) {
                    link.addEventListener("click", function (event) {
                        event.preventDefault();
                        open(link.getAttribute("href") || "");
                    });
                });
                go.addEventListener("click", function () {
                    if (target) { window.location.href = target; }
                });
            })();
            </script>';
        } else {
            $body .= '<a class="btn btn-poly" href="' . e($nextSlots) . '">Next</a></div>';
        }
        $body = '<div data-slot-minutes="' . e((string) $exam['slot_length_min']) . '">' . $body . '</div>';
    }

    if ($step === 4 && $exam !== null) {
        $body .= '<div class="example-actions">';
        $body .= '<div><a class="btn btn-outline-secondary" href="' . e(app_url('excel_example/import_grp.xlsx')) . '" download>Download group example</a><p class="form-text">Same Group ID means the same group. Empty Group Name becomes "Group" plus that ID.</p></div>';
        $body .= '<div><a class="btn btn-outline-secondary" href="' . e(app_url('excel_example/import_indv.xlsx')) . '" download>Download individual example</a><p class="form-text">Each row is a group of one. The group name is the student name. If two students share a name, the student ID is added.</p></div>';
        $body .= '</div>';
        $body .= '<form method="post" enctype="multipart/form-data" class="mt-3" id="preview-form">' . csrf_input() . '<input type="hidden" name="action" value="preview_import"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
        $body .= '<div class="file-drop"><label class="form-label" for="import_file">Spreadsheet</label><input class="form-control" type="file" id="import_file" name="import_file" accept=".xlsx" required><p class="file-drop-note" aria-live="polite">Drop an .xlsx file here, or choose a file.</p></div>';
        $body .= '<button class="btn btn-outline-secondary mt-3" type="submit" id="preview-submit">Preview</button></form>';
        $preview = $importPreview;
        if (is_array($preview) && !empty($preview['rows'])) {
            $ready = import_ready_count($preview['rows']);
            if (!empty($preview['renames'])) {
                $body .= '<p>Some existing one-person groups will be renamed so the same name is not shared.</p><ul>';
                foreach ($preview['renames'] as $rename) {
                    $body .= '<li>' . e($rename['display_name']) . '</li>';
                }
                $body .= '</ul>';
            }
            $body .= '<div class="mt-3"><table id="import-preview-table" data-client-table data-ignore-filter="true"><thead><tr><th data-sortable="true">Student ID</th><th data-sortable="true">Name</th><th data-sortable="true">Email</th><th data-sortable="true">Group</th><th data-sortable="true">Result of check</th></tr></thead><tbody>';
            foreach ($preview['rows'] as $row) {
                $body .= '<tr><td>' . e($row['student_id']) . '</td><td>' . e($row['name']) . '</td><td>' . e($row['email']) . '</td><td>' . e($row['group_name']) . '</td><td>' . e($row['result']) . '</td></tr>';
            }
            $body .= '</tbody></table></div>';
            if ($ready > 0) {
                $body .= '<form method="post" class="js-form">' . csrf_input() . '<input type="hidden" name="action" value="commit_import"><input type="hidden" name="exam_id" value="' . e($examId) . '"><button class="btn btn-poly" type="submit">Import ' . e((string) $ready) . ' ready rows</button></form>';
            }
        }
        $nextUrl = app_url(wizard_url($examId, 5));
        $body .= '<div class="d-flex gap-2 mt-3"><a class="btn btn-outline-secondary" href="' . e(app_url(wizard_url($examId, 3))) . '">Back</a>';
        $body .= '<button type="button" class="btn btn-poly" id="step4-next" data-next="' . e($nextUrl) . '" data-pending="' . e((string) $pendingReady) . '">Next</button></div>';
        $body .= '<div class="modal fade" id="import-next-modal" tabindex="-1" aria-labelledby="import-next-title" aria-hidden="true">';
        $body .= '<div class="modal-dialog"><div class="modal-content">';
        $body .= '<div class="modal-header"><h2 class="modal-title h5" id="import-next-title">Students are not imported yet</h2>';
        $body .= '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cancel"></button></div>';
        $body .= '<div class="modal-body">';
        $body .= '<div id="import-next-file" hidden><p>You chose a spreadsheet, but it has not been checked. Nothing in that file is in the exam yet.</p><p>Continue without importing and this file is left out.</p></div>';
        if ($pendingReady > 0) {
            $skipped = count($importPreview['rows']) - $pendingReady;
            $studentWord = $pendingReady === 1 ? 'student' : 'students';
            $verb = $pendingReady === 1 ? 'is' : 'are';
            $body .= '<div id="import-next-preview" hidden><p>' . e((string) $pendingReady) . ' ' . $studentWord . ' ' . $verb . ' ready in this preview. They are not in the exam until you import them.</p>';
            if ($skipped > 0) {
                $body .= '<p>' . e((string) $skipped) . ' ' . ($skipped === 1 ? 'row' : 'rows') . ' failed the check and will not be imported.</p>';
            }
            $body .= '<p>Continue without importing and this preview is deleted.</p></div>';
        }
        $body .= '</div><div class="modal-footer">';
        $body .= '<button type="button" class="btn btn-poly" id="import-check-next" hidden>Check and import, then continue</button>';
        if ($pendingReady > 0) {
            $studentWord = $pendingReady === 1 ? 'student' : 'students';
            $body .= '<form class="js-form" method="post" action="' . e(request_path()) . '" id="import-commit-next" hidden>' . csrf_input();
            $body .= '<input type="hidden" name="action" value="commit_import"><input type="hidden" name="go" value="next"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
            $body .= '<button class="btn btn-poly" type="submit" data-busy-label="Importing">Import ' . e((string) $pendingReady) . ' ' . $studentWord . ' and continue</button></form>';
        }
        $body .= '<form class="js-form" method="post" action="' . e(request_path()) . '">' . csrf_input();
        $body .= '<input type="hidden" name="action" value="discard_import"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
        $body .= '<button class="btn btn-outline-secondary" type="submit" data-busy-label="Continuing">Continue without importing</button></form>';
        $body .= '</div></div></div></div>';
        $body .= '<script>
        (function () {
            const button = document.getElementById("step4-next");
            const modal = document.getElementById("import-next-modal");
            const file = document.getElementById("import_file");
            const previewForm = document.getElementById("preview-form");
            if (!button || !modal) { return; }
            const pending = parseInt(button.getAttribute("data-pending") || "0", 10);
            function fileChosen() { return !!(file && file.files && file.files.length > 0); }
            function shouldAsk() { return fileChosen() || pending > 0; }
            function showPane() {
                const chosen = fileChosen();
                const filePane = document.getElementById("import-next-file");
                const fileAction = document.getElementById("import-check-next");
                const previewPane = document.getElementById("import-next-preview");
                const commit = document.getElementById("import-commit-next");
                if (filePane) { filePane.hidden = !chosen; }
                if (fileAction) { fileAction.hidden = !chosen; }
                if (previewPane) { previewPane.hidden = chosen; }
                if (commit) { commit.hidden = chosen; }
            }
            function openModal() {
                showPane();
                function open() {
                    if (!window.bootstrap) { window.setTimeout(open, 30); return; }
                    window.bootstrap.Modal.getOrCreateInstance(modal).show();
                }
                open();
            }
            button.addEventListener("click", function () {
                if (!shouldAsk()) { window.location.href = button.getAttribute("data-next") || window.location.href; return; }
                openModal();
            });
            document.querySelectorAll("[data-import-next]").forEach(function (link) {
                link.addEventListener("click", function (event) {
                    if (!shouldAsk()) { return; }
                    event.preventDefault();
                    openModal();
                });
            });
            const check = document.getElementById("import-check-next");
            if (check && previewForm) {
                check.addEventListener("click", function () {
                    let go = previewForm.querySelector("[data-go-next]");
                    if (!go) {
                        go = document.createElement("input");
                        go.type = "hidden";
                        go.name = "go";
                        go.value = "next_import";
                        go.setAttribute("data-go-next", "1");
                        previewForm.appendChild(go);
                    }
                    previewForm.requestSubmit();
                });
            }
            const previewButton = document.getElementById("preview-submit");
            if (previewButton && previewForm) {
                previewButton.addEventListener("click", function () {
                    const go = previewForm.querySelector("[data-go-next]");
                    if (go) { go.remove(); }
                });
            }
        })();
        </script>';
    }

    if ($step === 5 && $exam !== null) {
        $canGrant = can_grant_access($admin, $exam);
        $access = db_all(
            'SELECT u.username, u.display_name, u.role FROM exam_admin ea JOIN admin_user u ON u.username = ea.admin_username WHERE ea.exam_id = ? ORDER BY u.display_name',
            [$examId]
        );
        if ($canGrant) {
            $body .= '<form class="admin-suggest mb-3" id="admin-search-form" autocomplete="off">';
            $body .= '<label class="form-label" for="admin-q">Add an admin</label>';
            $body .= '<input class="form-control" id="admin-q" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="admin-results" placeholder="Name or username" autocomplete="off">';
            $body .= '<div id="admin-results" class="admin-suggest-list" role="listbox" hidden></div></form>';
        } else {
            $body .= '<p>Only a professor can add or remove an admin.</p>';
        }
        $body .= '<ul class="attention-list">';
        foreach ($access as $row) {
            $body .= '<li><span>' . e($row['display_name']) . ' · ' . e($row['username']) . ' · ' . e(role_label((string) $row['role'])) . '</span>';
            if ($row['username'] === $exam['created_by_admin_username']) {
                $body .= '<span class="form-text">The person who created this exam must keep access.</span>';
            } elseif ($canGrant) {
                $body .= '<form class="js-form" method="post">' . csrf_input() . '<input type="hidden" name="action" value="revoke"><input type="hidden" name="exam_id" value="' . e($examId) . '"><input type="hidden" name="username" value="' . e($row['username']) . '"><button class="btn btn-link text-danger" type="submit">Remove</button></form>';
            }
            $body .= '</li>';
        }
        $body .= '</ul>';
        $mailReady = mail_is_configured();
        $body .= '<form class="js-form" method="post">' . csrf_input() . '<input type="hidden" name="action" value="finish"><input type="hidden" name="exam_id" value="' . e($examId) . '">';
        $body .= textarea_field('email_message', 'Message to students', (string) ($exam['email_message'] ?? ''), ['rows' => 4, 'help' => 'Added to every entry email. Leave this blank to send only the entry code.']);
        $body .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="send_now" id="send_now" value="1"' . ($mailReady ? '' : ' disabled') . '><label class="form-check-label" for="send_now">Send each student their entry code now</label></div>';
        if (!$mailReady) {
            $body .= '<p class="form-text">Email is not configured. Finish without sending.</p>';
        }
        $body .= '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="open_now" id="open_now" value="1"><label class="form-check-label" for="open_now">Open round 1 now</label></div>';
        $body .= '<div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="' . e(app_url(wizard_url($examId, 4))) . '">Back</a><button class="btn btn-poly" type="submit">Finish</button></div></form>';
        if ($canGrant) {
            $searchBoot = json_encode([
                'csrf' => csrf_input() . '<input type="hidden" name="action" value="grant"><input type="hidden" name="exam_id" value="' . e($examId) . '">',
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $body .= '<script>document.addEventListener("DOMContentLoaded", function () { if (window.bindAdminSuggest) { window.bindAdminSuggest(' . $searchBoot . '); } });</script>';
        }
    }

    $slotMinutes = (int) ($exam['slot_length_min'] ?? 0);
    $crumbs = [
        ['label' => 'Exams', 'href' => app_url('admin/exams.php')],
        ['label' => $exam['title'] ?? 'New exam', 'href' => ''],
    ];
    if ($exam !== null && (string) ($exam['exam_code'] ?? '') !== '') {
        $crumbs[1]['note'] = (string) $exam['exam_code'];
    }
    render_admin($admin, [
        'title' => 'New exam',
        'subtitle' => 'Set up one oral exam. You can save a draft at any step.',
        'nav' => 'exams',
        'crumbs' => $crumbs,
    ], $body);
} catch (Throwable $e) {
    error_log($e->__toString());
    if (wants_json()) {
        json_out(['ok' => false, 'message' => friendly_exception($e)], 500);
    }
    render_error_page('The service is not available right now. Try again later.');
}
