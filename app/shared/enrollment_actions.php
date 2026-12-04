<?php
// ============================================================
//  ENROLLMENT_ACTIONS.PHP  (shared/)
//  AJAX handler for all enrollment module operations.
// ============================================================
ob_start(); // buffer any stray PHP warnings so they don't corrupt JSON
session_start();
require_once __DIR__ . '/db.php';
ob_clean(); // discard any warnings output by db.php
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']); exit;
}

$action  = $_POST['action'] ?? $_GET['action'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$is_admin = in_array($_SESSION['role'] ?? '', ['admin', 'staff']);

function respond(bool $ok, string $msg, array $extra = []): void {
    ob_clean(); // discard any PHP warnings before outputting JSON
    header('Content-Type: application/json');
    echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $extra)); exit;
}

switch ($action) {

// ── PRE-REGISTRATION ─────────────────────────────────────────
case 'pre_register': {
    $first_name     = trim($_POST['first_name']          ?? '');
    $last_name      = trim($_POST['last_name']           ?? '');
    $email          = trim($_POST['email']               ?? '');
    $phone          = trim($_POST['phone']               ?? '');
    $birthday       = trim($_POST['birthday']            ?? '');
    $course         = trim($_POST['course']              ?? '');
    $year_level     = trim($_POST['year_level']          ?? '');
    $prev_school    = trim($_POST['prev_school']         ?? '');
    $applicant_type = trim($_POST['applicant_type']      ?? '');
    $transfer_yr    = trim($_POST['transfer_year_level'] ?? '');

    // Validate applicant_type
    $valid_types = ['College', 'Senior High'];
    if (!$applicant_type || !in_array($applicant_type, $valid_types))
        respond(false, 'Please select an applicant type.');

    if (!$first_name||!$last_name||!$email||!$phone||!$birthday||!$course)
        respond(false, 'All required fields must be filled.');

    // For transferees, transfer_year_level is required
    if ($applicant_type === 'Transferee' && !$transfer_yr)
        respond(false, 'Please specify the year level you are transferring into.');

    // For College, lock year_level to 1st Year
    if ($applicant_type === 'College') $year_level = '1st Year';

    // Ensure new columns exist (safe no-op)
    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS applicant_type ENUM('College','Senior High') DEFAULT NULL");
    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS transfer_year_level VARCHAR(50) DEFAULT NULL");

    // Check for existing pending application
    $chk = $conn->prepare('SELECT id FROM pre_registrations WHERE user_id=? AND status IN ("Pending","Processing","Approved") LIMIT 1');
    $chk->bind_param('i', $user_id); $chk->execute();
    if ($chk->get_result()->num_rows > 0) respond(false, 'You already have a pending or approved application.');
    $chk->close();

    $stmt = $conn->prepare(
        'INSERT INTO pre_registrations
            (user_id, first_name, last_name, email, phone, birthday, course, year_level,
             prev_school, applicant_type, transfer_year_level)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)'
    );
    $stmt->bind_param('issssssssss',
        $user_id, $first_name, $last_name, $email, $phone, $birthday,
        $course, $year_level, $prev_school, $applicant_type, $transfer_yr
    );
    if ($stmt->execute()) respond(true, 'Pre-registration submitted successfully.', ['id' => $conn->insert_id]);
    respond(false, 'Submission failed: ' . $conn->error);
}

// ── GET OWN PRE-REG STATUS ────────────────────────────────────
case 'get_my_prereg': {
    $stmt = $conn->prepare('SELECT * FROM pre_registrations WHERE user_id=? ORDER BY submitted_at DESC LIMIT 1');
    $stmt->bind_param('i', $user_id); $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    respond(true, 'OK', ['data' => $row]);
}

// ── CHECK EMAIL CONFLICT (admin) ──────────────────────────────
// Returns whether the applicant's email is already tied to another student account
// that has a different active application, so the admin can be informed before approving.
case 'check_email_conflict': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);

    $pr = $conn->prepare('SELECT email, user_id FROM pre_registrations WHERE id=? LIMIT 1');
    $pr->bind_param('i', $pre_reg_id); $pr->execute();
    $applicant = $pr->get_result()->fetch_assoc(); $pr->close();
    if (!$applicant) respond(false, 'Application not found.');

    // If already linked to a portal account, no conflict possible
    if (!empty($applicant['user_id'])) {
        respond(true, 'OK', ['conflict' => false]);
    }

    $email = $applicant['email'];
    $ec = $conn->prepare('SELECT id, role FROM users WHERE email=? LIMIT 1');
    $ec->bind_param('s', $email); $ec->execute();
    $eu = $ec->get_result()->fetch_assoc(); $ec->close();

    if (!$eu) respond(true, 'OK', ['conflict' => false]);

    if ($eu['role'] === 'admin') {
        respond(true, 'OK', [
            'conflict' => true,
            'type'     => 'admin_email',
            'message'  => "This email belongs to an admin account. A new student account will be created with a prefixed email (stu{$pre_reg_id}.{$email}).",
        ]);
    }

    // Student account exists — check if it owns another approved application
    $existing_uid = (int)$eu['id'];
    $conflict = $conn->prepare(
        'SELECT id FROM pre_registrations WHERE user_id=? AND id != ? AND status IN ("Approved","Enrolled") LIMIT 1'
    );
    $conflict->bind_param('ii', $existing_uid, $pre_reg_id);
    $conflict->execute();
    $conflict_row = $conflict->get_result()->fetch_assoc();
    $conflict->close();

    if ($conflict_row) {
        respond(true, 'OK', [
            'conflict' => true,
            'type'     => 'different_student',
            'message'  => "The email \"{$email}\" is already used by a different student with an active application. A separate student account will be created automatically.",
        ]);
    }

    respond(true, 'OK', ['conflict' => false]);
}

