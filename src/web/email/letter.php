<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/template/entry.php';
require_once __DIR__ . '/template/result.php';
require_once __DIR__ . '/template/time_change.php';
require_once __DIR__ . '/template/admin_account.php';

function email_letter(string $type, array $data): array
{
    if ($type === 'entry') {
        return email_entry($data['exam'], (string) $data['student_id'], (string) $data['password']);
    }
    if ($type === 'result') {
        return email_result($data['exam'], (string) $data['student_name'], (string) $data['group_name'], (string) $data['when']);
    }
    if ($type === 'time_change') {
        return email_time_change(
            $data['exam'],
            (string) $data['student_name'],
            (string) $data['group_name'],
            (string) $data['before'],
            (string) $data['after']
        );
    }
    if ($type === 'admin_account') {
        return email_admin_account(
            (string) $data['display_name'],
            (string) $data['username'],
            (string) $data['role_label'],
            (string) $data['password']
        );
    }
    throw new InvalidArgumentException('Unknown email type.');
}
