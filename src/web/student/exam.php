<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/bootstrap.php';
require_once __DIR__ . '/copy.php';

try {
    if (($_SESSION['actor'] ?? '') === 'teacher') {
        if (current_admin() !== null) {
            redirect_to('admin/index.php');
        }
        redirect_to('index.php');
    }
    $student = current_student();
    if ($student === null) {
        redirect_to(($_SESSION['actor'] ?? '') === 'student' ? 'student/index.php' : 'index.php');
    }
    $examId = (string) $student['exam_id'];
    $studentId = (string) $student['student_id'];
    $exam = db_one(
        'SELECT exam_id, title, subject, exam_code, status, acceptance_mode, preference_limit, slot_length_min
         FROM exam WHERE exam_id = ?',
        [$examId]
    );
    if ($exam === null) {
        render_error_page('The service is not available right now. Try again later.');
        exit;
    }

    $justSaved = !empty($_SESSION['student_just_saved']);
    unset($_SESSION['student_just_saved']);

    $group = db_one(
        'SELECT g.group_id, g.display_name
         FROM group_member gm
         JOIN project_group g ON g.group_id = gm.group_id
         WHERE gm.student_id = ? AND gm.exam_id = ?',
        [$studentId, $examId]
    );
    $members = [];
    if ($group !== null) {
        $members = db_all(
            'SELECT sa.display_name
             FROM group_member gm
             JOIN student_account sa ON sa.student_id = gm.student_id AND sa.exam_id = gm.exam_id
             WHERE gm.group_id = ?
             ORDER BY sa.display_name ASC, sa.student_id ASC',
            [$group['group_id']]
        );
    }
    $count = count($members);
    $rounds = db_all(
        'SELECT round_id, round_index, start_at, deadline, status
         FROM exam_round WHERE exam_id = ? ORDER BY round_index ASC',
        [$examId]
    );
    $now = hk_now()->format('Y-m-d H:i:s');
    $assignment = null;
    $submissions = [];
    $choiceRows = [];
    if ($group !== null) {
        $assignment = db_one(
            'SELECT a.source, a.selected_choice_id, a.timeslot_id, t.start_at, t.end_at, t.label, t.status
             FROM assignment a
             LEFT JOIN exam_timeslot t ON t.timeslot_id = a.timeslot_id
             WHERE a.group_id = ?',
            [$group['group_id']]
        );
        $submissions = db_all(
            'SELECT ps.submission_id, ps.round_id, ps.submitted_by_student_id, ps.status, ps.submitted_at,
                    er.round_index, sa.display_name AS sender_name
             FROM preference_submission ps
             JOIN exam_round er ON er.round_id = ps.round_id
             LEFT JOIN student_account sa
               ON sa.student_id = ps.submitted_by_student_id AND sa.exam_id = ?
             WHERE ps.group_id = ?
             ORDER BY ps.submitted_at ASC, ps.submission_id ASC',
            [$examId, $group['group_id']]
        );
        $choiceRows = db_all(
            'SELECT pc.choice_id, pc.submission_id, pc.timeslot_id, pc.priority,
                    t.start_at, t.end_at, t.label, t.status
             FROM preference_choice pc
             JOIN preference_submission ps ON ps.submission_id = pc.submission_id
             JOIN exam_timeslot t ON t.timeslot_id = pc.timeslot_id
             WHERE ps.group_id = ?
             ORDER BY pc.priority ASC, pc.choice_id ASC',
            [$group['group_id']]
        );
    }
    $faces = slot_faces($examId);
    $bySubmission = student_choice_map($choiceRows);
    $view = student_pick_view($exam, $group !== null, $assignment !== null, $rounds, $now);
    $primaryRound = ($view['state'] ?? '') === 'choose' ? (string) $view['round']['round_id'] : null;
    $primary = $group === null ? null : student_latest_current($submissions, $primaryRound);
    $primaryId = $primary === null ? '' : (string) $primary['submission_id'];
    $primaryChoices = $primaryId === '' ? [] : ($bySubmission[$primaryId] ?? []);

    $lines = student_state_lines($view, $exam, $count, $group);
    $switchExam = count(student_exam_catalog()) > 1;
    $home = app_url($switchExam ? 'student/index.php' : 'student/exam.php');
    $body = '<a class="skip-link" href="#content">Skip to content</a>'
        . '<header class="topbar"><div class="topbar-inner">'
        . '<a class="brand" href="' . e($home) . '">Batch Meeting Scheduler</a>'
        . '<div class="topbar-user">'
        . ($switchExam
            ? '<a class="change-exam" href="' . e(app_url('student/index.php')) . '">Change exam</a>'
            : '')
        . '<span class="topbar-name">' . e((string) $student['display_name']) . '</span>'
        . sign_out_form()
        . '</div></div></header>'
        . '<main class="student-main" id="content">'
        . '<h1>' . e((string) $exam['title']) . '</h1>'
        . '<p class="page-subtitle">' . e((string) $exam['subject']) . '</p>'
        . '<p class="entry-code"><span class="entry-label">Entry code</span> ' . e((string) $exam['exam_code']) . '</p>';

    $times = '';
    if ($primaryChoices !== []) {
        $times = student_readonly_html($count, $primary, $primaryChoices, $faces, $studentId, $justSaved);
    }
    $earlier = student_earlier_html($submissions, $bySubmission, $faces, $primaryId);
    $people = student_many($count) && $group !== null
        ? student_people_html((string) $group['display_name'], $members)
        : '';

    if (($view['state'] ?? '') === 'seated' && $assignment !== null) {
        $priority = student_priority_on($assignment, $primary, $bySubmission);
        $body .= student_ticket_html($count, $assignment, $faces, $priority);
        $body .= $people;
        $body .= $times;
        $body .= $earlier;
    } else {
        $body .= student_lines_html($lines);
        if (($view['state'] ?? '') === 'choose' && $group !== null) {
            $body .= student_form_html($exam, $count, $primaryChoices, $faces, $primary, $studentId, $justSaved);
        } else {
            $body .= $times;
        }
        $body .= $earlier;
        $body .= $people;
    }
    $body .= student_account_html($student);
    if (($view['state'] ?? '') === 'choose' && $primary !== null && $group !== null) {
        $body .= student_change_modal($count, (string) $group['display_name'], (string) $exam['acceptance_mode']);
    }
    $body .= '</main>';
    render_student_page((string) $exam['title'] . ' · Batch Meeting Scheduler', $body);
} catch (Throwable $e) {
    page_fail($e);
}

