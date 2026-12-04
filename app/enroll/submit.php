<?php
session_start();
require_once __DIR__ . '/../shared/db.php';

$d = $_SESSION['enroll'] ?? [];
if (empty($d['first_name'])) { header('Location: index.php'); exit; }

$user_id = $_SESSION['user_id'] ?? 0;

if (!enrollment_tables_exist($conn)) { header('Location: ../shared/full_setup.php'); exit; }

// ── Generate reference number ─────────────────────────────────
$ref = 'BCP-' . strtoupper(substr($d['course'] ?? 'XX', 0, 2)) . '-' . date('Ymd') . '-' . rand(1000, 9999);
$_SESSION['enroll_ref'] = $ref;

// ── Collect all fields ────────────────────────────────────────
$first           = trim($d['first_name']          ?? '');
$last            = trim($d['last_name']            ?? '');
$middle          = trim($d['middle_name']          ?? '');
$suffix          = trim($d['suffix']               ?? '');
$email           = trim($d['email']                ?? '');
$phone           = trim($d['phone']                ?? '');
$bday            = trim($d['birthday']             ?? date('Y-m-d'));
$sex             = trim($d['sex']                  ?? '');
$civil_status    = trim($d['civil_status']         ?? '');
$nationality     = trim($d['nationality']          ?? 'Filipino');
$religion        = trim($d['religion']             ?? '');
$place_of_birth  = trim($d['place_of_birth']       ?? '');
$address         = trim($d['address']              ?? '');
$course          = trim($d['course']               ?? '');
$branch          = trim($d['branch']               ?? '');
$atype           = trim($d['applicant_type']       ?? 'College');
$student_type    = trim($d['student_type']         ?? 'New Regular');
$prev            = trim($d['prev_school']          ?? '');
$prev_address    = trim($d['prev_school_address']  ?? '');
$last_yr         = trim($d['last_year_level']      ?? '');
$grad_year       = trim($d['grad_year']            ?? '');
$gen_avg         = trim($d['general_average']      ?? '');
$honors          = trim($d['honors']               ?? '');
// Parent info
$father_first    = trim($d['father_first_name']    ?? '');
$father_last     = trim($d['father_last_name']     ?? '');
$father_mid      = trim($d['father_middle_name']   ?? '');
$father_occ      = trim($d['father_occupation']    ?? '');
$father_phone    = trim($d['father_phone']         ?? '');
$mother_first    = trim($d['mother_first_name']    ?? '');
$mother_last     = trim($d['mother_last_name']     ?? '');
$mother_mid      = trim($d['mother_middle_name']   ?? '');
$mother_occ      = trim($d['mother_occupation']    ?? '');
$mother_phone    = trim($d['mother_phone']         ?? '');
$guardian_name   = trim($d['guardian_name']        ?? '');
$guardian_rel    = trim($d['guardian_relation']    ?? '');
$guardian_phone  = trim($d['guardian_phone']       ?? '');
// Emergency contact
$emerg_name      = trim($d['emergency_name']       ?? '');
$emerg_rel       = trim($d['emergency_relation']   ?? '');
$emerg_phone     = trim($d['emergency_phone']      ?? '');

$year = $last_yr ?: '1st Year';
if ($atype === 'College') $year = '1st Year';

// ── Ensure all columns exist (idempotent) ─────────────────────
// ── Ensure all required columns exist (MySQL 5.7 safe) ───────
// information_schema check avoids "IF NOT EXISTS" which MySQL 5.7 doesn't support for columns.
$_tbl = 'pre_registrations';
$_existing_cols = [];
$_col_res = $conn->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$_tbl'"
);
if ($_col_res) while ($_cr = $_col_res->fetch_assoc()) $_existing_cols[] = $_cr['COLUMN_NAME'];

