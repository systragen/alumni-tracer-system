<?php
// admin/includes/mailer.php
// Sends a welcome email with an embedded QR code to a newly imported alumni.
// Reads all credentials from constants defined in config.php — no hardcoded values.

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Encoding\Encoding;



// Guard: only load autoloader once
if (!class_exists(PHPMailer::class)) {
    $autoload = __DIR__ . '/../../vendor/autoload.php';
    if (!file_exists($autoload)) {
        // Composer not installed yet — log and bail gracefully
        error_log('[Mailer] vendor/autoload.php not found. Run: composer require phpmailer/phpmailer endroid/qr-code');
        if (!function_exists('sendAlumniWelcomeEmail')) {
            function sendAlumniWelcomeEmail(array $alumni, string $course_code): bool|string {
                return 'Mailer not available: run composer require phpmailer/phpmailer endroid/qr-code';
            }
        }
        if (!function_exists('sendEventInviteEmail')) {
            function sendEventInviteEmail(array $alumni, array $event, string $token): bool|string {
                return 'Mailer not available: run composer require phpmailer/phpmailer endroid/qr-code';
            }
        }
        if (!function_exists('sendRegistrationApprovedEmail')) {
            function sendRegistrationApprovedEmail(array $alumni, string $course_code): bool|string {
                return 'Mailer not available: run composer require phpmailer/phpmailer endroid/qr-code';
            }
        }
        if (!function_exists('sendEventCancelledEmail')) {
            function sendEventCancelledEmail(array $alumni, array $event, string $reason): bool|string {
                return 'Mailer not available: run composer require phpmailer/phpmailer endroid/qr-code';
            }
        }
        if (!function_exists('sendSurveyReminderEmail')) {
            function sendSurveyReminderEmail(array $alumni, int $year): bool|string {
                return 'Mailer not available: run composer require phpmailer/phpmailer endroid/qr-code';
            }
        }
        if (!function_exists('sendJobPostingEmail')) {
            function sendJobPostingEmail(array $alumni, array $job): bool|string {
                return 'Mailer not available: run composer require phpmailer/phpmailer endroid/qr-code';
            }
        }
        return;
    }
    require_once $autoload;
}

/**
 * Addresses on reserved test domains (.test, .invalid, .example, .localhost, .local, example.com)
 * can never receive mail. Sending to them only makes Gmail bounce a "Address not found" message
 * back to the sender, so the mailer skips them without connecting.
 */
function email_is_reserved(string $email): bool
{
    $d = strtolower(substr((string)strrchr($email, '@'), 1));
    if ($d === '') return false;
    return (bool)preg_match('/(^|\.)(test|invalid|example|localhost|local)$/', $d)
        || in_array($d, ['example.com', 'example.org', 'example.net'], true);
}

/**
 * Finds a way to reach the mail server BEFORE sending, so a blocked network fails in
 * a few seconds with a clear message instead of freezing the page for 120 seconds.
 *  - resolves the host to an IPv4 address (Windows/XAMPP can hang trying IPv6)
 *  - tries port 465 (SSL), then 587 (STARTTLS) for networks that block 465
 * The result is remembered for the rest of the request.
 */
function smtp_route(): array
{
    static $route = null;
    if ($route !== null) return $route;

    $host = defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com';
    $ip   = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
    if ($ip === $host && !filter_var($host, FILTER_VALIDATE_IP)) {
        return $route = ['error' => "Cannot find the mail server ({$host}). Check that this computer is online (DNS is not resolving)."];
    }
    foreach ([[465, 'ssl'], [587, 'tls']] as [$port, $mode]) {
        $errno = 0; $errstr = '';
        $fp = @fsockopen($ip, $port, $errno, $errstr, 5);
        if ($fp) {
            fclose($fp);
            return $route = ['host' => $host, 'ip' => $ip, 'port' => $port, 'mode' => $mode, 'error' => null];
        }
    }
    return $route = ['error' => "Cannot reach the mail server ({$host}) on port 465 or 587. The internet or Wi-Fi may be blocking email, or a firewall/antivirus is blocking PHP."];
}

function smtp_apply_route(PHPMailer $mail): void
{
    $r = smtp_route();
    if (!empty($r['error'])) return;
    $mail->Host       = $r['ip'];
    $mail->Port       = $r['port'];
    $mail->SMTPSecure = $r['mode'] === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    $mail->SMTPOptions = ['ssl' => ['peer_name' => $r['host']]];
}

/**
 * Send a welcome email with an embedded QR code to an alumni.
 *
 * @param array  $alumni {
 *   first_name, last_name, email, student_number, batch_year, qr_token
 * }
 * @param string $course_code  e.g. "BSIT"
 * @return true|string  true on success, descriptive error string on failure
 */