function student_slot_phrase(array $slot, array $faces): string
{
    $face = slot_face($faces, (string) ($slot['timeslot_id'] ?? ''));
    $rowLabel = trim((string) ($slot['label'] ?? ''));
    if (trim((string) ($face['label'] ?? '')) === '' && $rowLabel !== '') {
        $face['label'] = $rowLabel;
    }
    $start = isset($slot['start_at']) ? (string) $slot['start_at'] : null;
    $end = isset($slot['end_at']) ? (string) $slot['end_at'] : null;
    return range_face($start, $end, $face);
}

function student_choice_map(array $rows): array
{
    $map = [];
    foreach ($rows as $row) {
        $map[(string) $row['submission_id']][] = $row;
    }
    return $map;
}

function student_latest_current(array $submissions, ?string $roundId): ?array
{
    $best = null;
    foreach ($submissions as $submission) {
        if ((string) $submission['status'] !== 'current') {
            continue;
        }
        if ($roundId !== null && (string) $submission['round_id'] !== $roundId) {
            continue;
        }
        if ($best === null) {
            $best = $submission;
            continue;
        }
        $byTime = strcmp((string) $submission['submitted_at'], (string) $best['submitted_at']);
        $later = $byTime > 0
            || ($byTime === 0 && strcmp((string) $submission['submission_id'], (string) $best['submission_id']) > 0);
        if ($later) {
            $best = $submission;
        }
    }
    return $best;
}

