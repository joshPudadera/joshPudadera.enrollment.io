<?php
session_start();
require_once __DIR__ . '/../shared/db.php';
require_enrollment_tables($conn);
if (empty($_SESSION['user_id'])) { header('Location: ../auth/signin.php'); exit; }
if (!is_admin_or_staff()) { header('Location: ../auth/signin.php'); exit; }
$sess_initial = strtoupper(substr($_SESSION['first_name'] ?? 'U', 0, 1));

// ── Ensure required columns ──────────────────────────────────
@$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS cross_status ENUM('Unchecked','Flagged','Cleared') NOT NULL DEFAULT 'Unchecked'");
@$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS grade_confirmed TINYINT(1) NOT NULL DEFAULT 0");
@$conn->query("ALTER TABLE pre_registrations ADD COLUMN IF NOT EXISTS confirmed_year_level VARCHAR(50) DEFAULT NULL");

// ── Step 6 of 7: ID Generation ───────────────────────────────
// Gate:  p.status = 'Approved'
//        AND p.grade_confirmed = 1   (grade level confirmed in Step 4)
//        AND e.id IS NULL            (no enrollment row yet)
// Section is NOT required — section assignment happens AFTER ID generation (Step 7).
// After: Creates enrollment row with official ID number → fires external API.

$search        = trim($_GET['q']      ?? '');
$filter_course = trim($_GET['course'] ?? '');
$rows_per_page = 10;
$page          = max(1, (int)($_GET['page'] ?? 1));

$pending_where = "p.status = 'Approved' AND e.id IS NULL";
if ($search) {
    $esc = $conn->real_escape_string($search);
    $pending_where .= " AND (p.first_name LIKE '%$esc%' OR p.last_name LIKE '%$esc%'
                            OR p.ref_number LIKE '%$esc%')";
}
if ($filter_course) {
    $esc = $conn->real_escape_string($filter_course);
    $pending_where .= " AND p.course LIKE '%$esc%'";
}

$pending_count = (int)$conn->query(
    "SELECT COUNT(*) c
     FROM pre_registrations p
     LEFT JOIN enrollments e ON e.pre_reg_id = p.id
     WHERE $pending_where"
)->fetch_assoc()['c'];

$pending_pages = max(1, (int)ceil($pending_count / $rows_per_page));
$page          = min($page, $pending_pages);
$offset        = ($page - 1) * $rows_per_page;

$apps = [];
$res = $conn->query(
    "SELECT p.*
     FROM pre_registrations p
     LEFT JOIN enrollments e ON e.pre_reg_id = p.id
     WHERE $pending_where
     ORDER BY p.submitted_at ASC
     LIMIT $rows_per_page OFFSET $offset"
);
if ($res) while ($r = $res->fetch_assoc()) $apps[] = $r;

// For returnees, look up old enrollment ID from students table by name
foreach ($apps as &$app) {
    $app['old_id_number'] = null;
    if (strtolower(trim($app['student_type'] ?? '')) === 'returnee') {
        $fn_e = $conn->real_escape_string(trim($app['first_name']));
        $ln_e = $conn->real_escape_string(trim($app['last_name']));
        $pid  = (int)$app['id'];
        $old = $conn->query(
            "SELECT e.id_number
             FROM students s
             LEFT JOIN enrollments e ON e.pre_reg_id = s.pre_reg_id
             WHERE LOWER(TRIM(s.first_name)) = LOWER('$fn_e')
               AND LOWER(TRIM(s.last_name))  = LOWER('$ln_e')
               AND s.pre_reg_id != $pid
               AND e.id_number IS NOT NULL
             ORDER BY e.enrolled_at DESC
             LIMIT 1"
        );
        if ($old && $row = $old->fetch_assoc()) {
            $app['old_id_number'] = $row['id_number'];
        }
    }
}
unset($app);

// Recently generated (last 20)
$enrolled = [];
$res2 = $conn->query(
    "SELECT e.*, p.first_name, p.last_name
     FROM enrollments e
     JOIN pre_registrations p ON e.pre_reg_id = p.id
     ORDER BY e.enrolled_at DESC LIMIT 20"
);
if ($res2) while ($r = $res2->fetch_assoc()) $enrolled[] = $r;