function sendAlumniWelcomeEmail(array $alumni, string $course_code): bool|string
{
    if (email_is_reserved((string)($alumni['email'] ?? ''))) { return '[Mailer] Skipped: ' . $alumni['email'] . ' is a test address that cannot receive mail.'; }
    if ($route_err = smtp_route()['error']) { error_log('[Mailer] ' . $route_err); return '[Mailer] ' . $route_err; }
    // ── Pull credentials from config.php constants ────────────
    $smtp_host  = defined('SMTP_HOST')      ? SMTP_HOST      : 'smtp.gmail.com';
    $smtp_port  = defined('SMTP_PORT')      ? SMTP_PORT      : 465;
    $smtp_user  = defined('SMTP_USER')      ? SMTP_USER      : '';
    $smtp_pass  = defined('SMTP_PASS')      ? SMTP_PASS      : '';
    $from_name  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Alumni System';
    $system_url = defined('SYSTEM_URL')     ? SYSTEM_URL     : '';

    // ── Sanity check — catch missing config early ─────────────
    $config_errors = [];
    if (!$smtp_user || str_contains($smtp_user, 'your_'))   $config_errors[] = 'SMTP_USER not set in config.php';
    if (!$smtp_pass || str_contains($smtp_pass, 'xxxx'))    $config_errors[] = 'SMTP_PASS not set in config.php';
    if (!$system_url || str_contains($system_url, 'yourdomain')) $config_errors[] = 'SYSTEM_URL not set in config.php';

    if (!empty($config_errors)) {
        $msg = '[Mailer] Config incomplete: ' . implode('; ', $config_errors);
        error_log($msg);
        return $msg;
    }

    // ── Validate recipient email ──────────────────────────────
    if (!filter_var($alumni['email'], FILTER_VALIDATE_EMAIL)) {
        return '[Mailer] Invalid recipient email: ' . $alumni['email'];
    }

    // ── Generate QR Code PNG (raw bytes) ──────────────────────
$qr_url = rtrim($system_url, '/') . '/qr_login.php?token=' . urlencode($alumni['qr_token']);

    try {
        $result = Builder::create()
            ->writer(new PngWriter())
            ->data($qr_url)
            ->encoding(new Encoding('UTF-8'))
            ->size(300)
            ->margin(12)
            ->build();

        $qr_png = $result->getString(); // raw PNG bytes
    } catch (\Throwable $e) {
        $msg = '[Mailer] QR generation failed: ' . $e->getMessage();
        error_log($msg);
        return $msg;
    }

    // ── Prepare display values ────────────────────────────────
    $full_name  = trim($alumni['first_name'] . ' ' . $alumni['last_name']);
    $full_name_safe = htmlspecialchars($full_name, ENT_QUOTES);
    $stu_no     = htmlspecialchars($alumni['student_number'], ENT_QUOTES);
    $course     = htmlspecialchars($course_code, ENT_QUOTES);
    $batch      = htmlspecialchars((string)$alumni['batch_year'], ENT_QUOTES);
    $portal_url = htmlspecialchars(rtrim($system_url, '/'), ENT_QUOTES);

    // ── HTML email body ───────────────────────────────────────
    $html = <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
    <body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">
      <table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:40px 16px;">
        <tr><td align="center">
          <table width="100%" style="max-width:560px;" cellpadding="0" cellspacing="0">

            <!-- Card -->
            <tr><td style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 16px rgba(0,0,0,.08);">

              <!-- Header -->
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#1e40af;padding:32px;text-align:center;">
                  <p style="margin:0;font-size:28px;">🎓</p>
                  <h1 style="margin:8px 0 4px;color:#fff;font-size:20px;font-weight:700;">{$from_name}</h1>
                  <p style="margin:0;color:#bfdbfe;font-size:13px;">Welcome to your alumni portal</p>
                </td></tr>
              </table>

              <!-- Body -->
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="padding:32px;">

                  <p style="margin:0 0 12px;font-size:16px;color:#1e293b;">
                    Hello, <strong>{$full_name_safe}</strong>!
                  </p>
                  <p style="margin:0 0 24px;color:#475569;font-size:14px;line-height:1.75;">
                    Your alumni account has been successfully created.
                    Use the QR code below to access your alumni portal — it is your personal key, so keep it safe.
                  </p>

                  <!-- Details box -->
                  <table width="100%" cellpadding="0" cellspacing="0"
                         style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:28px;">
                    <tr><td style="padding:20px;">
                      <table width="100%" cellpadding="6" cellspacing="0">
                        <tr>
                          <td style="color:#64748b;font-size:13px;width:150px;">Student Number</td>
                          <td style="color:#0f172a;font-size:13px;font-weight:700;">{$stu_no}</td>
                        </tr>
                        <tr>
                          <td style="color:#64748b;font-size:13px;">Course</td>
                          <td style="color:#0f172a;font-size:13px;font-weight:700;">{$course}</td>
                        </tr>
                        <tr>
                          <td style="color:#64748b;font-size:13px;">Batch Year</td>
                          <td style="color:#0f172a;font-size:13px;font-weight:700;">{$batch}</td>
                        </tr>
                      </table>

                      <div style="margin-top:14px;">
                        <div style="font-size:12px;color:#475569;line-height:1.6;">
                          <strong>Default Password:</strong> {$alumni['student_number']}
                          <span style="color:#94a3b8;">(please change after first login)</span>
                        </div>
                      </div>
                    </td></tr>
                  </table>

                  <!-- QR Code -->
                  <table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:28px;">
                    <tr><td style="text-align:center;">
                      <p style="margin:0 0 16px;color:#475569;font-size:14px;font-weight:600;">
                        Your Personal QR Code
                      </p>
                      <img src="cid:qrcode" alt="QR Code for {$full_name_safe}"
                           width="200" height="200"
                           style="display:block;margin:0 auto;border:6px solid #e2e8f0;border-radius:10px;">
                      <p style="margin:12px 0 0;color:#94a3b8;font-size:12px;line-height:1.6;">
                        Show or scan this code at any alumni event or kiosk.<br>
                        Do not share it with others.
                      </p>
                    </td></tr>
                  </table>

                  <!-- CTA -->
                  <table width="100%" cellpadding="0" cellspacing="0">
                    <tr><td style="text-align:center;">
                      <a href="{$portal_url}"
                         style="display:inline-block;background:#1e40af;color:#fff;text-decoration:none;
                                padding:13px 36px;border-radius:8px;font-size:15px;font-weight:600;
                                letter-spacing:.3px;">
                        Visit Alumni Portal →
                      </a>
                    </td></tr>
                  </table>

                </td></tr>
              </table>

              <!-- Footer -->
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:20px 32px;text-align:center;">
                  <p style="margin:0;color:#94a3b8;font-size:12px;line-height:1.7;">
                    This is an automated message — please do not reply.<br>
                    For questions, contact your college's alumni office.
                  </p>
                </td></tr>
              </table>

            </td></tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>
    HTML;

    // ── Plain text email body ────────────────────────────────
    $plain = "Hello {$full_name}!\n\n"
           . "Your alumni account has been created.\n\n"
           . "Student Number : {$alumni['student_number']}\n"
           . "Course         : {$course_code}\n"
           . "Batch Year     : {$alumni['batch_year']}\n\n"
           . "You can access your account in two ways:\n\n"
           . "1. SCAN YOUR QR CODE (easiest)\n"
           . "   Just scan the QR code attached to this email.\n\n"
           . "2. EMAIL + PASSWORD LOGIN\n"
           . "   Email    : {$alumni['email']}\n"
           . "   Password : {$alumni['student_number']}\n\n"
           . "Please change your password after first login.\n\n"
           . "Visit the alumni portal: {$system_url}\n\n"
           . "— {$from_name}";

    // ── Send via PHPMailer ────────────────────────────────────
    try {
        $mail = new PHPMailer(true); // true = throw exceptions

        // Server
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;
        $mail->Timeout    = 10;
        smtp_apply_route($mail);

        // Content
        $mail->CharSet  = 'UTF-8';
        $mail->setFrom($smtp_user, $from_name);
        $mail->addAddress($alumni['email'], $full_name);
        $mail->Subject  = "\xF0\x9F\x8E\x93 Your Alumni Portal Account \xe2\x80\x94 {$from_name}";
        $mail->isHTML(true);
        $mail->Body     = $html;
        $mail->AltBody  = $plain;

        // Embed QR code as inline image (cid:qrcode)
        $mail->addStringEmbeddedImage(
            $qr_png,
            'qrcode',           // Content-ID referenced in <img src="cid:qrcode">
            'qrcode.png',
            PHPMailer::ENCODING_BASE64,
            'image/png'
        );

        $mail->send();

        error_log("[Mailer] Welcome email sent to {$alumni['email']} (student: {$alumni['student_number']})");
        return true;

    } catch (Exception $e) {
        $msg = '[Mailer] PHPMailer error for ' . $alumni['email'] . ': ' . $mail->ErrorInfo;
        error_log($msg);
        return $msg;
    } catch (\Throwable $e) {
        $msg = '[Mailer] Unexpected error for ' . $alumni['email'] . ': ' . $e->getMessage();
        error_log($msg);
        return $msg;
    }
}


