<?php
// scripts/import_alumni_csv.php
// Import real alumni + employment status from a CSV (for forecasting / demo).
//
// USAGE (command line only):
//   php scripts/import_alumni_csv.php data.csv            # DRY RUN: validates, writes nothing
//   php scripts/import_alumni_csv.php data.csv --commit   # actually imports
//
// BACK UP THE DATABASE BEFORE USING --commit.
//
// CSV columns (see alumni_import_template.csv):
//   student_number, first_name, middle_name, last_name, email, course_code,
//   batch_year, employment_status, employment_type, company_name, job_title, industry
//
// Rules:
//   - student_number, first_name, last_name, course_code, batch_year, employment_status are required.
//   - course_code must already exist in the courses table (e.g. BSIT).
//   - employment_status: employed | unemployed
//   - employment_type (only for employed): full-time | part-time | self-employed | freelance
//     (blank = full-time)
//   - email may be blank (anonymized data); a placeholder <student_number>@imported.invalid is used.
//   - Rows whose student_number or email already exist are skipped, never overwritten.
//   - Imported alumni get status 'active' but NO login account, so they cannot sign in.
//   - Everything runs in one transaction: any DB error rolls back the whole import.

function csv_import(PDO $pdo, string $file, bool $commit): array {
    $report = ['read'=>0,'imported'=>0,'skipped'=>[],'errors'=>[],'by_course_year'=>[]];

    $fh = fopen($file, 'r');
    if (!$fh) { $report['errors'][] = "Cannot open file: $file"; return $report; }

    $header = fgetcsv($fh);
    if ($header === false) { $report['errors'][] = 'CSV is empty.'; fclose($fh); return $report; }
    $header = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))), $header);

    $required = ['student_number','first_name','last_name','course_code','batch_year','employment_status'];
    foreach ($required as $col) {
        if (!in_array($col, $header, true)) {
            $report['errors'][] = "Missing required column: $col";
        }
    }
    if ($report['errors']) { fclose($fh); return $report; }

    $courses = [];
    foreach ($pdo->query("SELECT id, code FROM courses") as $c) {
        $courses[strtoupper($c['code'])] = (int)$c['id'];
    }

    $types = ['full-time','part-time','self-employed','freelance'];
    $seen_student = []; $seen_email = [];

    $find   = $pdo->prepare("SELECT id FROM alumni WHERE student_number = ? OR email = ? LIMIT 1");
    $insA   = $pdo->prepare("INSERT INTO alumni (student_number, first_name, middle_name, last_name, email, course_id, batch_year, qr_token, status)
                             VALUES (?,?,?,?,?,?,?,?, 'active')");
    $insE   = $pdo->prepare("INSERT INTO employment (alumni_id, company_name, job_title, industry, employment_type, is_current)
                             VALUES (?,?,?,?,?,1)");

    if ($commit) $pdo->beginTransaction();

    try {
        $line = 1;
        while (($row = fgetcsv($fh)) !== false) {
            $line++;
            if (count($row) === 1 && trim((string)$row[0]) === '') continue;   // blank line
            $report['read']++;
            $r = [];
            foreach ($header as $i => $h) $r[$h] = trim((string)($row[$i] ?? ''));

            $sn = $r['student_number'];
            $course = strtoupper($r['course_code']);
            $year = $r['batch_year'];
            $status = strtolower($r['employment_status']);
            $etype = strtolower($r['employment_type'] ?? '');

            $problems = [];
            if ($sn === '' || $r['first_name'] === '' || $r['last_name'] === '') $problems[] = 'missing student_number/first_name/last_name';
            if (!isset($courses[$course])) $problems[] = "unknown course_code '{$r['course_code']}'";
            if (!ctype_digit($year) || (int)$year < 1990 || (int)$year > (int)date('Y')) $problems[] = "invalid batch_year '$year'";
            if (!in_array($status, ['employed','unemployed'], true)) $problems[] = "employment_status must be employed/unemployed (got '{$r['employment_status']}')";
            if ($status === 'employed' && $etype !== '' && !in_array($etype, $types, true)) $problems[] = "invalid employment_type '$etype'";
            if ($r['email'] !== '' && !filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $problems[] = "invalid email '{$r['email']}'";
            if ($problems) { $report['errors'][] = "Line $line: " . implode('; ', $problems); continue; }

            $email = $r['email'] !== '' ? strtolower($r['email']) : strtolower(preg_replace('/[^A-Za-z0-9._-]/', '', $sn)) . '@imported.invalid';

            if (isset($seen_student[$sn]) || isset($seen_email[$email])) { $report['skipped'][] = "Line $line: duplicate inside CSV ($sn)"; continue; }
            $seen_student[$sn] = $seen_email[$email] = true;

            $find->execute([$sn, $email]);
            if ($find->fetchColumn()) { $report['skipped'][] = "Line $line: $sn already in database"; continue; }

            $key = $course . ' ' . (int)$year;
            $report['by_course_year'][$key]['total']    = ($report['by_course_year'][$key]['total'] ?? 0) + 1;
            $report['by_course_year'][$key]['employed'] = ($report['by_course_year'][$key]['employed'] ?? 0) + ($status === 'employed' ? 1 : 0);
            $report['imported']++;

            if ($commit) {
                $insA->execute([$sn, $r['first_name'], $r['middle_name'] ?: null, $r['last_name'], $email,
                                $courses[$course], (int)$year, bin2hex(random_bytes(32))]);
                $aid = (int)$pdo->lastInsertId();
                if ($status === 'employed') {
                    $insE->execute([$aid, $r['company_name'] ?: null, $r['job_title'] ?: null, $r['industry'] ?: null, $etype ?: 'full-time']);
                } else {
                    $insE->execute([$aid, null, null, null, 'unemployed']);
                }
            }
        }
        if ($commit) $pdo->commit();
    } catch (Throwable $e) {
        if ($commit && $pdo->inTransaction()) $pdo->rollBack();
        $report['errors'][] = 'DATABASE ERROR, nothing was imported: ' . $e->getMessage();
        $report['imported'] = 0;
    }
    fclose($fh);
    return $report;
}

function csv_import_print(array $rep, bool $commit): void {
    echo $commit ? "== IMPORT (committed) ==\n" : "== DRY RUN (nothing written) ==\n";
    echo "Rows read: {$rep['read']}\n";
    echo ($commit ? "Imported: " : "Would import: ") . "{$rep['imported']}\n";
    if ($rep['by_course_year']) {
        ksort($rep['by_course_year']);
        echo "\nEmployment rate per course/batch in this file:\n";
        foreach ($rep['by_course_year'] as $k => $v) {
            printf("  %-14s total %-4d employed %-4d rate %5.1f%%\n", $k, $v['total'], $v['employed'], $v['total'] ? 100 * $v['employed'] / $v['total'] : 0);
        }
    }
    if ($rep['skipped']) { echo "\nSkipped (" . count($rep['skipped']) . "):\n  " . implode("\n  ", array_slice($rep['skipped'], 0, 20)) . "\n"; }
    if ($rep['errors'])  { echo "\nERRORS (" . count($rep['errors']) . "), these rows were NOT imported:\n  " . implode("\n  ", array_slice($rep['errors'], 0, 30)) . "\n"; }
    if (!$commit) echo "\nLooks right? Back up the database, then re-run with --commit.\n";
}

// ---- main (CLI only) ----
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $file = $argv[1] ?? null;
    if (!$file || !is_file($file)) { fwrite(STDERR, "Usage: php scripts/import_alumni_csv.php file.csv [--commit]\n"); exit(1); }
    require_once __DIR__ . '/../config.php';   // provides $pdo
    $commit = in_array('--commit', $argv, true);
    $rep = csv_import($pdo, $file, $commit);
    csv_import_print($rep, $commit);
    exit($rep['errors'] ? 2 : 0);
}
