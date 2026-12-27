<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/frame.php';

function email_result(array $exam, string $studentName, string $groupName, string $when): array
{
    return [
        'subject' => 'Your time slot for ' . $exam['title'],
        'plain' => result_plain($exam, $studentName, $groupName, $when),
        'html' => result_html($exam, $studentName, $groupName, $when),
    ];
}

function result_plain(array $exam, string $studentName, string $groupName, string $when): string
{
    return $exam['title'] . "\n\n"
        . $studentName . ",\n\n"
        . $groupName . ' is assigned to ' . $when . ".\n\n"
        . 'Open ' . \root_url() . " and sign in as Student to see this time.\n";
}

function result_html(array $exam, string $studentName, string $groupName, string $when): string
{
    $who = \e($studentName);
    $group = \e($groupName);
    $seat = \e($when);
    $url = \e(\root_url());
    $inner = '<p>' . $who . ',</p>'
        . '<p>' . $group . ' is assigned to ' . $seat . '.</p>'
        . '<p>Open <a href="' . $url . '">' . $url . '</a> and sign in as Student to see this time.</p>';
    return \email_frame((string) ($exam['title'] ?? ''), $inner);
}