/**
 * Send a one-time-use event QR code to an alumni for a specific event.
 * Scanning this code (ajax/event_checkin.php) marks it used and can't be reused.
 *
 * @param array $alumni { first_name, last_name, email }
 * @param array $event  { name, event_date, location }
 * @param string $token one-time event_attendance.token
 * @return true|string
 */
function sendEventInviteEmail(array $alumni, array $event, string $token): bool|string
{
    if (email_is_reserved((string)($alumni['email'] ?? ''))) { return '[Mailer] Skipped: ' . $alumni['email'] . ' is a test address that cannot receive mail.'; }
    if ($route_err = smtp_route()['error']) { error_log('[Mailer] ' . $route_err); return '[Mailer] ' . $route_err; }
    $smtp_host  = defined('SMTP_HOST')      ? SMTP_HOST      : 'smtp.gmail.com';
    $smtp_user  = defined('SMTP_USER')      ? SMTP_USER      : '';
    $smtp_pass  = defined('SMTP_PASS')      ? SMTP_PASS      : '';
    $from_name  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Alumni System';

    if (!filter_var($alumni['email'], FILTER_VALIDATE_EMAIL)) {
        return '[Mailer] Invalid recipient email: ' . $alumni['email'];
    }

    try {
        $result = Builder::create()
            ->writer(new PngWriter())
            ->data($token)
            ->encoding(new Encoding('UTF-8'))
            ->size(280)
            ->margin(12)
            ->build();
        $qr_png = $result->getString();
    } catch (\Throwable $e) {
        $msg = '[Mailer] Event QR generation failed: ' . $e->getMessage();
        error_log($msg);
        return $msg;
    }

    $full_name   = htmlspecialchars(trim($alumni['first_name'] . ' ' . $alumni['last_name']), ENT_QUOTES);
    $event_name  = htmlspecialchars($event['name'], ENT_QUOTES);
    $event_date  = htmlspecialchars(date('l, F j, Y', strtotime($event['event_date'])), ENT_QUOTES);
    $event_loc   = htmlspecialchars($event['location'] ?: 'To be announced', ENT_QUOTES);

    $html = <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
    <body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">
      <table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:40px 16px;">
        <tr><td align="center">
          <table width="100%" style="max-width:560px;" cellpadding="0" cellspacing="0">
            <tr><td style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 16px rgba(0,0,0,.08);">
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#1e40af;padding:32px;text-align:center;">
                  <p style="margin:0;font-size:28px;">🎟️</p>
                  <h1 style="margin:8px 0 4px;color:#fff;font-size:20px;font-weight:700;">You're Invited!</h1>
                  <p style="margin:0;color:#bfdbfe;font-size:13px;">{$event_name}</p>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="padding:32px;">
                  <p style="margin:0 0 12px;font-size:16px;color:#1e293b;">Hello, <strong>{$full_name}</strong>!</p>
                  <p style="margin:0 0 24px;color:#475569;font-size:14px;line-height:1.75;">
                    You're invited to <strong>{$event_name}</strong>. Present the QR code below at the
                    entrance for check-in — it can only be used once, so please don't share it.
                  </p>
                  <table width="100%" cellpadding="0" cellspacing="0"
                         style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:28px;">
                    <tr><td style="padding:20px;">
                      <table width="100%" cellpadding="6" cellspacing="0">
                        <tr><td style="color:#64748b;font-size:13px;width:100px;">Date</td>
                            <td style="color:#0f172a;font-size:13px;font-weight:700;">{$event_date}</td></tr>
                        <tr><td style="color:#64748b;font-size:13px;">Location</td>
                            <td style="color:#0f172a;font-size:13px;font-weight:700;">{$event_loc}</td></tr>
                      </table>
                    </td></tr>
                  </table>
                  <table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:8px;">
                    <tr><td style="text-align:center;">
                      <p style="margin:0 0 16px;color:#475569;font-size:14px;font-weight:600;">Your Event Pass</p>
                      <img src="cid:eventqr" alt="Event QR code for {$full_name}"
                           width="200" height="200"
                           style="display:block;margin:0 auto;border:6px solid #e2e8f0;border-radius:10px;">
                      <p style="margin:12px 0 0;color:#94a3b8;font-size:12px;line-height:1.6;">
                        This code is valid for one check-in only.
                      </p>
                    </td></tr>
                  </table>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:20px 32px;text-align:center;">
                  <p style="margin:0;color:#94a3b8;font-size:12px;line-height:1.7;">
                    This is an automated message — please do not reply.<br>
                    For questions, contact your college's alumni office.
                  </p>
                </td></tr>
              </table>
            </td></tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>
    HTML;

    $plain = "You're invited to {$event['name']}!\n\n"
           . "Date: " . date('l, F j, Y', strtotime($event['event_date'])) . "\n"
           . "Location: " . ($event['location'] ?: 'To be announced') . "\n\n"
           . "Your one-time check-in QR code is attached to this email.\n"
           . "— {$from_name}";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;
        $mail->Timeout    = 10;
        smtp_apply_route($mail);

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($smtp_user, $from_name);
        $mail->addAddress($alumni['email'], $full_name);
        $mail->Subject = "🎟️ You're Invited: {$event['name']}";
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $plain;

        $mail->addStringEmbeddedImage($qr_png, 'eventqr', 'event-qr.png', PHPMailer::ENCODING_BASE64, 'image/png');

        $mail->send();
        return true;

    } catch (Exception $e) {
        return '[Mailer] PHPMailer error for ' . $alumni['email'] . ': ' . $mail->ErrorInfo;
    } catch (\Throwable $e) {
        return '[Mailer] Unexpected error for ' . $alumni['email'] . ': ' . $e->getMessage();
    }
}