// ── CHECK NAME CONFLICT (admin) ───────────────────────────────
// Finds already-approved or enrolled applications with the same
// first + last name as the given applicant (different pre_reg_id).
// Covers same name in a different course as well.
case 'check_name_conflict': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);

    $pr = $conn->prepare('SELECT first_name, last_name FROM pre_registrations WHERE id=? LIMIT 1');
    $pr->bind_param('i', $pre_reg_id); $pr->execute();
    $applicant = $pr->get_result()->fetch_assoc(); $pr->close();
    if (!$applicant) respond(false, 'Application not found.');

    $first = trim($applicant['first_name']);
    $last  = trim($applicant['last_name']);

    // Find any other approved/enrolled application with the same full name
    $dup = $conn->prepare(
        'SELECT first_name, last_name, course, status, ref_number
         FROM pre_registrations
         WHERE id != ?
           AND status IN ("Approved","Enrolled")
           AND LOWER(TRIM(first_name)) = LOWER(?)
           AND LOWER(TRIM(last_name))  = LOWER(?)
         ORDER BY submitted_at DESC'
    );
    $dup->bind_param('iss', $pre_reg_id, $first, $last);
    $dup->execute();
    $rows = $dup->get_result()->fetch_all(MYSQLI_ASSOC);
    $dup->close();

    if (empty($rows)) {
        respond(true, 'OK', ['conflict' => false]);
    }

    // Return every match so the admin can see course + status
    $matches = array_map(fn($r) => [
        'name'    => $r['first_name'] . ' ' . $r['last_name'],
        'course'  => $r['course'],
        'status'  => $r['status'],
        'ref'     => $r['ref_number'] ?? '—',
    ], $rows);

    respond(true, 'OK', ['conflict' => true, 'matches' => $matches]);
}


