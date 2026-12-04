<?php
// ============================================================
//  DB_DIAGNOSTIC.PHP  (shared/)
//  Admin-only database schema diagnostic.
//  Open in browser:  /app/shared/db_diagnostic.php
//  Checks every table/column the enrollment pipeline needs
//  and prints the exact SQL to fix anything missing.
// ============================================================
session_start();
require_once __DIR__ . '/db.php';

if (empty($_SESSION['user_id']) || !is_admin_or_staff()) {
    http_response_code(403);
    die('Admin/staff login required.');
}

// ── Requirements map ──────────────────────────────────────────
$req_tables = [
    'pre_registrations' => [
        'id','user_id','first_name','last_name','middle_name','suffix','email','phone',
        'birthday','sex','civil_status','nationality','religion','place_of_birth',
        'address','course','year_level','branch','applicant_type','student_type',
        'prev_school','prev_school_address','grad_year','general_average','honors',
        'father_first_name','father_last_name','father_middle_name','father_occupation','father_phone',
        'mother_first_name','mother_last_name','mother_middle_name','mother_occupation','mother_phone',
        'guardian_name','guardian_relation','guardian_phone',
        'emergency_name','emergency_relation','emergency_phone',
        'ref_number','status','cross_status','grade_confirmed','confirmed_year_level',
        'student_type','submitted_at','remarks','validated_by',
    ],
    'users' => [
        'id','username','email','first_name','last_name','password_hash',
        'role','must_change_password','created_at',
    ],
    'enrollments' => [
        'id','pre_reg_id','id_number','course','year_level','section',
        'validated_by','validated_at','enrolled_at',
    ],
    'waiting_list' => [
        'id','pre_reg_id','course','year_level','reason','queue_position','status','queued_at',
    ],
    'enrollment_documents' => [
        'id','pre_reg_id','document_type','file_name','file_path','status','uploaded_at','ai_result',
    ],
    'sections' => [
        'id','section_code','course','year_level','semester','max_capacity','current_count','is_active',
    ],
    'students' => [
        'id','pre_reg_id','first_name','last_name','birthday','course','year_level','section','phone','status',
    ],
    'generated_documents' => [
        'id','pre_reg_id','file_name','file_path','generated_at','generated_by',
    ],
];

// ── Gather info ───────────────────────────────────────────────
$mysql_ver = $conn->query('SELECT VERSION() v')->fetch_assoc()['v'] ?? '?';
$db_user   = $conn->query('SELECT CURRENT_USER() u')->fetch_assoc()['u'] ?? '?';
$db_name   = $conn->query('SELECT DATABASE() d')->fetch_assoc()['d'] ?? '?';

$grants = [];
$g = $conn->query('SHOW GRANTS');
if ($g) while ($r = $g->fetch_assoc()) $grants[] = implode(' ', $r);

$has_alter = false;
foreach ($grants as $gr) {
    if (stripos($gr, 'ALL PRIVILEGES') !== false || stripos($gr, 'ALTER') !== false) {
        $has_alter = true; break;
    }
}

// Column inventory
$columns = [];
$cres = $conn->query(
    "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT
     FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()"
);
if ($cres) while ($r = $cres->fetch_assoc()) {
    $columns[$r['TABLE_NAME']][$r['COLUMN_NAME']] = $r;
}

// Status ENUM check
$status_enum = '';
$enum_def = '';
if (isset($columns['pre_registrations']['status'])) {
    $enum_def = $columns['pre_registrations']['status']['COLUMN_TYPE'];
    preg_match_all("/'([^']+)'/", $enum_def, $m);
    $status_enum = $m[1] ?? [];
}

// Users role ENUM
$role_enum = [];
if (isset($columns['users']['role'])) {
    preg_match_all("/'([^']+)'/", $columns['users']['role']['COLUMN_TYPE'], $m2);
    $role_enum = $m2[1] ?? [];
}

// Row counts (existence proof)
$counts = [];
foreach (array_keys($req_tables) as $t) {
    if (isset($columns[$t])) {
        $counts[$t] = (int)$conn->query("SELECT COUNT(*) c FROM `$t`")->fetch_assoc()['c'];
    }
}