/**
 * Plain welcome message for an alumni who registered HERSELF and was just approved.
 * No password and no QR code: she chose her own password, and her QR is in her portal.
 *
 * @param array  $alumni { first_name, last_name, email, student_number, batch_year }
 * @param string $course_code e.g. "BSIT"
 * @return true|string
 */
function sendRegistrationApprovedEmail(array $alumni, string $course_code): bool|string
{
    if (email_is_reserved((string)($alumni['email'] ?? ''))) { return '[Mailer] Skipped: ' . $alumni['email'] . ' is a test address that cannot receive mail.'; }
    if ($route_err = smtp_route()['error']) { error_log('[Mailer] ' . $route_err); return '[Mailer] ' . $route_err; }
    $smtp_host  = defined('SMTP_HOST')      ? SMTP_HOST      : 'smtp.gmail.com';
    $smtp_user  = defined('SMTP_USER')      ? SMTP_USER      : '';
    $smtp_pass  = defined('SMTP_PASS')      ? SMTP_PASS      : '';
    $from_name  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Alumni System';
    $system_url = defined('SYSTEM_URL')     ? rtrim(SYSTEM_URL, '/') : '';

    if (!filter_var($alumni['email'], FILTER_VALIDATE_EMAIL)) {
        return '[Mailer] Invalid recipient email: ' . $alumni['email'];
    }

    $full_name = htmlspecialchars(trim($alumni['first_name'] . ' ' . $alumni['last_name']), ENT_QUOTES);
    $sn        = htmlspecialchars((string)($alumni['student_number'] ?? ''), ENT_QUOTES);
    $course_h  = htmlspecialchars($course_code, ENT_QUOTES);
    $batch_h   = htmlspecialchars((string)($alumni['batch_year'] ?? ''), ENT_QUOTES);
    $login_url = $system_url !== '' ? htmlspecialchars($system_url . '/login.php', ENT_QUOTES) : '';
    $button    = $login_url !== ''
        ? '<p style="margin:24px 0 0;text-align:center;"><a href="' . $login_url . '" style="display:inline-block;background:#1e1b6e;color:#fff;text-decoration:none;font-weight:700;font-size:14px;padding:13px 28px;border-radius:10px;">Log in to your account</a></p>'
        : '';

    $html = <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
    <body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">
      <table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:40px 16px;">
        <tr><td align="center">
          <table width="100%" style="max-width:560px;" cellpadding="0" cellspacing="0">
            <tr><td style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 16px rgba(0,0,0,.08);">
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#1e40af;padding:32px;text-align:center;">
                  <p style="margin:0;font-size:28px;">&#127881;</p>
                  <h1 style="margin:8px 0 4px;color:#fff;font-size:20px;font-weight:700;">Welcome to the Alumni Tracer System</h1>
                  <p style="margin:0;color:#bfdbfe;font-size:13px;">Your registration is confirmed</p>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="padding:32px;">
                  <p style="margin:0 0 12px;font-size:16px;color:#1e293b;">Hello, <strong>{$full_name}</strong>!</p>
                  <p style="margin:0 0 20px;color:#475569;font-size:14px;line-height:1.75;">
                    Thank you for registering. Your alumni account has been <strong>approved</strong>, and you can now log in
                    using your email address and the password you created when you registered.
                  </p>
                  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                    <tr><td style="padding:16px 20px;">
                      <table width="100%" cellpadding="6" cellspacing="0">
                        <tr><td style="color:#64748b;font-size:13px;width:130px;">Student Number</td><td style="color:#0f172a;font-size:13px;font-weight:700;">{$sn}</td></tr>
                        <tr><td style="color:#64748b;font-size:13px;">Course</td><td style="color:#0f172a;font-size:13px;font-weight:700;">{$course_h}</td></tr>
                        <tr><td style="color:#64748b;font-size:13px;">Batch Year</td><td style="color:#0f172a;font-size:13px;font-weight:700;">{$batch_h}</td></tr>
                      </table>
                    </td></tr>
                  </table>
                  {$button}
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:20px 32px;text-align:center;">
                  <p style="margin:0;color:#94a3b8;font-size:12px;line-height:1.7;">
                    This is an automated message &mdash; please do not reply.<br>
                    If you did not register for this account, you can ignore this email.
                  </p>
                </td></tr>
              </table>
            </td></tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>
    HTML;

    $plain = "Welcome to the Alumni Tracer System\n\n"
           . "Hello {$alumni['first_name']},\n"
           . "Thank you for registering. Your alumni account has been approved. "
           . "You can now log in with your email address and the password you created when you registered.\n\n"
           . "Student Number: " . ($alumni['student_number'] ?? '') . "\n"
           . "Course: {$course_code}\n"
           . "Batch Year: " . ($alumni['batch_year'] ?? '') . "\n"
           . ($system_url !== '' ? "\nLog in: {$system_url}/login.php\n" : '')
           . "\n— {$from_name}";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;
        $mail->Timeout    = 10;
        smtp_apply_route($mail);

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($smtp_user, $from_name);
        $mail->addAddress($alumni['email'], trim($alumni['first_name'] . ' ' . $alumni['last_name']));
        $mail->Subject = 'Welcome to the Alumni Tracer System';
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $plain;
        $mail->send();
        return true;

    } catch (Exception $e) {
        return '[Mailer] PHPMailer error for ' . $alumni['email'] . ': ' . $mail->ErrorInfo;
    } catch (\Throwable $e) {
        return '[Mailer] Unexpected error for ' . $alumni['email'] . ': ' . $e->getMessage();
    }
}