case 'validate_application': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);
    $status     = $_POST['status'] ?? '';
    $remarks    = trim($_POST['remarks'] ?? '');
    if (!in_array($status, ['Approved','Rejected'])) respond(false, 'Invalid status.');

    // Fetch applicant first (needed for both rejection log and approval flow)
    $pr = $conn->prepare('SELECT * FROM pre_registrations WHERE id=? LIMIT 1');
    $pr->bind_param('i', $pre_reg_id); $pr->execute();
    $applicant = $pr->get_result()->fetch_assoc(); $pr->close();
    if (!$applicant) respond(false, 'Applicant not found.');

    $first  = $applicant['first_name'];
    $last   = $applicant['last_name'];
    $email  = $applicant['email'];
    $course = $applicant['course'];

    if ($status === 'Rejected') {
        $stmt = $conn->prepare('UPDATE pre_registrations SET status=?, remarks=? WHERE id=?');
        $stmt->bind_param('ssi', $status, $remarks, $pre_reg_id);
        $stmt->execute(); $stmt->close();
        log_action($conn, 'application_rejected',
            "Application rejected. Remarks: " . ($remarks ?: 'none'),
            'pre_registration', $pre_reg_id, "$first $last"
        );
        respond(true, 'Application Rejected.');
    }

    // ── APPROVED path ─────────────────────────────────────────
    // Account was already created at submission time (submit.php).
    // Set status=Approved so the student proceeds to Grade Assignment next.

    // Ensure ENUM includes all statuses
    @$conn->query("ALTER TABLE pre_registrations MODIFY COLUMN status ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending'");

    $approved_status = 'Approved';
    $upd = $conn->prepare('UPDATE pre_registrations SET status=?, remarks=?, validated_by=? WHERE id=?');
    if (!$upd) {
        @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS validated_by INT UNSIGNED NULL DEFAULT NULL");
        $upd = $conn->prepare('UPDATE pre_registrations SET status=?, remarks=?, validated_by=? WHERE id=?');
    }
    $upd->bind_param('ssii', $approved_status, $remarks, $user_id, $pre_reg_id);
    if (!$upd->execute()) respond(false, $conn->error);
    $upd->close();

    // Update enrollments row (record who validated and when)
    $enr_upd = $conn->prepare('UPDATE enrollments SET validated_by=?, validated_at=NOW() WHERE pre_reg_id=?');
    $enr_upd->bind_param('ii', $user_id, $pre_reg_id);
    $enr_upd->execute(); $enr_upd->close();

    // ── Retrieve existing credentials from users table ────────
    $linked_uid = (int)($applicant['user_id'] ?? 0);
    $username   = '';
    if ($linked_uid > 0) {
        $uc = $conn->prepare('SELECT username FROM users WHERE id=? LIMIT 1');
        $uc->bind_param('i', $linked_uid); $uc->execute();
        $ur = $uc->get_result()->fetch_assoc(); $uc->close();
        $username = $ur['username'] ?? '';
    }
    // Rebuild temp password (deterministic — same formula as submit.php)
    $last_clean = preg_replace('/[^A-Za-z]/', '', $last);
    $last2      = strtoupper(substr($last_clean, -2, 2));
    $temp_pass  = '#' . $last2 . '8080';

    require_once __DIR__ . '/mailer.php';

    // ── Resolve APP_URL ───────────────────────────────────────
    $_app_url = '';
    $_env_file = __DIR__ . '/../.env';
    if (file_exists($_env_file)) {
        foreach (file($_env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $_ln) {
            $_ln = trim($_ln);
            if ($_ln === '' || $_ln[0] === '#') continue;
            if (str_starts_with($_ln, 'APP_URL=')) { $_app_url = trim(substr($_ln, 8)); break; }
        }
    }
    if (!$_app_url) {
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) $proto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $app_root = dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/shared/enrollment_actions.php'));
        $app_root = ($app_root === '/' || $app_root === '\\') ? '' : $app_root;
        $_app_url = "$proto://$host$app_root";
    }

    $sc = preg_replace('/Bachelor of Science in /i', 'BS ', $course);
    $cred_block = $username
        ? "<p style='color:#333;font-size:14px;line-height:1.7;'>
             <strong>Username:</strong> <code style='background:#f3f4f6;padding:2px 6px;border-radius:4px;'>$username</code><br>
             <strong>Temporary Password:</strong> <code style='background:#f3f4f6;padding:2px 6px;border-radius:4px;'>$temp_pass</code>
           </p>
           <p style='color:#333;font-size:14px;line-height:1.7;'>If you have already changed your password, use that to log in.</p>"
        : '';

    $body = email_template(
        'Your Application Has Been Validated!',
        "<p style='color:#333;font-size:14px;line-height:1.7;'>Dear <strong>$first $last</strong>,</p>
         <p style='color:#333;font-size:14px;line-height:1.7;'>
           Great news! Your enrollment application for <strong>$sc</strong> has been
           <strong style='color:#16a34a;'>validated and approved</strong> by the registrar.
         </p>
         <p style='color:#333;font-size:14px;line-height:1.7;'>
           Your application is now being processed for grade assignment and section placement.
           Your official Student ID will be issued once the process is complete.
         </p>
         $cred_block",
        rtrim($_app_url, '/') . '/student_dashboard/enrollment.php', 'View My Enrollment →'
    );

    $email_sent  = false;
    $email_error = '';
    try {
        send_email($email, 'Your BCP Application Has Been Validated', $body);
        $email_sent = true;
    } catch (Throwable $e) {
        $email_error = $e->getMessage();
        error_log('[BCP Mailer] Failed to send validation email to ' . $email . ': ' . $email_error);
    }

    log_action($conn, 'application_validated',
        "Application validated — status set to Approved. Email sent: " . ($email_sent ? 'yes' : 'no'),
        'pre_registration', $pre_reg_id, "$first $last"
    );
    respond(true, 'Application Validated.', [
        'username'     => $username,
        'temp_pass'    => $temp_pass,
        'student_name' => "$first $last",
        'email_sent'   => $email_sent,
        'email_to'     => $email,
        'email_error'  => $email_error,
    ]);

    // ── Fetch ID and section for the enrollment-complete email ─
    $enr_info = $conn->query("SELECT id_number, section, year_level FROM enrollments WHERE pre_reg_id=$pre_reg_id LIMIT 1");
    $enr_row  = $enr_info ? $enr_info->fetch_assoc() : [];
    $id_number  = $enr_row['id_number']  ?? '—';
    $section    = $enr_row['section']    ?? '—';
    $year_level = $enr_row['year_level'] ?? $applicant['year_level'] ?? '—';

    require_once __DIR__ . '/mailer.php';

    // ── Resolve APP_URL ───────────────────────────────────────
    $_app_url = '';
    $_env_file = __DIR__ . '/../.env';
    if (file_exists($_env_file)) {
        foreach (file($_env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $_ln) {
            $_ln = trim($_ln);
            if ($_ln === '' || $_ln[0] === '#') continue;
            if (str_starts_with($_ln, 'APP_URL=')) { $_app_url = trim(substr($_ln, 8)); break; }
        }
    }
    if (!$_app_url) {
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) $proto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $app_root = dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/shared/enrollment_actions.php'));
        $app_root = ($app_root === '/' || $app_root === '\\') ? '' : $app_root;
        $_app_url = "$proto://$host$app_root";
    }

    $sc   = preg_replace('/Bachelor of Science in /i', 'BS ', $course);
    $cred_block = $username
        ? "<p style='color:#333;font-size:14px;line-height:1.7;'>
             <strong>Username:</strong> <code style='background:#f3f4f6;padding:2px 6px;border-radius:4px;'>$username</code><br>
             <strong>Temporary Password:</strong> <code style='background:#f3f4f6;padding:2px 6px;border-radius:4px;'>$temp_pass</code>
           </p>
           <p style='color:#333;font-size:14px;line-height:1.7;'>If you have already changed your password, use that password to log in.</p>"
        : '';

    $body = email_template(
        'You Are Now Enrolled at BCP!',
        "<p style='color:#333;font-size:14px;line-height:1.7;'>Dear <strong>$first $last</strong>,</p>
         <p style='color:#333;font-size:14px;line-height:1.7;'>
           Congratulations! Your enrollment for <strong>$sc</strong> has been
           <strong style='color:#16a34a;'>fully approved</strong>.
         </p>
         <table style='font-size:14px;border-collapse:collapse;margin:16px 0;'>
           <tr><td style='padding:4px 12px 4px 0;color:#888;'>Student ID:</td><td><strong>$id_number</strong></td></tr>
           <tr><td style='padding:4px 12px 4px 0;color:#888;'>Year Level:</td><td>$year_level</td></tr>
           <tr><td style='padding:4px 12px 4px 0;color:#888;'>Section:</td><td>$section</td></tr>
         </table>
         $cred_block",
        rtrim($_app_url, '/') . '/auth/signin.php', 'Sign In to Student Portal →'
    );

    $email_sent  = false;
    $email_error = '';
    try {
        send_email($email, 'Your BCP Enrollment is Complete', $body);
        $email_sent = true;
    } catch (Throwable $e) {
        $email_error = $e->getMessage();
        error_log('[BCP Mailer] Failed to send enrollment email to ' . $email . ': ' . $email_error);
    }

    log_action($conn, 'application_approved',
        "Enrollment validated. Student ID: $id_number. Section: $section. Email sent: " . ($email_sent ? 'yes' : 'no'),
        'pre_registration', $pre_reg_id, "$first $last"
    );
    respond(true, 'Application Approved.', [
        'username'     => $username,
        'temp_pass'    => $temp_pass,
        'student_name' => "$first $last",
        'id_number'    => $id_number,
        'section'      => $section,
        'year_level'   => $year_level,
        'email_sent'   => $email_sent,
        'email_to'     => $email,
        'email_error'  => $email_error,
    ]);
}