// Recent submissions — what status did they get?
$recent = [];
if (isset($columns['pre_registrations'])) {
    $rr = $conn->query(
        "SELECT id, first_name, last_name, ref_number, status, submitted_at
         FROM pre_registrations ORDER BY id DESC LIMIT 10"
    );
    if ($rr) while ($r = $rr->fetch_assoc()) $recent[] = $r;
}
$conn->close();

function req2(array $a): void { echo htmlspecialchars($a[0]); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
<title>DB Diagnostic – BCP</title>
<style>
  body{font-family:'Segoe UI',sans-serif;background:#e8edf4;margin:0;padding:24px;color:#1a1a2e;}
  .wrap{max-width:960px;margin:0 auto;}
  h1{font-size:1.3rem;color:#1a3a8c;} h2{font-size:1rem;color:#1a3a8c;margin:28px 0 10px;}
  .card{background:#fff;border-radius:10px;padding:18px 22px;margin-bottom:16px;box-shadow:0 1px 6px rgba(0,0,0,.07);}
  .ok{color:#16a34a;font-weight:700;} .bad{color:#dc2626;font-weight:700;} .warn{color:#d97706;font-weight:700;}
  code,pre{background:#f3f4f6;border-radius:6px;padding:2px 6px;font-size:.8rem;}
  pre{padding:12px;overflow-x:auto;}
  table{width:100%;border-collapse:collapse;font-size:.8rem;}
  th{background:#2563eb;color:#fff;text-align:left;padding:7px 10px;}
  td{padding:6px 10px;border-bottom:1px solid #f0f2f5;vertical-align:top;}
  .pill{display:inline-block;border-radius:20px;padding:1px 9px;font-size:.72rem;font-weight:700;}
</style>
</head>
<body>
<div class="wrap">
  <h1><i class="fa-solid fa-stethoscope"></i> Database Diagnostic</h1>

  <div class="card">
    <h2 style="margin-top:0;">Server</h2>
    <table>
      <tr><td>MySQL version</td><td><strong><?= htmlspecialchars($mysql_ver) ?></strong></td></tr>
      <tr><td>Current user</td><td><code><?= htmlspecialchars($db_user) ?></code></td></tr>
      <tr><td>Database</td><td><code><?= htmlspecialchars($db_name) ?></code></td></tr>
      <tr><td>ALTER privilege</td>
        <td><?= $has_alter ? '<span class="pill" style="background:#dcfce7;color:#16a34a;">YES</span>' : '<span class="pill" style="background:#fee2e2;color:#dc2626;">NO — schema auto-repair is impossible</span>' ?></td></tr>
    </table>
    <details style="margin-top:10px;"><summary style="cursor:pointer;font-size:.8rem;color:#555;">Show grants</summary>
      <pre><?php foreach ($grants as $g) echo htmlspecialchars($g), "\n"; ?></pre>
    </details>
  </div>

  <div class="card">
    <h2 style="margin-top:0;">pre_registrations.status ENUM — <span class="<?= in_array('Processing',$status_enum) ? 'ok' : 'bad' ?>">
      <?= in_array('Processing',$status_enum) ? 'includes Processing' : 'MISSING Processing' ?></span></h2>
    <p style="font-size:.85rem;">Current: <code><?= htmlspecialchars($enum_def) ?></code></p>
    <?php if (!in_array('Processing', $status_enum)): ?>
    <p class="bad" style="font-size:.85rem;">
      This is why Validation and Cross Enrollment show nothing — submissions get an empty status.
    </p>
    <p style="font-size:.85rem;">Fix (run in phpMyAdmin):</p>
    <pre>ALTER TABLE pre_registrations
  MODIFY COLUMN status ENUM('Pending','Processing','Approved','Rejected','Enrolled')
  NOT NULL DEFAULT 'Pending';</pre>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2 style="margin-top:0;">users.role ENUM — <span class="<?= in_array('staff',$role_enum) ? 'ok' : 'warn' ?>">
      <?= in_array('staff',$role_enum) ? 'complete' : 'missing staff' ?></span></h2>
    <p style="font-size:.85rem;">Current: <code><?= htmlspecialchars($columns['users']['role']['COLUMN_TYPE'] ?? '—') ?></code></p>
    <?php if (!in_array('staff', $role_enum)): ?>
    <pre>ALTER TABLE users
  MODIFY COLUMN role ENUM('admin','student','staff')
  NOT NULL DEFAULT 'student';</pre>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2 style="margin-top:0;">Table &amp; column inventory</h2>
    <table>
      <tr><th>Table</th><th>Exists</th><th>Rows</th><th>Missing columns</th></tr>
      <?php foreach ($req_tables as $t => $cols):
        $exists = isset($columns[$t]);
        $missing = [];
        if ($exists) {
            foreach ($cols as $c) if (!isset($columns[$t][$c])) $missing[] = $c;
        }
      ?>
      <tr>
        <td><strong><?= htmlspecialchars($t) ?></strong></td>
        <td><?= $exists ? '<span class="ok">✓</span>' : '<span class="bad">✗ MISSING TABLE</span>' ?></td>
        <td><?= $exists ? ($counts[$t] ?? '—') : '—' ?></td>
        <td>
          <?php if (!$exists): ?>
            <span class="bad">Run the full setup to create it.</span>
          <?php elseif (empty($missing)): ?>
            <span class="ok">all present</span>
          <?php else: ?>
            <span class="bad"><?= htmlspecialchars(implode(', ', $missing)) ?></span>
            <details style="margin-top:6px;"><summary style="cursor:pointer;font-size:.75rem;color:#2563eb;">Fix SQL</summary>
              <pre><?php
                foreach ($missing as $mc) {
                    $type = match (true) {
                        str_contains($mc, 'phone')        => 'VARCHAR(30) DEFAULT NULL',
                        str_contains($mc, 'name')          => 'VARCHAR(150) DEFAULT NULL',
                        str_contains($mc, 'relation')      => 'VARCHAR(80) DEFAULT NULL',
                        str_contains($mc, 'occupation')    => 'VARCHAR(150) DEFAULT NULL',
                        str_contains($mc, 'address')       => 'VARCHAR(300) DEFAULT NULL',
                        default                            => 'VARCHAR(100) DEFAULT NULL',
                    };
                    echo "ALTER TABLE `$t` ADD COLUMN `$mc` $type;\n";
                }
              ?></pre>
            </details>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <div class="card">
    <h2 style="margin-top:0;">Recent submissions (what status did they actually get?)</h2>
    <?php if (empty($recent)): ?>
    <p class="bad" style="font-size:.85rem;">No rows at all — the INSERT into pre_registrations is failing.</p>
    <?php else: ?>
    <table>
      <tr><th>ID</th><th>Name</th><th>Ref</th><th>Status</th><th>Submitted</th></tr>
      <?php foreach ($recent as $r): ?>
      <tr>
        <td><?= $r['id'] ?></td>
        <td><?= htmlspecialchars($r['first_name'].' '.$r['last_name']) ?></td>
        <td><code><?= htmlspecialchars($r['ref_number'] ?? '—') ?></code></td>
        <td><?php $st = $r['status'] ?? '';
             $clr = $st==='Processing' ? '#16a34a' : ($st==='' || $st===null ? '#dc2626' : '#d97706'); ?>
            <span class="pill" style="background:<?=$clr?>22;color:<?=$clr?>;">
              <?= $st==='' ? 'EMPTY (broken!)' : htmlspecialchars($st) ?>
            </span></td>
        <td><?= htmlspecialchars($r['submitted_at'] ?? '—') ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php if (in_array('', array_column($recent, 'status'), true) || in_array(null, array_column($recent, 'status'), true)): ?>
    <p class="bad" style="font-size:.85rem;margin-top:10px;">
      Rows with EMPTY status confirm the ENUM problem above — MySQL couldn't store 'Processing'.
      After fixing the ENUM, run:
    </p>
    <pre>UPDATE pre_registrations SET status='Processing' WHERE status='' OR status IS NULL;</pre>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2 style="margin-top:0;">Likely account-creation blockers (users table)</h2>
    <table>
      <tr><td>must_change_password column</td>
        <td><?= isset($columns['users']['must_change_password'])
            ? '<span class="ok">present</span>'
            : '<span class="bad">MISSING — run: <code>ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0;</code></span>' ?>
        </td></tr>
      <tr><td>role accepts 'student'</td>
        <td><?= in_array('student', $role_enum) ? '<span class="ok">yes</span>' : '<span class="bad">no</span>' ?></td></tr>
    </table>
  </div>
</div>
</body>
</html>
