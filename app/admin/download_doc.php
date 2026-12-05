<?php
// Securely serves a generated document (HTML or DOCX) to admin/staff.
session_start();
require_once __DIR__ . '/../shared/db.php';
if (empty($_SESSION['user_id']) || !is_admin_or_staff()) {
    http_response_code(403); die('Access denied.');
}

$id = (int)($_GET['id'] ?? 0);
if (!$id) { http_response_code(400); die('Missing document ID.'); }

$stmt = $conn->prepare("SELECT file_name, file_path FROM generated_documents WHERE id=? LIMIT 1");
$stmt->bind_param('i', $id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
$conn->close();

if (!$row) { http_response_code(404); die('Document record not found.'); }

// Resolve absolute path — file_path is relative to the app root
$abs = rtrim(realpath(__DIR__ . '/..'), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
     . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($row['file_path'], '/\\'));

if (!file_exists($abs)) {
    http_response_code(404);
    die('File not found on disk. It may have been deleted. Re-generate the document from Document Review.');
}

$ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));

// Determine content-type and disposition
switch ($ext) {
    case 'html':
    case 'htm':
        $mime        = 'text/html; charset=utf-8';
        $disposition = 'inline'; // open in browser so user can print → save as PDF
        break;
    case 'pdf':
        $mime        = 'application/pdf';
        $disposition = 'inline';
        break;
    case 'docx':
        $mime        = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $disposition = 'attachment';
        break;
    default:
        $mime        = 'application/octet-stream';
        $disposition = 'attachment';
}

header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . basename($row['file_name']) . '"');
header('Content-Length: ' . filesize($abs));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($abs);
exit;