/**
 * Tell an invited alumni that an event was cancelled, with the reason the admin gave.
 *
 * @param array  $alumni { first_name, last_name, email }
 * @param array  $event  { name, event_date, location }
 * @param string $reason why the event was cancelled
 * @return true|string
 */
function sendEventCancelledEmail(array $alumni, array $event, string $reason): bool|string
{
    if (email_is_reserved((string)($alumni['email'] ?? ''))) { return '[Mailer] Skipped: ' . $alumni['email'] . ' is a test address that cannot receive mail.'; }
    if ($route_err = smtp_route()['error']) { error_log('[Mailer] ' . $route_err); return '[Mailer] ' . $route_err; }
    $smtp_host  = defined('SMTP_HOST')      ? SMTP_HOST      : 'smtp.gmail.com';
    $smtp_user  = defined('SMTP_USER')      ? SMTP_USER      : '';
    $smtp_pass  = defined('SMTP_PASS')      ? SMTP_PASS      : '';
    $from_name  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Alumni System';

    if (!filter_var($alumni['email'], FILTER_VALIDATE_EMAIL)) {
        return '[Mailer] Invalid recipient email: ' . $alumni['email'];
    }

    $full_name  = htmlspecialchars(trim($alumni['first_name'] . ' ' . $alumni['last_name']), ENT_QUOTES);
    $event_name = htmlspecialchars($event['name'], ENT_QUOTES);
    $event_date = htmlspecialchars(date('l, F j, Y', strtotime($event['event_date'])), ENT_QUOTES);
    $event_loc  = htmlspecialchars($event['location'] ?: 'To be announced', ENT_QUOTES);
    $reason_h   = nl2br(htmlspecialchars(trim($reason) !== '' ? trim($reason) : 'No reason was given.', ENT_QUOTES));

    $html = <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
    <body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">
      <table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:40px 16px;">
        <tr><td align="center">
          <table width="100%" style="max-width:560px;" cellpadding="0" cellspacing="0">
            <tr><td style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 16px rgba(0,0,0,.08);">
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#b91c1c;padding:32px;text-align:center;">
                  <p style="margin:0;font-size:28px;">&#9888;&#65039;</p>
                  <h1 style="margin:8px 0 4px;color:#fff;font-size:20px;font-weight:700;">Event Cancelled</h1>
                  <p style="margin:0;color:#fecaca;font-size:13px;">{$event_name}</p>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="padding:32px;">
                  <p style="margin:0 0 12px;font-size:16px;color:#1e293b;">Hello, <strong>{$full_name}</strong>.</p>
                  <p style="margin:0 0 24px;color:#475569;font-size:14px;line-height:1.75;">
                    We're sorry to let you know that <strong>{$event_name}</strong> has been cancelled.
                    The QR pass we sent you for this event can no longer be used.
                  </p>
                  <table width="100%" cellpadding="0" cellspacing="0"
                         style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;margin-bottom:24px;">
                    <tr><td style="padding:18px 20px;">
                      <p style="margin:0 0 6px;color:#991b1b;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;">Reason</p>
                      <p style="margin:0;color:#1e293b;font-size:14px;line-height:1.7;">{$reason_h}</p>
                    </td></tr>
                  </table>
                  <table width="100%" cellpadding="0" cellspacing="0"
                         style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                    <tr><td style="padding:18px 20px;">
                      <table width="100%" cellpadding="6" cellspacing="0">
                        <tr><td style="color:#64748b;font-size:13px;width:100px;">Was on</td>
                            <td style="color:#0f172a;font-size:13px;font-weight:700;">{$event_date}</td></tr>
                        <tr><td style="color:#64748b;font-size:13px;">Location</td>
                            <td style="color:#0f172a;font-size:13px;font-weight:700;">{$event_loc}</td></tr>
                      </table>
                    </td></tr>
                  </table>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:20px 32px;text-align:center;">
                  <p style="margin:0;color:#94a3b8;font-size:12px;line-height:1.7;">
                    This is an automated message — please do not reply.<br>
                    For questions, contact your college's alumni office.
                  </p>
                </td></tr>
              </table>
            </td></tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>
    HTML;

    $plain = "Event cancelled: {$event['name']}\n\n"
           . "Hello {$alumni['first_name']},\n"
           . "We're sorry to let you know that this event has been cancelled. Your QR pass can no longer be used.\n\n"
           . "Reason: " . (trim($reason) !== '' ? trim($reason) : 'No reason was given.') . "\n\n"
           . "Was on: " . date('l, F j, Y', strtotime($event['event_date'])) . "\n"
           . "Location: " . ($event['location'] ?: 'To be announced') . "\n\n"
           . "— {$from_name}";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;
        $mail->Timeout    = 10;
        smtp_apply_route($mail);

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($smtp_user, $from_name);
        $mail->addAddress($alumni['email'], $full_name);
        $mail->Subject = "Event Cancelled: {$event['name']}";
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $plain;
        $mail->send();
        return true;

    } catch (Exception $e) {
        return '[Mailer] PHPMailer error for ' . $alumni['email'] . ': ' . $mail->ErrorInfo;
    } catch (\Throwable $e) {
        return '[Mailer] Unexpected error for ' . $alumni['email'] . ': ' . $e->getMessage();
    }
}