$_needed_cols = [
    'user_id'            => "INT UNSIGNED NULL DEFAULT NULL",
    'cross_status'       => "ENUM('Unchecked','Flagged','Cleared') NOT NULL DEFAULT 'Unchecked'",
    'student_type'       => "VARCHAR(30) DEFAULT NULL",
    'middle_name'        => "VARCHAR(100) DEFAULT NULL",
    'suffix'             => "VARCHAR(20) DEFAULT NULL",
    'sex'                => "VARCHAR(20) DEFAULT NULL",
    'civil_status'       => "VARCHAR(30) DEFAULT NULL",
    'nationality'        => "VARCHAR(80) DEFAULT NULL",
    'religion'           => "VARCHAR(100) DEFAULT NULL",
    'place_of_birth'     => "VARCHAR(200) DEFAULT NULL",
    'address'            => "VARCHAR(300) DEFAULT NULL",
    'branch'             => "VARCHAR(100) DEFAULT NULL",
    'prev_school_address'=> "VARCHAR(200) DEFAULT NULL",
    'grad_year'          => "VARCHAR(20) DEFAULT NULL",
    'general_average'    => "VARCHAR(20) DEFAULT NULL",
    'honors'             => "VARCHAR(150) DEFAULT NULL",
    'father_first_name'  => "VARCHAR(100) DEFAULT NULL",
    'father_last_name'   => "VARCHAR(100) DEFAULT NULL",
    'father_middle_name' => "VARCHAR(100) DEFAULT NULL",
    'father_occupation'  => "VARCHAR(150) DEFAULT NULL",
    'father_phone'       => "VARCHAR(30) DEFAULT NULL",
    'mother_first_name'  => "VARCHAR(100) DEFAULT NULL",
    'mother_last_name'   => "VARCHAR(100) DEFAULT NULL",
    'mother_middle_name' => "VARCHAR(100) DEFAULT NULL",
    'mother_occupation'  => "VARCHAR(150) DEFAULT NULL",
    'mother_phone'       => "VARCHAR(30) DEFAULT NULL",
    'guardian_name'      => "VARCHAR(150) DEFAULT NULL",
    'guardian_relation'  => "VARCHAR(80) DEFAULT NULL",
    'guardian_phone'     => "VARCHAR(30) DEFAULT NULL",
    'emergency_name'     => "VARCHAR(150) DEFAULT NULL",
    'emergency_relation' => "VARCHAR(80) DEFAULT NULL",
    'emergency_phone'    => "VARCHAR(30) DEFAULT NULL",
];
foreach ($_needed_cols as $_col => $_def) {
    if (!in_array($_col, $_existing_cols)) {
        $conn->query("ALTER TABLE `$_tbl` ADD COLUMN `$_col` $_def");
    }
}
// MODIFY (safe — always run; these change type/null-ability not column existence)
@$conn->query("ALTER TABLE pre_registrations MODIFY COLUMN user_id INT UNSIGNED NULL DEFAULT NULL");
@$conn->query("ALTER TABLE pre_registrations MODIFY COLUMN applicant_type ENUM('College','Senior High') DEFAULT NULL");
@$conn->query("ALTER TABLE pre_registrations MODIFY COLUMN status ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending'");

// ── Verify 'Processing' is actually in the status ENUM ───────
// If the host's DB user lacks ALTER privilege, the MODIFY above failed silently
// and the old ENUM (without 'Processing') rejects or empties the status.
$_enum_check = $conn->query(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'pre_registrations'
       AND COLUMN_NAME  = 'status'"
);
$_status_type = $_enum_check ? ($_enum_check->fetch_assoc()['COLUMN_TYPE'] ?? '') : '';
$_has_processing = str_contains($_status_type, 'Processing');

if (!$_has_processing) {
    // Try once more without suppression so a real error surfaces in the log
    $conn->query("ALTER TABLE pre_registrations MODIFY COLUMN status ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending'");
    $_enum_check = $conn->query(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'pre_registrations'
           AND COLUMN_NAME  = 'status'"
    );
    $_status_type = $_enum_check ? ($_enum_check->fetch_assoc()['COLUMN_TYPE'] ?? '') : '';
    $_has_processing = str_contains($_status_type, 'Processing');
}

