<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function get_email_plain(array $exam, string $studentId, string $password): string
{
    $body = $exam['title'] . "\n\n"
        . 'Entry code: ' . $exam['exam_code'] . "\n"
        . 'Login name: ' . $studentId . "\n"
        . 'Password: ' . $password . "\n\n"
        . 'Open ' . root_url() . " and sign in.\n"
        . "In Login as, choose Student.\n";
    $note = trim(str_replace(["\r\n", "\r"], "\n", (string) ($exam['email_message'] ?? '')));
    if ($note !== '') {
        $body .= "\n" . $note . "\n";
    }
    return $body;
}

function get_email_html(array $exam, string $studentId, string $password): string
{
    $title = e((string) ($exam['title'] ?? ''));
    $code = e((string) ($exam['exam_code'] ?? ''));
    $login = e($studentId);
    $secret = e($password);
    $url = e(root_url());
    $note = trim(str_replace(["\r\n", "\r"], "\n", (string) ($exam['email_message'] ?? '')));
    $noteBlock = $note === '' ? '' : '<p class="note">' . nl2br(e($note), false) . '</p>';

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
<style>
  body { margin: 0; padding: 24px; background: #f6f3f1; color: #1c1c1c; font-family: "Segoe UI", "PingFang HK", "Microsoft JhengHei", sans-serif; font-size: 16px; line-height: 1.5; }
  .card { max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e4ddd8; border-radius: 12px; padding: 28px 32px; }
  h1 { font-size: 22px; line-height: 1.3; margin: 0 0 20px; font-weight: 650; }
  p { margin: 0 0 12px; }
  .label { color: #5c534c; }
  a { color: #8f3d47; }
  .note { margin-top: 20px; }
</style>
</head>
<body>
  <div class="card">
    <h1>{$title}</h1>
    <p><span class="label">Entry code:</span> {$code}</p>
    <p><span class="label">Login name:</span> {$login}</p>
    <p><span class="label">Password:</span> {$secret}</p>
    <p>Open <a href="{$url}">{$url}</a> and sign in.</p>
    <p>In Login as, choose Student.</p>
    {$noteBlock}
  </div>
</body>
</html>
HTML;
}
