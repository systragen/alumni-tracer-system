<?php
// password_reset_helper.php
// Sends the password-reset email using the same SMTP settings as the rest of the system (config.php).

use PHPMailer\PHPMailer\PHPMailer;

function sendPasswordResetEmail(string $to_email, string $first_name, string $link, int $minutes = 60): bool|string
{
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!file_exists($autoload)) return 'Mailer not available: vendor/autoload.php not found.';
    require_once $autoload;

    $smtp_host = defined('SMTP_HOST')      ? SMTP_HOST      : 'smtp.gmail.com';
    $smtp_port = defined('SMTP_PORT')      ? SMTP_PORT      : 465;
    $smtp_user = defined('SMTP_USER')      ? SMTP_USER      : '';
    $smtp_pass = defined('SMTP_PASS')      ? SMTP_PASS      : '';
    $from_name = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Alumni System';

    if (!$smtp_user || !$smtp_pass) return 'SMTP_USER / SMTP_PASS not set in config.php';

    $name_safe = htmlspecialchars($first_name, ENT_QUOTES);
    $link_safe = htmlspecialchars($link, ENT_QUOTES);
    $from_safe = htmlspecialchars($from_name, ENT_QUOTES);

    $html = <<<HTML
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:40px 16px;">
    <tr><td align="center">
      <table width="100%" style="max-width:520px;background:#fff;border-radius:12px;overflow:hidden;" cellpadding="0" cellspacing="0">
        <tr><td style="background:#1e40af;padding:28px;text-align:center;">
          <h1 style="margin:0;color:#fff;font-size:20px;">{$from_safe}</h1>
          <p style="margin:6px 0 0;color:#bfdbfe;font-size:13px;">Password reset request</p>
        </td></tr>
        <tr><td style="padding:28px;">
          <p style="margin:0 0 12px;font-size:16px;color:#1e293b;">Hello, <strong>{$name_safe}</strong>!</p>
          <p style="margin:0 0 20px;color:#475569;font-size:14px;line-height:1.7;">
            We received a request to reset the password for your account. Click the button below to choose a new one.
            This link works once and expires in {$minutes} minutes.
          </p>
          <p style="text-align:center;margin:0 0 20px;">
            <a href="{$link_safe}" style="display:inline-block;background:#1e40af;color:#fff;text-decoration:none;padding:12px 28px;border-radius:8px;font-size:14px;font-weight:bold;">Reset my password</a>
          </p>
          <p style="margin:0 0 8px;color:#64748b;font-size:12px;line-height:1.6;">If the button doesn't work, copy this link into your browser:<br>
            <span style="word-break:break-all;color:#1e40af;">{$link_safe}</span></p>
          <p style="margin:16px 0 0;color:#64748b;font-size:12px;line-height:1.6;">
            If you didn't ask for this, you can ignore this email. Your password will not change.
          </p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body></html>
HTML;

    $plain = "Hello {$first_name},\n\nWe received a request to reset your password. Open this link to choose a new one "
           . "(works once, expires in {$minutes} minutes):\n\n{$link}\n\nIf you didn't ask for this, ignore this email.";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = (int)$smtp_port;
        $mail->Timeout    = 15;
        $mail->CharSet    = 'UTF-8';
        $mail->setFrom($smtp_user, $from_name);
        $mail->addAddress($to_email, $first_name);
        $mail->Subject = 'Reset your password - ' . $from_name;
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $plain;
        $mail->send();
        return true;
    } catch (\Throwable $e) {
        return '[PasswordReset] Mail error: ' . $e->getMessage();
    }
}