/**
 * Send a yearly reminder to an alumni who hasn't submitted this year's tracer survey.
 *
 * @param array $alumni { first_name, last_name, email }
 * @param int   $year
 * @return true|string
 */
function sendSurveyReminderEmail(array $alumni, int $year): bool|string
{
    if (email_is_reserved((string)($alumni['email'] ?? ''))) { return '[Mailer] Skipped: ' . $alumni['email'] . ' is a test address that cannot receive mail.'; }
    if ($route_err = smtp_route()['error']) { error_log('[Mailer] ' . $route_err); return '[Mailer] ' . $route_err; }
    $smtp_host  = defined('SMTP_HOST')      ? SMTP_HOST      : 'smtp.gmail.com';
    $smtp_user  = defined('SMTP_USER')      ? SMTP_USER      : '';
    $smtp_pass  = defined('SMTP_PASS')      ? SMTP_PASS      : '';
    $from_name  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Alumni System';
    $system_url = defined('SYSTEM_URL')     ? SYSTEM_URL     : '';

    if (!filter_var($alumni['email'], FILTER_VALIDATE_EMAIL)) {
        return '[Mailer] Invalid recipient email: ' . $alumni['email'];
    }

    $full_name  = htmlspecialchars(trim($alumni['first_name'] . ' ' . $alumni['last_name']), ENT_QUOTES);
    $portal_url = htmlspecialchars(rtrim($system_url, '/'), ENT_QUOTES);

    $html = <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
    <body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">
      <table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:40px 16px;">
        <tr><td align="center">
          <table width="100%" style="max-width:560px;" cellpadding="0" cellspacing="0">
            <tr><td style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 16px rgba(0,0,0,.08);">
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#1e40af;padding:32px;text-align:center;">
                  <p style="margin:0;font-size:28px;">📋</p>
                  <h1 style="margin:8px 0 4px;color:#fff;font-size:20px;font-weight:700;">{$year} Tracer Survey</h1>
                  <p style="margin:0;color:#bfdbfe;font-size:13px;">We'd love to hear from you</p>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="padding:32px;">
                  <p style="margin:0 0 12px;font-size:16px;color:#1e293b;">Hello, <strong>{$full_name}</strong>!</p>
                  <p style="margin:0 0 24px;color:#475569;font-size:14px;line-height:1.75;">
                    It's that time of year again! We haven't received your {$year} tracer survey response yet.
                    Your input helps the school understand alumni outcomes and improve programs for future students —
                    it only takes a few minutes.
                  </p>
                  <table width="100%" cellpadding="0" cellspacing="0">
                    <tr><td style="text-align:center;">
                      <a href="{$portal_url}/alumni/survey.php"
                         style="display:inline-block;background:#1e40af;color:#fff;text-decoration:none;
                                padding:13px 36px;border-radius:8px;font-size:15px;font-weight:600;
                                letter-spacing:.3px;">
                        Update My Survey →
                      </a>
                    </td></tr>
                  </table>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:20px 32px;text-align:center;">
                  <p style="margin:0;color:#94a3b8;font-size:12px;line-height:1.7;">
                    This is an automated yearly reminder — please do not reply.<br>
                    For questions, contact your college's alumni office.
                  </p>
                </td></tr>
              </table>
            </td></tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>
    HTML;

    $plain = "Hello {$alumni['first_name']}!\n\n"
           . "We haven't received your {$year} tracer survey response yet. "
           . "Please take a few minutes to update your information:\n\n"
           . "{$system_url}/alumni/survey.php\n\n"
           . "— {$from_name}";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;
        $mail->Timeout    = 10;
        smtp_apply_route($mail);

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($smtp_user, $from_name);
        $mail->addAddress($alumni['email'], $full_name);
        $mail->Subject = "📋 Please update your {$year} Tracer Survey";
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $plain;

        $mail->send();
        return true;

    } catch (Exception $e) {
        return '[Mailer] PHPMailer error for ' . $alumni['email'] . ': ' . $mail->ErrorInfo;
    } catch (\Throwable $e) {
        return '[Mailer] Unexpected error for ' . $alumni['email'] . ': ' . $e->getMessage();
    }
}


