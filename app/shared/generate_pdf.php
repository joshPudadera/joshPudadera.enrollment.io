<?php
// ============================================================
//  GENERATE_PDF.PHP  (shared/)
//  Generates a PDF admission summary from pre_registrations.
//  POST params:  pre_reg_id — integer ID
//  On success:   streams the PDF as a download/inline response.
//  On error:     returns JSON {success:false, error:"..."}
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
$cols = [
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS middle_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS suffix VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS sex VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS civil_status VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS nationality VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS religion VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS place_of_birth VARCHAR(200) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS address VARCHAR(300) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS grad_year VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS general_average VARCHAR(20) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS honors VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS emergency_name VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS emergency_relation VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS emergency_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS branch VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS prev_school_address VARCHAR(200) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS student_type VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS father_first_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS father_last_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS father_middle_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS father_occupation VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS father_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS mother_first_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS mother_last_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS mother_middle_name VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS mother_occupation VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS mother_phone VARCHAR(30) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS guardian_name VARCHAR(150) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS guardian_relation VARCHAR(80) DEFAULT NULL",
    "ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS guardian_phone VARCHAR(30) DEFAULT NULL",
];
foreach ($cols as $sql) @$conn->query($sql);

// ── Fetch applicant ───────────────────────────────────────────
$stmt = $conn->prepare("SELECT * FROM pre_registrations WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $pre_reg_id);
$stmt->execute();
$applicant = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$applicant) fail('Applicant not found (ID: ' . $pre_reg_id . ')');

// ── Fetch documents ───────────────────────────────────────────
$dres = $conn->prepare(
    "SELECT document_type, file_name, status, ai_result, ai_inspected_at, uploaded_at
     FROM enrollment_documents WHERE pre_reg_id = ? ORDER BY uploaded_at ASC"
);
$dres->bind_param('i', $pre_reg_id);
$dres->execute();
$doc_rows = $dres->get_result()->fetch_all(MYSQLI_ASSOC);
$dres->close();

// ── Build payload ─────────────────────────────────────────────
$payload = [
    'applicant' => [
        'ref_number'          => $applicant['ref_number']          ?? '',
        'first_name'          => $applicant['first_name']          ?? '',
        'last_name'           => $applicant['last_name']           ?? '',
        'middle_name'         => $applicant['middle_name']         ?? '',
        'suffix'              => $applicant['suffix']              ?? '',
        'birthday'            => $applicant['birthday']            ?? '',
        'sex'                 => $applicant['sex']                 ?? '',
        'civil_status'        => $applicant['civil_status']        ?? '',
        'nationality'         => $applicant['nationality']         ?? 'Filipino',
        'religion'            => $applicant['religion']            ?? '',
        'place_of_birth'      => $applicant['place_of_birth']      ?? '',
        'email'               => $applicant['email']               ?? '',
        'phone'               => $applicant['phone']               ?? '',
        'address'             => $applicant['address']             ?? '',
        'course'              => $applicant['course']              ?? '',
        'year_level'          => $applicant['year_level']          ?? '',
        'branch'              => $applicant['branch']              ?? '',
        'applicant_type'      => $applicant['applicant_type']      ?? '',
        'student_type'        => $applicant['student_type']        ?? '',
        'transfer_year_level' => $applicant['transfer_year_level'] ?? '',
        'prev_school'         => $applicant['prev_school']         ?? '',
        'prev_school_address' => $applicant['prev_school_address'] ?? '',
        'grad_year'           => $applicant['grad_year']           ?? '',
        'general_average'     => $applicant['general_average']     ?? '',
        'honors'              => $applicant['honors']              ?? '',
        'father_first_name'   => $applicant['father_first_name']   ?? '',
        'father_last_name'    => $applicant['father_last_name']    ?? '',
        'father_middle_name'  => $applicant['father_middle_name']  ?? '',
        'father_occupation'   => $applicant['father_occupation']   ?? '',
        'father_phone'        => $applicant['father_phone']        ?? '',
        'mother_first_name'   => $applicant['mother_first_name']   ?? '',
        'mother_last_name'    => $applicant['mother_last_name']    ?? '',
        'mother_middle_name'  => $applicant['mother_middle_name']  ?? '',
        'mother_occupation'   => $applicant['mother_occupation']   ?? '',
        'mother_phone'        => $applicant['mother_phone']        ?? '',
        'guardian_name'       => $applicant['guardian_name']       ?? '',
        'guardian_relation'   => $applicant['guardian_relation']   ?? '',
        'guardian_phone'      => $applicant['guardian_phone']      ?? '',
        'emergency_name'      => $applicant['emergency_name']      ?? '',
        'emergency_relation'  => $applicant['emergency_relation']  ?? '',
        'emergency_phone'     => $applicant['emergency_phone']     ?? '',
        'submitted_at'        => $applicant['submitted_at']        ?? '',
        'status'              => $applicant['status']              ?? '',
    ],
    'documents'    => $doc_rows,
    'generated_at' => date('Y-m-d H:i:s'),
    'generated_by' => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')),
];