case 'generate_id': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);
    $course     = trim($_POST['course']      ?? '');
    $year_level = trim($_POST['year_level']  ?? '');
    $reuse_id   = trim($_POST['reuse_id']    ?? ''); // non-empty = reuse existing ID

    if (!$pre_reg_id) respond(false, 'pre_reg_id is required.');

    // ── Gate checks ──────────────────────────────────────────
    // 1. Not already enrolled
    $chk = $conn->prepare('SELECT id FROM enrollments WHERE pre_reg_id=? LIMIT 1');
    $chk->bind_param('i', $pre_reg_id); $chk->execute();
    if ($chk->get_result()->num_rows > 0) respond(false, 'Already enrolled.');
    $chk->close();

    // 2. Fetch pre_reg — must be Approved
    $pr = $conn->prepare('SELECT * FROM pre_registrations WHERE id=? LIMIT 1');
    $pr->bind_param('i', $pre_reg_id); $pr->execute();
    $pre_reg = $pr->get_result()->fetch_assoc(); $pr->close();
    if (!$pre_reg) respond(false, 'Application not found.');
    if (!in_array($pre_reg['status'] ?? '', ['Approved'])) respond(false, 'Application must be validated (Approved status) before generating an ID.');

    // Resolve final year level and course
    $final_year   = $pre_reg['confirmed_year_level'] ?: ($year_level ?: $pre_reg['year_level']);
    $final_course = $course ?: $pre_reg['course'];

    // ── Determine ID number to use ───────────────────────────
    if ($reuse_id) {
        // Admin chose to reuse a previous ID (returnee path)
        // Validate the ID actually exists in enrollments
        $esc_reuse = $conn->real_escape_string($reuse_id);
        $id_check = $conn->query("SELECT id_number FROM enrollments WHERE id_number='$esc_reuse' LIMIT 1");
        if (!$id_check || $id_check->num_rows === 0) {
            respond(false, 'The specified old ID number was not found: ' . $reuse_id);
        }
        $id_num = $reuse_id;
    } else {
        // Generate a fresh ID: BCP-YY-XXXXX
        $year   = date('y');
        $count  = $conn->query("SELECT COUNT(*)+1 AS n FROM enrollments")->fetch_assoc()['n'];
        $id_num = 'BCP-' . $year . '-' . str_pad($count, 5, '0', STR_PAD_LEFT);
    }

    // Section starts as TBA — filled in by Section Assignment (Step 7)
    $tba = 'TBA';
    $stmt = $conn->prepare(
        'INSERT INTO enrollments (pre_reg_id, id_number, course, year_level, section, validated_by, validated_at)
         VALUES (?,?,?,?,?,?,NOW())'
    );
    $stmt->bind_param('issssi', $pre_reg_id, $id_num, $final_course, $final_year, $tba, $user_id);
    if ($stmt->execute()) {
        $stmt->close();

        // Update pre_registration status to Enrolled
        $enrolled_status = 'Enrolled';
        $upd = $conn->prepare('UPDATE pre_registrations SET status=? WHERE id=?');
        $upd->bind_param('si', $enrolled_status, $pre_reg_id);
        $upd->execute();
        $upd->close();

        // Sync students year_level; leave section as-is (still TBA until Step 7)
        $sync = $conn->prepare('UPDATE students SET year_level=? WHERE pre_reg_id=?');
        $sync->bind_param('si', $final_year, $pre_reg_id);
        $sync->execute();
        $sync->close();

        // ── Ensure students row exists (created here if not from validation) ─
        $dup_chk = $conn->prepare("SELECT id FROM students WHERE pre_reg_id=? LIMIT 1");
        $dup_chk->bind_param('i', $pre_reg_id); $dup_chk->execute();
        if ($dup_chk->get_result()->num_rows === 0) {
            $dup_chk->close();
            $phone_s   = $pre_reg['phone']    ?? '';
            $birthday_s = $pre_reg['birthday'] ?? '2000-01-01';
            $s_ins = $conn->prepare(
                "INSERT INTO students (pre_reg_id, first_name, last_name, birthday, course, year_level, section, phone, status)
                 VALUES (?, ?, ?, ?, ?, ?, 'TBA', ?, 'Active')"
            );
            $s_ins->bind_param('issssss',
                $pre_reg_id,
                $pre_reg['first_name'], $pre_reg['last_name'],
                $birthday_s, $final_course, $final_year, $phone_s
            );
            $s_ins->execute();
            $s_ins->close();
        } else {
            $dup_chk->close();
            $sync2 = $conn->prepare('UPDATE students SET year_level=? WHERE pre_reg_id=?');
            $sync2->bind_param('si', $final_year, $pre_reg_id);
            $sync2->execute();
            $sync2->close();
        }

        // ── Auto-send to external system ──────────────────────────────
        // Fires at ID generation time — section may still be TBA but the
        // student record is now official. Failure does not block the response.
        $send_script = __DIR__ . '/../../api/send_students.php';
        if (file_exists($send_script)) {
            require_once $send_script;
            $send_result = send_student_to_external((int)$pre_reg_id, $conn);
            if (!$send_result['success']) {
                error_log('[BCP API] send_student_to_external failed for pre_reg_id=' . $pre_reg_id . ': ' . ($send_result['error'] ?? 'unknown'));
            }
        }

        log_action($conn, 'id_generated',
            "Student ID $id_num generated. Course: $final_course, Year: $final_year.",
            'enrollment', $pre_reg_id,
            trim($pre_reg['first_name'] . ' ' . $pre_reg['last_name'])
        );
        respond(true, 'ID generated.', ['id_number' => $id_num]);
    }
    $stmt->close();
    respond(false, $conn->error);
}

