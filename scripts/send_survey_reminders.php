<?php
// scripts/send_survey_reminders.php
//
// Sends this year's tracer survey reminder email to every active alumni
// who hasn't submitted a response yet.
//
// Run manually:
//   php scripts/send_survey_reminders.php
//
// To automate yearly, you can schedule this with Windows Task Scheduler:
//   Program:   C:\xampp\php\php.exe
//   Arguments: C:\xampp\htdocs\ALUMNI-TRACER-SYSTEM\scripts\send_survey_reminders.php
//   Trigger:   Yearly (e.g. every January 1st)
//
// This does the exact same thing as the "Send Reminders" button on
// admin/surveys.php — use whichever is more convenient.

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../admin/includes/mailer.php';

$this_year = (int)date('Y');

$stmt = $pdo->prepare("
    SELECT a.id, a.first_name, a.last_name, a.email
    FROM alumni a
    WHERE a.status = 'active'
      AND a.id NOT IN (SELECT alumni_id FROM surveys WHERE survey_year = ?)
");
$stmt->execute([$this_year]);
$recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "Found " . count($recipients) . " active alumni without a {$this_year} survey response.\n";

$sent = 0;
$failed = 0;
foreach ($recipients as $alumni) {
    $result = sendSurveyReminderEmail($alumni, $this_year);
    if ($result === true) {
        $sent++;
        echo "  ✓ Sent to {$alumni['email']}\n";
    } else {
        $failed++;
        echo "  ✗ Failed for {$alumni['email']}: {$result}\n";
    }
}

echo "\nDone. Sent: {$sent}, Failed: {$failed}\n";
