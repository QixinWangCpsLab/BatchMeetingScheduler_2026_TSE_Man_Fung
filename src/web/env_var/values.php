<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

// Edit these when this machine has no environment variables.
// If the system environment already has a name, that value is used and the line here is ignored.
// Leave a password blank unless you cannot set it any other way.

return [
    'DB_HOST' => 'localhost',
    'DB_PORT' => '3306',
    'DB_USER' => 'root',
    'DB_PASS' => '',
    'DB_NAME' => 'testwsqlnew',
    'DB_CHARSET' => 'utf8mb4',
    'DB_COLLATION' => 'utf8mb4_general_ci',
    'MAIL_HOST' => '',
    'MAIL_PORT' => '465',
    'MAIL_SECURE' => 'ssl',
    'MAIL_USER' => '',
    'MAIL_PASS' => '',
    'MAIL_FROM' => '',
    'MAIL_FROM_NAME' => 'do-not-reply',
    'ROOT_URL' => 'http://localhost:8080',
    'ROOT_PATH' => '/testwsqlnew',
];
