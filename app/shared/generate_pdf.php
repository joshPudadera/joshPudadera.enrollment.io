<?php
// ============================================================
//  GENERATE_PDF.PHP  (shared/)
//  Generates a print-ready HTML admission summary.
//  No Python, no Composer, no external libraries required.
//  Works on any PHP 7.4+ shared hosting.
//
//  POST params:  pre_reg_id — integer ID
//  Returns:      HTML document (browser prints/saves as PDF)
// ============================================================
session_start();
require_once __DIR__ . '/db.php';

function fail(string $msg): void {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

if (empty($_SESSION['user_id']) || !is_admin_or_staff()) {
    fail('Unauthorized');
}

$pre_reg_id = (int)($_POST['pre_reg_id'] ?? 0);
if (!$pre_reg_id) fail('Missing pre_reg_id');

// ── Ensure optional columns exist ────────────────────────────
$opt_cols = [
    "ALTER TABLE pre_registrations ADD COLUMN middle_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN suffix VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN sex VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN civil_status VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN nationality VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN religion VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN place_of_birth VARCHAR(200) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN address VARCHAR(300) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN branch VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN grad_year VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN general_average VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN honors VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN emergency_name VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN emergency_relation VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN emergency_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN student_type VARCHAR(30) DEFAULT NULL",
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
    "ALTER TABLE pre_registrations ADD COLUMN prev_school_address VARCHAR(200) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN validated_by INT UNSIGNED DEFAULT NULL",
];
foreach ($opt_cols as $sql) @$conn->query($sql);

// ── Fetch applicant ───────────────────────────────────────────
$stmt = $conn->prepare("SELECT * FROM pre_registrations WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $pre_reg_id);
$stmt->execute();
$a = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$a) fail('Applicant not found (ID: ' . $pre_reg_id . ')');

// ── Fetch documents ───────────────────────────────────────────
$dres = $conn->prepare(
    "SELECT document_type, file_name, status, uploaded_at
     FROM enrollment_documents WHERE pre_reg_id = ? ORDER BY uploaded_at ASC"
);
$dres->bind_param('i', $pre_reg_id);
$dres->execute();
$docs = $dres->get_result()->fetch_all(MYSQLI_ASSOC);
$dres->close();

// ── Save record to generated_documents and write file to disk ─
@$conn->query("CREATE TABLE IF NOT EXISTS generated_documents (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pre_reg_id   INT UNSIGNED NOT NULL UNIQUE,
    file_name    VARCHAR(300) NOT NULL,
    file_path    VARCHAR(500) NOT NULL,
    generated_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    generated_by VARCHAR(150) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$gen_by   = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
$safe     = preg_replace('/[^a-zA-Z0-9_-]/', '_',
                ($a['last_name'] ?? 'Unknown') . '_' . ($a['first_name'] ?? ''));
$fname    = 'admission_' . $safe . '_' . $pre_reg_id . '.html';
$out_dir  = __DIR__ . '/../admin/generated_docs/';
if (!is_dir($out_dir)) mkdir($out_dir, 0755, true);
$out_file = $out_dir . $fname;
$rel_path = 'admin/generated_docs/' . $fname;

// We'll write the file after generating the HTML (output buffering below).

// ── Helper ────────────────────────────────────────────────────
function h(string $v): string {
    return htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
function val(array $a, string $k): string {
    $v = trim($a[$k] ?? '');
    return $v !== '' ? h($v) : '<span style="color:#aaa;">—</span>';
}
function row(string $label, string $value): string {
    return "<tr>
        <td style='padding:5px 12px 5px 0;color:#6b7280;font-size:12px;font-weight:600;
                   text-transform:uppercase;letter-spacing:.04em;white-space:nowrap;width:38%;
                   vertical-align:top;'>" . h($label) . "</td>
        <td style='padding:5px 0;font-size:13px;color:#1a1a2e;vertical-align:top;'>$value</td>
    </tr>";
}
function sec(string $title): string {
    return "<tr><td colspan='2' style='padding:16px 0 6px;'>
        <div style='font-size:11px;font-weight:800;color:#1a3a8c;text-transform:uppercase;
                    letter-spacing:.07em;border-bottom:2px solid #1a3a8c;padding-bottom:4px;'>
            $title
        </div>
    </td></tr>";
}

$gen_date  = date('F j, Y  g:i A');
$full_name = trim(($a['last_name'] ?? '') . ', ' . ($a['first_name'] ?? '') . ' ' .
             ($a['middle_name'] ?? '') . ' ' . ($a['suffix'] ?? ''));

$status = $a['status'] ?? 'Processing';
$status_color = match($status) {
    'Approved','Enrolled' => '#16a34a',
    'Rejected'            => '#dc2626',
    'Processing'          => '#2563eb',
    default               => '#d97706',
};

$doc_type_labels = [
    'BirthCertificate'    => 'PSA Birth Certificate',
    'ReportCard'          => 'Report Card (Form 138)',
    'GoodMoral'           => 'Good Moral Certificate',
    'Form137'             => 'Form 137',
    'MedicalCert'         => 'Medical Certificate',
    'IDPhoto'             => 'ID Photo (2×2)',
    'TranscriptOfRecords' => 'Transcript of Records',
    'NCEResult'           => 'NCE Result',
    'HonorableDismissal'  => 'Honorable Dismissal',
    'Other'               => 'Other Document',
];

// ── Stream HTML ───────────────────────────────────────────────
header('Content-Type: text/html; charset=utf-8');
ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1.0"/>
<title>Admission Summary — <?= h($full_name) ?></title>
<style>
  /* Screen styles */
  *{box-sizing:border-box;margin:0;padding:0;}
  body{font-family:'Segoe UI',Arial,sans-serif;background:#e8edf4;padding:0;margin:0;}

  /* Toolbar — hidden when printing */
  .toolbar{
    position:fixed;top:0;left:0;right:0;z-index:999;
    background:#1a3a8c;padding:10px 24px;
    display:flex;align-items:center;justify-content:space-between;
    box-shadow:0 2px 8px rgba(0,0,0,.2);
  }
  .toolbar-title{color:#fff;font-size:.9rem;font-weight:700;}
  .toolbar-actions{display:flex;gap:8px;}
  .btn-print,.btn-close{
    padding:7px 18px;border-radius:7px;font-size:.82rem;font-weight:700;
    cursor:pointer;border:none;font-family:inherit;display:inline-flex;align-items:center;gap:6px;
  }
  .btn-print{background:#22c55e;color:#fff;}
  .btn-print:hover{background:#16a34a;}
  .btn-close{background:rgba(255,255,255,.18);color:#fff;border:1.5px solid rgba(255,255,255,.35);}
  .btn-close:hover{background:rgba(255,255,255,.28);}

  /* Page wrapper */
  .page-wrap{margin-top:52px;padding:28px 20px 40px;max-width:860px;margin-left:auto;margin-right:auto;}
  .doc{background:#fff;border-radius:12px;box-shadow:0 2px 16px rgba(0,0,0,.1);overflow:hidden;}

  /* Header band */
  .doc-header{background:#1a3a8c;padding:24px 32px;text-align:center;}
  .doc-header h1{color:#fff;font-size:1.1rem;font-weight:800;letter-spacing:.02em;}
  .doc-header p{color:#c8d8f5;font-size:.8rem;margin-top:4px;}

  /* Status banner */
  .status-banner{
    display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;
    padding:14px 32px;border-bottom:1px solid #f0f2f5;background:#f8fafc;
  }
  .ref{font-size:.82rem;color:#1a3a8c;font-weight:700;}
  .ref span{font-family:monospace;background:#eff6ff;padding:2px 10px;border-radius:6px;font-size:.88rem;}
  .status-pill{padding:4px 14px;border-radius:20px;font-size:.78rem;font-weight:700;}

  /* Body */
  .doc-body{padding:28px 32px;}
  .two-col{display:grid;grid-template-columns:1fr 1fr;gap:0 32px;}
  table{width:100%;border-collapse:collapse;}

  /* Document list */
  .doc-table{width:100%;border-collapse:collapse;font-size:12px;margin-top:8px;}
  .doc-table th{background:#1a3a8c;color:#fff;padding:7px 10px;text-align:left;font-size:11px;letter-spacing:.04em;}
  .doc-table td{padding:6px 10px;border-bottom:1px solid #f0f2f5;color:#333;}
  .doc-table tr:last-child td{border-bottom:none;}
  .doc-table tr:nth-child(even) td{background:#f8fafc;}
  .pill{display:inline-block;border-radius:20px;padding:1px 8px;font-size:11px;font-weight:700;}

  /* Footer */
  .doc-footer{padding:16px 32px;border-top:1px solid #f0f2f5;background:#f8fafc;
              font-size:11px;color:#9ca3af;text-align:center;line-height:1.6;}
  .meta-row{font-size:11px;color:#9ca3af;text-align:right;padding:0 32px 16px;}

  /* ── Print styles ── */
  @media print {
    body{background:#fff!important;padding:0;margin:0;}
    .toolbar{display:none!important;}
    .page-wrap{margin:0!important;padding:0!important;max-width:none!important;}
    .doc{box-shadow:none!important;border-radius:0!important;}
    .doc-header{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .doc-table th{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .status-pill{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    @page{margin:12mm 14mm;size:A4 portrait;}
  }
</style>
</head>
<body>

<!-- Toolbar (screen only) -->
<div class="toolbar">
  <div class="toolbar-title">
    <i>&#128196;</i> Admission Summary — <?= h($full_name) ?>
  </div>
  <div class="toolbar-actions">
    <button class="btn-print" onclick="window.print()">&#128424; Save as PDF / Print</button>
    <button class="btn-close" onclick="window.close()">&#10005; Close</button>
  </div>
</div>

<div class="page-wrap">
<div class="doc">

  <!-- Header -->
  <div class="doc-header">
    <h1>BESTLINK COLLEGE OF THE PHILIPPINES</h1>
    <p>Office of the Registrar &mdash; Student Admission Summary</p>
  </div>

  <!-- Status / Ref banner -->
  <div class="status-banner">
    <div class="ref">
      Reference No: <span><?= val($a, 'ref_number') ?></span>
    </div>
    <div>
      <span class="status-pill"
            style="background:<?= $status_color ?>20;color:<?= $status_color ?>;border:1px solid <?= $status_color ?>40;">
        <?= h($status) ?>
      </span>
    </div>
  </div>

  <!-- Body -->
  <div class="doc-body">

    <!-- Two-column layout -->
    <div class="two-col">

      <!-- LEFT COLUMN -->
      <div>
        <table>
          <?= sec('1. Applicant Identity') ?>
          <?= row('Full Name',       val($a, 'first_name') . ' ' . val($a, 'middle_name') . ' ' . val($a, 'last_name') . ($a['suffix'] ? ', ' . h($a['suffix']) : '')) ?>
          <?= row('Last Name',       val($a, 'last_name')) ?>
          <?= row('First Name',      val($a, 'first_name')) ?>
          <?= row('Middle Name',     val($a, 'middle_name')) ?>
          <?= row('Suffix',          val($a, 'suffix')) ?>
          <?= row('Applicant Type',  val($a, 'applicant_type')) ?>
          <?= row('Student Type',    val($a, 'student_type')) ?>
          <?= row('Date Submitted',  val($a, 'submitted_at')) ?>

          <?= sec('2. Personal Details') ?>
          <?= row('Date of Birth',   val($a, 'birthday')) ?>
          <?= row('Sex',             val($a, 'sex')) ?>
          <?= row('Civil Status',    val($a, 'civil_status')) ?>
          <?= row('Nationality',     val($a, 'nationality')) ?>
          <?= row('Religion',        val($a, 'religion')) ?>
          <?= row('Place of Birth',  val($a, 'place_of_birth')) ?>

          <?= sec('3. Contact Information') ?>
          <?= row('Email',           val($a, 'email')) ?>
          <?= row('Mobile',          val($a, 'phone')) ?>
          <?= row('Home Address',    val($a, 'address')) ?>
        </table>
      </div>

      <!-- RIGHT COLUMN -->
      <div>
        <table>
          <?= sec('4. Academic Information') ?>
          <?= row('Campus',          val($a, 'branch')) ?>
          <?= row('Course',          val($a, 'course')) ?>
          <?= row('Year Level',      val($a, 'year_level')) ?>
          <?= row('Previous School', val($a, 'prev_school')) ?>
          <?= row('School Address',  val($a, 'prev_school_address')) ?>
          <?= row('Year Graduated',  val($a, 'grad_year')) ?>
          <?= row('General Average', val($a, 'general_average')) ?>
          <?= row('Honors / Awards', val($a, 'honors')) ?>

          <?= sec('5. Family Information') ?>
          <?php
          $father = trim(($a['father_first_name'] ?? '') . ' ' . ($a['father_middle_name'] ?? '') . ' ' . ($a['father_last_name'] ?? ''));
          $mother = trim(($a['mother_first_name'] ?? '') . ' ' . ($a['mother_middle_name'] ?? '') . ' ' . ($a['mother_last_name'] ?? ''));
          ?>
          <?= row('Father',          $father !== '' ? h($father) : '<span style="color:#aaa;">—</span>') ?>
          <?= row("Father's Occ.",   val($a, 'father_occupation')) ?>
          <?= row("Father's Phone",  val($a, 'father_phone')) ?>
          <?= row('Mother',          $mother !== '' ? h($mother) : '<span style="color:#aaa;">—</span>') ?>
          <?= row("Mother's Occ.",   val($a, 'mother_occupation')) ?>
          <?= row("Mother's Phone",  val($a, 'mother_phone')) ?>
          <?= row('Guardian',        val($a, 'guardian_name')) ?>
          <?= row('Relationship',    val($a, 'guardian_relation')) ?>
          <?= row('Guardian Phone',  val($a, 'guardian_phone')) ?>

          <?= sec('6. Emergency Contact') ?>
          <?= row('Contact Person',  val($a, 'emergency_name')) ?>
          <?= row('Relationship',    val($a, 'emergency_relation')) ?>
          <?= row('Contact No.',     val($a, 'emergency_phone')) ?>
        </table>
      </div>

    </div><!-- end two-col -->

    <!-- Documents table -->
    <div style="margin-top:24px;">
      <div style="font-size:11px;font-weight:800;color:#1a3a8c;text-transform:uppercase;
                  letter-spacing:.07em;border-bottom:2px solid #1a3a8c;padding-bottom:4px;margin-bottom:10px;">
        7. Submitted Documents
      </div>
      <?php if (empty($docs)): ?>
      <p style="font-size:12px;color:#9ca3af;font-style:italic;">No documents uploaded yet.</p>
      <?php else: ?>
      <table class="doc-table">
        <thead>
          <tr>
            <th>Document Type</th>
            <th>File Name</th>
            <th>Status</th>
            <th>Uploaded</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($docs as $doc):
            $dtype  = $doc_type_labels[$doc['document_type']] ?? $doc['document_type'];
            $dstat  = $doc['status'] ?? 'Pending';
            $dclr   = match($dstat) { 'Approved'=>'#16a34a', 'Rejected'=>'#dc2626', default=>'#d97706' };
            $dbg    = match($dstat) { 'Approved'=>'#dcfce7', 'Rejected'=>'#fee2e2', default=>'#fff7ed' };
            $dup    = substr($doc['uploaded_at'] ?? '', 0, 10);
          ?>
          <tr>
            <td><?= h($dtype) ?></td>
            <td style="color:#6b7280;font-size:11px;"><?= h($doc['file_name'] ?? '—') ?></td>
            <td>
              <span class="pill" style="background:<?= $dbg ?>;color:<?= $dclr ?>;">
                <?= h($dstat) ?>
              </span>
            </td>
            <td><?= h($dup) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>

  </div><!-- end doc-body -->

  <!-- Meta row -->
  <div class="meta-row">
    Generated: <?= h($gen_date) ?> &nbsp;|&nbsp; By: <?= h($gen_by) ?>
  </div>

  <!-- Footer -->
  <div class="doc-footer">
    This document was system-generated by the BCP Enrollment Management System.<br>
    All information was provided by the applicant during the online admission process.<br>
    <strong>Bestlink College of the Philippines</strong> &mdash; Office of the Registrar
  </div>

</div><!-- end doc -->
</div><!-- end page-wrap -->

<script>
// If opened inside an iframe (from document_review.php), notify parent of the blob URL
// so the download button works. If opened standalone, do nothing extra.
if (window.parent && window.parent !== window) {
    // Parent already has a blob URL — no extra action needed.
    // The print button is visible inside the iframe header bar.
}
</script>
</body>
</html>
<?php
// ── Capture HTML, save to disk, update DB, then flush ────────
$html = ob_get_clean();

// Write file to disk
file_put_contents($out_file, $html);

// Save / update DB record
$ins = $conn->prepare(
    "INSERT INTO generated_documents (pre_reg_id, file_name, file_path, generated_by)
     VALUES (?,?,?,?)
     ON DUPLICATE KEY UPDATE file_name=VALUES(file_name), file_path=VALUES(file_path),
       generated_at=NOW(), generated_by=VALUES(generated_by)"
);
if (!$ins) {
    // Fallback for hosts without ON DUPLICATE KEY support issues
    $ins = $conn->prepare(
        "INSERT IGNORE INTO generated_documents (pre_reg_id, file_name, file_path, generated_by)
         VALUES (?,?,?,?)"
    );
}
if ($ins) {
    $ins->bind_param('isss', $pre_reg_id, $fname, $rel_path, $gen_by);
    $ins->execute(); $ins->close();
}
$conn->close();

// Stream to browser
echo $html;