$_fatal_schema_error = '';
if (!$_has_processing) {
    $_fatal_schema_error =
        "The pre_registrations.status column does not include 'Processing' " .
        "and could not be modified (current type: $_status_type). " .
        "The hosting DB user likely lacks ALTER privilege. " .
        "Run this SQL in phpMyAdmin: ALTER TABLE pre_registrations MODIFY COLUMN status " .
        "ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending';";
    error_log('[BCP submit] FATAL SCHEMA: ' . $_fatal_schema_error);

    $conn->close();
    $_SESSION['enroll_ref']      = $ref;
    $_SESSION['enroll_username'] = '';
    $_SESSION['enroll_pass']     = '';
    $_SESSION['enroll_email_ok'] = false;
    $_SESSION['enroll_error']    = $_fatal_schema_error;
    unset($_SESSION['enroll']);
    header('Location: confirmation.php?db_error=1');
    exit;
}


$uid = $user_id > 0 ? (int)$user_id : null;

// ── INSERT ────────────────────────────────────────────────────
$cols = 'first_name, last_name, middle_name, suffix,
         email, phone, birthday, sex, civil_status, nationality, religion, place_of_birth,
         address, course, year_level, branch,
         applicant_type, student_type,
         prev_school, prev_school_address, grad_year, general_average, honors,
         father_first_name, father_last_name, father_middle_name, father_occupation, father_phone,
         mother_first_name, mother_last_name, mother_middle_name, mother_occupation, mother_phone,
         guardian_name, guardian_relation, guardian_phone,
         emergency_name, emergency_relation, emergency_phone,
         ref_number, status';
$vals  = "?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'Processing'";
$types = 'ssssssssssssssssssssssssssssssssssssssss';
$params = [
    $first, $last, $middle, $suffix,
    $email, $phone, $bday, $sex, $civil_status, $nationality, $religion, $place_of_birth,
    $address, $course, $year, $branch,
    $atype, $student_type,
    $prev, $prev_address, $grad_year, $gen_avg, $honors,
    $father_first, $father_last, $father_mid, $father_occ, $father_phone,
    $mother_first, $mother_last, $mother_mid, $mother_occ, $mother_phone,
    $guardian_name, $guardian_rel, $guardian_phone,
    $emerg_name, $emerg_rel, $emerg_phone,
    $ref,
];

if ($uid !== null) {
    $cols   = 'user_id, ' . $cols;
    $vals   = '?, ' . $vals;
    $types  = 'i' . $types;
    array_unshift($params, $uid);
}

$stmt = $conn->prepare("INSERT INTO pre_registrations ($cols) VALUES ($vals)");
$stmt->bind_param($types, ...$params);
if (!$stmt->execute()) {
    error_log('pre_registrations insert failed: ' . $stmt->error . ' | SQL error: ' . $conn->error);
}
$new_pre_reg_id = (int)$conn->insert_id;
$stmt->close();

if (!$new_pre_reg_id) {
    // Critical: without a pre_reg row, nothing else in the pipeline can happen.
    // Log it clearly so the host's error_log shows why.
    $_fatal_db_error = $conn->error;
    error_log('[BCP submit] CRITICAL: pre_registrations insert produced no ID. MySQL said: ' . $_fatal_db_error);
    $conn->close();
    $_SESSION['enroll_ref']      = $ref;
    $_SESSION['enroll_username'] = '';
    $_SESSION['enroll_pass']     = '';
    $_SESSION['enroll_email_ok'] = false;
    $_SESSION['enroll_error']    = 'Application record could not be saved: ' . $_fatal_db_error;
    unset($_SESSION['enroll']);
    header('Location: confirmation.php?db_error=1');
    exit;
}

