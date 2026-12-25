<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function plan_timeslots(
    string $startDate,
    string $endDate,
    string $dailyStart,
    string $dailyEnd,
    int $slotMinutes,
    int $chairs,
    array $labels = []
): array {
    $errors = [];
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate, hk_zone());
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $endDate, hk_zone());
    $dayStart = DateTimeImmutable::createFromFormat('!H:i', $dailyStart, hk_zone());
    $dayEnd = DateTimeImmutable::createFromFormat('!H:i', $dailyEnd, hk_zone());
    if (!$start || !$end) {
        $errors[] = 'Choose a start date and an end date.';
    } elseif ($end < $start) {
        $errors[] = 'The end date must be on or after the start date.';
    }
    if (!$dayStart || !$dayEnd) {
        $errors[] = 'Choose the daily start and daily end.';
    } elseif ($dayEnd <= $dayStart) {
        $errors[] = 'The daily end must be after the daily start.';
    }
    if ($slotMinutes < 1) {
        $errors[] = 'Enter the length of one time slot.';
    }
    if ($chairs < 1) {
        $errors[] = 'Enter at least one session.';
    } elseif ($chairs > 20) {
        $errors[] = 'Enter 20 sessions or fewer.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'clocks' => 0, 'total' => 0, 'rows' => []];
    }

    $rows = [];
    $clocks = 0;
    for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
        $cursor = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i',
            $day->format('Y-m-d') . ' ' . $dayStart->format('H:i'),
            hk_zone()
        );
        $limit = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i',
            $day->format('Y-m-d') . ' ' . $dayEnd->format('H:i'),
            hk_zone()
        );
        if (!$cursor || !$limit) {
            continue;
        }
        while (true) {
            $slotEnd = $cursor->modify('+' . $slotMinutes . ' minutes');
            if ($slotEnd > $limit) {
                break;
            }
            $clocks++;
            for ($chair = 0; $chair < $chairs; $chair++) {
                $rows[] = [
                    'start_at' => $cursor->format('Y-m-d H:i:s'),
                    'end_at' => $slotEnd->format('Y-m-d H:i:s'),
                    'label' => trim((string) ($labels[$chair] ?? '')),
                ];
            }
            $cursor = $slotEnd;
        }
    }

    return [
        'ok' => true,
        'errors' => [],
        'clocks' => $clocks,
        'chairs' => $chairs,
        'total' => count($rows),
        'rows' => $rows,
        'labels' => $labels,
        'message' => timeslot_plan_message($clocks, $chairs, count($rows), $labels),
    ];
}

function timeslot_plan_message(int $clocks, int $chairs, int $total, array $labels = []): string
{
    if ($total < 1) {
        return 'No time slots fall in that range. Check the daily start and end.';
    }
    $text = 'This will add ' . $total . ' time slots. ' . $clocks . ' clock times, ' . $chairs . ' time slots each.';
    $names = [];
    foreach ($labels as $label) {
        $label = trim((string) $label);
        if ($label !== '') {
            $names[] = $label;
        }
    }
    if ($names !== []) {
        $text .= ' Sessions: ' . implode(', ', $names) . '.';
    }
    return $text;
}

function session_labels_from_input(array $input, int $chairs): array
{
    if ($chairs < 1) {
        return ['ok' => false, 'errors' => ['Enter at least one session.'], 'labels' => []];
    }
    if ($chairs > 20) {
        return ['ok' => false, 'errors' => ['Enter 20 sessions or fewer.'], 'labels' => []];
    }
    $raw = $input['labels'] ?? [];
    if (!is_array($raw)) {
        $raw = [];
    }
    $labels = [];
    $seen = [];
    $errors = [];
    for ($i = 0; $i < $chairs; $i++) {
        $label = trim((string) ($raw[$i] ?? ''));
        if (mb_strlen($label) > 64) {
            $errors[] = 'A session name must be 64 characters or fewer.';
        }
        if ($chairs > 1 && $label === '') {
            $errors[] = 'Name each session. Two seats at the same time need different names.';
        }
        $key = mb_strtolower($label);
        if ($label !== '' && isset($seen[$key])) {
            $errors[] = 'Use a different name for each session.';
        }
        if ($label !== '') {
            $seen[$key] = true;
        }
        $labels[] = $label;
    }
    return ['ok' => $errors === [], 'errors' => array_values(array_unique($errors)), 'labels' => $labels];
}

function session_name_clash(string $examId, array $rows): ?string
{
    $existing = db_all(
        'SELECT start_at, end_at, label FROM exam_timeslot WHERE exam_id = ?',
        [$examId]
    );
    $at = [];
    foreach ($existing as $row) {
        $interval = (string) $row['start_at'] . '|' . (string) $row['end_at'];
        $at[$interval][] = mb_strtolower(trim((string) $row['label']));
    }
    foreach ($rows as $row) {
        $interval = (string) $row['start_at'] . '|' . (string) $row['end_at'];
        $label = trim((string) ($row['label'] ?? ''));
        $key = mb_strtolower($label);
        $taken = $at[$interval] ?? [];
        if ($taken !== [] && $label === '') {
            return 'This clock time already has a time slot. Name the new session.';
        }
        if ($label !== '' && in_array($key, $taken, true)) {
            return $label . ' already has a time slot at that time.';
        }
        $at[$interval][] = $key;
    }
    return null;
}

function slot_faces(string $examId): array
{
    $rows = db_all(
        'SELECT timeslot_id, start_at, label FROM exam_timeslot WHERE exam_id = ? ORDER BY start_at ASC, timeslot_id ASC',
        [$examId]
    );
    $counts = [];
    foreach ($rows as $row) {
        $key = (string) $row['start_at'];
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
    $seen = [];
    $map = [];
    foreach ($rows as $row) {
        $key = (string) $row['start_at'];
        $seen[$key] = ($seen[$key] ?? 0) + 1;
        $map[(string) $row['timeslot_id']] = [
            'number' => $seen[$key],
            'peers' => $counts[$key],
            'label' => (string) $row['label'],
        ];
    }
    return $map;
}

function slot_face(array $faces, string $timeslotId): array
{
    return $faces[$timeslotId] ?? ['number' => 0, 'peers' => 1, 'label' => ''];
}

function slot_number_map(string $examId): array
{
    $numbers = [];
    foreach (slot_faces($examId) as $id => $face) {
        $numbers[$id] = $face['number'];
    }
    return $numbers;
}

function session_rename_modal(string $examId): string
{
    $html = modal_start('rename-session', 'Rename this session', 'rename_session', ['exam_id' => $examId]);
    $html .= '<input type="hidden" name="timeslot_id" id="rename-id" value="">';
    $html .= '<p id="rename-text"></p>';
    $html .= text_field('label', 'Session name', '', [
        'id' => 'rename-label',
        'maxlength' => '64',
        'help' => 'The same name is used on every time of this session.',
    ]);
    $html .= modal_end('Rename session');
    return $html;
}

function timeslot_is_used(string $timeslotId): bool
{
    $choices = (int) db_value('SELECT COUNT(*) FROM preference_choice WHERE timeslot_id = ?', [$timeslotId]);
    $assigned = (int) db_value('SELECT COUNT(*) FROM assignment WHERE timeslot_id = ?', [$timeslotId]);
    return $choices > 0 || $assigned > 0;
}