// ── Locate Python + script ────────────────────────────────────
$py_script  = __DIR__ . '/generate_pdf.py';
$output_dir = __DIR__ . '/../admin/generated_docs/';
if (!is_dir($output_dir)) mkdir($output_dir, 0755, true);

$safe_name   = preg_replace('/[^a-zA-Z0-9_-]/', '_',
                   trim(($applicant['last_name'] ?? 'Unknown') . '_' . ($applicant['first_name'] ?? '')));
$output_file = $output_dir . 'admission_' . $safe_name . '_' . $pre_reg_id . '.pdf';

$tmp_json = tempnam(sys_get_temp_dir(), 'pdf_') . '.json';
file_put_contents($tmp_json, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

// ── Find Python ───────────────────────────────────────────────
$python_candidates = [
    'C:\\Program Files\\Python312\\python.exe',
    'C:\\Program Files\\Python311\\python.exe',
    'C:\\Program Files\\Python310\\python.exe',
    'C:\\Python312\\python.exe',
    'python3', 'python',
];
$python_bin = 'python';
foreach ($python_candidates as $c) {
    if (str_contains($c, '\\')) {
        if (file_exists($c)) { $python_bin = $c; break; }
    } else {
        $ph = [['pipe','r'],['pipe','w'],['pipe','w']];
        $pr = proc_open([$c, '--version'], $ph, $pp);
        if (is_resource($pr)) { $rc = proc_close($pr); if ($rc === 0) { $python_bin = $c; break; } }
    }
}

$descriptors = [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']];
$proc        = proc_open([$python_bin, $py_script, $tmp_json, $output_file], $descriptors, $pipes);
if (!is_resource($proc)) { @unlink($tmp_json); fail('Failed to start Python process.'); }

fclose($pipes[0]);
$py_out  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
fclose($pipes[1]); fclose($pipes[2]);
$py_exit = proc_close($proc);
@unlink($tmp_json);

if ($py_exit !== 0 || !file_exists($output_file)) {
    fail('PDF generation failed: ' . trim($py_out));
}

// ── Save record to generated_documents ───────────────────────
@$conn->query("CREATE TABLE IF NOT EXISTS generated_documents (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pre_reg_id   INT UNSIGNED NOT NULL UNIQUE,
    file_name    VARCHAR(300) NOT NULL,
    file_path    VARCHAR(500) NOT NULL,
    generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    generated_by VARCHAR(150) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$rel_path    = 'admin/generated_docs/' . basename($output_file);
$gen_by      = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
$fname_store = basename($output_file);

// ── Save record (non-critical — PDF is already on disk) ───────
// Use REPLACE INTO which works regardless of unique index state,
// and wrap everything so a DB error never blocks the PDF stream.
try {
    $ins = $conn->prepare(
        "REPLACE INTO generated_documents (pre_reg_id, file_name, file_path, generated_by)
         VALUES (?,?,?,?)"
    );
    if ($ins) {
        $ins->bind_param('isss', $pre_reg_id, $fname_store, $rel_path, $gen_by);
        $ins->execute();
        $ins->close();
    }
} catch (Throwable $e) {
    error_log('[BCP] generate_pdf: DB record save failed: ' . $e->getMessage());
}
$conn->close();

// ── Stream PDF ────────────────────────────────────────────────
// Use inline so the browser opens it directly (view in site).
// The JS will also open it in the modal viewer.
$inline = ($_GET['inline'] ?? '0') === '1';
header('Content-Type: application/pdf');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') .
       '; filename="' . basename($output_file) . '"');
header('Content-Length: ' . filesize($output_file));
header('Cache-Control: private, max-age=3600');
readfile($output_file);
exit;
