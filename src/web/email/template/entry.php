<?php
declare(strict_types=1);

namespace EmailTemplate\Entry;

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/frame.php';

function get_email_plain(array $exam, string $studentId, string $password): string
{
    $body = $exam['title'] . "\n\n"
        . 'Entry code: ' . $exam['exam_code'] . "\n"
        . 'Login name: ' . $studentId . "\n"
        . 'Password: ' . $password . "\n\n"
        . 'Open ' . \root_url() . " and sign in.\n"
        . "In Login as, choose Student.\n";
    $note = trim(str_replace(["\r\n", "\r"], "\n", (string) ($exam['email_message'] ?? '')));
    if ($note !== '') {
        $body .= "\n" . $note . "\n";
    }
    return $body;
}

function get_email_html(array $exam, string $studentId, string $password): string
{
    $code = \e((string) ($exam['exam_code'] ?? ''));
    $login = \e($studentId);
    $secret = \e($password);
    $url = \e(\root_url());
    $note = trim(str_replace(["\r\n", "\r"], "\n", (string) ($exam['email_message'] ?? '')));
    $noteBlock = $note === '' ? '' : '<p class="note">' . nl2br(\e($note), false) . '</p>';
    $inner = '<p><span class="label">Entry code:</span> ' . $code . '</p>'
        . '<p><span class="label">Login name:</span> ' . $login . '</p>'
        . '<p><span class="label">Password:</span> ' . $secret . '</p>'
        . '<p>Open <a href="' . $url . '">' . $url . '</a> and sign in.</p>'
        . '<p>In Login as, choose Student.</p>'
        . $noteBlock;
    return \email_frame((string) ($exam['title'] ?? ''), $inner);
}