// Info counts for banners
$not_grade = (int)$conn->query(
    "SELECT COUNT(*) c FROM pre_registrations WHERE status='Approved' AND grade_confirmed=0"
)->fetch_assoc()['c'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>ID Generation – BCP</title>
  <link rel="stylesheet" href="../css/dashboard.css"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"/>
  <style>
    .btn-primary, .btn-approve, .btn-reject, .btn-secondary {
      font-family: 'Segoe UI', sans-serif; font-size: .82rem; font-weight: 700;
      cursor: pointer; border: none; border-radius: 8px; padding: 8px 18px;
      display: inline-flex; align-items: center; gap: 7px;
      text-decoration: none; transition: background .15s, box-shadow .15s;
    }
    .btn-primary  { background: #1a3a8c; color: #fff; }
    .btn-primary:hover  { background: #142d6e; box-shadow: 0 2px 8px rgba(26,58,140,.35); }
    .btn-approve  { background: #16a34a; color: #fff; }
    .btn-approve:hover  { background: #15803d; }
    .btn-secondary { background: #f3f4f6; color: #444; border: 1.5px solid #d0d7e2; }
    .btn-secondary:hover { background: #e5e7eb; }
  </style>
</head>
<body>
<?php $APP_ROOT = '../'; $ACTIVE_NAV = 'enrollment'; require_once __DIR__ . '/../admin_dashboard/sidebar.php'; ?>

<div class="main">
  <div class="topbar">
    <button class="hamburger" id="hamburgerBtn"><i class="fa-solid fa-bars"></i></button>
    <span class="topbar-spacer"></span>
    <div class="topbar-right">
      <div class="search-wrap"><input type="text" placeholder="Search..."/><i class="fa-solid fa-magnifying-glass"></i></div>
      <a href="../admin_dashboard/account.php" class="avatar"><?= $sess_initial ?></a>
    </div>
  </div>

  <div class="content">
    <div class="page-title-bar">
      <h2 class="page-title"><i class="fa-solid fa-id-badge"></i> ID Number Generation</h2>
    </div>

    <!-- Pending ID generation -->
    <div class="crud-card">
      <form method="GET" style="padding:0 0 16px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <div class="search-wrap" style="flex:1;min-width:200px;max-width:320px;">
          <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search name or ref no.…"/>
          <i class="fa-solid fa-magnifying-glass"></i>
        </div>
        <select name="course" style="height:36px;border:1px solid #ddd;border-radius:8px;padding:0 10px;font-size:.82rem;background:#fff;">
          <option value="">All Courses</option>
          <?php foreach(['Information Technology','Computer Engineering','Library Information Science',
                          'Psychology','Elementary Education','Technology and Livelihood Education',
                          'Secondary Education','Physical Education','Criminology',
                          'Accounting Information System','Entrepreneurship',
                          'Marketing Management','Human Resource Management','Financial Management',
                          'Office Administration','Tourism Management','Hospitality Management'] as $c): ?>
          <option value="<?= $c ?>" <?= str_contains($filter_course,$c)?'selected':'' ?>><?= $c ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="btn-primary" style="padding:6px 14px;font-size:.8rem;">
          <i class="fa-solid fa-filter"></i> Filter
        </button>
        <?php if($search||$filter_course): ?>
        <a href="id_generation.php" class="btn-secondary" style="padding:6px 12px;font-size:.8rem;text-decoration:none;">Clear</a>
        <?php endif; ?>
      </form>
      <div class="crud-header">
        <h3>Ready for ID Generation <span style="font-size:.75rem;font-weight:400;color:#888;">(<?= $pending_count ?>)</span></h3>
      </div>
      <table class="crud-table">
        <thead>
          <tr>
            <th>Name</th><th>Course</th><th>Year Level</th><th>Applicant Type</th><th>Submitted</th><th>Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($apps): foreach ($apps as $app):
            $yr   = $app['confirmed_year_level'] ?: $app['year_level'];
            $atype = $app['applicant_type'] ?? null;
            $stype = $app['student_type']   ?? null;
            $old_id = $app['old_id_number'] ?? null;
            $is_returnee = strtolower(trim($stype ?? '')) === 'returnee';
            $type_cfg = [
                'College'     => ['#dcfce7','#16a34a'],
                'Senior High' => ['#eff6ff','#2563eb'],
                'Octoberian'  => ['#faf5ff','#7c3aed'],
                'Transferee'  => ['#fff7ed','#d97706'],
            ][$atype] ?? ['#f3f4f6','#6b7280'];
            $stype_colors = [
                'New Regular' => ['#dcfce7','#16a34a'],
                'Transferee'  => ['#fff7ed','#d97706'],
                'Returnee'    => ['#faf5ff','#7c3aed'],
            ];
            [$sbg,$sclr] = $stype_colors[$stype] ?? ['#f3f4f6','#6b7280'];
          ?>
          <tr style="<?= ($is_returnee && $old_id) ? 'background:#fdf8ff;' : '' ?>">
            <td>
              <strong><?= htmlspecialchars($app['first_name'].' '.$app['last_name']) ?></strong>
              <div style="font-size:.7rem;color:#aaa;margin-top:1px;">Ref: <?= htmlspecialchars($app['ref_number'] ?? '—') ?></div>
              <?php if ($is_returnee && $old_id): ?>
              <div style="margin-top:5px;display:inline-flex;align-items:center;gap:6px;
                          background:#ede9fe;border:1px solid #c4b5fd;border-radius:6px;
                          padding:4px 9px;font-size:.7rem;color:#5b21b6;font-weight:600;">
                <i class="fa-solid fa-rotate-left"></i>
                Returnee · Past ID:
                <code style="background:#fff;padding:1px 6px;border-radius:4px;letter-spacing:.04em;">
                  <?= htmlspecialchars($old_id) ?>
                </code>
              </div>
              <?php endif; ?>
            </td>
            <td style="font-size:.78rem;"><?= htmlspecialchars(preg_replace('/Bachelor of Science in /i','BS ',$app['course'])) ?></td>
            <td><?= htmlspecialchars($yr) ?></td>
            <td>
              <div style="display:flex;flex-direction:column;gap:4px;align-items:flex-start;">
                <?php if ($atype): ?>
                <span style="background:<?= $type_cfg[0] ?>;color:<?= $type_cfg[1] ?>;
                             border-radius:20px;padding:2px 8px;font-size:.68rem;font-weight:700;">
                  <?= htmlspecialchars($atype) ?>
                </span>
                <?php endif; ?>
                <?php if ($stype): ?>
                <span style="background:<?= $sbg ?>;color:<?= $sclr ?>;
                             border-radius:20px;padding:2px 8px;font-size:.68rem;font-weight:700;">
                  <?= htmlspecialchars($stype) ?>
                </span>
                <?php endif; ?>
              </div>
            </td>
            <td style="font-size:.75rem;color:#888;"><?= date('M d, Y', strtotime($app['submitted_at'])) ?></td>
            <td>
              <?php if ($is_returnee && $old_id): ?>
              <!-- Returnee: offer choice of old ID or new ID -->
              <div style="display:flex;flex-direction:column;gap:6px;">
                <button class="btn-gen-id btn-reuse-id"
                        style="background:#7c3aed;color:#fff;border:none;border-radius:7px;
                               padding:7px 14px;font-size:.78rem;font-weight:700;cursor:pointer;
                               display:inline-flex;align-items:center;gap:5px;"
                        data-id="<?= (int)$app['id'] ?>"
                        data-name="<?= htmlspecialchars($app['first_name'].' '.$app['last_name']) ?>"
                        data-course="<?= htmlspecialchars($app['course']) ?>"
                        data-year="<?= htmlspecialchars($yr) ?>"
                        data-old-id="<?= htmlspecialchars($old_id) ?>"
                        data-reuse="1">
                  <i class="fa-solid fa-rotate-left"></i> Use Old ID
                </button>
                <button class="btn-gen-id btn-new-id"
                        style="background:#1a3a8c;color:#fff;border:none;border-radius:7px;
                               padding:7px 14px;font-size:.78rem;font-weight:700;cursor:pointer;
                               display:inline-flex;align-items:center;gap:5px;"
                        data-id="<?= (int)$app['id'] ?>"
                        data-name="<?= htmlspecialchars($app['first_name'].' '.$app['last_name']) ?>"
                        data-course="<?= htmlspecialchars($app['course']) ?>"
                        data-year="<?= htmlspecialchars($yr) ?>"
                        data-old-id="<?= htmlspecialchars($old_id) ?>"
                        data-reuse="0">
                  <i class="fa-solid fa-wand-magic-sparkles"></i> Generate New
                </button>
              </div>
              <?php else: ?>
              <button class="btn-gen-id"
                      data-id="<?= (int)$app['id'] ?>"
                      data-name="<?= htmlspecialchars($app['first_name'].' '.$app['last_name']) ?>"
                      data-course="<?= htmlspecialchars($app['course']) ?>"
                      data-year="<?= htmlspecialchars($yr) ?>"
                      data-reuse="0"
                      style="background:#1a3a8c;color:#fff;border:none;border-radius:7px;
                             padding:7px 14px;font-size:.78rem;font-weight:700;cursor:pointer;
                             display:inline-flex;align-items:center;gap:5px;">
                <i class="fa-solid fa-wand-magic-sparkles"></i> Generate ID
              </button>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; else: ?>
          <tr><td colspan="6" style="text-align:center;padding:28px;color:#aaa;">
            <?php if ($not_grade > 0): ?>
              No students ready yet — complete Grade Assignment first.
            <?php else: ?>
              No students pending ID generation.
            <?php endif; ?>
          </td></tr>
          <?php endif; ?>
        </tbody>
      </table>
      <?php if ($pending_pages > 1): ?>
      <div class="crud-pagination">
        <?php
        $qs = http_build_query(['q'=>$search,'course'=>$filter_course]);
        if ($page>1) echo "<a href='?$qs&page=".($page-1)."' class='pg-btn pg-label'>&laquo; Prev</a>";
        for ($p=max(1,$page-2);$p<=min($pending_pages,$page+2);$p++)
            echo "<a href='?$qs&page=$p' class='pg-btn".($p===$page?' active':'')."'>$p</a>";
        if ($page<$pending_pages) echo "<a href='?$qs&page=".($page+1)."' class='pg-btn pg-label'>Next &raquo;</a>";
        ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Recently generated -->
    <div class="crud-card">
      <div class="crud-header"><h3>Recently Generated IDs</h3></div>
      <table class="crud-table">
        <thead>
          <tr>
            <th>ID Number</th><th>Name</th><th>Course</th><th>Year</th><th>Section</th><th>Date</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($enrolled): foreach ($enrolled as $e): ?>
          <tr>
            <td><strong style="color:#2563eb;"><?= htmlspecialchars($e['id_number']) ?></strong></td>
            <td><?= htmlspecialchars($e['first_name'].' '.$e['last_name']) ?></td>
            <td style="font-size:.75rem;"><?= htmlspecialchars(preg_replace('/Bachelor of Science in /i','BS ',$e['course'])) ?></td>
            <td><?= htmlspecialchars($e['year_level']) ?></td>
            <td>
              <?php if (!empty($e['section']) && $e['section'] !== 'TBA'): ?>
              <code style="font-size:.73rem;background:#eff6ff;color:#2563eb;padding:2px 7px;border-radius:4px;">
                <?= htmlspecialchars($e['section']) ?>
              </code>
              <?php else: ?>
              <span style="color:#f59e0b;font-size:.72rem;font-weight:600;">
                <i class="fa-solid fa-clock"></i> Awaiting Section
              </span>
              <?php endif; ?>
            </td>
            <td style="font-size:.75rem;color:#888;"><?= date('M d, Y', strtotime($e['enrolled_at'])) ?></td>
          </tr>
          <?php endforeach; else: ?>
          <tr><td colspan="6" style="text-align:center;padding:24px;color:#aaa;">No IDs generated yet.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

  </div>
  <div class="footer">eLearning Commons &copy; 2026</div>
</div>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- Confirm Modal -->
<div class="modal-overlay" id="genConfirmModal">
  <div class="modal" style="max-width:420px;width:90%;padding:28px 28px 20px;">
    <h3 style="font-size:1rem;font-weight:700;color:#1a1a2e;margin-bottom:8px;">Generate Student ID</h3>
    <p id="genConfirmMsg" style="font-size:.88rem;color:#555;margin-bottom:20px;line-height:1.5;"></p>
    <div style="display:flex;gap:10px;justify-content:flex-end;">
      <button id="genConfirmCancel" style="background:#f3f4f6;color:#444;border:1.5px solid #d0d7e2;border-radius:8px;padding:9px 20px;font-size:.85rem;font-weight:600;cursor:pointer;font-family:'Segoe UI',sans-serif;">Cancel</button>
      <button id="genConfirmOk" style="background:#1a3a8c;color:#fff;border:none;border-radius:8px;padding:9px 20px;font-size:.85rem;font-weight:700;cursor:pointer;font-family:'Segoe UI',sans-serif;">Generate ID</button>
    </div>
  </div>
</div>

<!-- Result Modal -->
<div class="modal-overlay" id="genResultModal">
  <div class="modal" style="max-width:420px;width:90%;padding:28px;text-align:center;">
    <i id="genResultIcon" class="fa-solid fa-circle-check" style="font-size:2.5rem;color:#16a34a;display:block;margin-bottom:14px;"></i>
    <h3 id="genResultTitle" style="font-size:1rem;font-weight:700;color:#1a1a2e;margin-bottom:8px;"></h3>
    <p id="genResultMsg" style="font-size:.88rem;color:#555;margin-bottom:20px;line-height:1.5;"></p>
    <button id="genResultClose" style="background:#1a3a8c;color:#fff;border:none;border-radius:8px;padding:10px 32px;font-size:.88rem;font-weight:700;cursor:pointer;font-family:'Segoe UI',sans-serif;">
      OK — Go to Section Assignment
    </button>
  </div>
</div>

<script src="../js/dashboard.js"></script>
<script>
(function() {
    var API           = '../shared/enrollment_actions.php';
    var confirmModal  = document.getElementById('genConfirmModal');
    var confirmMsg    = document.getElementById('genConfirmMsg');
    var confirmOk     = document.getElementById('genConfirmOk');
    var confirmCancel = document.getElementById('genConfirmCancel');
    var resultModal   = document.getElementById('genResultModal');
    var resultIcon    = document.getElementById('genResultIcon');
    var resultTitle   = document.getElementById('genResultTitle');
    var resultMsg     = document.getElementById('genResultMsg');
    var resultClose   = document.getElementById('genResultClose');
    var _pendingBtn   = null;

    function showConfirm(msg, btn) {
        confirmMsg.textContent = msg;
        confirmModal.classList.add('active');
        _pendingBtn = btn;
    }
    function hideConfirm() {
        confirmModal.classList.remove('active');
        _pendingBtn = null;
    }
    function showResult(success, title, msg) {
        resultIcon.className   = success ? 'fa-solid fa-circle-check' : 'fa-solid fa-circle-xmark';
        resultIcon.style.color = success ? '#16a34a' : '#dc2626';
        resultTitle.textContent = title;
        resultMsg.textContent   = msg;
        resultModal.classList.add('active');
    }

    confirmCancel.addEventListener('click', hideConfirm);
    confirmModal.addEventListener('click', function(e) {
        if (e.target === confirmModal) hideConfirm();
    });

    confirmOk.addEventListener('click', function() {
        var btn = _pendingBtn;
        hideConfirm();
        if (!btn) return;

        var reuse = btn.getAttribute('data-reuse') === '1';
        btn.disabled  = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> ' + (reuse ? 'Restoring…' : 'Generating…');

        var fd = new FormData();
        fd.append('action',     'generate_id');
        fd.append('pre_reg_id', btn.getAttribute('data-id'));
        fd.append('course',     btn.getAttribute('data-course'));
        fd.append('year_level', btn.getAttribute('data-year'));
        if (btn.getAttribute('data-reuse') === '1') {
            fd.append('reuse_id', btn.getAttribute('data-old-id'));
        }

        fetch(API, { method: 'POST', body: fd })
            .then(function(r) { return r.text(); })
            .then(function(text) {
                var data;
                try { data = JSON.parse(text); }
                catch(e) {
                    btn.disabled  = false;
                    btn.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles"></i> Generate ID';
                    showResult(false, 'Server Error', text.substring(0, 300));
                    return;
                }
                if (data.success) {
                    var reuse = btn.getAttribute('data-reuse') === '1';
                    showResult(true,
                        reuse ? 'Old ID Restored!' : 'ID Generated!',
                        'Student ID: ' + data.id_number +
                        (reuse ? '\n\nThe student\'s previous ID has been linked to their new enrollment.' :
                                 '\n\nSection assignment can now be completed in the next step.')
                    );
                    resultClose.onclick = function() {
                        resultModal.classList.remove('active');
                        window.location.href = 'section_assignment.php';
                    };
                } else {
                    btn.disabled  = false;
                    btn.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles"></i> Generate ID';
                    showResult(false, 'Error', data.message);
                    resultClose.onclick = function() { resultModal.classList.remove('active'); };
                }
            })
            .catch(function() {
                btn.disabled  = false;
                btn.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles"></i> Generate ID';
                showResult(false, 'Request Failed', 'Could not reach the server.');
                resultClose.onclick = function() { resultModal.classList.remove('active'); };
            });
    });

    resultClose.addEventListener('click', function() { resultModal.classList.remove('active'); });
    resultModal.addEventListener('click', function(e) {
        if (e.target === resultModal) resultModal.classList.remove('active');
    });

    document.querySelectorAll('.btn-gen-id').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var reuse  = btn.getAttribute('data-reuse') === '1';
            var oldId  = btn.getAttribute('data-old-id') || '';
            var name   = btn.getAttribute('data-name');
            var msg = reuse
                ? 'Restore previous ID <strong>' + oldId + '</strong> for ' + name + '?\n\nThis will link the old student ID to their new enrollment record.'
                : (oldId
                    ? 'Generate a <strong>new</strong> student ID for ' + name + '?\n\nTheir previous ID (' + oldId + ') will not be used.'
                    : 'Generate a student ID for ' + name + '?\n\nSection assignment will be done in the next step.');
            confirmMsg.innerHTML = msg.replace(/\n\n/g, '<br><br>');
            confirmModal.classList.add('active');
            _pendingBtn = btn;
        });
    });
}());
</script>
</body>
</html>
<?php $conn->close(); ?>
