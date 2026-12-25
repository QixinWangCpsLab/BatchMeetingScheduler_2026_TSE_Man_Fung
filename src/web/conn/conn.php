<?php
require_once __DIR__ . '/../env_var/load.php';
$db_hostname = env_var('DB_HOST') !== '' ? env_var('DB_HOST') : 'localhost';
$db_port = (int) (env_var('DB_PORT') !== '' ? env_var('DB_PORT') : 3306);
$db_username = env_var('DB_USER') !== '' ? env_var('DB_USER') : 'root';
$db_password = env_var('DB_PASS');
$db_name = env_var('DB_NAME') !== '' ? env_var('DB_NAME') : 'testwsqlnew';
$db_charset = env_var('DB_CHARSET') !== '' ? env_var('DB_CHARSET') : 'utf8mb4';
$conn = new mysqli($db_hostname, $db_username, $db_password, $db_name, $db_port);
$conn->set_charset($db_charset);
