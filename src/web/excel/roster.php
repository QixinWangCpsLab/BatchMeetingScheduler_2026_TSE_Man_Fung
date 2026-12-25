<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/write.php';

function export_roster(array $exam, string $adminUsername): array
{
    $rows = db_all(
        'SELECT s.student_id, s.display_name, s.email, s.is_active,
                g.group_id, g.display_name AS group_name,
                t.timeslot_id, t.start_at, t.end_at, t.label,
                r.round_index
         FROM student_account s
         LEFT JOIN group_member gm ON gm.student_id = s.student_id AND gm.exam_id = s.exam_id
         LEFT JOIN project_group g ON g.group_id = gm.group_id
         LEFT JOIN assignment a ON a.group_id = g.group_id
         LEFT JOIN exam_timeslot t ON t.timeslot_id = a.timeslot_id
         LEFT JOIN exam_round r ON r.round_id = a.round_id
         WHERE s.exam_id = ?',
        [$exam['exam_id']]
    );
    if ($rows === []) {
        return ['ok' => false, 'message' => 'This exam has no students yet.'];
    }
    usort($rows, static function (array $a, array $b): int {
        $aMissing = (string) ($a['group_id'] ?? '') === '';
        $bMissing = (string) ($b['group_id'] ?? '') === '';
        if ($aMissing !== $bMissing) {
            return $aMissing ? 1 : -1;
        }
        $byGroup = strcasecmp((string) ($a['group_name'] ?? ''), (string) ($b['group_name'] ?? ''));
        if ($byGroup !== 0) {
            return $byGroup;
        }
        $byName = strcasecmp((string) $a['display_name'], (string) $b['display_name']);
        if ($byName !== 0) {
            return $byName;
        }
        return strcmp((string) $a['student_id'], (string) $b['student_id']);
    });
    $faces = slot_faces((string) $exam['exam_id']);
    $buckets = [];
    $waiting = [];
    foreach ($rows as $row) {
        if ((string) ($row['timeslot_id'] ?? '') === '') {
            $waiting[] = $row;
            continue;
        }
        $label = trim((string) ($row['label'] ?? ''));
        $key = mb_strtolower($label);
        if (!isset($buckets[$key])) {
            $buckets[$key] = [
                'label' => $label,
                'start' => (string) $row['start_at'],
                'rows' => [],
            ];
        }
        if ((string) $row['start_at'] < $buckets[$key]['start']) {
            $buckets[$key]['start'] = (string) $row['start_at'];
        }
        $buckets[$key]['rows'][] = $row;
    }
    uasort($buckets, static function (array $left, array $right): int {
        return [$left['start'], mb_strtolower($left['label'])] <=> [$right['start'], mb_strtolower($right['label'])];
    });
    $usedTitles = [];
    $sheets = [];
    foreach ($buckets as $bucket) {
        $title = roster_sheet_title($bucket['label'] === '' ? 'Unnamed' : $bucket['label'], $usedTitles);
        $sheets[$title] = roster_sheet_rows($bucket['rows'], $faces);
    }
    if ($waiting !== []) {
        $title = roster_sheet_title('No time slot', $usedTitles);
        $sheets[$title] = roster_sheet_rows($waiting, $faces);
    }
    $temp = tempnam(sys_get_temp_dir(), 'bmsroster');
    if ($temp === false) {
        return ['ok' => false, 'message' => 'Not saved. Check the connection and try again.'];
    }
    try {
        write_xlsx_book($sheets, $temp);
    } catch (Throwable $e) {
        @unlink($temp);
        throw $e;
    }
    audit_write(
        (string) $exam['exam_id'],
        null,
        null,
        $adminUsername,
        'roster_exported',
        'Exported the roster for ' . count($rows) . ' students on ' . count($sheets) . ' sheets.'
    );
    return [
        'ok' => true,
        'path' => $temp,
        'filename' => excel_filename((string) $exam['exam_code'], 'roster'),
        'count' => count($rows),
    ];
}

function roster_sheet_title(string $label, array &$used): string
{
    $name = trim($label);
    if ($name === '') {
        $name = 'Unnamed';
    }
    $name = str_replace(['\\', '/', '*', '?', ':', '[', ']'], ' ', $name);
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));
    $name = trim($name, "'");
    if ($name === '') {
        $name = 'Unnamed';
    }
    if (mb_strlen($name) > 31) {
        $name = rtrim(mb_substr($name, 0, 31));
    }
    $base = $name;
    $n = 2;
    while (isset($used[mb_strtolower($name)])) {
        $suffix = ' ' . $n;
        $keep = 31 - mb_strlen($suffix);
        $name = rtrim(mb_substr($base, 0, max(1, $keep))) . $suffix;
        $n++;
    }
    $used[mb_strtolower($name)] = true;
    return $name;
}

function roster_sheet_rows(array $rows, array $faces): array
{
    $sheetRows = [[
        'Student ID',
        'Student Name',
        'Student Email',
        'Group ID',
        'Group Name',
        'Time',
        'Time slot',
        'Round',
        'Account',
    ]];
    $numbers = [];
    $next = 1;
    foreach ($rows as $row) {
        $groupId = (string) ($row['group_id'] ?? '');
        if ($groupId === '' || !isset($numbers[$groupId])) {
            if ($groupId !== '') {
                $numbers[$groupId] = (string) $next;
                $next++;
            }
        }
        if ($groupId === '') {
            $groupKey = (string) $next;
            $next++;
            $groupName = (string) $row['display_name'];
        } else {
            $groupKey = $numbers[$groupId];
            $groupName = (string) $row['group_name'];
        }
        $time = '';
        $slot = '';
        $round = '';
        if ((string) ($row['timeslot_id'] ?? '') !== '') {
            $time = hk_full((string) $row['start_at']);
            $end = hk_time((string) ($row['end_at'] ?? ''));
            if ($end !== '—') {
                $time .= '–' . $end;
            }
            $face = slot_face($faces, (string) $row['timeslot_id']);
            $slot = slot_mark((string) ($row['label'] ?? ''), (int) $face['number'], (int) $face['peers']);
            $round = (string) ($row['round_index'] ?? '');
        }
        $sheetRows[] = [
            (string) $row['student_id'],
            (string) $row['display_name'],
            (string) $row['email'],
            $groupKey,
            $groupName,
            $time,
            $slot,
            $round,
            (int) $row['is_active'] === 1 ? 'Active' : 'Disabled',
        ];
    }
    return $sheetRows;
}

function roster_export_form(string $examId): string
{
    return '<form method="post" class="js-download">'
        . csrf_input()
        . '<input type="hidden" name="action" value="export_roster">'
        . '<input type="hidden" name="exam_id" value="' . e($examId) . '">'
        . '<button class="btn btn-outline-secondary" type="submit">Export roster</button>'
        . '</form>';
}

function send_roster_export(array $exam, string $adminUsername, string $back): never
{
    $result = export_roster($exam, $adminUsername);
    if (!$result['ok']) {
        respond_back($result, $back);
    }
    flash('Exported the roster for ' . (int) $result['count'] . ' students.');
    session_write_close();
    send_download((string) $result['path'], (string) $result['filename']);
}
