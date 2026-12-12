<?php
// ============================================================
//  REDACT_DOCUMENT.PHP  (shared/)
//  Draws black rectangles over PII zones on a Birth Certificate.
//
//  Strategy:
//    1. Try Python + Pillow (best quality, all platforms)
//    2. Fall back to pure PHP GD (works on any PHP host with gd extension)
//
//  The PHP GD fallback means redaction works even when Python
//  is unavailable or proc_open is disabled by the host.
// ============================================================

function redact_document(string $abs_input, string $doc_type): array {

    if (!file_exists($abs_input)) {
        return ['success' => false, 'error' => 'Input file not found: ' . $abs_input];
    }

    $ext = strtolower(pathinfo($abs_input, PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        return ['success' => false,
                'error'   => 'PDF redaction is not supported. Upload a JPG or PNG scan.'];
    }

    $dir     = dirname($abs_input);
    $base    = pathinfo($abs_input, PATHINFO_FILENAME);
    $abs_out = $dir . DIRECTORY_SEPARATOR . $base . '_redacted.' . $ext;

    // ── 1. Try Python ──────────────────────────────────────────
    if (function_exists('proc_open')) {
        $python = _find_python();
        if ($python) {
            $py_script   = __DIR__ . DIRECTORY_SEPARATOR . 'redact_document.py';
            $descriptors = [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']];
            $cmd_array   = [$python, $py_script, 'redact', $abs_input, $abs_out, $doc_type];
            $process     = proc_open($cmd_array, $descriptors, $pipes);

            if (is_resource($process)) {
                fclose($pipes[0]);
                $stdout    = stream_get_contents($pipes[1]);
                $stderr    = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit_code = proc_close($process);

                $raw        = trim($stdout . "\n" . $stderr);
                $json_start = strrpos($raw, '{');
                $json_str   = $json_start !== false ? substr($raw, $json_start) : $raw;
                $parsed     = json_decode($json_str, true);

                if ($exit_code === 0 && $parsed && ($parsed['success'] ?? false) && file_exists($abs_out)) {
                    return ['success' => true, 'redacted_path' => $abs_out, 'original_path' => $abs_input, 'doc_type' => $doc_type];
                }
                // Python failed — fall through to GD
                error_log('[BCP Redact] Python failed (exit ' . $exit_code . '): ' . $raw . ' — falling back to GD');
            }
        }
    }

    // ── 2. PHP GD fallback ─────────────────────────────────────
    return _redact_gd($abs_input, $abs_out, $doc_type, $ext);
}

// ── Locate Python executable ──────────────────────────────────
function _find_python(): ?string {
    $candidates = [
        // Linux / cPanel hosting
        '/usr/bin/python3',
        '/usr/local/bin/python3',
        '/usr/bin/python',
        '/usr/local/bin/python',
        '/opt/python3/bin/python3',
        '/opt/cpanel/ea-python311/root/usr/bin/python3',
        '/opt/cpanel/ea-python310/root/usr/bin/python3',
        // Windows XAMPP
        'C:\\Program Files\\Python312\\python.exe',
        'C:\\Program Files\\Python311\\python.exe',
        'C:\\Program Files\\Python310\\python.exe',
        'C:\\Python312\\python.exe',
        'C:\\Python311\\python.exe',
        'python3',
        'python',
    ];

    foreach ($candidates as $c) {
        // Absolute path — just check it exists
        if (str_starts_with($c, '/') || str_contains($c, ':\\')) {
            if (file_exists($c) && is_executable($c)) return $c;
            continue;
        }
        // Short name — probe with proc_open (no shell)
        if (!function_exists('proc_open')) continue;
        $ph = [['pipe','r'],['pipe','w'],['pipe','w']];
        $pr = @proc_open([$c, '--version'], $ph, $pipes2);
        if (is_resource($pr)) {
            fclose($pipes2[0]); fclose($pipes2[1]); fclose($pipes2[2]);
            if (proc_close($pr) === 0) return $c;
        }
    }
    return null;
}

// ── Pure PHP GD redaction ─────────────────────────────────────
// Draws solid black rectangles over PII zones using the same
// percentage-based coordinates as redact_document.py.
function _redact_gd(string $abs_input, string $abs_out, string $doc_type, string $ext): array {
    if (!extension_loaded('gd')) {
        return ['success' => false, 'error' => 'Neither Python nor PHP GD extension is available on this server.'];
    }

    // Load image
    $img = null;
    switch ($ext) {
        case 'jpg': case 'jpeg': $img = @imagecreatefromjpeg($abs_input); break;
        case 'png':              $img = @imagecreatefrompng($abs_input);  break;
        default:
            return ['success' => false, 'error' => 'Unsupported image type for GD redaction: ' . $ext];
    }
    if (!$img) {
        return ['success' => false, 'error' => 'GD could not load image: ' . $abs_input];
    }

    $W = imagesx($img);
    $H = imagesy($img);
    $black = imagecolorallocate($img, 0, 0, 0);

    // Only apply zones for supported types; others get skipped
    $zones_map = [
        'BirthCertificate' => [
            // Header
            [0.08,0.075,0.28,0.025],[0.57,0.075,0.38,0.025],[0.08,0.100,0.56,0.025],
            // Child name (1)
            [0.06,0.128,0.30,0.030],[0.37,0.128,0.26,0.030],[0.64,0.128,0.30,0.030],
            // Sex, DOB (2-3)
            [0.07,0.158,0.12,0.024],[0.36,0.158,0.08,0.024],[0.45,0.158,0.14,0.024],[0.60,0.158,0.09,0.024],
            // Place of birth (4)
            [0.06,0.183,0.88,0.028],[0.06,0.210,0.88,0.025],
            // Type, order, weight (5a-d)
            [0.07,0.237,0.14,0.022],[0.07,0.260,0.32,0.022],[0.42,0.260,0.22,0.022],
            // Mother name (6)
            [0.06,0.300,0.30,0.030],[0.37,0.300,0.26,0.030],[0.64,0.300,0.30,0.030],
            // Mother citizenship, religion (7-8)
            [0.06,0.332,0.30,0.025],[0.42,0.332,0.28,0.025],
            // Children counts (9a-c)
            [0.07,0.360,0.10,0.022],[0.29,0.360,0.10,0.022],[0.56,0.360,0.10,0.022],
            // Mother occupation, age (10-11)
            [0.06,0.385,0.35,0.025],[0.58,0.385,0.12,0.025],
            // Mother residence (12)
            [0.06,0.408,0.88,0.025],[0.06,0.430,0.88,0.022],
            // Father name (13)
            [0.06,0.465,0.30,0.030],[0.37,0.465,0.26,0.030],[0.64,0.465,0.30,0.030],
            // Father citizenship, religion (14-15)
            [0.06,0.498,0.30,0.025],[0.42,0.498,0.28,0.025],
            // Father occupation, age (16-17)
            [0.06,0.523,0.35,0.025],[0.58,0.523,0.12,0.025],
            // Marriage date/place (18)
            [0.06,0.555,0.88,0.028],
            // Time of birth (19a)
            [0.46,0.605,0.14,0.022],
            // Attendant block (19b)
            [0.06,0.643,0.38,0.028],[0.06,0.668,0.38,0.025],
            [0.42,0.643,0.52,0.025],[0.42,0.665,0.52,0.025],
            [0.06,0.692,0.30,0.022],[0.42,0.690,0.22,0.022],
            // Informant block (20)
            [0.06,0.718,0.38,0.028],[0.06,0.743,0.38,0.025],
            [0.42,0.718,0.52,0.025],[0.42,0.740,0.52,0.025],
            [0.06,0.765,0.30,0.022],[0.42,0.763,0.22,0.022],
            // Prepared by (21)
            [0.06,0.800,0.36,0.030],[0.06,0.830,0.36,0.025],
            [0.06,0.853,0.36,0.022],[0.06,0.875,0.20,0.020],
            // Received by (22)
            [0.42,0.800,0.52,0.030],[0.42,0.830,0.52,0.025],
            [0.42,0.853,0.52,0.022],[0.42,0.875,0.22,0.020],
        ],
        'Form137' => [
            // Header: student name, LRN, DOB, sex, address (top ~20%)
            [0.08,0.040,0.55,0.030],   // Student name
            [0.68,0.040,0.28,0.030],   // LRN
            [0.08,0.072,0.25,0.028],   // Date of birth
            [0.40,0.072,0.08,0.028],   // Age
            [0.52,0.072,0.08,0.028],   // Sex
            [0.08,0.102,0.88,0.028],   // Address line 1
            [0.08,0.130,0.88,0.028],   // Address line 2 / parent name
            [0.08,0.158,0.55,0.028],   // Parent/guardian name
            [0.65,0.158,0.30,0.028],   // Parent occupation
            [0.08,0.186,0.88,0.025],   // Parent address
            // Footer: adviser signature, school head (bottom ~12%)
            [0.06,0.880,0.42,0.030],   // Adviser signature/name
            [0.52,0.880,0.42,0.030],   // School head signature/name
            [0.06,0.910,0.30,0.025],   // Adviser date
            [0.52,0.910,0.30,0.025],   // School head date
        ],
        'ReportCard' => [
            [0.18,0.055,0.43,0.030],[0.68,0.055,0.28,0.030],[0.18,0.092,0.23,0.028],
            [0.44,0.092,0.09,0.028],[0.57,0.092,0.09,0.028],[0.18,0.125,0.37,0.028],
            [0.61,0.125,0.37,0.028],[0.12,0.158,0.86,0.028],[0.12,0.880,0.31,0.026],
            [0.63,0.880,0.34,0.026],[0.12,0.908,0.23,0.022],
        ],
        'GoodMoral' => [
            [0.10,0.295,0.80,0.040],[0.10,0.355,0.80,0.040],[0.10,0.415,0.80,0.038],
            [0.25,0.778,0.50,0.032],[0.25,0.812,0.50,0.028],
        ],
    ];

    $zones = $zones_map[$doc_type] ?? [];
    foreach ($zones as [$xp, $yp, $wp, $hp]) {
        $x0 = max(0, (int)($xp * $W));
        $y0 = max(0, (int)($yp * $H));
        $x1 = min($W - 1, (int)(($xp + $wp) * $W));
        $y1 = min($H - 1, (int)(($yp + $hp) * $H));
        imagefilledrectangle($img, $x0, $y0, $x1, $y1, $black);
    }

    // Save
    $ok = false;
    switch ($ext) {
        case 'jpg': case 'jpeg': $ok = imagejpeg($img, $abs_out, 92); break;
        case 'png':              $ok = imagepng($img, $abs_out);       break;
    }
    imagedestroy($img);

    if (!$ok || !file_exists($abs_out)) {
        return ['success' => false, 'error' => 'GD could not save redacted image to: ' . $abs_out];
    }

    return ['success' => true, 'redacted_path' => $abs_out, 'original_path' => $abs_input, 'doc_type' => $doc_type];
}
