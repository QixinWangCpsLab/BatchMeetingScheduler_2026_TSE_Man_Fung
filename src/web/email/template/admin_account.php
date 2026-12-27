<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/frame.php';

function email_admin_account(string $displayName, string $username, string $roleLabel, string $password): array
{
    return [
        'subject' => 'Your admin account for Batch Meeting Scheduler',
        'plain' => admin_account_plain($displayName, $username, $roleLabel, $password),
        'html' => admin_account_html($displayName, $username, $roleLabel, $password),
    ];
}

function admin_account_plain(string $displayName, string $username, string $roleLabel, string $password): string
{
    return "Batch Meeting Scheduler\n\n"
        . $displayName . ",\n\n"
        . "An admin account is ready.\n"
        . 'Login name: ' . $username . "\n"
        . 'Role: ' . $roleLabel . "\n"
        . 'Password: ' . $password . "\n\n"
        . 'Open ' . \root_url() . " and sign in.\n"
        . "In Login as, choose Teacher.\n";
}

function admin_account_html(string $displayName, string $username, string $roleLabel, string $password): string
{
    $who = \e($displayName);
    $login = \e($username);
    $role = \e($roleLabel);
    $secret = \e($password);
    $url = \e(\root_url());
    $inner = '<p>' . $who . ',</p>'
        . '<p>An admin account is ready.</p>'
        . '<p><span class="label">Login name:</span> ' . $login . '</p>'
        . '<p><span class="label">Role:</span> ' . $role . '</p>'
        . '<p><span class="label">Password:</span> ' . $secret . '</p>'
        . '<p>Open <a href="' . $url . '">' . $url . '</a> and sign in.</p>'
        . '<p>In Login as, choose Teacher.</p>';
    return \email_frame('Batch Meeting Scheduler', $inner);
}
