<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/template/entry.php';

function get_email_plain(array $exam, string $studentId, string $password): string
{
    return \EmailTemplate\Entry\get_email_plain($exam, $studentId, $password);
}

function get_email_html(array $exam, string $studentId, string $password): string
{
    return \EmailTemplate\Entry\get_email_html($exam, $studentId, $password);
}