// ── Auto cross-enrollment check on submission ─────────────────
// If the student's name has no conflict with existing approved/enrolled
// students, set cross_status='Cleared' so they skip the cross-enrollment
// review step and go straight to grade assignment.
if ($new_pre_reg_id) {
    $fn_e = $conn->real_escape_string(trim($first));
    $ln_e = $conn->real_escape_string(trim($last));
    $has_match = false;

    $mc1 = $conn->query(
        "SELECT id FROM pre_registrations
         WHERE id != $new_pre_reg_id
           AND status IN ('Processing','Approved','Enrolled')
           AND LOWER(TRIM(first_name)) = LOWER('$fn_e')
           AND LOWER(TRIM(last_name))  = LOWER('$ln_e')
         LIMIT 1"
    );
    if ($mc1 && $mc1->num_rows > 0) $has_match = true;

    if (!$has_match) {
        $mc2 = $conn->query(
            "SELECT id FROM students
             WHERE LOWER(TRIM(first_name)) = LOWER('$fn_e')
               AND LOWER(TRIM(last_name))  = LOWER('$ln_e')
             LIMIT 1"
        );
        if ($mc2 && $mc2->num_rows > 0) $has_match = true;
    }

    if (!$has_match) {
        $conn->query("UPDATE pre_registrations SET cross_status='Cleared' WHERE id=$new_pre_reg_id");
    }
}
// ── Create student account immediately on submission ──────────
$_cred_username  = '';
$_cred_pass      = '';
$_cred_email_ok  = false;
$_cred_error     = '';