/**
 * Email an unemployed alumni about a job opening.
 *
 * @param array $alumni { first_name, last_name, email }
 * @param array $job    { title, company, description, location, employment_type }
 * @return true|string
 */
function sendJobPostingEmail(array $alumni, array $job): bool|string
{
    if (email_is_reserved((string)($alumni['email'] ?? ''))) { return '[Mailer] Skipped: ' . $alumni['email'] . ' is a test address that cannot receive mail.'; }
    if ($route_err = smtp_route()['error']) { error_log('[Mailer] ' . $route_err); return '[Mailer] ' . $route_err; }
    $smtp_host  = defined('SMTP_HOST')      ? SMTP_HOST      : 'smtp.gmail.com';
    $smtp_user  = defined('SMTP_USER')      ? SMTP_USER      : '';
    $smtp_pass  = defined('SMTP_PASS')      ? SMTP_PASS      : '';
    $from_name  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Alumni System';

    if (!filter_var($alumni['email'], FILTER_VALIDATE_EMAIL)) {
        return '[Mailer] Invalid recipient email: ' . $alumni['email'];
    }

    $full_name   = htmlspecialchars(trim($alumni['first_name'] . ' ' . $alumni['last_name']), ENT_QUOTES);
    $job_title   = htmlspecialchars($job['title'], ENT_QUOTES);
    $company     = htmlspecialchars($job['company'], ENT_QUOTES);
    $location    = htmlspecialchars($job['location'] ?: 'Not specified', ENT_QUOTES);
    $type        = htmlspecialchars(ucwords(str_replace('-', ' ', $job['employment_type'])), ENT_QUOTES);
    $description = nl2br(htmlspecialchars($job['description'] ?? '', ENT_QUOTES));

    $html = <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
    <body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">
      <table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:40px 16px;">
        <tr><td align="center">
          <table width="100%" style="max-width:560px;" cellpadding="0" cellspacing="0">
            <tr><td style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 16px rgba(0,0,0,.08);">
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#1e40af;padding:32px;text-align:center;">
                  <p style="margin:0;font-size:28px;">💼</p>
                  <h1 style="margin:8px 0 4px;color:#fff;font-size:20px;font-weight:700;">New Job Opening</h1>
                  <p style="margin:0;color:#bfdbfe;font-size:13px;">{$company}</p>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="padding:32px;">
                  <p style="margin:0 0 12px;font-size:16px;color:#1e293b;">Hello, <strong>{$full_name}</strong>!</p>
                  <p style="margin:0 0 24px;color:#475569;font-size:14px;line-height:1.75;">
                    We came across an opportunity that may interest you:
                  </p>
                  <table width="100%" cellpadding="0" cellspacing="0"
                         style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:24px;">
                    <tr><td style="padding:20px;">
                      <p style="margin:0 0 4px;font-size:16px;font-weight:700;color:#0f172a;">{$job_title}</p>
                      <p style="margin:0 0 14px;font-size:13px;color:#64748b;">{$company} · {$location} · {$type}</p>
                      <p style="margin:0;font-size:13px;color:#334155;line-height:1.7;">{$description}</p>
                    </td></tr>
                  </table>
                  <p style="margin:0;color:#94a3b8;font-size:12px;">
                    Contact your college's alumni office for more details on how to apply.
                  </p>
                </td></tr>
              </table>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:20px 32px;text-align:center;">
                  <p style="margin:0;color:#94a3b8;font-size:12px;line-height:1.7;">
                    This is an automated message — please do not reply.
                  </p>
                </td></tr>
              </table>
            </td></tr>
          </table>
        </td></tr>
      </table>
    </body>
    </html>
    HTML;

    $plain = "New Job Opening: {$job['title']}\n\n"
           . "Company: {$job['company']}\n"
           . "Location: " . ($job['location'] ?: 'Not specified') . "\n"
           . "Type: " . ucwords(str_replace('-', ' ', $job['employment_type'])) . "\n\n"
           . ($job['description'] ?? '') . "\n\n"
           . "— {$from_name}";

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;
        $mail->Timeout    = 10;
        smtp_apply_route($mail);

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($smtp_user, $from_name);
        $mail->addAddress($alumni['email'], $full_name);
        $mail->Subject = "💼 Job Opening: {$job['title']} at {$job['company']}";
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $plain;

        $mail->send();
        return true;

    } catch (Exception $e) {
        return '[Mailer] PHPMailer error for ' . $alumni['email'] . ': ' . $mail->ErrorInfo;
    } catch (\Throwable $e) {
        return '[Mailer] Unexpected error for ' . $alumni['email'] . ': ' . $e->getMessage();
    }
}

