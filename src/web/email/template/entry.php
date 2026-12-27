<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/frame.php';

function email_entry(array $exam, string $studentId, string $password): array
{
    return [
        'subject' => 'Your entry code for ' . $exam['title'],
        'plain' => entry_plain($exam, $studentId, $password),
        'html' => entry_html($exam, $studentId, $password),
    ];
}

function entry_plain(array $exam, string $studentId, string $password): string
{
    $body = $exam['title'] . "\n\n"
        . 'Entry code: ' . $exam['exam_code'] . "\n"
        . 'Login name: ' . $studentId . "\n"
        . 'Password: ' . $password . "\n\n"
        . 'Open ' . \root_url() . " and sign in.\n"
        . "In Login as, choose Student.\n\n"
        . entry_blocks_plain(entry_blocks($exam, $studentId));
    $note = entry_note($exam);
    if ($note !== '') {
        $body .= "\nMessage from your instructor:\n" . $note . "\n";
    }
    return $body;
}

function entry_html(array $exam, string $studentId, string $password): string
{
    $code = \e((string) ($exam['exam_code'] ?? ''));
    $login = \e($studentId);
    $secret = \e($password);
    $url = \e(\root_url());
    $note = entry_note($exam);
    $noteBlock = $note === '' ? '' : '<p class="note">Message from your instructor: <br/>' . nl2br(\e($note), false) . '</p>';
    $inner = '<p><span class="label">Entry code:</span> ' . $code . '</p>'
        . '<p><span class="label">Login name:</span> ' . $login . '</p>'
        . '<p><span class="label">Password:</span> ' . $secret . '</p>'
        . '<p>Open <a href="' . $url . '">' . $url . '</a> and sign in.</p>'
        . '<p>In Login as, choose Student.</p>'
        . entry_blocks_html(entry_blocks($exam, $studentId))
        . $noteBlock;
    return \email_frame((string) ($exam['title'] ?? ''), $inner);
}

function entry_note(array $exam): string
{
    return trim(str_replace(["\r\n", "\r"], "\n", (string) ($exam['email_message'] ?? '')));
}

