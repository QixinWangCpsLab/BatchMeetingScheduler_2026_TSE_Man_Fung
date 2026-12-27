<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/letter.php';

function mail_raw(string $name): string
{
    return env_var($name);
}

function mail_value(string $name): string
{
    return trim(mail_raw($name));
}

function mail_from_address(): string
{
    $from = mail_value('MAIL_FROM');
    if (filter_var($from, FILTER_VALIDATE_EMAIL) !== false) {
        return $from;
    }
    $user = mail_value('MAIL_USER');
    if (filter_var($user, FILTER_VALIDATE_EMAIL) !== false) {
        return $user;
    }
    return '';
}

function mail_is_configured(): bool
{
    return mail_value('MAIL_HOST') !== ''
        && mail_value('MAIL_USER') !== ''
        && mail_value('MAIL_PASS') !== ''
        && mail_from_address() !== '';
}

function send_mail(string $to, string $toName, string $subject, string $plain, string $html): ?string
{
    if (!mail_is_configured()) {
        return 'Email is not configured.';
    }
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = mail_value('MAIL_HOST');
        $mail->SMTPAuth = true;
        $mail->Username = mail_value('MAIL_USER');
        $mail->Password = mail_raw('MAIL_PASS');
        $secure = strtolower(mail_value('MAIL_SECURE') !== '' ? mail_value('MAIL_SECURE') : 'ssl');
        $mail->SMTPSecure = $secure === 'tls'
            ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS
            : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        $port = mail_value('MAIL_PORT');
        $mail->Port = $port !== '' ? (int) $port : 465;
        $mail->Timeout = 20;
        $mail->CharSet = 'UTF-8';
        $fromName = mail_value('MAIL_FROM_NAME');
        $mail->setFrom(mail_from_address(), $fromName !== '' ? $fromName : 'do-not-reply');
        $mail->addAddress($to, $toName);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = $plain;
        $mail->send();
        return null;
    } catch (Throwable $e) {
        $reason = trim($mail->ErrorInfo) !== '' ? trim($mail->ErrorInfo) : $e->getMessage();
        error_log('Mail send failed: ' . $reason);
        return mb_substr($reason, 0, 1000);
    }
}

function send_letter(string $to, string $toName, string $type, array $data): ?string
{
    $letter = email_letter($type, $data);
    return send_mail($to, $toName, $letter['subject'], $letter['plain'], $letter['html']);
}