// ── ASSIGN SECTION (admin) ────────────────────────────────────
// Step 7: Student already has an enrollment row (ID generated at Step 6).
// Update enrollments.section and sync students.section.
case 'assign_section': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $enrollment_id = (int)($_POST['enrollment_id'] ?? 0);
    $section_code  = trim($_POST['section_code']   ?? '');
    if (!$section_code) respond(false, 'Section code is required.');

    // enrollment_id is the enrollments.id (student has ID from Step 6)
    $chk_enr = $conn->prepare('SELECT id, pre_reg_id FROM enrollments WHERE id=? LIMIT 1');
    $chk_enr->bind_param('i', $enrollment_id);
    $chk_enr->execute();
    $enr_row = $chk_enr->get_result()->fetch_assoc();
    $chk_enr->close();
    if (!$enr_row) respond(false, 'Enrollment record not found. ID must be generated first.');

    $pre_reg_id = (int)$enr_row['pre_reg_id'];

    // Get section and check capacity
    $sec = $conn->query(
        "SELECT * FROM sections WHERE section_code='" .
        $conn->real_escape_string($section_code) . "' LIMIT 1"
    )->fetch_assoc();
    if (!$sec) respond(false, 'Section not found.');

    // Count students in this section from enrollments (source of truth after Step 6)
    $actual = (int)$conn->query(
        "SELECT COUNT(*) c FROM enrollments WHERE section='" .
        $conn->real_escape_string($section_code) . "'"
    )->fetch_assoc()['c'];

    if ($actual >= $sec['max_capacity']) {
        respond(false, 'Section is full. Student remains in waiting list.');
    }

    // Assign section in enrollments row (now exists from ID generation)
    $upd_enr = $conn->prepare('UPDATE enrollments SET section=? WHERE id=?');
    $upd_enr->bind_param('si', $section_code, $enrollment_id);
    if (!$upd_enr->execute()) respond(false, $conn->error);
    $upd_enr->close();

    // Sync students.section
    $sync = $conn->prepare('UPDATE students SET section=? WHERE pre_reg_id=?');
    $sync->bind_param('si', $section_code, $pre_reg_id);
    $sync->execute();
    $sync->close();

    // Sync sections.current_count
    $conn->query(
        "UPDATE sections SET current_count=(
            SELECT COUNT(*) FROM enrollments WHERE section='" .
            $conn->real_escape_string($section_code) . "'
        ) WHERE section_code='" . $conn->real_escape_string($section_code) . "'"
    );

    // Mark student as Promoted in waiting list
    $promoted = 'Promoted';
    $upd_wl = $conn->prepare(
        "UPDATE waiting_list SET status=? WHERE pre_reg_id=? AND status='Waiting'"
    );
    $upd_wl->bind_param('si', $promoted, $pre_reg_id);
    $upd_wl->execute();
    $upd_wl->close();

    log_action($conn, 'section_assigned',
        "Section $section_code assigned.",
        'enrollment', $pre_reg_id,
        (function() use ($conn, $pre_reg_id) {
            $r = $conn->query("SELECT CONCAT(first_name,' ',last_name) n FROM pre_registrations WHERE id=$pre_reg_id LIMIT 1");
            return $r ? ($r->fetch_assoc()['n'] ?? '') : '';
        })()
    );
    respond(true, "Section $section_code assigned.");
}