function student_pick_view(array $exam, bool $hasGroup, bool $seated, array $rounds, string $now): array
{
    if (!$hasGroup) {
        return ['state' => 'none'];
    }
    if ($seated) {
        return ['state' => 'seated'];
    }
    if ((string) $exam['status'] === 'draft') {
        return ['state' => 'draft'];
    }
    if ((string) $exam['status'] === 'completed') {
        return ['state' => 'finished'];
    }
    $open = student_first_round($rounds, static function (array $round) use ($now): bool {
        return (string) $round['status'] === 'open'
            && $now < (string) $round['deadline'];
    });
    if ($open !== null) {
        return ['state' => 'choose', 'round' => $open];
    }
    $upcoming = student_first_round($rounds, static function (array $round): bool {
        return (string) $round['status'] === 'pending';
    });
    if ($upcoming !== null) {
        return ['state' => 'upcoming', 'round' => $upcoming];
    }
    $closed = null;
    foreach ($rounds as $round) {
        $past = (string) $round['deadline'] <= $now;
        $shut = in_array((string) $round['status'], ['closed', 'matched'], true)
            || ((string) $round['status'] === 'open' && $past);
        if (!$shut && !$past) {
            continue;
        }
        if ($closed === null || (int) $round['round_index'] > (int) $closed['round_index']) {
            $closed = $round;
        }
    }
    if ($closed !== null) {
        return ['state' => 'closed', 'round' => $closed];
    }
    return ['state' => 'draft'];
}

function student_first_round(array $rounds, callable $match): ?array
{
    $found = null;
    foreach ($rounds as $round) {
        if (!$match($round)) {
            continue;
        }
        if ($found === null || (int) $round['round_index'] < (int) $found['round_index']) {
            $found = $round;
        }
    }
    return $found;
}

function student_state_lines(array $view, array $exam, int $count, ?array $group): array
{
    $state = (string) ($view['state'] ?? '');
    if ($state === 'none') {
        return [student_not_on_exam_line()];
    }
    if ($state === 'draft') {
        return [student_draft_line()];
    }
    if ($state === 'finished') {
        return [student_finished_line($count)];
    }
    if ($state === 'upcoming') {
        $round = $view['round'];
        $index = (int) $round['round_index'];
        $lines = [student_upcoming_line($index, hk_full((string) $round['start_at']), hk_full((string) $round['deadline']))];
        if ((string) $exam['acceptance_mode'] === 'sealed') {
            $lines[] = 'Times are not given out from these choices yet.';
            $lines[] = '1 is the time you want most.';
            if (student_many($count)) {
                $lines[] = 'Anyone in the group can save.';
            }
        } else {
            $lines[] = 'Earlier choices go first.';
            $lines[] = student_many($count)
                ? 'Anyone in the group can save. Saving does not take a time.'
                : 'Saving does not take a time.';
            $lines[] = '1 is the time you want most.';
            $lines[] = student_result_line($index);
        }
        $later = student_following_round_line((string) $exam['exam_id'], $index, $count);
        if ($later !== null) {
            $lines[] = $later;
        }
        return $lines;
    }
    if ($state === 'choose' && $group !== null) {
        $round = $view['round'];
        $index = (int) $round['round_index'];
        $lines = student_open_lines(
            $count,
            (string) $group['display_name'],
            $index,
            hk_full((string) $round['deadline']),
            (string) $exam['acceptance_mode']
        );
        $lines[] = student_length_line((int) $exam['slot_length_min']);
        $lines[] = student_limit_line($count, (int) $exam['preference_limit']);
        if ((string) $exam['acceptance_mode'] !== 'sealed') {
            $lines[] = 'Earlier choices go first.';
            $lines[] = student_result_line($index);
        }
        $later = student_following_round_line((string) $exam['exam_id'], $index, $count);
        if ($later !== null) {
            $lines[] = $later;
        }
        return $lines;
    }
    if ($state === 'closed' && $group !== null) {
        $round = $view['round'];
        $roundId = (string) $round['round_id'];
        $groupId = (string) $group['group_id'];
        $hadSubmission = (int) db_value(
            'SELECT COUNT(*) FROM preference_submission WHERE round_id = ? AND group_id = ?',
            [$roundId, $groupId]
        ) > 0;
        $hadChoices = (int) db_value(
            'SELECT COUNT(*) FROM preference_choice c
             JOIN preference_submission s ON s.submission_id = c.submission_id
             WHERE s.round_id = ? AND s.group_id = ?',
            [$roundId, $groupId]
        ) > 0;
        $matched = (int) db_value(
            'SELECT COUNT(*) FROM match_run WHERE round_id = ? AND completed_at IS NOT NULL',
            [$roundId]
        ) > 0;
        return student_closed_lines(
            $count,
            (int) $round['round_index'],
            hk_full((string) $round['deadline']),
            (string) $exam['acceptance_mode'] === 'sealed',
            $matched,
            $hadChoices,
            $hadSubmission
        );
    }
    return [];
}

