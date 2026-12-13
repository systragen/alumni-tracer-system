<?php
require_once __DIR__ . '/../security.php';
// admin/alumni.php — FIXED VERSION
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../email_check.php';
guard('admin');
sec_ensure_pw_column($pdo);

// Sends welcome emails for newly added alumni (manual add + CSV import)
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/csv_mapping.php';

$active_page = 'alumni';
$msg = '';
$msg_type = '';
$mapping_view = null;   // set when the "confirm column mapping" step must be shown

// ── HANDLE ACTIONS ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── ADD / EDIT ───────────────────────────────────────────
    if ($action === 'add' || $action === 'edit') {
        $fields = [
            'student_number' => trim($_POST['student_number'] ?? ''),
            'first_name'     => properCase(trim($_POST['first_name'] ?? '')),
            'middle_name'    => properCase(trim($_POST['middle_name'] ?? '')),
            'last_name'      => properCase(trim($_POST['last_name'] ?? '')),
            'email'          => trim($_POST['email'] ?? ''),
            'course_id'      => (int)($_POST['course_id'] ?? 0),
            'batch_year'     => (int)($_POST['batch_year'] ?? 0),
            'status'         => in_array($_POST['status'] ?? '', ['active','inactive'], true)
                                 ? $_POST['status'] : 'active',
        ];

        $email_problem = email_check_problem($fields['email']);
        if (!$fields['course_id']) {
            $msg = 'Please select a valid course.';
            $msg_type = 'error';
        } elseif ($email_problem) {
            $msg = 'The email address ' . $email_problem . '. Please enter a real email address.';
            $msg_type = 'error';
        } elseif ($action === 'add') {
            // Prevent duplicate insert (unique: student_number & email)
            $dup = $pdo->prepare("SELECT id FROM alumni WHERE student_number = ? OR email = ? LIMIT 1");
            $dup->execute([$fields['student_number'], $fields['email']]);
            if ($dup->fetch()) {
                $msg = "Alumni already exists (student number or email).";
                $msg_type = 'error';
            } else {
                $qr_token = bin2hex(random_bytes(32));
                $pdo->prepare("
                    INSERT INTO alumni (student_number,first_name,middle_name,last_name,email,course_id,batch_year,qr_token,status)
                    VALUES (?,?,?,?,?,?,?,?,'active')
                ")->execute([
                    $fields['student_number'], $fields['first_name'], $fields['middle_name'],
                    $fields['last_name'], $fields['email'], $fields['course_id'],
                    $fields['batch_year'], $qr_token
                ]);
                $alumni_id = $pdo->lastInsertId();
                log_action($pdo, 'alumni', (int)$alumni_id, 'INSERT', null, ['student_number' => $fields['student_number'], 'name' => trim($fields['first_name'].' '.$fields['last_name']), 'email' => $fields['email'], 'source' => 'added by admin']);
                $pdo->prepare("INSERT INTO qr_tokens (alumni_id,token,purpose,status) VALUES (?,?,'general','active')")
                    ->execute([$alumni_id, $qr_token]);

                // Create alumni login account (required for QR verification)
                // Default password policy: use student_number
                $random_password = password_hash($fields['student_number'], PASSWORD_DEFAULT);
                $pdo->prepare("INSERT IGNORE INTO users (alumni_id, email, password_hash, role, is_active, must_change_password) VALUES (?, ?, ?, 'alumni', 1, 1)")
                    ->execute([$alumni_id, $fields['email'], $random_password]);


                // Send welcome email with QR code (uses $qr_token defined inside else)
                $course_stmt = $pdo->prepare("SELECT code FROM courses WHERE id = ? LIMIT 1");

                $course_stmt->execute([$fields['course_id']]);
                $course_code = $course_stmt->fetchColumn();

                if ($course_code) {
                    $mail_result = sendAlumniWelcomeEmail([
                        'first_name'     => $fields['first_name'],
                        'last_name'      => $fields['last_name'],
                        'email'          => $fields['email'],
                        'student_number' => $fields['student_number'],
                        'batch_year'     => $fields['batch_year'],
                        'qr_token'       => $qr_token,
                    ], $course_code);

                    if ($mail_result !== true) {
                        $msg_type = 'error';
                        $msg = 'Alumni record added, but email failed: ' . $mail_result;
                    } else {
                        $msg_type = 'success';
                        $msg = 'Alumni record added and welcome email sent!';
                    }
                } else {
                    $msg_type = 'warning';
                    $msg = 'Alumni record added, but course code not found. Email not sent.';
                }
            }

            if (!$msg) $msg = 'Alumni record added.';
        } else {

            $id = (int)$_POST['alumni_id'];
            $old_row = $pdo->prepare("SELECT student_number,first_name,middle_name,last_name,email,course_id,batch_year,status FROM alumni WHERE id=?");
            $old_row->execute([$id]);
            $old_row = $old_row->fetch(PDO::FETCH_ASSOC) ?: [];
            $pdo->prepare("
                UPDATE alumni SET student_number=?,first_name=?,middle_name=?,last_name=?,
                email=?,course_id=?,batch_year=?,status=? WHERE id=?
            ")->execute([
                $fields['student_number'], $fields['first_name'], $fields['middle_name'],
                $fields['last_name'], $fields['email'], $fields['course_id'],
                $fields['batch_year'], $fields['status'], $id
            ]);
            $changed_old = []; $changed_new = [];
            foreach ($old_row as $k => $v) { if (array_key_exists($k, $fields) && (string)$fields[$k] !== (string)$v) { $changed_old[$k] = $v; $changed_new[$k] = $fields[$k]; } }
            if ($changed_new) { log_action($pdo, 'alumni', $id, 'UPDATE', $changed_old, $changed_new); }
            $msg = 'Alumni record updated!';
            $msg_type = 'success';
        }
    }

    // ── DELETE ───────────────────────────────────────────────
    if ($action === 'delete') {
        $msg = 'Deleting alumni records is disabled.';
        $msg_type = 'error';
    }

    // ── APPROVE PENDING REGISTRATION ──────────────────────────
    if ($action === 'approve') {
        $id = (int)($_POST['alumni_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT a.*, c.code AS course_code FROM alumni a JOIN courses c ON c.id = a.course_id WHERE a.id = ? AND a.status = 'pending' LIMIT 1");
        $stmt->execute([$id]);
        $pending = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pending) {
            $msg = 'That registration is no longer pending.';
            $msg_type = 'error';
        } else {
            $pdo->prepare("UPDATE alumni SET status = 'active' WHERE id = ?")->execute([$id]);

            log_action($pdo, 'alumni', (int)$id, 'UPDATE', null, ['status' => 'active', 'note' => 'approved self-registration']);

            // Welcome message only. She chose her own password, so no password and no QR code in this email
            // (the QR + default-password email is for alumni added by the admin / CSV import).
            $mail_result = sendRegistrationApprovedEmail([
                'first_name'     => $pending['first_name'],
                'last_name'      => $pending['last_name'],
                'email'          => $pending['email'],
                'student_number' => $pending['student_number'],
                'batch_year'     => $pending['batch_year'],
            ], $pending['course_code']);

            if ($mail_result === true) {
                $msg = 'Registration approved! Welcome email sent.';
                $msg_type = 'success';
            } else {
                $msg = 'Registration approved, but the welcome email failed to send: ' . $mail_result;
                $msg_type = 'error';
            }
        }
    }

    // ── REJECT PENDING REGISTRATION ───────────────────────────
    if ($action === 'reject') {
        $id = (int)($_POST['alumni_id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $pending = $pdo->prepare("SELECT student_number, first_name, last_name, email FROM alumni WHERE id = ? AND status = 'pending' FOR UPDATE");
            $pending->execute([$id]);
            $pending = $pending->fetch(PDO::FETCH_ASSOC);

            if (!$pending) {
                $pdo->rollBack();
                $msg = 'That registration is no longer pending.';
                $msg_type = 'error';
            } else {
                $pdo->prepare("DELETE FROM users WHERE alumni_id = ?")->execute([$id]);
                $delete = $pdo->prepare("DELETE FROM alumni WHERE id = ? AND status = 'pending'");
                $delete->execute([$id]);
                if ($delete->rowCount() !== 1) {
                    throw new RuntimeException('Pending alumni registration was not deleted.');
                }
                $pdo->commit();

                log_action($pdo, 'alumni', $id, 'DELETE', $pending, ['note' => 'registration rejected and deleted']);
                $msg = 'Registration rejected and deleted.';
                $msg_type = 'success';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Reject alumni registration: ' . $e->getMessage());
            $msg = 'Unable to reject the registration. No changes were made.';
            $msg_type = 'error';
        }
    }

    // ── UPLOAD CSV: step 1 (upload → confirm mapping) and step 2 (confirmed → import) ──
    if ($action === 'import_cancel') {
        csv_map_discard();
        $msg = 'Import cancelled. Nothing was imported.';
        $msg_type = 'success';
    }
    if ($action === 'upload' || $action === 'import_mapped') {
        $upload_name   = '';
        $import_state  = null;
        $confirmed     = null;
        if ($action === 'import_mapped') {
            $import_state = csv_map_state();
            if ($import_state) {
                $upload_name = $import_state['name'];
                $confirmed   = csv_confirm_mapping($_POST['map'] ?? [], count($import_state['headers']));
            }
        }

        if ($action === 'upload' && (!isset($_FILES['excel_file']) || $_FILES['excel_file']['error'] !== UPLOAD_ERR_OK)) {
            $msg = 'Please select a valid CSV file.';
            $msg_type = 'error';
        } elseif ($action === 'import_mapped' && !$import_state) {
            $msg = 'The uploaded file is no longer available. Please upload it again.';
            $msg_type = 'error';
        } elseif ($action === 'import_mapped' && isset($confirmed['error'])) {
            // Not valid yet: show the same confirmation page again with the admin's choices kept
            $msg = $confirmed['error'];
            $msg_type = 'error';
            $mapping_view = csv_map_view($import_state, $confirmed['selected'], '');
        } else {
            if ($action === 'upload') { $upload_name = (string)($_FILES['excel_file']['name'] ?? ''); }
            $file   = $action === 'upload' ? $_FILES['excel_file']['tmp_name'] : $import_state['path'];
            $handle = fopen($file, 'r');

            if (!$handle) {
                $msg = 'Failed to read the uploaded file.';
                $msg_type = 'error';
            } else {
                // Strip UTF-8 BOM (Excel adds this when saving as CSV)
                $bom = fread($handle, 3);
                if ($bom !== "\xEF\xBB\xBF") rewind($handle);

                $inserted = 0;
                $bad_emails = 0;
                $errors   = [];

                // Read first non-empty row
                $firstRow = fgetcsv($handle);
                while ($firstRow !== false && count(array_filter(array_map('trim', $firstRow))) === 0) {
                    $firstRow = fgetcsv($handle);
                }

                if ($firstRow === false) {
                    $msg = 'Uploaded file is empty or has no data.';
                    $msg_type = 'error';
                    fclose($handle);
                } else {
                    // ── Normalize header string ───────────────────
                    // Strips everything except a-z and 0-9 → lowercase
                    $norm = fn(string $h): string => strtolower(preg_replace('/[^a-zA-Z0-9]/', '', trim($h)));

                    // ── Detect if first row is a header ──────────
                    // If col 0 matches YYYY-NNNNN pattern → it's data, not a header
                    $col0 = trim($firstRow[0] ?? '');
                    $isDataRow = preg_match('/^\d{4}[-\/]\d+/', $col0)
                              || (is_numeric(str_replace(['-','/'], '', $col0)) && strlen($col0) >= 6);

                    $columnMap = [];
                    $dataQueue = []; // rows to process immediately

                    if ($isDataRow) {
                        // ── No header: use fixed positional mapping ─
                        // Support both 6-col and 7-col (with middle name)
                        if (count($firstRow) >= 7) {
                            // stuNo | fName | mName | lName | email | course | batchYear
                            $columnMap = [
                                'student_number' => 0, 'first_name' => 1, 'middle_name' => 2,
                                'last_name' => 3, 'email' => 4, 'course_code' => 5, 'batch_year' => 6
                            ];
                        } else {
                            // stuNo | fName | lName | email | course | batchYear
                            $columnMap = [
                                'student_number' => 0, 'first_name' => 1,
                                'last_name' => 2, 'email' => 3, 'course_code' => 4, 'batch_year' => 5
                            ];
                        }
                        $dataQueue[] = $firstRow; // first row is data

                    } else {
                        // ── Has header row: map columns by name ─────
                        $normalized = array_map($norm, $firstRow);

                        foreach ($normalized as $idx => $col) {
                            // FIX: use str_contains() instead of strpos() !== false
                            // str_contains is cleaner and avoids the 0==false PHP gotcha
                            if (str_contains($col, 'student') || str_contains($col, 'studno') || $col === 'sn') {
                                $columnMap['student_number'] = $idx;
                            } elseif (str_contains($col, 'firstname') || str_contains($col, 'givenname') || $col === 'fname') {
                                $columnMap['first_name'] = $idx;
                            } elseif (str_contains($col, 'middlename') || str_contains($col, 'middle') || $col === 'mname') {
                                $columnMap['middle_name'] = $idx;
                            } elseif (str_contains($col, 'lastname') || str_contains($col, 'surname') || $col === 'lname') {
                                $columnMap['last_name'] = $idx;
                            } elseif (str_contains($col, 'email')) {
                                $columnMap['email'] = $idx;
                            } elseif (str_contains($col, 'course') || str_contains($col, 'program')) {
                                $columnMap['course_code'] = $idx;
                            } elseif (str_contains($col, 'batch') || str_contains($col, 'batchyear') || str_contains($col, 'graduationyear') || $col === 'year') {
                                $columnMap['batch_year'] = $idx;
                            }
                        }

                        // ── Positional fallback for any still-missing required cols ──
                        // If header detection still missed something, assume standard order
                        $positional = [
                            'student_number' => 0, 'first_name' => 1,
                            'last_name' => 2, 'email' => 3,
                            'course_code' => 4, 'batch_year' => 5
                        ];
                        foreach ($positional as $field => $pos) {
                            if (!isset($columnMap[$field]) && isset($firstRow[$pos])) {
                                $columnMap[$field] = $pos;
                            }
                        }
                    }

                    // ── Smart mapping, step 1: do NOT import yet. Suggest a mapping and ask the admin to confirm. ──
                    if ($action === 'upload') {
                        $sample = $isDataRow ? [$firstRow] : [];
                        while (count($sample) < 3 && ($sr = fgetcsv($handle)) !== false) {
                            if (count(array_filter(array_map('trim', $sr))) > 0) { $sample[] = $sr; }
                        }
                        fclose($handle);
                        $headers = $isDataRow
                            ? array_map(fn($i) => 'Column ' . ($i + 1), array_keys($firstRow))
                            : array_map('trim', $firstRow);
                        $old_rules = [];                               // position => field, from the existing header/position rules
                        foreach ($columnMap as $fld => $pos) { if (!isset($old_rules[$pos])) { $old_rules[$pos] = $fld; } }   // a column can hold only one field: first (header-detected) wins
                        $notice = '';
                        $suggested = $old_rules;
                        if (!$isDataRow) {                              // no header row = nothing meaningful to ask Gemini
                            $sug = suggestCsvMapping($headers, $sample);
                            if ($sug['mapping'] !== null) { $suggested = $sug['mapping']; } else { $notice = $sug['notice']; }
                        }
                        if (!csv_map_save($file, $upload_name, $headers, !$isDataRow)) {
                            $msg = 'Could not keep the uploaded file for the confirmation step. Please try again.';
                            $msg_type = 'error';
                            goto upload_done;
                        }
                        $mapping_view = csv_map_view(csv_map_state(), $suggested, $notice, $sample);
                        goto upload_done;
                    }
                    // ── Smart mapping, step 2: use the mapping the admin confirmed (already checked in PHP) ──
                    if ($action === 'import_mapped') {
                        $columnMap = array_flip($confirmed['mapping']);   // field => position
                    }

                    // ── Verify all required columns are mapped ────
                    $required = ['student_number', 'first_name', 'last_name', 'email', 'course_code'];
                    $missing  = array_filter($required, fn($r) => !isset($columnMap[$r]));

                    if (!empty($missing)) {
                        $msg = 'Could not detect required columns: '
                             . implode(', ', array_map(fn($m) => str_replace('_', ' ', ucwords($m, '_')), $missing))
                             . '. Please ensure your CSV has headers: student_number, first_name, last_name, email, course_code';
                        $msg_type = 'error';
                        fclose($handle);
                        goto upload_done;
                    }

                    // ── Row processor closure ─────────────────────
                    $rowNum = 1;
                    @set_time_limit(300); // importing many rows takes longer than the default limit
                    $unknown_courses = [];
                    $valid_codes = implode(', ', $pdo->query("SELECT code FROM courses WHERE is_active=1 ORDER BY code")->fetchAll(PDO::FETCH_COLUMN));
                    $processRow = function(array $data) use ($pdo, $columnMap, &$inserted, &$errors, &$rowNum, &$unknown_courses, &$bad_emails, $valid_codes): void {
                        $rowNum++;
                        if (count(array_filter(array_map('trim', $data))) === 0) return; // skip blank

                        $get = fn(string $key): string =>
                            isset($columnMap[$key]) ? trim($data[$columnMap[$key]] ?? '') : '';

                        $student_number = $get('student_number');
                        
                        // Skip description/format rows (they usually contain non-numeric student numbers)
                        if (preg_match('/^(format|description|example|yyyy|studno|student)/i', $student_number)) {
                            return;
                        }
                        
                        $first_name     = properCase($get('first_name'));
                        $middle_name    = properCase($get('middle_name'));
                        $last_name      = properCase($get('last_name'));
                        $email          = strtolower($get('email'));
                        $course_raw     = $get('course_code');
                        $batch_raw      = $get('batch_year');
                        $batch_year     = ($batch_raw !== '' && is_numeric($batch_raw))
                                          ? (int)$batch_raw : (int)date('Y');

                        // Validate
                        $rowErrors = [];
                        if (!$student_number) $rowErrors[] = 'missing student number';
                        if (!$first_name)     $rowErrors[] = 'missing first name';
                        if (!$last_name)      $rowErrors[] = 'missing last name';
                        if (!$email)          $rowErrors[] = 'missing email';
                        elseif ($mail_problem = email_check_problem($email)) { $rowErrors[] = 'email ' . $mail_problem; $bad_emails++; }
                        if (!$course_raw)     $rowErrors[] = 'missing course';

                        if (!empty($rowErrors)) {
                            $errors[] = "Row $rowNum: " . implode(', ', $rowErrors);
                            return;
                        }

                        // Resolve course (exact code or exact name)
                        $cs = $pdo->prepare("SELECT id FROM courses WHERE LOWER(code)=LOWER(?) OR LOWER(name)=LOWER(?) LIMIT 1");
                        $cs->execute([$course_raw, $course_raw]);
                        $course = $cs->fetch();

                        // No partial matching: 'BSIS' must never land in 'BSISM'. Only an exact code or exact course name counts.

                        if (!$course) {
                            $unknown_courses[$course_raw] = ($unknown_courses[$course_raw] ?? 0) + 1;
                            $errors[] = "Row $rowNum: Unknown course '$course_raw'. Valid codes: $valid_codes";
                            return;
                        }

                        // Check duplicate student number or email
                        $dup = $pdo->prepare("SELECT id FROM alumni WHERE student_number=? OR email=? LIMIT 1");
                        $dup->execute([$student_number, $email]);
                        if ($dup->fetch()) {
                            $errors[] = "Row $rowNum: Duplicate — '$student_number' or '$email' already exists, skipped.";
                            return;
                        }

                        // Insert
                        try {
                            $qr_token = bin2hex(random_bytes(32));
                            $pdo->prepare("
                                INSERT INTO alumni
                                    (student_number, first_name, middle_name, last_name, email, course_id, batch_year, qr_token, status)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')
                            ")->execute([$student_number, $first_name, $middle_name, $last_name, $email, $course['id'], $batch_year, $qr_token]);

                            $alumni_id = (int)$pdo->lastInsertId();
                            $pdo->prepare("INSERT INTO qr_tokens (alumni_id, token, purpose, status) VALUES (?, ?, 'general', 'active')")
                                ->execute([$alumni_id, $qr_token]);

                            // Create alumni login account (required for QR verification)
                            // Default password policy: use student_number
                            $random_password = password_hash($student_number, PASSWORD_DEFAULT);
                            $pdo->prepare("INSERT IGNORE INTO users (alumni_id, email, password_hash, role, is_active, must_change_password) VALUES (?, ?, ?, 'alumni', 1, 1)")
                                ->execute([$alumni_id, $email, $random_password]);


                            $inserted++;


                            // Send welcome email with QR code
                            require_once __DIR__ . '/includes/mailer.php';

                            // Test/placeholder addresses (.test, .invalid, ...) cannot receive mail, and after ~60 s we stop
                            // emailing so a slow or blocked mail server can never freeze the import.
                            if (email_is_reserved($email)) { return; }
                            if (!isset($GLOBALS['import_mail_deadline'])) { $GLOBALS['import_mail_deadline'] = time() + 60; }
                            if (time() > $GLOBALS['import_mail_deadline']) {
                                $errors[] = "Row $rowNum: Imported OK, welcome email not sent (taking too long).";
                                return;
                            }

                            $mail_result = sendAlumniWelcomeEmail([
                                'first_name'     => $first_name,
                                'last_name'      => $last_name,
                                'email'          => $email,
                                'student_number' => $student_number,
                                'batch_year'     => $batch_year,
                                'qr_token'       => $qr_token,
                            ], $course_raw);

                            if ($mail_result !== true) {
                                // Don't fail the import — just log the email error
                                $errors[] = "Row $rowNum: Imported OK but email failed — " . $mail_result;
                            }
                        } catch (PDOException $e) {
                            $errors[] = "Row $rowNum: " . substr($e->getMessage(), 0, 100);
                        }
                    };

                    // Process buffered first row (if it was data)
                    foreach ($dataQueue as $row) $processRow($row);

                    // Process remaining rows from file
                    while (($data = fgetcsv($handle)) !== false) $processRow($data);
                    fclose($handle);

                    log_action($pdo, 'alumni', 0, 'IMPORT', null, ['file' => substr($upload_name, 0, 80), 'imported' => $inserted, 'skipped' => count($errors)]);
                    if ($action === 'import_mapped') { csv_map_discard(); }
                    // Result message
                    if ($bad_emails) {
                        array_unshift($errors, "$bad_emails row(s) skipped because the email address is not real (test domains like .test, or a domain that does not exist). Use real addresses.");
                    }
                    if ($unknown_courses) {
                        $parts = [];
                        foreach ($unknown_courses as $code => $n) { $parts[] = "$code ($n rows)"; }
                        array_unshift($errors, 'Courses not found, add them on the Courses page first: ' . implode(', ', $parts));
                    }
                    if ($inserted > 0) {
                        $msg = "✅ Successfully imported $inserted alumni record" . ($inserted !== 1 ? 's' : '') . "!";
                        $msg_type = 'success';
                        if (!empty($errors)) {
                            $msg .= " ⚠ " . count($errors) . " row(s) skipped: "
                        . implode(' | ', array_slice($errors, 0, 3))
                        . (count($errors) > 3 ? ' ...' : '');
                        }
                    } else {
                        $errSample = implode(' | ', array_slice($errors, 0, 3));
                        $msg = "❌ No records imported. " . ($errors ? "Errors: $errSample" : "Check file format.");
                        $msg_type = 'error';
                    }
                }
            }
        }
        upload_done:;
    }
}

// ── FETCH DATA ──────────────────────────────────────────────
$search        = trim($_GET['search'] ?? '');
$filter_course = (int)($_GET['course'] ?? 0);
$filter_level  = in_array($_GET['level'] ?? '', ['college','shs'], true) ? $_GET['level'] : '';
$filter_batch  = (int)($_GET['batch']  ?? 0);
$filter_status = trim($_GET['status'] ?? '');
$page          = max(1, (int)($_GET['page'] ?? 1));
$per_page      = 10;
$offset        = ($page - 1) * $per_page;

$where  = ['1=1'];
$params = [];
if ($search) {
    $where[]  = "(a.first_name LIKE ? OR a.middle_name LIKE ? OR a.last_name LIKE ? OR a.student_number LIKE ? OR a.email LIKE ?)";
    $params   = array_merge($params, ["%$search%","%$search%","%$search%","%$search%","%$search%"]);
}
if ($filter_level === 'shs')     { $where[] = "a.course_id IN (SELECT id FROM courses WHERE department = 'Senior High School')"; }
if ($filter_level === 'college') { $where[] = "a.course_id NOT IN (SELECT id FROM courses WHERE COALESCE(department,'') = 'Senior High School')"; }
if ($filter_course) { $where[] = 'a.course_id = ?'; $params[] = $filter_course; }
if ($filter_batch)  { $where[] = 'a.batch_year = ?'; $params[] = $filter_batch; }
if ($filter_status && in_array($filter_status, ['pending','active','inactive'], true)) {
    $where[] = 'a.status = ?';
    $params[] = $filter_status;
}
$where_sql = implode(' AND ', $where);

$total_rows = $pdo->prepare("SELECT COUNT(*) FROM alumni a WHERE $where_sql");
$total_rows->execute($params);
$total       = $total_rows->fetchColumn();
$total_pages = (int)ceil($total / $per_page);

$stmt = $pdo->prepare("
    SELECT a.*, c.code AS course_code, c.name AS course_name,
           (SELECT COUNT(*) FROM employment e WHERE e.alumni_id=a.id AND e.is_current=1) AS is_employed
    FROM alumni a
    JOIN courses c ON c.id = a.course_id
    WHERE $where_sql
    ORDER BY (a.status = 'pending') DESC, a.created_at DESC
    LIMIT $per_page OFFSET $offset
");
$stmt->execute($params);
$alumni_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

$courses       = $pdo->query("SELECT id,code,name,department FROM courses ORDER BY code")->fetchAll() ?: [];
$batches       = $pdo->query("SELECT DISTINCT batch_year FROM alumni ORDER BY batch_year DESC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
$total_alumni  = (int)$pdo->query("SELECT COUNT(*) FROM alumni")->fetchColumn();
$employed_count= (int)$pdo->query("SELECT COUNT(DISTINCT alumni_id) FROM employment WHERE is_current=1")->fetchColumn();
$pending_count = (int)$pdo->query("SELECT COUNT(*) FROM alumni WHERE status = 'pending'")->fetchColumn();
?>
<?php
$page_title = "Alumni Records";
$user_role = 'Admin';
ob_start(); ?>
<button type="button" class="btn-add" onclick="openModal('upload-modal')">⬆ Upload CSV</button>
            <button class="btn-add" onclick="openModal('add-modal')">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Add Alumni
            </button>
            
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <!-- Stats -->
        <div class="stats-grid stats-grid-4">
            <div class="stat-card">
                <div class="stat-icon-wrap icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
                        <path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                    </svg>
                </div>
                <div class="stat-text"><div class="stat-label">Total Alumni</div><div class="stat-value"><?= number_format($total_alumni) ?></div></div>
            </div>
            <a href="?status=pending" class="stat-card" style="text-decoration:none;">
                <div class="stat-icon-wrap icon-amber">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
                    </svg>
                </div>
                <div class="stat-text"><div class="stat-label">Pending Approval</div><div class="stat-value"><?= number_format($pending_count) ?></div></div>
            </a>
            <div class="stat-card">
                <div class="stat-icon-wrap icon-green">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                    </svg>
                </div>
                <div class="stat-text"><div class="stat-label">Employed</div><div class="stat-value"><?= number_format($employed_count) ?></div></div>
            </div>
            <div class="stat-card">
                <div class="stat-icon-wrap icon-amber">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                    </svg>
                </div>
                <div class="stat-text"><div class="stat-label">Courses</div><div class="stat-value"><?= count($courses) ?></div></div>
            </div>
        </div>

        <!-- Table Card -->
        <div class="card">
            <div class="filter-bar">
                <form method="GET" style="display:contents;">
                    <div class="search-wrap">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
                        </svg>
                        <input class="search-input" type="text" name="search"
                               placeholder="Search name, student no, email..."
                               value="<?= htmlspecialchars($search) ?>">
                    </div>
                    <select class="select-field" name="level" style="width:auto;min-width:130px;">
                        <option value="">All Levels</option>
                        <option value="college" <?= $filter_level==='college' ? 'selected' : '' ?>>College</option>
                        <option value="shs"     <?= $filter_level==='shs'     ? 'selected' : '' ?>>Senior High (SHS)</option>
                    </select>
                    <select class="select-field" name="course" style="width:auto;min-width:130px;">
                        <option value="">All Courses</option>
                        <?php foreach ($courses as $c):
                            $c_level = (($c['department'] ?? '') === 'Senior High School') ? 'shs' : 'college'; ?>
                        <option value="<?= $c['id'] ?>" data-level="<?= $c_level ?>" <?= $filter_course==$c['id']?'selected':'' ?>>
                            <?= htmlspecialchars($c['code']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <select class="select-field" name="batch" style="width:auto;min-width:110px;">
                        <option value="">All Batches</option>
                        <?php foreach ($batches as $b): ?>
                        <option value="<?= $b ?>" <?= $filter_batch==$b?'selected':'' ?>><?= $b ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select class="select-field" name="status" style="width:auto;min-width:130px;">
                        <option value="">All Statuses</option>
                        <option value="pending"  <?= $filter_status==='pending'  ? 'selected' : '' ?>>Pending Approval</option>
                        <option value="active"   <?= $filter_status==='active'   ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $filter_status==='inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <button type="submit" class="btn-primary btn-sm">Filter</button>
                    <?php if ($search || $filter_level || $filter_course || $filter_batch || $filter_status): ?>
                    <a href="alumni.php" class="btn-secondary btn-sm">Clear</a>
                    <?php endif; ?>
                </form>
            </div>

            <?php if (empty($alumni_list)): ?>
            <div class="empty-state">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
                </svg>
                <p>No alumni records found.</p>
                <button class="btn-add" onclick="openModal('add-modal')">+ Add Alumni</button>
            </div>
            <?php else: ?>
            <div class="table-scroll">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>#</th><th>Name</th><th>Student No.</th>
                        <th>Course</th><th>Batch</th><th>Status</th><th>Employment</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($alumni_list as $i => $al): ?>
                    <tr>
                        <td class="text-muted"><?= $offset + $i + 1 ?></td>
                        <td>
                            <div class="flex-ai-c gap-8">
                                <div class="t-avatar"><?= avatarHtml($al['profile_photo'] ?? null, strtoupper(substr($al['first_name'],0,1))) ?></div>
                                <div>
                                    <div class="t-name"><?= htmlspecialchars(trim($al['first_name'].' '.($al['middle_name']?$al['middle_name'].' ':'').$al['last_name'])) ?></div>
                                    <div class="email-small"><?= htmlspecialchars($al['email']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td><code><?= htmlspecialchars($al['student_number']) ?></code></td>
                        <td><span class="chip chip-blue"><?= htmlspecialchars($al['course_code']) ?></span></td>
                        <td><?= $al['batch_year'] ?></td>
                        <td>
                            <?php
                            $statusChip = match($al['status']) {
                                'active'   => 'chip-green',
                                'pending'  => 'chip-amber',
                                default    => 'chip-gray',
                            };
                            ?>
                            <span class="chip <?= $statusChip ?>"><?= ucfirst($al['status']) ?></span>
                        </td>
                        <td><?php if ($al['is_employed']): ?><span class="chip chip-green">Employed</span><?php if (!empty($al['is_studying'])): ?> <span class="chip chip-blue">Studying</span><?php endif; ?><?php elseif (!empty($al['is_studying'])): ?><span class="chip chip-blue">Studying</span><?php else: ?><span class="chip chip-amber">Unemployed</span><?php endif; ?></td>
                        <td>
                            <div style="display:flex;gap:6px;">
                                <?php if ($al['status'] === 'pending'): ?>
                                <form method="POST" data-title="Approve this registration?" data-confirm="A welcome email will be sent to this alumnus and they can log in right away." data-ok="Approve" data-type="success" style="display:inline;">
            <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="approve">
                                    <input type="hidden" name="alumni_id" value="<?= $al['id'] ?>">
                                    <button type="submit" class="btn-primary btn-sm btn-icon" title="Approve" style="background:var(--green,#2e7d32);">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                    </button>
                                </form>
                                <form method="POST" data-title="Reject this registration?" data-confirm="This registration will be permanently deleted. The person can register again." data-ok="Reject" data-type="danger" style="display:inline;">
            <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="reject">
                                    <input type="hidden" name="alumni_id" value="<?= $al['id'] ?>">
                                    <button type="submit" class="btn-danger btn-sm btn-icon" title="Reject">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                    </button>
                                </form>
                                <?php else: ?>
                                <button class="btn-primary btn-sm btn-icon" onclick="openEdit(<?= htmlspecialchars(json_encode($al)) ?>)" title="Edit">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                </button>
                                <a href="qr_manager.php?alumni_id=<?= $al['id'] ?>" class="btn-secondary btn-sm btn-icon" title="QR Code">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <span class="page-info"><?= $total ?> records · Page <?= $page ?> of <?= $total_pages ?></span>
                <?php if ($page > 1): ?>
                <a href="?page=<?= $page-1 ?>&search=<?= urlencode($search) ?>&level=<?= urlencode($filter_level) ?>&course=<?= $filter_course ?>&batch=<?= $filter_batch ?>&status=<?= urlencode($filter_status) ?>" class="page-btn">‹</a>
                <?php endif; ?>
                <?php for ($p = max(1,$page-2); $p <= min($total_pages,$page+2); $p++): ?>
                <a href="?page=<?= $p ?>&search=<?= urlencode($search) ?>&level=<?= urlencode($filter_level) ?>&course=<?= $filter_course ?>&batch=<?= $filter_batch ?>&status=<?= urlencode($filter_status) ?>"
                   class="page-btn <?= $p==$page?'active':'' ?>"><?= $p ?></a>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                <a href="?page=<?= $page+1 ?>&search=<?= urlencode($search) ?>&level=<?= urlencode($filter_level) ?>&course=<?= $filter_course ?>&batch=<?= $filter_batch ?>&status=<?= urlencode($filter_status) ?>" class="page-btn">›</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php ob_start(); ?>
<!-- ADD MODAL -->
<div class="modal-backdrop" id="add-modal">
    <div class="modal">
        <div class="modal-head"><h3>Add New Alumni</h3><button class="modal-close" onclick="closeModal('add-modal')">✕</button></div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group"><label class="form-label">First Name *</label><input class="input-field" type="text" name="first_name" required></div>
                    <div class="form-group"><label class="form-label">Middle Name</label><input class="input-field" type="text" name="middle_name" placeholder="Optional"></div>
                    <div class="form-group"><label class="form-label">Last Name *</label><input class="input-field" type="text" name="last_name" required></div>
                </div>
                <div class="form-group"><label class="form-label">Student Number *</label><input class="input-field" type="text" name="student_number" placeholder="e.g. 2020-00123" required></div>
                <div class="form-group"><label class="form-label">Email Address *</label><input class="input-field" type="email" name="email" required></div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Course *</label>
                        <select class="select-field" name="course_id" required>
                            <option value="">Select Course</option>
                            <?php foreach ($courses as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['code'].' — '.$c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label class="form-label">Batch Year *</label>
                        <select class="select-field" name="batch_year" required>
                            <option value="">Select Year</option>
                            <?php foreach (range(date('Y'),1990) as $y): ?>
                            <option value="<?= $y ?>"><?= $y ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('add-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Save Alumni</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT MODAL -->
<div class="modal-backdrop" id="edit-modal">
    <div class="modal">
        <div class="modal-head"><h3>Edit Alumni Record</h3><button class="modal-close" onclick="closeModal('edit-modal')">✕</button></div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="alumni_id" id="edit-id">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group"><label class="form-label">First Name *</label><input class="input-field" type="text" name="first_name" id="edit-fname" required></div>
                    <div class="form-group"><label class="form-label">Middle Name</label><input class="input-field" type="text" name="middle_name" id="edit-mname"></div>
                    <div class="form-group"><label class="form-label">Last Name *</label><input class="input-field" type="text" name="last_name" id="edit-lname" required></div>
                </div>
                <div class="form-group"><label class="form-label">Student Number *</label><input class="input-field" type="text" name="student_number" id="edit-sn" required></div>
                <div class="form-group"><label class="form-label">Email Address *</label><input class="input-field" type="email" name="email" id="edit-email" required></div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Course *</label>
                        <select class="select-field" name="course_id" id="edit-course" required>
                            <?php foreach ($courses as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['code'].' — '.$c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label class="form-label">Batch Year *</label>
                        <select class="select-field" name="batch_year" id="edit-batch" required>
                            <?php foreach (range(date('Y'),1990) as $y): ?>
                            <option value="<?= $y ?>"><?= $y ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group"><label class="form-label">Status</label>
                    <select class="select-field" name="status" id="edit-status">
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                    <small class="form-help" style="display:block;margin-top:6px;color:var(--text-light);font-size:11px;">
                        Pending and Rejected are set automatically by the registration approval process — use the Approve/Reject buttons on a pending row instead.
                    </small>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('edit-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Update Alumni</button>
            </div>
        </form>
    </div>
</div>

<!-- UPLOAD MODAL -->
<div class="modal-backdrop" id="upload-modal">
    <div class="modal">
        <div class="modal-head"><h3>Upload Alumni from CSV</h3><button class="modal-close" onclick="closeModal('upload-modal')">✕</button></div>
        <form method="POST" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">Select CSV File *</label>
                    <input class="input-field" type="file" name="excel_file" accept=".csv" required>
                    <small class="form-help" style="display:block;margin-top:8px;line-height:1.6;color:#64748b">
                        Upload a CSV file exported from Excel with columns:<br>
                        <strong>Student Number, First Name, Last Name, Email, Course Code</strong> or Course Name, Batch Year (optional)<br><br>
                        Example row:<br>
                        <code style="background:#f1f5f9;padding:4px 8px;border-radius:4px;font-size:12px">2020-00123,John,Doe,john.doe@email.com,BSIT,2020</code><br><br>
                        ✅ The system accepts most CSV header formats and also works without a header row. You will confirm which column is which before anything is imported.
                    </small>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('upload-modal')">Cancel</button>
                <button type="submit" class="btn-primary">⬆ Upload & Review</button>
            </div>
        </form>
    </div>
</div>

<?php if ($mapping_view): ?>
<!-- CONFIRM COLUMN MAPPING (nothing is imported until the admin clicks Confirm) -->
<div class="modal-backdrop show" id="map-modal">
    <div class="modal" style="max-width:980px;width:96%;max-height:92vh;overflow:auto;">
        <div class="modal-head"><h3>Confirm column mapping — <?= htmlspecialchars($mapping_view['name']) ?></h3></div>
        <form method="POST">
            <?= csrf_field() ?>
            <div class="modal-body">
                <?php if ($mapping_view['notice']): ?>
                <div class="alert alert-error" style="margin-bottom:12px;"><?= htmlspecialchars($mapping_view['notice']) ?></div>
                <?php endif; ?>
                <p style="font-size:13px;color:#64748b;margin:0 0 12px;line-height:1.6;">
                    Check which field each column of your file belongs to. Fields marked * are required.
                    Nothing is saved until you click <strong>Confirm &amp; Import</strong>.
                    Only the column names and masked examples (no real names or emails) are sent to the AI for suggestions.
                </p>
                <div style="overflow-x:auto;">
                <table class="data-table">
                    <thead><tr><th>Column in your file</th><th>Goes into</th><?php foreach ($mapping_view['rows'] as $ri => $_): ?><th>Row <?= $ri + 1 ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($mapping_view['headers'] as $ci => $hd): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($hd !== '' ? $hd : '(blank)') ?></strong></td>
                            <td>
                                <select class="select-field" name="map[<?= $ci ?>]" style="min-width:260px;">
                                    <option value="">Ignore this column</option>
                                    <?php foreach (CSV_TARGET_FIELDS as $fk => $fl): ?>
                                    <option value="<?= $fk ?>" <?= (($mapping_view['selected'][$ci] ?? '') === $fk) ? 'selected' : '' ?>><?= htmlspecialchars($fl) ?><?= in_array($fk, CSV_REQUIRED_FIELDS, true) ? ' *' : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <?php foreach ($mapping_view['rows'] as $row): ?>
                            <td style="font-size:12px;color:#475569;max-width:170px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars((string)($row[$ci] ?? '')) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <div class="modal-foot">
                <button type="submit" name="action" value="import_cancel" class="btn-secondary" formnovalidate>Cancel</button>
                <button type="submit" name="action" value="import_mapped" class="btn-primary">✔ Confirm &amp; Import</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }

function openEdit(data) {
    document.getElementById('edit-id').value     = data.id;
    document.getElementById('edit-fname').value  = data.first_name;
    document.getElementById('edit-mname').value  = data.middle_name || '';
    document.getElementById('edit-lname').value  = data.last_name;
    document.getElementById('edit-sn').value     = data.student_number;
    document.getElementById('edit-email').value  = data.email;
    document.getElementById('edit-course').value = data.course_id;
    document.getElementById('edit-batch').value  = data.batch_year;
    document.getElementById('edit-status').value = data.status;
    openModal('edit-modal');
}

document.querySelectorAll('.modal-backdrop').forEach(el => {
    el.addEventListener('click', e => { if (e.target === el) el.classList.remove('show'); });
});

</script>
<script>
// The Course list follows the Level choice: Senior High shows only strands, College shows only college courses.
(function () {
    var lvl = document.querySelector('select[name="level"]'), crs = document.querySelector('select[name="course"]');
    if (!lvl || !crs) return;
    var all = Array.prototype.map.call(crs.options, function (o) { return {v: o.value, t: o.text.trim(), l: o.getAttribute('data-level') || ''}; });
    function render() {
        var cur = crs.value, lv = lvl.value;
        crs.innerHTML = '';
        all.forEach(function (o) { if (!o.v || !lv || o.l === lv) crs.add(new Option(o.t, o.v)); });
        crs.value = Array.prototype.some.call(crs.options, function (x) { return x.value === cur; }) ? cur : '';
    }
    lvl.addEventListener('change', render);
    render();
})();

</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
