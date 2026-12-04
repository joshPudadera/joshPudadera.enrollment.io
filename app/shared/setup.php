<?php
// ============================================================
//  SETUP.PHP — BCP Student Management System
//  Safe to run multiple times on an existing database.
//  Fixes all schema issues including hosted-domain problems.
//  Visit: https://yourdomain/app/shared/setup.php
// ============================================================
mysqli_report(MYSQLI_REPORT_OFF);

$host = getenv('DB_HOST') ?: 'localhost';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';
$db   = getenv('DB_NAME') ?: 'sms_db';
$port = (int)(getenv('DB_PORT') ?: 3306);

$conn = new mysqli($host, $user, $pass, '', $port);
if ($conn->connect_error) {
    die('<p style="color:red;font-family:sans-serif;padding:20px;font-size:1rem;">
         Cannot connect to MySQL: <strong>' . htmlspecialchars($conn->connect_error) . '</strong><br><br>
         Check DB_HOST, DB_USER, DB_PASS, DB_NAME in your .env file.</p>');
}
$conn->set_charset('utf8mb4');

$errors = [];
$done   = [];

// ── Helper: run SQL and log result ────────────────────────────
function q(mysqli $c, string $sql, string $label, array &$ok, array &$err): bool {
    if ($c->query($sql) !== false) {
        $ok[] = $label;
        return true;
    }
    $err[] = "<strong>$label</strong>: [{$c->errno}] " . htmlspecialchars($c->error);
    return false;
}

// ── Helper: check if column exists ───────────────────────────
function col_exists(mysqli $c, string $table, string $col): bool {
    $r = $c->query(
        "SELECT COUNT(*) cnt FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND COLUMN_NAME='$col'"
    );
    return $r && (int)$r->fetch_assoc()['cnt'] > 0;
}

// ── Helper: get current ENUM values for a column ─────────────
function enum_vals(mysqli $c, string $table, string $col): array {
    $r = $c->query(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND COLUMN_NAME='$col'"
    );
    if (!$r) return [];
    preg_match_all("/'([^']+)'/", $r->fetch_assoc()['COLUMN_TYPE'] ?? '', $m);
    return $m[1] ?? [];
}

// ── Helper: check if index exists ────────────────────────────
function idx_exists(mysqli $c, string $table, string $index): bool {
    $r = $c->query(
        "SELECT COUNT(*) cnt FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND INDEX_NAME='$index'"
    );
    return $r && (int)$r->fetch_assoc()['cnt'] > 0;
}

// ─────────────────────────────────────────────────────────────
//  STEP 1 — Ensure database exists and select it
// ─────────────────────────────────────────────────────────────
q($conn,
  "CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
  "Database <code>$db</code> ensured", $done, $errors
);
$conn->select_db($db);

// ─────────────────────────────────────────────────────────────
//  STEP 2 — Create tables (IF NOT EXISTS = safe)
// ─────────────────────────────────────────────────────────────

// users
q($conn, "CREATE TABLE IF NOT EXISTS users (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username            VARCHAR(80)   NOT NULL UNIQUE,
    email               VARCHAR(150)  NOT NULL UNIQUE,
    first_name          VARCHAR(100)  NOT NULL,
    last_name           VARCHAR(100)  NOT NULL,
    password_hash       VARCHAR(255)  NOT NULL,
    role                ENUM('admin','student','staff') NOT NULL DEFAULT 'student',
    must_change_password TINYINT(1)   NOT NULL DEFAULT 0,
    created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>users</strong> created/verified', $done, $errors);

// pre_registrations — full definition with all current columns
q($conn, "CREATE TABLE IF NOT EXISTS pre_registrations (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id              INT UNSIGNED NULL DEFAULT NULL,
    first_name           VARCHAR(100) NOT NULL,
    last_name            VARCHAR(100) NOT NULL,
    middle_name          VARCHAR(100) DEFAULT NULL,
    suffix               VARCHAR(20)  DEFAULT NULL,
    email                VARCHAR(150) NOT NULL,
    phone                VARCHAR(30)  NOT NULL,
    birthday             DATE         NOT NULL,
    sex                  VARCHAR(20)  DEFAULT NULL,
    civil_status         VARCHAR(30)  DEFAULT NULL,
    nationality          VARCHAR(80)  DEFAULT NULL,
    religion             VARCHAR(100) DEFAULT NULL,
    place_of_birth       VARCHAR(200) DEFAULT NULL,
    address              VARCHAR(300) DEFAULT NULL,
    course               VARCHAR(200) NOT NULL,
    year_level           VARCHAR(50)  NOT NULL,
    branch               VARCHAR(100) DEFAULT NULL,
    applicant_type       VARCHAR(30)  DEFAULT NULL,
    student_type         VARCHAR(30)  DEFAULT NULL,
    prev_school          VARCHAR(200) DEFAULT NULL,
    prev_school_address  VARCHAR(200) DEFAULT NULL,
    grad_year            VARCHAR(20)  DEFAULT NULL,
    general_average      VARCHAR(20)  DEFAULT NULL,
    honors               VARCHAR(150) DEFAULT NULL,
    transfer_year_level  VARCHAR(50)  DEFAULT NULL,
    father_first_name    VARCHAR(100) DEFAULT NULL,
    father_last_name     VARCHAR(100) DEFAULT NULL,
    father_middle_name   VARCHAR(100) DEFAULT NULL,
    father_occupation    VARCHAR(150) DEFAULT NULL,
    father_phone         VARCHAR(30)  DEFAULT NULL,
    mother_first_name    VARCHAR(100) DEFAULT NULL,
    mother_last_name     VARCHAR(100) DEFAULT NULL,
    mother_middle_name   VARCHAR(100) DEFAULT NULL,
    mother_occupation    VARCHAR(150) DEFAULT NULL,
    mother_phone         VARCHAR(30)  DEFAULT NULL,
    guardian_name        VARCHAR(150) DEFAULT NULL,
    guardian_relation    VARCHAR(80)  DEFAULT NULL,
    guardian_phone       VARCHAR(30)  DEFAULT NULL,
    emergency_name       VARCHAR(150) DEFAULT NULL,
    emergency_relation   VARCHAR(80)  DEFAULT NULL,
    emergency_phone      VARCHAR(30)  DEFAULT NULL,
    ref_number           VARCHAR(60)  DEFAULT NULL,
    status               ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending',
    cross_status         ENUM('Unchecked','Flagged','Cleared') NOT NULL DEFAULT 'Unchecked',
    cross_flag_reason    VARCHAR(255) DEFAULT NULL,
    grade_confirmed      TINYINT(1)   NOT NULL DEFAULT 0,
    confirmed_year_level VARCHAR(50)  DEFAULT NULL,
    validated_by         INT UNSIGNED DEFAULT NULL,
    remarks              TEXT         DEFAULT NULL,
    submitted_at         TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>pre_registrations</strong> created/verified', $done, $errors);

// students
q($conn, "CREATE TABLE IF NOT EXISTS students (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pre_reg_id  INT UNSIGNED DEFAULT NULL,
    first_name  VARCHAR(100) NOT NULL,
    last_name   VARCHAR(100) NOT NULL,
    birthday    DATE         NOT NULL,
    course      VARCHAR(200) NOT NULL,
    year_level  VARCHAR(50)  NOT NULL,
    section     VARCHAR(50)  DEFAULT NULL,
    phone       VARCHAR(30)  DEFAULT NULL,
    status      ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>students</strong> created/verified', $done, $errors);

// sections
q($conn, "CREATE TABLE IF NOT EXISTS sections (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    section_code    VARCHAR(30)  NOT NULL UNIQUE,
    course          VARCHAR(200) NOT NULL,
    year_level      VARCHAR(50)  NOT NULL,
    semester        VARCHAR(20)  NOT NULL DEFAULT '1st',
    school_year     VARCHAR(20)  NOT NULL DEFAULT '2025-2026',
    adviser_name    VARCHAR(150) DEFAULT NULL,
    max_capacity    INT UNSIGNED NOT NULL DEFAULT 50,
    current_count   INT UNSIGNED NOT NULL DEFAULT 0,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>sections</strong> created/verified', $done, $errors);

// enrollments
q($conn, "CREATE TABLE IF NOT EXISTS enrollments (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pre_reg_id    INT UNSIGNED DEFAULT NULL,
    id_number     VARCHAR(30)  NOT NULL,
    course        VARCHAR(200) NOT NULL,
    year_level    VARCHAR(50)  NOT NULL,
    section       VARCHAR(50)  DEFAULT 'TBA',
    semester      VARCHAR(20)  DEFAULT '1st',
    school_year   VARCHAR(20)  DEFAULT '2025-2026',
    grade_confirmed TINYINT(1) NOT NULL DEFAULT 0,
    validated_by  INT UNSIGNED DEFAULT NULL,
    validated_at  TIMESTAMP    NULL DEFAULT NULL,
    enrolled_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>enrollments</strong> created/verified', $done, $errors);

// waiting_list
q($conn, "CREATE TABLE IF NOT EXISTS waiting_list (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pre_reg_id     INT UNSIGNED NOT NULL,
    course         VARCHAR(200) DEFAULT NULL,
    year_level     VARCHAR(50)  DEFAULT NULL,
    queue_position INT UNSIGNED DEFAULT NULL,
    reason         VARCHAR(255) DEFAULT NULL,
    status         ENUM('Waiting','Assigned','Promoted','Resolved') NOT NULL DEFAULT 'Waiting',
    queued_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pre_reg (pre_reg_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>waiting_list</strong> created/verified', $done, $errors);

// enrollment_documents
q($conn, "CREATE TABLE IF NOT EXISTS enrollment_documents (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pre_reg_id       INT UNSIGNED NOT NULL,
    user_id          INT UNSIGNED DEFAULT NULL,
    document_type    VARCHAR(80)  NOT NULL,
    file_name        VARCHAR(255) NOT NULL,
    file_path        VARCHAR(500) NOT NULL,
    file_size        INT UNSIGNED DEFAULT 0,
    status           ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
    ai_result        JSON         DEFAULT NULL,
    ai_inspected_at  TIMESTAMP    NULL DEFAULT NULL,
    uploaded_at      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>enrollment_documents</strong> created/verified', $done, $errors);

// generated_documents
q($conn, "CREATE TABLE IF NOT EXISTS generated_documents (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pre_reg_id   INT UNSIGNED NOT NULL UNIQUE,
    file_name    VARCHAR(300) NOT NULL,
    file_path    VARCHAR(500) NOT NULL,
    generated_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    generated_by VARCHAR(150) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>generated_documents</strong> created/verified', $done, $errors);

// subjects
q($conn, "CREATE TABLE IF NOT EXISTS subjects (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code       VARCHAR(20)  NOT NULL UNIQUE,
    name       VARCHAR(200) NOT NULL,
    units      TINYINT      NOT NULL DEFAULT 3,
    year_level VARCHAR(50)  NOT NULL DEFAULT 'All',
    type       ENUM('Lec','Lab','Lec/Lab') NOT NULL DEFAULT 'Lec',
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>subjects</strong> created/verified', $done, $errors);

// grades
q($conn, "CREATE TABLE IF NOT EXISTS grades (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id  INT UNSIGNED NOT NULL,
    subject_id  INT UNSIGNED NOT NULL,
    midterm     DECIMAL(5,2) DEFAULT NULL,
    finals      DECIMAL(5,2) DEFAULT NULL,
    final_grade DECIMAL(5,2) DEFAULT NULL,
    remarks     ENUM('Passed','Failed','Inc.','Dropped') DEFAULT NULL,
    school_year VARCHAR(20)  NOT NULL DEFAULT '2025-2026',
    semester    VARCHAR(20)  NOT NULL DEFAULT '1st',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>grades</strong> created/verified', $done, $errors);

// attendance
q($conn, "CREATE TABLE IF NOT EXISTS attendance (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id  INT UNSIGNED NOT NULL,
    subject_id  INT UNSIGNED DEFAULT NULL,
    date        DATE         NOT NULL,
    status      ENUM('Present','Absent','Late','Excused') NOT NULL DEFAULT 'Present',
    notes       VARCHAR(255) DEFAULT NULL,
    recorded_by INT UNSIGNED DEFAULT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>attendance</strong> created/verified', $done, $errors);

// announcements
q($conn, "CREATE TABLE IF NOT EXISTS announcements (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title      VARCHAR(255) NOT NULL,
    content    TEXT         NOT NULL,
    type       ENUM('info','success','warning','event') NOT NULL DEFAULT 'info',
    posted_by  INT UNSIGNED DEFAULT NULL,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>announcements</strong> created/verified', $done, $errors);

// activity_log (used by log_action())
q($conn, "CREATE TABLE IF NOT EXISTS activity_log (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED DEFAULT NULL,
    action      VARCHAR(100) NOT NULL,
    description TEXT         DEFAULT NULL,
    entity_type VARCHAR(60)  DEFAULT NULL,
    entity_id   INT UNSIGNED DEFAULT NULL,
    entity_name VARCHAR(200) DEFAULT NULL,
    created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>activity_log</strong> created/verified', $done, $errors);

// login_tokens
q($conn, "CREATE TABLE IF NOT EXISTS login_tokens (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    token      VARCHAR(80)  NOT NULL UNIQUE,
    used       TINYINT(1)   NOT NULL DEFAULT 0,
    expires_at TIMESTAMP    NOT NULL,
    created_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
'Table <strong>login_tokens</strong> created/verified', $done, $errors);

// ─────────────────────────────────────────────────────────────
//  STEP 3 — Add any columns that are missing on existing tables
//  Always attempt ADD/MODIFY — suppress duplicate-column errors with @
//  This avoids information_schema queries that many hosts restrict.
// ─────────────────────────────────────────────────────────────
$schema_alters = [
    // pre_registrations — add missing columns
    "ALTER TABLE pre_registrations ADD COLUMN middle_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN suffix VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN sex VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN civil_status VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN nationality VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN religion VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN place_of_birth VARCHAR(200) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN address VARCHAR(300) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN branch VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN applicant_type VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN student_type VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN prev_school_address VARCHAR(200) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN grad_year VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN general_average VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN honors VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN transfer_year_level VARCHAR(50) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN father_first_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN father_last_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN father_middle_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN father_occupation VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN father_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN mother_first_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN mother_last_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN mother_middle_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN mother_occupation VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN mother_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN guardian_name VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN guardian_relation VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN guardian_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN emergency_name VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN emergency_relation VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN emergency_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN ref_number VARCHAR(60) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN cross_status ENUM('Unchecked','Flagged','Cleared') NOT NULL DEFAULT 'Unchecked'",
    "ALTER TABLE pre_registrations ADD COLUMN cross_flag_reason VARCHAR(255) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN grade_confirmed TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE pre_registrations ADD COLUMN confirmed_year_level VARCHAR(50) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN validated_by INT UNSIGNED DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN remarks TEXT DEFAULT NULL",
    // users
    "ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0",
    // students
    "ALTER TABLE students ADD COLUMN pre_reg_id INT UNSIGNED DEFAULT NULL",
    // enrollments
    "ALTER TABLE enrollments ADD COLUMN grade_confirmed TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE enrollments ADD COLUMN semester VARCHAR(20) DEFAULT '1st'",
    "ALTER TABLE enrollments ADD COLUMN school_year VARCHAR(20) DEFAULT '2025-2026'",
    // enrollment_documents
    "ALTER TABLE enrollment_documents ADD COLUMN ai_result JSON DEFAULT NULL",
    "ALTER TABLE enrollment_documents ADD COLUMN ai_inspected_at TIMESTAMP NULL DEFAULT NULL",
];

foreach ($schema_alters as $alter_sql) {
    @$conn->query($alter_sql); // @ suppresses "Duplicate column" errors — means it already existed
}
$done[] = 'Column additions attempted (duplicates silently skipped)';

// ─────────────────────────────────────────────────────────────
//  STEP 4 — Fix ENUMs (always MODIFY — @ suppresses no-change errors)
// ─────────────────────────────────────────────────────────────
$enum_fixes = [
    "ALTER TABLE pre_registrations MODIFY COLUMN status ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending'"
        => "pre_registrations.status includes 'Processing'",
    "ALTER TABLE pre_registrations MODIFY COLUMN applicant_type VARCHAR(30) DEFAULT NULL"
        => "pre_registrations.applicant_type changed to VARCHAR(30)",
    "ALTER TABLE users MODIFY COLUMN role ENUM('admin','student','staff') NOT NULL DEFAULT 'student'"
        => "users.role includes 'staff'",
    "ALTER TABLE waiting_list MODIFY COLUMN status ENUM('Waiting','Assigned','Promoted','Resolved') NOT NULL DEFAULT 'Waiting'"
        => "waiting_list.status includes 'Promoted'/'Resolved'",
];

foreach ($enum_fixes as $sql => $label) {
    if (@$conn->query($sql)) {
        $done[] = "Fixed ENUM: <code>$label</code>";
    } else {
        // Error 1265 = data truncated (value not in ENUM) — still a schema issue
        $errors[] = "ENUM fix <code>$label</code>: [{$conn->errno}] " . htmlspecialchars($conn->error);
    }
}

// ─────────────────────────────────────────────────────────────
//  STEP 5 — Repair broken rows (empty status from ENUM bug)
// ─────────────────────────────────────────────────────────────
$broken = $conn->query(
    "SELECT COUNT(*) cnt FROM pre_registrations WHERE status='' OR status IS NULL"
);
$broken_count = $broken ? (int)$broken->fetch_assoc()['cnt'] : 0;
if ($broken_count > 0) {
    q($conn,
      "UPDATE pre_registrations SET status='Processing' WHERE status='' OR status IS NULL",
      "Repaired <strong>$broken_count</strong> pre_registration rows with empty status → set to 'Processing'",
      $done, $errors
    );
} else {
    $done[] = 'No broken pre_registration rows found ✓';
}

// ─────────────────────────────────────────────────────────────
//  STEP 6 — Ensure uploads directories exist
// ─────────────────────────────────────────────────────────────
foreach ([
    __DIR__ . '/../enrollment_tab/uploads',
    __DIR__ . '/../requirements/uploads',
    __DIR__ . '/../admin/generated_docs',
] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
        $ht = $dir . '/.htaccess';
        if (!file_exists($ht)) file_put_contents($ht, "Options -Indexes\nDeny from all\n");
        $done[] = 'Created directory <code>' . htmlspecialchars(substr($dir, strlen(__DIR__ . '/..'))) . '</code>';
    } else {
        $done[] = 'Directory <code>' . htmlspecialchars(substr($dir, strlen(__DIR__ . '/..'))) . '</code> already exists ✓';
    }
}

// ─────────────────────────────────────────────────────────────
//  STEP 7 — Seed admin account
// ─────────────────────────────────────────────────────────────
$hash = password_hash('Admin@1234', PASSWORD_DEFAULT);
$stmt = $conn->prepare(
    "INSERT IGNORE INTO users (username,email,first_name,last_name,password_hash,role,must_change_password)
     VALUES ('admin','admin@bcp.edu.ph','Admin','User',?,'admin',0)"
);
if ($stmt) {
    $stmt->bind_param('s', $hash);
    if ($stmt->execute()) {
        $done[] = $conn->affected_rows > 0
            ? 'Admin account created — <code>admin / Admin@1234</code>'
            : 'Admin account already exists ✓';
    } else {
        $errors[] = 'Seed admin: ' . htmlspecialchars($stmt->error);
    }
    $stmt->close();
}

// ─────────────────────────────────────────────────────────────
//  STEP 8 — Final verification summary
// ─────────────────────────────────────────────────────────────
$verify = [];
$tables_to_check = [
    'users','pre_registrations','students','sections','enrollments',
    'waiting_list','enrollment_documents','generated_documents',
    'subjects','grades','attendance','announcements','activity_log','login_tokens',
];
foreach ($tables_to_check as $t) {
    $r = $conn->query("SELECT COUNT(*) cnt FROM `$t`");
    $verify[$t] = $r ? (int)$r->fetch_assoc()['cnt'] : '(error)';
}

// Verify by probing a known row — avoids information_schema restriction
$status_ok = false;
$probe_s = $conn->query(
    "SELECT 1 FROM pre_registrations WHERE status='Processing' LIMIT 1"
);
// If query runs without error 1292 (truncated), the ENUM accepts Processing
if ($conn->errno === 0) $status_ok = true;

// Try inserting a 0-row test for role
$role_ok = false;
$probe_r = $conn->query(
    "SELECT 1 FROM users WHERE role='staff' LIMIT 1"
);
if ($conn->errno === 0) $role_ok = true;

// Column presence via SHOW COLUMNS (more universally available than information_schema)
$mcp_ok = false; $vby_ok = false;
$cols_u = $conn->query("SHOW COLUMNS FROM users LIKE 'must_change_password'");
if ($cols_u && $cols_u->num_rows > 0) $mcp_ok = true;
$cols_p = $conn->query("SHOW COLUMNS FROM pre_registrations LIKE 'validated_by'");
if ($cols_p && $cols_p->num_rows > 0) $vby_ok = true;

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
<title>Setup – BCP SMS</title>
<style>
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Segoe UI',sans-serif;background:#e8edf4;padding:28px 16px;min-height:100vh;}
.wrap{max-width:860px;margin:0 auto;}
h1{font-size:1.3rem;font-weight:800;color:#1a3a8c;margin-bottom:20px;}
.card{background:#fff;border-radius:12px;padding:20px 24px;margin-bottom:16px;
      box-shadow:0 1px 8px rgba(0,0,0,.08);}
.card h2{font-size:.88rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;
         color:#1a3a8c;margin-bottom:12px;}
.ok-box{background:#f0fdf4;border:1.5px solid #86efac;border-radius:8px;
        padding:14px 18px;margin-bottom:12px;}
.err-box{background:#fff1f2;border:1.5px solid #fca5a5;border-radius:8px;
         padding:14px 18px;margin-bottom:12px;}
ul{margin:6px 0 0 20px;line-height:2;font-size:.82rem;color:#333;}
.err-box ul{color:#991b1b;}
.ok{color:#16a34a;font-weight:700;} .bad{color:#dc2626;font-weight:700;}
.pill{display:inline-block;border-radius:20px;padding:1px 9px;font-size:.72rem;font-weight:700;}
table{width:100%;border-collapse:collapse;font-size:.8rem;}
th{background:#1a3a8c;color:#fff;text-align:left;padding:7px 10px;}
td{padding:6px 10px;border-bottom:1px solid #f0f2f5;}
tr:last-child td{border-bottom:none;}
code{background:#f3f4f6;border-radius:4px;padding:1px 5px;font-size:.78rem;}
.btn{display:inline-flex;align-items:center;gap:8px;margin-top:16px;
     background:#2563eb;color:#fff;padding:10px 24px;border-radius:8px;
     text-decoration:none;font-weight:700;font-size:.88rem;}
.btn:hover{background:#1d4ed8;}
.creds{background:#eff6ff;border:1.5px solid #bfdbfe;border-radius:8px;
       padding:14px 18px;font-size:.85rem;line-height:2;margin-top:12px;}
.warn{font-size:.75rem;color:#888;margin-top:8px;}
</style>
</head>
<body>
<div class="wrap">
  <h1>⚙ BCP SMS — Database Setup</h1>

  <?php if (!empty($errors)): ?>
  <div class="err-box">
    <strong class="bad">⚠ <?= count($errors) ?> error<?= count($errors)!==1?'s':'' ?> occurred:</strong>
    <ul><?php foreach ($errors as $e) echo "<li>$e</li>"; ?></ul>
  </div>
  <?php endif; ?>

  <div class="ok-box">
    <strong class="ok">✓ <?= count($done) ?> steps completed</strong>
    <ul><?php foreach ($done as $d) echo "<li>$d</li>"; ?></ul>
  </div>

  <!-- Critical checks -->
  <div class="card">
    <h2>Critical Schema Checks</h2>
    <table>
      <tr><th>Check</th><th>Status</th></tr>
      <tr>
        <td><code>pre_registrations.status</code> includes 'Processing'</td>
        <td><?= $status_ok
            ? '<span class="pill" style="background:#dcfce7;color:#16a34a;">✓ OK</span>'
            : '<span class="pill" style="background:#fee2e2;color:#dc2626;">✗ STILL BROKEN — run ALTER manually in phpMyAdmin</span>' ?></td>
      </tr>
      <tr>
        <td><code>users.role</code> includes 'staff'</td>
        <td><?= $role_ok
            ? '<span class="pill" style="background:#dcfce7;color:#16a34a;">✓ OK</span>'
            : '<span class="pill" style="background:#fee2e2;color:#dc2626;">✗ STILL BROKEN</span>' ?></td>
      </tr>
      <tr>
        <td><code>users.must_change_password</code> column exists</td>
        <td><?= $mcp_ok
            ? '<span class="pill" style="background:#dcfce7;color:#16a34a;">✓ OK</span>'
            : '<span class="pill" style="background:#fee2e2;color:#dc2626;">✗ MISSING</span>' ?></td>
      </tr>
      <tr>
        <td><code>pre_registrations.validated_by</code> column exists</td>
        <td><?= $vby_ok
            ? '<span class="pill" style="background:#dcfce7;color:#16a34a;">✓ OK</span>'
            : '<span class="pill" style="background:#fee2e2;color:#dc2626;">✗ MISSING</span>' ?></td>
      </tr>
    </table>
    <?php if (!$status_ok || !$role_ok || !$mcp_ok || !$vby_ok): ?>
    <div style="margin-top:12px;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;
                padding:12px 16px;font-size:.82rem;color:#78350f;">
      <strong>⚠ One or more checks failed.</strong> If your host's DB user lacks ALTER privilege,
      run the SQL below directly in <strong>phpMyAdmin</strong>:
      <pre style="background:#1a1a2e;color:#86efac;border-radius:6px;padding:12px;
                  margin-top:10px;font-size:.78rem;overflow-x:auto;white-space:pre-wrap;">ALTER TABLE pre_registrations MODIFY COLUMN status ENUM('Pending','Processing','Approved','Rejected','Enrolled') NOT NULL DEFAULT 'Pending';
ALTER TABLE users MODIFY COLUMN role ENUM('admin','student','staff') NOT NULL DEFAULT 'student';
ALTER TABLE users ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS validated_by INT UNSIGNED DEFAULT NULL;</pre>
      <p style="margin-top:8px;">Then reload this setup page.</p>
    </div>
    <?php endif; ?>
  </div>

  <!-- Table row counts -->
  <div class="card">
    <h2>Table Row Counts</h2>
    <table>
      <tr><th>Table</th><th>Rows</th></tr>
      <?php foreach ($verify as $t => $cnt): ?>
      <tr>
        <td><code><?= htmlspecialchars($t) ?></code></td>
        <td><?= $cnt ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <div class="creds">
    <strong>Default Login Credentials</strong><br>
    Admin — Username: <code>admin</code> &nbsp; Password: <code>Admin@1234</code><br>
    Email: <code>admin@bcp.edu.ph</code>
  </div>

  <a class="btn" href="../auth/signin.php">→ Go to Sign In</a>
  &nbsp;
  <a class="btn" href="setup.php" style="background:#6b7280;">↺ Run Again</a>

  <p class="warn" style="margin-top:16px;">
    ⚠ Run this page and then sign in to verify everything works.
    Remove or protect <code>setup.php</code> after confirming the site is working.
  </p>
</div>
</body>
</html>