function student_priority_on(?array $assignment, ?array $primary, array $bySubmission): ?int
{
    if ($assignment === null || $primary === null) {
        return null;
    }
    $choices = $bySubmission[(string) $primary['submission_id']] ?? [];
    $selected = trim((string) ($assignment['selected_choice_id'] ?? ''));
    if ($selected !== '') {
        foreach ($choices as $choice) {
            if ((string) $choice['choice_id'] === $selected) {
                return (int) $choice['priority'];
            }
        }
    }
    $slotId = (string) ($assignment['timeslot_id'] ?? '');
    foreach ($choices as $choice) {
        if ((string) $choice['timeslot_id'] === $slotId) {
            return (int) $choice['priority'];
        }
    }
    return null;
}

function student_following_round_line(string $examId, int $afterIndex, int $count): ?string
{
    $later = db_one(
        'SELECT round_index, start_at, deadline
         FROM exam_round
         WHERE exam_id = ? AND round_index > ? AND status IN ("pending", "open")
         ORDER BY round_index ASC
         LIMIT 1',
        [$examId, $afterIndex]
    );
    if ($later === null) {
        return null;
    }
    return student_later_line(
        $count,
        (int) $later['round_index'],
        hk_full((string) $later['start_at']),
        hk_full((string) $later['deadline'])
    );
}

function student_lines_html(array $lines): string
{
    if ($lines === []) {
        return '';
    }
    $html = '<div class="state-lines student-block">';
    foreach ($lines as $line) {
        $html .= '<p>' . e($line) . '</p>';
    }
    $html .= '</div>';
    return $html;
}

function student_ticket_html(int $count, array $assignment, array $faces, ?int $priority): string
{
    $why = student_assignment_line($count, (string) ($assignment['source'] ?? 'fcfs'), $priority);
    return '<section class="time-ticket">'
        . '<h2>' . e(student_time_title($count)) . '</h2>'
        . '<p class="ticket-when">' . e(student_slot_phrase($assignment, $faces)) . '</p>'
        . '<p class="ticket-why">' . e($why) . '</p>'
        . '</section>';
}

function student_rows_html(array $choices, array $faces, bool $edit): string
{
    $html = '';
    $rank = 0;
    foreach ($choices as $choice) {
        $rank++;
        $phrase = student_slot_phrase($choice, $faces);
        if (!$edit) {
            $html .= '<li class="time-row"><span class="time-rank">' . $rank . '</span>'
                . '<span class="time-phrase">' . e($phrase) . '</span></li>';
            continue;
        }
        $taken = (string) ($choice['status'] ?? '') !== 'available';
        $html .= '<li class="time-row" data-phrase="' . e($phrase) . '"' . ($taken ? ' data-taken="1"' : '') . '>'
            . '<span class="time-handle" aria-hidden="true"></span>'
            . '<span class="time-rank">' . $rank . '</span>'
            . '<span class="time-phrase">' . e($phrase) . '</span>'
            . '<span class="time-actions">'
            . ($taken ? '<span class="time-flag">Taken</span>' : '')
            . '<button type="button" class="time-remove">Remove</button>'
            . '</span>'
            . '<input type="hidden" name="choices[]" value="' . e((string) $choice['timeslot_id']) . '">'
            . '</li>';
    }
    return $html;
}