// ── ASSIGN GRADE LEVEL (admin) ────────────────────────────────
// Works on pre_registrations directly — no enrollment row required yet.
case 'assign_grade': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);
    $year_level = trim($_POST['year_level']   ?? '');
    if (!$pre_reg_id) respond(false, 'pre_reg_id is required.');
    if (!$year_level) respond(false, 'Year level is required.');

    // ── Gate: student must be Cleared in cross-enrollment ──────
    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS cross_status ENUM('Unchecked','Flagged','Cleared') NOT NULL DEFAULT 'Unchecked'");
    @$conn->query("ALTER TABLE pre_registrations MODIFY COLUMN status ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending'");
    $gate = $conn->prepare('SELECT cross_status, status FROM pre_registrations WHERE id=? LIMIT 1');
    $gate->bind_param('i', $pre_reg_id);
    $gate->execute();
    $gate_row = $gate->get_result()->fetch_assoc();
    $gate->close();
    if (!$gate_row) respond(false, 'Application not found.');
    if ($gate_row['cross_status'] !== 'Cleared') {
        respond(false, 'Student must be cleared in Cross Enrollment before grade assignment. Current status: ' . $gate_row['cross_status']);
    }
    if (!in_array($gate_row['status'] ?? '', ['Enrolled'])) {
        respond(false, 'Student must have an ID generated before grade assignment.');
    }

    // Ensure columns exist (idempotent)
    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS grade_confirmed TINYINT(1) NOT NULL DEFAULT 0");
    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS confirmed_year_level VARCHAR(50) DEFAULT NULL");

    // Confirm grade level on pre_registrations
    $stmt = $conn->prepare(
        'UPDATE pre_registrations SET grade_confirmed=1, confirmed_year_level=? WHERE id=?'
    );
    $stmt->bind_param('si', $year_level, $pre_reg_id);
    if (!$stmt->execute()) respond(false, $conn->error);
    $stmt->close();

    // Also sync students table year_level
    $sync = $conn->prepare('UPDATE students SET year_level=? WHERE pre_reg_id=?');
    $sync->bind_param('si', $year_level, $pre_reg_id);
    $sync->execute();
    $sync->close();

    // ── Add to waiting list (or update if already there) ─────
    // Fetch course for the waiting_list row
    @$conn->query("CREATE TABLE IF NOT EXISTS waiting_list (
        id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        pre_reg_id     INT UNSIGNED NOT NULL,
        course         VARCHAR(200) DEFAULT NULL,
        year_level     VARCHAR(50)  DEFAULT NULL,
        reason         VARCHAR(255) DEFAULT NULL,
        queue_position INT UNSIGNED DEFAULT NULL,
        status         ENUM('Waiting','Assigned','Resolved') NOT NULL DEFAULT 'Waiting',
        queued_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_pre_reg (pre_reg_id)
    )");

    $pr_row = $conn->query("SELECT course FROM pre_registrations WHERE id=$pre_reg_id LIMIT 1")->fetch_assoc();
    $pr_course = $pr_row['course'] ?? '';
    $wl_reason = 'Awaiting section assignment';

    // Count current waiting students for this course+year to set queue position
    $wl_pos_res = $conn->query(
        "SELECT COUNT(*)+1 AS pos FROM waiting_list
         WHERE status='Waiting'
           AND course='" . $conn->real_escape_string($pr_course) . "'
           AND year_level='" . $conn->real_escape_string($year_level) . "'"
    );
    $wl_pos = $wl_pos_res ? (int)$wl_pos_res->fetch_assoc()['pos'] : 1;

    // Upsert — if already in waiting list (e.g. re-confirmed), just update it
    $wl_ins = $conn->prepare(
        "INSERT INTO waiting_list (pre_reg_id, course, year_level, reason, queue_position, status)
         VALUES (?, ?, ?, ?, ?, 'Waiting')
         ON DUPLICATE KEY UPDATE
           course=VALUES(course),
           year_level=VALUES(year_level),
           reason=VALUES(reason),
           status='Waiting'"
    );
    $wl_ins->bind_param('isssi', $pre_reg_id, $pr_course, $year_level, $wl_reason, $wl_pos);
    $wl_ins->execute();
    $wl_ins->close();

    log_action($conn, 'grade_confirmed',
        "Year level confirmed as: $year_level.",
        'pre_registration', $pre_reg_id,
        (function() use ($conn, $pre_reg_id) {
            $r = $conn->query("SELECT CONCAT(first_name,' ',last_name) n FROM pre_registrations WHERE id=$pre_reg_id LIMIT 1");
            return $r ? ($r->fetch_assoc()['n'] ?? '') : '';
        })()
    );
    respond(true, 'Grade level confirmed.');
}