if ($new_pre_reg_id) {
    // ── Detect must_change_password column (some hosts deny ALTER) ──
    $col_check = $conn->query(
        "SELECT COUNT(*) AS cnt FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'users'
           AND COLUMN_NAME  = 'must_change_password'"
    );
    $_has_mcp = $col_check && (int)$col_check->fetch_assoc()['cnt'] > 0;
    if (!$_has_mcp) {
        // Try to add it — may fail if the DB user lacks ALTER privilege
        @$conn->query("ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0");
        $col_check = $conn->query(
            "SELECT COUNT(*) AS cnt FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME   = 'users'
               AND COLUMN_NAME  = 'must_change_password'"
        );
        $_has_mcp = $col_check && (int)$col_check->fetch_assoc()['cnt'] > 0;
    }

    // Build username:  fLast#YY0000001
    $_year2     = date('y');
    $_seq       = str_pad($new_pre_reg_id, 7, '0', STR_PAD_LEFT);
    $_base_user = strtolower(substr($first, 0, 1)) . preg_replace('/[^A-Za-z]/', '', $last);
    $_username  = $_base_user . '#' . $_year2 . $_seq;

    // Build temp password:  #XX8080  (last 2 chars of last name, uppercase)
    $_last_clean = preg_replace('/[^A-Za-z]/', '', $last);
    $_last2      = strtoupper(substr($_last_clean, -2, 2));
    $_temp_pass  = '#' . $_last2 . '8080';
    $_hash       = password_hash($_temp_pass, PASSWORD_DEFAULT);

    // Check if email already exists
    $_use_email = $email;
    $ec = $conn->prepare('SELECT id, role FROM users WHERE email=? LIMIT 1');
    $ec->bind_param('s', $email); $ec->execute();
    $_eu = $ec->get_result()->fetch_assoc(); $ec->close();

    $_account_created = false;

    if ($_eu) {
        if ($_eu['role'] === 'admin') {
            // Admin email collision — prefix to keep separate
            $_use_email = 'stu' . $new_pre_reg_id . '.' . $email;
            // fall through to INSERT below
        } else {
            // Existing student account — reuse it, no new INSERT needed
            $_existing_uid = (int)$_eu['id'];
            $ulk2 = $conn->prepare('UPDATE pre_registrations SET user_id=? WHERE id=?');
            $ulk2->bind_param('ii', $_existing_uid, $new_pre_reg_id);
            $ulk2->execute(); $ulk2->close();
            $uq = $conn->prepare('SELECT username FROM users WHERE id=? LIMIT 1');
            $uq->bind_param('i', $_existing_uid); $uq->execute();
            $ur = $uq->get_result()->fetch_assoc(); $uq->close();
            $_cred_username  = $ur['username'] ?? '';
            $_cred_pass      = $_temp_pass;
            $_account_created = true; // skip INSERT
        }
    }

    if (!$_account_created) {
        // Check for duplicate username and make it unique if needed
        $ucheck = $conn->prepare('SELECT id FROM users WHERE username=? LIMIT 1');
        $ucheck->bind_param('s', $_username); $ucheck->execute();
        if ($ucheck->get_result()->num_rows > 0) {
            $_username = $_username . '_' . $new_pre_reg_id;
        }
        $ucheck->close();

        // Adaptive INSERT — only reference must_change_password if it exists
        if ($_has_mcp) {
            $ins = $conn->prepare(
                "INSERT INTO users (username,email,first_name,last_name,password_hash,role,must_change_password)
                 VALUES (?,?,?,?,?,'student',1)"
            );
        } else {
            $ins = $conn->prepare(
                "INSERT INTO users (username,email,first_name,last_name,password_hash,role)
                 VALUES (?,?,?,?,?,'student')"
            );
        }
        if (!$ins) {
            $_cred_error = 'INSERT prepare failed: ' . $conn->error;
            error_log('[BCP submit] ' . $_cred_error);
        } else {
            $ins->bind_param('sssss', $_username, $_use_email, $first, $last, $_hash);
            if ($ins->execute()) {
                $_new_uid = (int)$conn->insert_id;
                $ins->close();
                $ulk = $conn->prepare('UPDATE pre_registrations SET user_id=? WHERE id=?');
                $ulk->bind_param('ii', $_new_uid, $new_pre_reg_id);
                $ulk->execute(); $ulk->close();
                $_cred_username = $_username;
                $_cred_pass     = $_temp_pass;
            } else {
                $_cred_error = 'INSERT execute failed: ' . $ins->error;
                error_log('[BCP submit] Failed to create student account for pre_reg_id='
                    . $new_pre_reg_id . ': ' . $_cred_error);
                $ins->close();
            }
        }
    }

    // ── Send credentials email (non-fatal) ───────────────────
    if ($_cred_username) {
        require_once __DIR__ . '/../shared/mailer.php';

        // Resolve APP_URL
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
            $_proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $_host  = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $_root  = dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/enroll/submit.php'));
            $_root  = ($_root === '/' || $_root === '\\') ? '' : $_root;
            $_app_url = "$_proto://$_host$_root";
        }

        $_sc = preg_replace('/Bachelor of Science in /i', 'BS ', $course);
        $_email_body = email_template(
            'Your BCP Student Account is Ready!',
            "<p style='color:#333;font-size:14px;line-height:1.7;'>Dear <strong>$first $last</strong>,</p>
             <p style='color:#333;font-size:14px;line-height:1.7;'>
               Your enrollment application for <strong>$_sc</strong> has been received and your
               student portal account is now <strong style='color:#16a34a;'>active</strong>.
             </p>
             <p style='color:#333;font-size:14px;line-height:1.7;'>
               <strong>Reference No:</strong> <code style='background:#f3f4f6;padding:2px 6px;border-radius:4px;'>{$ref}</code><br>
               <strong>Username:</strong> <code style='background:#f3f4f6;padding:2px 6px;border-radius:4px;'>{$_cred_username}</code><br>
               <strong>Temporary Password:</strong> <code style='background:#f3f4f6;padding:2px 6px;border-radius:4px;'>{$_cred_pass}</code>
             </p>
             <p style='color:#333;font-size:14px;line-height:1.7;'>
               You will be asked to change your password on your first login.<br>
               Keep these credentials private.
             </p>
             <p style='color:#333;font-size:14px;line-height:1.7;color:#888;'>
               Your application is now under review. You will receive another email once it has been fully processed.
             </p>",
            rtrim($_app_url, '/') . '/auth/signin.php', 'Sign In to Student Portal →'
        );

        try {
            send_email($email, 'Your BCP Student Portal Account is Ready', $_email_body);
            $_cred_email_ok = true;
        } catch (Throwable $_e) {
            error_log('[BCP Mailer] submit.php: failed to send credentials to ' . $email . ': ' . $_e->getMessage());
        }
    }
}

$conn->close();

$saved_ref = $_SESSION['enroll_ref'];
unset($_SESSION['enroll']);
$_SESSION['enroll_ref']      = $saved_ref;
$_SESSION['enroll_username'] = $_cred_username;
$_SESSION['enroll_pass']     = $_cred_pass;
$_SESSION['enroll_email_ok'] = $_cred_email_ok;
$_SESSION['enroll_error']    = $_cred_error;

header('Location: confirmation.php');
exit;