function student_saved_by_html(int $count, array $primary, string $studentId): string
{
    $name = trim((string) ($primary['sender_name'] ?? ''));
    if ($name === '') {
        $name = 'A student';
    }
    $line = student_saved_by_line(
        $count,
        (string) $primary['submitted_by_student_id'] === $studentId,
        $name,
        hk_full((string) $primary['submitted_at'])
    );
    return '<p class="saved-by">' . e($line) . '</p>';
}

function student_readonly_html(
    int $count,
    ?array $primary,
    array $choices,
    array $faces,
    string $studentId,
    bool $justSaved
): string {
    if ($choices === [] || $primary === null) {
        return '';
    }
    $class = 'panel times-panel student-block' . ($justSaved ? ' is-just-saved' : '');
    return '<section class="' . $class . '">'
        . '<div class="times-heading"><h2>Times you chose</h2>' . submission_badge('current') . '</div>'
        . '<ol class="time-list is-quiet">' . student_rows_html($choices, $faces, false) . '</ol>'
        . student_saved_by_html($count, $primary, $studentId)
        . '</section>';
}

function student_catalog(string $examId, array $faces): array
{
    $slots = db_all(
        'SELECT timeslot_id, start_at, end_at, label, status FROM exam_timeslot WHERE exam_id = ? AND status = "available"',
        [$examId]
    );
    usort($slots, static function (array $a, array $b): int {
        $byStart = strcmp((string) $a['start_at'], (string) $b['start_at']);
        if ($byStart !== 0) {
            return $byStart;
        }
        $byLabel = strcmp(mb_strtolower(trim((string) $a['label'])), mb_strtolower(trim((string) $b['label'])));
        if ($byLabel !== 0) {
            return $byLabel;
        }
        return strcmp((string) $a['timeslot_id'], (string) $b['timeslot_id']);
    });
    $catalog = [];
    foreach ($slots as $slot) {
        $catalog[] = [
            'id' => (string) $slot['timeslot_id'],
            'phrase' => student_slot_phrase($slot, $faces),
        ];
    }
    return $catalog;
}

