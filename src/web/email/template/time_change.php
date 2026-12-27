<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/frame.php';

function email_time_change(array $exam, string $studentName, string $groupName, string $before, string $after): array
{
    return [
        'subject' => 'Your time slot changed for ' . $exam['title'],
        'plain' => time_change_plain($exam, $studentName, $groupName, $before, $after),
        'html' => time_change_html($exam, $studentName, $groupName, $before, $after),
    ];
}

function time_change_plain(array $exam, string $studentName, string $groupName, string $before, string $after): string
{
    $change = $before === ''
        ? $groupName . ' is now assigned to ' . $after . '.'
        : $groupName . ' moved from ' . $before . ' to ' . $after . '.';
    return $exam['title'] . "\n\n"
        . $studentName . ",\n\n"
        . $change . "\n\n"
        . 'Open ' . \root_url() . " and sign in as Student to see this time.\n";
}

function time_change_html(array $exam, string $studentName, string $groupName, string $before, string $after): string
{
    $who = \e($studentName);
    $group = \e($groupName);
    $from = \e($before);
    $to = \e($after);
    $url = \e(\root_url());
    $change = $before === ''
        ? $group . ' is now assigned to ' . $to . '.'
        : $group . ' moved from ' . $from . ' to ' . $to . '.';
    $inner = '<p>' . $who . ',</p>'
        . '<p>' . $change . '</p>'
        . '<p>Open <a href="' . $url . '">' . $url . '</a> and sign in as Student to see this time.</p>';
    return \email_frame((string) ($exam['title'] ?? ''), $inner);
}
