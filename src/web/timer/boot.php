<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BMS_APP', true);
date_default_timezone_set('Asia/Hong_Kong');
mb_internal_encoding('UTF-8');

require_once dirname(__DIR__) . '/env_var/load.php';
require_once dirname(__DIR__) . '/components/session.php';
require_once dirname(__DIR__) . '/components/db.php';
require_once dirname(__DIR__) . '/components/http.php';
require_once dirname(__DIR__) . '/components/format.php';
require_once dirname(__DIR__) . '/components/audit.php';
require_once dirname(__DIR__) . '/components/passwords.php';
require_once dirname(__DIR__) . '/components/ids.php';
require_once dirname(__DIR__) . '/components/slots.php';
require_once dirname(__DIR__) . '/components/matching.php';
require_once dirname(__DIR__) . '/email/mailer.php';
require_once dirname(__DIR__) . '/email/notify.php';
require_once dirname(__DIR__) . '/email/send.php';
require_once dirname(__DIR__) . '/algo/fcfs.php';
require_once dirname(__DIR__) . '/algo/sealed.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/heap.php';
require_once __DIR__ . '/pool.php';