function student_form_html(
    array $exam,
    int $count,
    array $choices,
    array $faces,
    ?array $primary,
    string $studentId,
    bool $justSaved
): string {
    $catalog = student_catalog((string) $exam['exam_id'], $faces);
    $chosen = [];
    foreach ($choices as $choice) {
        $chosen[(string) $choice['timeslot_id']] = true;
    }
    $remaining = [];
    foreach ($catalog as $item) {
        if (!isset($chosen[$item['id']])) {
            $remaining[] = $item;
        }
    }
    $atLimit = count($choices) >= (int) $exam['preference_limit'];
    $json = json_encode(
        $catalog,
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    if ($json === false) {
        $json = '[]';
    }
    $class = 'panel times-panel student-block' . ($justSaved ? ' is-just-saved' : '');
    $html = '<section class="' . $class . '">';
    if ($primary !== null) {
        $html .= '<div class="times-heading"><h2>Times you chose</h2>' . submission_badge('current') . '</div>';
    }
    $html .= '<form id="times-form" method="post" action="' . e(app_url('student/save.php')) . '" autocomplete="off"'
        . ' data-limit="' . e((string) (int) $exam['preference_limit']) . '">'
        . csrf_input()
        . '<ol class="time-list" id="time-list">' . student_rows_html($choices, $faces, true) . '</ol>'
        . '<p id="times-error" class="times-error" role="alert" tabindex="-1" hidden></p>'
        . '<p id="rank-live" class="visually-hidden" aria-live="polite" aria-atomic="true"></p>';
    if ($primary !== null) {
        $html .= student_saved_by_html($count, $primary, $studentId);
    }
    $disabled = ($atLimit || $remaining === []) ? ' disabled' : '';
    $html .= '<div class="add-row" id="add-row"' . ($remaining === [] ? ' hidden' : '') . '>'
        . '<label for="add-time">Add a time</label>'
        . '<select id="add-time"' . $disabled . '>';
    foreach ($remaining as $item) {
        $html .= '<option value="' . e($item['id']) . '">' . e($item['phrase']) . '</option>';
    }
    $html .= '</select>'
        . '<button type="button" class="btn btn-outline-secondary" id="add-time-button"' . $disabled . '>Add</button>'
        . '</div>'
        . '<p id="no-open-time" class="student-note"' . ($remaining === [] ? '' : ' hidden') . '>No open time can be added.</p>';
    if ($primary === null) {
        $html .= '<div class="form-actions"><button type="submit" class="btn btn-poly" id="save-times">Save times</button></div>';
    }
    $html .= '</form>';
    $html .= '<script type="application/json" id="open-times">' . $json . '</script>';
    if ($primary !== null) {
        $html .= '<div class="form-actions"><button type="button" class="btn btn-poly" id="change-times-open"'
            . ' data-bs-toggle="modal" data-bs-target="#change-times">Change times</button></div>';
    }
    $html .= '</section>';
    return $html;
}

function student_change_modal(int $count, string $groupName, string $mode): string
{
    return '<div class="modal fade" id="change-times" tabindex="-1" aria-labelledby="change-times-title" aria-hidden="true">'
        . '<div class="modal-dialog"><div class="modal-content">'
        . '<div class="modal-header"><h2 class="modal-title h5" id="change-times-title">'
        . e(student_change_title($count, $groupName)) . '</h2>'
        . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cancel"></button></div>'
        . '<div class="modal-body"><p>' . e(student_change_body($count, $groupName, $mode)) . '</p></div>'
        . '<div class="modal-footer">'
        . '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="change-cancel">Cancel</button>'
        . '<button type="submit" class="btn btn-poly" form="times-form" id="change-times-submit">Change times</button>'
        . '</div></div></div></div>';
}

function student_sender_name(array $submission): string
{
    $name = trim((string) ($submission['sender_name'] ?? ''));
    return $name === '' ? 'A student' : $name;
}

function student_earlier_html(array $submissions, array $bySubmission, array $faces, string $primaryId): string
{
    $items = [];
    foreach ($submissions as $submission) {
        if ((string) $submission['submission_id'] === $primaryId) {
            continue;
        }
        $items[] = $submission;
    }
    if ($items === []) {
        return '';
    }
    usort($items, static function (array $a, array $b): int {
        $byTime = strcmp((string) $b['submitted_at'], (string) $a['submitted_at']);
        if ($byTime !== 0) {
            return $byTime;
        }
        return strcmp((string) $b['submission_id'], (string) $a['submission_id']);
    });
    $html = '<section class="earlier student-block"><h2>Earlier times</h2>';
    foreach ($items as $submission) {
        $when = e(hk_full((string) $submission['submitted_at']));
        $who = e(student_sender_name($submission));
        $choices = $bySubmission[(string) $submission['submission_id']] ?? [];
        $list = '<ol class="time-list is-quiet">' . student_rows_html($choices, $faces, false) . '</ol>';
        if ((string) $submission['status'] === 'current') {
            $html .= '<article class="earlier-item"><p class="earlier-meta"><span class="earlier-round">Round '
                . e((string) (int) $submission['round_index']) . '</span><span>' . $when . '</span><span>'
                . $who . '</span></p>' . $list . '</article>';
            continue;
        }
        $html .= '<details class="earlier-item"><summary>' . submission_badge('superseded')
            . '<span>' . $when . '</span><span>' . $who . '</span></summary>' . $list . '</details>';
    }
    $html .= '</section>';
    return $html;
}

function student_people_html(string $name, array $members): string
{
    $html = '<section class="people student-block"><h2>' . e($name) . '</h2><ul class="people-list">';
    foreach ($members as $member) {
        $html .= '<li>' . e((string) $member['display_name']) . '</li>';
    }
    $html .= '</ul></section>';
    return $html;
}

function student_account_html(array $student): string
{
    return '<section class="account student-block"><h2>Your account</h2>'
        . '<dl class="account-list">'
        . '<dt>Name</dt><dd>' . e((string) $student['display_name']) . '</dd>'
        . '<dt>Login name</dt><dd>' . e((string) $student['student_id']) . '</dd>'
        . '<dt>Email</dt><dd>' . e((string) $student['email']) . '</dd>'
        . '</dl><p class="student-note">You cannot change these.</p></section>';
}