// ── CROSS ENROLLMENT — FLAG (admin) ──────────────────────────
// Blocks the student from Grade Assignment until cleared.
case 'flag_cross': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);
    $reason     = trim($_POST['reason']      ?? '');
    if (!$pre_reg_id) respond(false, 'pre_reg_id is required.');

    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS cross_status ENUM('Unchecked','Flagged','Cleared') NOT NULL DEFAULT 'Unchecked'");
    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS cross_flag_reason VARCHAR(255) DEFAULT NULL");

    $flagged = 'Flagged';
    $stmt = $conn->prepare('UPDATE pre_registrations SET cross_status=?, cross_flag_reason=? WHERE id=?');
    $stmt->bind_param('ssi', $flagged, $reason, $pre_reg_id);
    if ($stmt->execute()) {
        $pr_n = $conn->query("SELECT CONCAT(first_name,' ',last_name) n FROM pre_registrations WHERE id=$pre_reg_id LIMIT 1");
        $nm = $pr_n ? ($pr_n->fetch_assoc()['n'] ?? '') : '';
        log_action($conn, 'cross_enrollment_flagged',
            "Flagged for duplicate name review." . ($reason ? " Note: $reason" : ''),
            'pre_registration', $pre_reg_id, $nm
        );
        respond(true, 'Student flagged and blocked from Grade Assignment.');
    }
    respond(false, $conn->error);
}

// ── CROSS ENROLLMENT — CLEAR (admin) ─────────────────────────
// Allows the student to proceed to Grade Assignment.
case 'clear_cross': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);
    if (!$pre_reg_id) respond(false, 'pre_reg_id is required.');

    @$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS cross_status ENUM('Unchecked','Flagged','Cleared') NOT NULL DEFAULT 'Unchecked'");

    $cleared = 'Cleared';
    $stmt = $conn->prepare('UPDATE pre_registrations SET cross_status=? WHERE id=?');
    $stmt->bind_param('si', $cleared, $pre_reg_id);
    if ($stmt->execute()) {
        $stmt->close();
        $conn->query("UPDATE waiting_list SET status='Resolved' WHERE pre_reg_id=$pre_reg_id AND status='Waiting'");
        $pr_n = $conn->query("SELECT CONCAT(first_name,' ',last_name) n FROM pre_registrations WHERE id=$pre_reg_id LIMIT 1");
        $nm = $pr_n ? ($pr_n->fetch_assoc()['n'] ?? '') : '';
        log_action($conn, 'cross_enrollment_cleared',
            "Cleared — allowed to proceed to Grade Assignment.",
            'pre_registration', $pre_reg_id, $nm
        );
        respond(true, 'Student cleared — can proceed to Grade Assignment.');
    }
    respond(false, $conn->error);
}

// ── CROSS ENROLLMENT (legacy — mark cross-enrolled institution) ──
case 'cross_enroll': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $enrollment_id = (int)($_POST['enrollment_id'] ?? 0);
    $cross_from    = trim($_POST['cross_from']      ?? '');
    $stmt = $conn->prepare('UPDATE enrollments SET is_cross=1, cross_from=? WHERE id=?');
    $stmt->bind_param('si', $cross_from, $enrollment_id);
    if ($stmt->execute()) respond(true, 'Marked as cross-enrolled.');
    respond(false, $conn->error);
}