function entry_blocks(array $exam, string $studentId): array
{
    if (!function_exists('db_one')) {
        return [];
    }
    $examId = (string) ($exam['exam_id'] ?? '');
    if ($examId === '') {
        return [];
    }
    require_once dirname(__DIR__, 2) . '/student/copy.php';
    $blocks = [];
    $subject = trim((string) ($exam['subject'] ?? ''));
    if ($subject !== '' && strcasecmp($subject, trim((string) ($exam['title'] ?? ''))) !== 0) {
        $blocks[] = ['p', $subject];
    }
    $sealed = (string) ($exam['acceptance_mode'] ?? 'fcfs') !== 'fcfs';
    $status = (string) ($exam['status'] ?? '');
    if ($status === 'draft') {
        $blocks[] = ['p', \student_draft_line()];
    }
    $row = db_one(
        'SELECT g.group_id, g.display_name
         FROM group_member gm
         JOIN project_group g ON g.group_id = gm.group_id
         WHERE gm.student_id = ? AND gm.exam_id = ?',
        [$studentId, $examId]
    );
    $names = [];
    $seated = false;
    if ($row === null) {
        $blocks[] = ['p', \student_not_on_exam_line()];
    } else {
        $people = db_all(
            'SELECT sa.display_name
             FROM group_member gm
             JOIN student_account sa ON sa.student_id = gm.student_id AND sa.exam_id = gm.exam_id
             WHERE gm.group_id = ?
             ORDER BY sa.display_name ASC, sa.student_id ASC',
            [$row['group_id']]
        );
        foreach ($people as $person) {
            $name = trim((string) ($person['display_name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }
        $seated = db_one('SELECT assignment_id FROM assignment WHERE group_id = ?', [$row['group_id']]) !== null;
        if (count($people) >= 2 && $names !== []) {
            $blocks[] = ['h', (string) ($row['display_name'] !== '' ? $row['display_name'] : 'Your group')];
            $blocks[] = ['ul', $names];
        }
    }
    $count = max(1, $row === null ? 1 : count($people));
    if ($seated) {
        $blocks[] = ['p', \student_already_line($count)];
        $minutes = (int) ($exam['slot_length_min'] ?? 0);
        if ($minutes > 0) {
            $blocks[] = ['p', \student_length_line($minutes)];
        }
        return $blocks;
    }
    if ($status === 'completed') {
        $blocks[] = ['p', \student_finished_line($count)];
        return $blocks;
    }
    $minutes = (int) ($exam['slot_length_min'] ?? 0);
    $limit = (int) ($exam['preference_limit'] ?? 0);
    if ($minutes > 0) {
        $blocks[] = ['p', \student_length_line($minutes)];
    }
    if ($limit > 0 && $row !== null) {
        $blocks[] = ['p', \student_limit_line($count, $limit)];
    }
    $rounds = db_all(
        'SELECT round_index, start_at, deadline, status
         FROM exam_round WHERE exam_id = ? ORDER BY round_index ASC',
        [$examId]
    );
    $now = \hk_now()->format('Y-m-d H:i:s');
    $target = entry_first_round($rounds, static function (array $round) use ($now): bool {
        return (string) $round['status'] === 'open' && $now < (string) $round['deadline'];
    });
    $openNow = $target !== null && $status !== 'draft';
    if ($target === null) {
        $target = entry_first_round($rounds, static function (array $round): bool {
            return (string) $round['status'] === 'pending';
        });
    }
    if ($target === null) {
        if ($rounds === []) {
            $blocks[] = ['p', 'A round has not been set yet. Sign in later to see when it opens.'];
            foreach (entry_method_lines($sealed, $count, $row !== null) as $line) {
                $blocks[] = ['p', $line];
            }
            return $blocks;
        }
        $latest = $rounds[array_key_last($rounds)];
        $blocks[] = ['p', 'Round ' . (int) $latest['round_index'] . ' closed on ' . \hk_full((string) $latest['deadline']) . '.'];
        if ($sealed) {
            $blocks[] = ['p', 'Times are not given out from these choices yet.'];
        } else {
            $blocks[] = ['p', 'Earlier choices go first.'];
            $blocks[] = ['p', 'You will see your time after that. It may not be ready at that exact minute.'];
        }
        return $blocks;
    }
    $index = (int) $target['round_index'];
    if ($openNow) {
        $blocks[] = ['p', 'Round ' . $index . ' is open until ' . \hk_full((string) $target['deadline']) . '.'];
    } else {
        $blocks[] = ['p', \student_upcoming_line($index, \hk_full((string) $target['start_at']), \hk_full((string) $target['deadline']))];
    }
    foreach (entry_method_lines($sealed, $count, $row !== null) as $line) {
        $blocks[] = ['p', $line];
    }
    if (!$sealed) {
        $blocks[] = ['p', \student_result_line($index)];
    }
    $later = null;
    foreach ($rounds as $round) {
        if ((int) $round['round_index'] <= $index) {
            continue;
        }
        if (!in_array((string) $round['status'], ['pending', 'open'], true)) {
            continue;
        }
        if ($later === null || (int) $round['round_index'] < (int) $later['round_index']) {
            $later = $round;
        }
    }
    if ($later !== null) {
        $opens = \hk_full((string) $later['start_at']);
        $closes = \hk_full((string) $later['deadline']);
        $blocks[] = ['p', $row === null
            ? \student_upcoming_line((int) $later['round_index'], $opens, $closes)
            : \student_later_line($count, (int) $later['round_index'], $opens, $closes)];
    }
    return $blocks;
}

function entry_first_round(array $rounds, callable $match): ?array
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

function entry_method_lines(bool $sealed, int $count, bool $canChoose): array
{
    if ($sealed) {
        $lines = ['Times are not given out from these choices yet.'];
        if ($canChoose) {
            $lines[] = '1 is the time you want most.';
            if ($count >= 2) {
                $lines[] = 'Anyone in the group can save.';
            }
        }
        return $lines;
    }
    $lines = ['Earlier choices go first.'];
    if ($canChoose) {
        $lines[] = $count >= 2
            ? 'Anyone in the group can save. Saving does not take a time.'
            : 'Saving does not take a time.';
        $lines[] = '1 is the time you want most.';
    }
    return $lines;
}

function entry_blocks_plain(array $blocks): string
{
    $text = '';
    foreach ($blocks as $block) {
        if ($block[0] === 'ul') {
            foreach ($block[1] as $item) {
                $text .= $item . "\n";
            }
            $text .= "\n";
            continue;
        }
        $text .= $block[1] . ($block[0] === 'h' ? "\n" : "\n\n");
    }
    return rtrim($text) . ($text === '' ? '' : "\n");
}

function entry_blocks_html(array $blocks): string
{
    $html = '';
    foreach ($blocks as $block) {
        if ($block[0] === 'h') {
            $html .= '<h2>' . \e($block[1]) . '</h2>';
            continue;
        }
        if ($block[0] === 'ul') {
            $html .= '<ul>';
            foreach ($block[1] as $item) {
                $html .= '<li>' . \e($item) . '</li>';
            }
            $html .= '</ul>';
            continue;
        }
        $html .= '<p>' . \e($block[1]) . '</p>';
    }
    return $html;
}