// ── PROMOTE FROM WAITING LIST (admin) ────────────────────────
case 'promote_waiting': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $waiting_id    = (int)($_POST['waiting_id']    ?? 0);
    $section_code  = trim($_POST['section_code']   ?? '');
    if (!$waiting_id || !$section_code) respond(false, 'Missing parameters.');

    // Get waiting entry
    $wl = $conn->prepare('SELECT * FROM waiting_list WHERE id=? AND status=\'Waiting\' LIMIT 1');
    $wl->bind_param('i', $waiting_id);
    $wl->execute();
    $wl_row = $wl->get_result()->fetch_assoc();
    $wl->close();
    if (!$wl_row) respond(false, 'Waiting entry not found or already processed.');

    $pre_reg_id_wl = (int)$wl_row['pre_reg_id'];

    // Gate: grade must be confirmed (check pre_registrations)
    $pr_chk = $conn->prepare('SELECT grade_confirmed FROM pre_registrations WHERE id=? LIMIT 1');
    $pr_chk->bind_param('i', $pre_reg_id_wl);
    $pr_chk->execute();
    $pr_chk_row = $pr_chk->get_result()->fetch_assoc();
    $pr_chk->close();
    if (!$pr_chk_row || !$pr_chk_row['grade_confirmed']) respond(false, 'Grade level must be confirmed first.');

    // Check section capacity
    $sec = $conn->query(
        "SELECT * FROM sections WHERE section_code='" .
        $conn->real_escape_string($section_code) . "' LIMIT 1"
    )->fetch_assoc();
    if (!$sec) respond(false, 'Section not found.');
    $actual = (int)$conn->query(
        "SELECT COUNT(*) c FROM students WHERE section='" .
        $conn->real_escape_string($section_code) . "'"
    )->fetch_assoc()['c'];
    if ($actual >= $sec['max_capacity']) respond(false, 'Section is still full.');

    // Assign section in enrollments row (exists since ID was generated at Step 6)
    $upd_enr = $conn->prepare('UPDATE enrollments SET section=? WHERE pre_reg_id=?');
    $upd_enr->bind_param('si', $section_code, $pre_reg_id_wl);
    $upd_enr->execute();
    $upd_enr->close();

    // Also sync students.section
    $sync = $conn->prepare('UPDATE students SET section=? WHERE pre_reg_id=?');
    $sync->bind_param('si', $section_code, $pre_reg_id_wl);
    $sync->execute();
    $sync->close();

    // Sync sections.current_count
    $conn->query(
        "UPDATE sections SET current_count=(
            SELECT COUNT(*) FROM enrollments WHERE section='" .
            $conn->real_escape_string($section_code) . "'
         ) WHERE section_code='" . $conn->real_escape_string($section_code) . "'"
    );

    // Mark waiting entry as Promoted
    $pst = $conn->prepare("UPDATE waiting_list SET status='Promoted' WHERE id=?");
    $pst->bind_param('i', $waiting_id);
    $pst->execute();
    $pst->close();

    // Re-number remaining queue for this course/year
    $remaining = [];
    $rq = $conn->query(
        "SELECT id FROM waiting_list
         WHERE course='" . $conn->real_escape_string($wl_row['course']) . "'
           AND year_level='" . $conn->real_escape_string($wl_row['year_level']) . "'
           AND status='Waiting'
         ORDER BY queue_position ASC"
    );
    if ($rq) while ($r = $rq->fetch_assoc()) $remaining[] = $r['id'];
    foreach ($remaining as $pos => $rid) {
        $conn->query("UPDATE waiting_list SET queue_position=" . ($pos + 1) . " WHERE id=$rid");
    }

    respond(true, "Student promoted and assigned to section $section_code.");
}

// ── CANCEL WAITING LIST ENTRY (admin) ─────────────────────────
case 'cancel_waiting': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $waiting_id = (int)($_POST['waiting_id'] ?? 0);
    if (!$waiting_id) respond(false, 'Missing waiting_id.');

    $wl = $conn->prepare('SELECT course, year_level FROM waiting_list WHERE id=? LIMIT 1');
    $wl->bind_param('i', $waiting_id);
    $wl->execute();
    $wl_row = $wl->get_result()->fetch_assoc();
    $wl->close();
    if (!$wl_row) respond(false, 'Entry not found.');

    $upd = $conn->prepare("UPDATE waiting_list SET status='Cancelled' WHERE id=?");
    $upd->bind_param('i', $waiting_id);
    $upd->execute();
    $upd->close();

    // Re-number remaining queue
    $remaining = [];
    $rq = $conn->query(
        "SELECT id FROM waiting_list
         WHERE course='" . $conn->real_escape_string($wl_row['course']) . "'
           AND year_level='" . $conn->real_escape_string($wl_row['year_level']) . "'
           AND status='Waiting'
         ORDER BY queue_position ASC"
    );
    if ($rq) while ($r = $rq->fetch_assoc()) $remaining[] = $r['id'];
    foreach ($remaining as $pos => $rid) {
        $conn->query("UPDATE waiting_list SET queue_position=" . ($pos + 1) . " WHERE id=$rid");
    }

    respond(true, 'Waiting list entry cancelled.');
}

// ── LIST PRE-REGS (admin) ─────────────────────────────────────
case 'list_pre_regs': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $status = $_GET['status'] ?? '';
    $where  = $status ? "WHERE status='" . $conn->real_escape_string($status) . "'" : '';
    $rows   = [];
    $res    = $conn->query("SELECT * FROM pre_registrations $where ORDER BY submitted_at DESC");
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    respond(true, 'OK', ['data' => $rows]);
}

// ── LIST ENROLLMENTS (admin) ──────────────────────────────────
case 'list_enrollments': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $rows = [];
    $res  = $conn->query(
        'SELECT e.*, p.first_name, p.last_name, p.email, p.phone
         FROM enrollments e
         JOIN pre_registrations p ON e.pre_reg_id = p.id
         ORDER BY e.enrolled_at DESC'
    );
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    respond(true, 'OK', ['data' => $rows]);
}

// ── LIST WAITING LIST ─────────────────────────────────────────
case 'list_waiting': {
    if (!$is_admin) respond(false, 'Unauthorized.');
    $rows = [];
    $res  = $conn->query(
        'SELECT w.*, p.first_name, p.last_name FROM waiting_list w
         JOIN pre_registrations p ON w.pre_reg_id = p.id
         WHERE w.status="Waiting" ORDER BY w.queue_position ASC'
    );
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    respond(true, 'OK', ['data' => $rows]);
}

// ── LIST SECTIONS ─────────────────────────────────────────────
case 'list_sections': {
    $rows = [];
    $res  = $conn->query('SELECT * FROM sections WHERE is_active=1 ORDER BY section_code ASC');
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    respond(true, 'OK', ['data' => $rows]);
}

default:
    respond(false, 'Unknown action.');
}

$conn->close();
