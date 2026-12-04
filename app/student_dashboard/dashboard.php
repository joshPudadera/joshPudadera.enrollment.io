<?php
session_start();
require_once __DIR__ . '/../shared/db.php';
if (empty($_SESSION['user_id']))          { header('Location: ../auth/signin.php'); exit; }
if ($_SESSION['role'] !== 'student')      { header('Location: ../admin_dashboard/dashboard.php'); exit; }
if (!empty($_SESSION['must_set_password'])){ header('Location: ../auth/set_password.php'); exit; }

$uid          = (int)$_SESSION['user_id'];
$sess_first   = htmlspecialchars($_SESSION['first_name'] ?? '');
$sess_last    = htmlspecialchars($_SESSION['last_name']  ?? '');
$sess_initial = strtoupper(substr($_SESSION['first_name'] ?? 'U', 0, 1));

// My application status
$my_app        = null;
$my_enr        = null;
$my_docs_count = 0;
if (enrollment_tables_exist($conn)) {
    $r = $conn->prepare("SELECT * FROM pre_registrations WHERE user_id=? ORDER BY submitted_at DESC LIMIT 1");
    $r->bind_param('i', $uid); $r->execute();
    $my_app = $r->get_result()->fetch_assoc(); $r->close();

    // Fallback: find by email when user_id was NULL at submission time
    if (!$my_app) {
        $er = $conn->query("SELECT email FROM users WHERE id=$uid LIMIT 1");
        if ($er && $erow = $er->fetch_assoc()) {
            $esc_email = $conn->real_escape_string($erow['email']);
            $r2 = $conn->query(
                "SELECT * FROM pre_registrations
                 WHERE email='$esc_email' AND (user_id IS NULL OR user_id=0)
                 ORDER BY submitted_at DESC LIMIT 1"
            );
            if ($r2 && $my_app = $r2->fetch_assoc()) {
                $conn->query("UPDATE pre_registrations SET user_id=$uid WHERE id=" . (int)$my_app['id']);
            }
        }
    }

    if ($my_app) {
        $r2 = $conn->query("SELECT COUNT(*) c FROM enrollment_documents WHERE pre_reg_id={$my_app['id']}");
        if ($r2) $my_docs_count = (int)$r2->fetch_assoc()['c'];

        // Fetch enrollment record (Student ID, section, year level)
        $er3 = $conn->query(
            "SELECT id_number, section, year_level, school_year, semester
             FROM enrollments WHERE pre_reg_id={$my_app['id']} LIMIT 1"
        );
        if ($er3) $my_enr = $er3->fetch_assoc();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>My Dashboard – BCP Student Portal</title>
  <link rel="stylesheet" href="../css/dashboard.css"/>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"/>
</head>
<body>
<?php $APP_ROOT='../'; $ACTIVE_NAV='home'; require_once __DIR__.'/sidebar.php'; ?>

<div class="main">
  <div class="topbar">
    <button class="hamburger" id="hamburgerBtn"><i class="fa-solid fa-bars"></i></button>
    <span class="topbar-spacer"></span>
    <div class="topbar-right">
      <a href="account.php" class="avatar" title="Account Settings"><?= $sess_initial ?></a>
    </div>
  </div>

  <div class="content">
    <div class="page-title-bar">
      <h2 class="page-title"><i class="fa-solid fa-gauge"></i>Dashboard</h2>
    </div>

    <!-- ── Student ID / Section banner ───────────────────────────
         Shown first — only when an enrollment record (ID) exists.   -->
    <?php if ($my_enr): ?>
    <div style="background:linear-gradient(135deg,#1a3a8c 0%,#2563eb 100%);
                border-radius:12px;padding:22px 28px;margin:20px;
                box-shadow:0 4px 20px rgba(37,99,235,.28);">

      <!-- Top row: ID badge + details + course pill -->
      <div style="display:flex;align-items:center;gap:20px;flex-wrap:wrap;justify-content:space-between;">

        <!-- Left: icon + ID number -->
        <div style="display:flex;align-items:center;gap:16px;min-width:0;">
          <div style="width:54px;height:54px;border-radius:50%;flex-shrink:0;
                      background:rgba(255,255,255,.18);
                      display:flex;align-items:center;justify-content:center;">
            <i class="fa-solid fa-id-badge" style="font-size:1.6rem;color:#fff;"></i>
          </div>
          <div style="min-width:0;">
            <div style="font-size:.62rem;color:rgba(255,255,255,.65);font-weight:600;
                        text-transform:uppercase;letter-spacing:.08em;margin-bottom:4px;">
              Student ID Number
            </div>
            <div style="font-size:1.5rem;font-weight:800;color:#fff;
                        letter-spacing:.1em;font-family:'Courier New',monospace;
                        white-space:nowrap;">
              <?= htmlspecialchars($my_enr['id_number']) ?>
            </div>
          </div>
        </div>

        <!-- Middle: Section · Year Level · School Year -->
        <div style="display:flex;gap:28px;flex-wrap:wrap;align-items:center;">

          <div style="text-align:center;">
            <div style="font-size:.6rem;color:rgba(255,255,255,.6);text-transform:uppercase;
                        letter-spacing:.06em;margin-bottom:5px;">Section</div>
            <div style="font-size:1rem;font-weight:700;color:#fff;">
              <?php if ($my_enr['section'] && $my_enr['section'] !== 'TBA'): ?>
                <?= htmlspecialchars($my_enr['section']) ?>
              <?php else: ?>
                <span style="font-style:italic;opacity:.5;font-size:.82rem;">TBA</span>
              <?php endif; ?>
            </div>
          </div>

          <div style="text-align:center;">
            <div style="font-size:.6rem;color:rgba(255,255,255,.6);text-transform:uppercase;
                        letter-spacing:.06em;margin-bottom:5px;">Year Level</div>
            <div style="font-size:1rem;font-weight:700;color:#fff;">
              <?= htmlspecialchars($my_enr['year_level'] ?: ($my_app['year_level'] ?? '—')) ?>
            </div>
          </div>

          <?php if (!empty($my_enr['school_year'])): ?>
          <div style="text-align:center;">
            <div style="font-size:.6rem;color:rgba(255,255,255,.6);text-transform:uppercase;
                        letter-spacing:.06em;margin-bottom:5px;">School Year</div>
            <div style="font-size:.88rem;font-weight:700;color:#fff;">
              <?= htmlspecialchars($my_enr['school_year']) ?>
              <?php if (!empty($my_enr['semester'])): ?>
              <span style="opacity:.65;font-weight:500;font-size:.8rem;">
                · <?= htmlspecialchars($my_enr['semester']) ?> Sem
              </span>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; ?>

        </div>

        <!-- Right: course pill + link -->
        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:8px;flex-shrink:0;">
          <span style="background:rgba(255,255,255,.18);color:#fff;padding:5px 16px;
                       border-radius:20px;font-size:.75rem;font-weight:700;white-space:nowrap;">
            <?= htmlspecialchars(str_replace('Bachelor of Science in ','BS ',$my_app['course'])) ?>
          </span>
          <a href="enrollment.php"
             style="font-size:.72rem;color:rgba(255,255,255,.7);text-decoration:none;
                    display:inline-flex;align-items:center;gap:5px;
                    transition:color .15s;"
             onmouseover="this.style.color='#fff'"
             onmouseout="this.style.color='rgba(255,255,255,.7)'">
            <i class="fa-solid fa-arrow-right"></i> Full enrollment details
          </a>
        </div>

      </div>
    </div>

    <?php elseif ($my_app && in_array($my_app['status'], ['Processing','Approved'])): ?>
    <!-- Application submitted/validated but no ID assigned yet -->
    <div style="background:#eff6ff;border:1.5px dashed #93c5fd;border-radius:12px;
                padding:16px 22px;margin-bottom:20px;
                display:flex;align-items:center;gap:14px;">
      <i class="fa-solid fa-clock" style="font-size:1.3rem;color:#2563eb;flex-shrink:0;"></i>
      <div>
        <div style="font-size:.85rem;font-weight:700;color:#1a3a8c;margin-bottom:3px;">
          Student ID &amp; Section — Pending Assignment
        </div>
        <div style="font-size:.78rem;color:#555;line-height:1.6;">
          <?php if ($my_app['status'] === 'Processing'): ?>
          Your application is under review. Once validated by the registrar, grade assignment and section placement will begin.
          <?php else: ?>
          Your application has been validated. The registrar is processing your grade assignment and section placement.
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- ── Info cards row ──────────────────────────────────────── -->
    <div class="info-row">
      <div class="info-card" style="flex:2;min-width:180px;">
        <div class="card-label"><i class="fa-solid fa-user-graduate"></i> Welcome</div>
        <div class="card-name"><?= $sess_first . ' ' . $sess_last ?></div>
        <div class="card-detail">
          Student · BCP Student Portal<br>
          <span style="font-size:.72rem;color:#aaa;">A.Y. 2025–2026</span>
        </div>
      </div>

      <div class="info-card" style="min-width:150px;">
        <div class="card-label"><i class="fa-solid fa-graduation-cap"></i> Application</div>
        <?php if ($my_app):
          $enr_label = $my_enr ? 'Enrolled' : match($my_app['status']) {
            'Approved'=>'Validated','Rejected'=>'Rejected',
            'Processing'=>'Under Review',default=>'Pending'
          };
          $sc = match($enr_label) {
            'Validated'=>'#2563eb','Rejected'=>'#ef4444','Enrolled'=>'#16a34a',default=>'#f59e0b'
          }; ?>
        <div class="card-amount" style="color:<?= $sc ?>;font-size:1.1rem;">
          <?= $enr_label ?>
        </div>
        <div class="card-detail"><?= htmlspecialchars(str_replace('Bachelor of Science in ','BS ',$my_app['course'])) ?></div>
        <a href="enrollment.php" class="card-btn" style="margin-top:8px;">
          <i class="fa-solid fa-arrow-right"></i> View Details
        </a>
        <?php else: ?>
        <div class="card-detail" style="margin-top:8px;">No application yet.</div>
        <a href="../enroll/index.php" class="card-btn" style="margin-top:8px;">
          <i class="fa-solid fa-plus"></i> Apply Now
        </a>
        <?php endif; ?>
      </div>

      <div class="info-card" style="min-width:130px;">
        <div class="card-label"><i class="fa-solid fa-file-lines"></i> Documents</div>
        <div class="card-amount"><?= $my_docs_count ?></div>
        <div class="card-detail">Filed with registrar</div>
        <a href="../requirements/index.php" class="card-btn" style="margin-top:8px;">
          <i class="fa-solid fa-upload"></i> Upload More
        </a>
      </div>
    </div>

    <!-- ── Quick links ──────────────────────────────────────────── -->
    <div class="form-card">
      <h3>Quick Actions</h3>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px;margin-top:14px;">
        <?php $links = [
          ['enrollment.php',                    'fa-graduation-cap',       '#2563eb','My Enrollment',    'View application status'],
          ['requirements.php',                  'fa-upload',               '#7c3aed','Submit Docs',      'Upload requirements'],
          ['../schedule_tab/class_schedule.php','fa-calendar-days',        '#059669','Schedule',         'Class & exam schedule'],
          ['account.php',                       'fa-user-gear',            '#d97706','Account',          'Change password & profile'],
          ['../enroll/index.php',               'fa-file-pen',             '#0891b2','New Application',  'Start enrollment'],
          ['../auth/signin.php',                'fa-right-from-bracket',   '#dc2626','Sign Out',         'End your session'],
        ];
        foreach ($links as [$href,$icon,$color,$title,$sub]): ?>
        <a href="<?= $href ?>"
           style="display:flex;flex-direction:column;gap:6px;background:#fff;
                  border:1.5px solid #e8edf4;border-radius:10px;padding:16px;
                  text-decoration:none;transition:box-shadow .15s,border-color .15s;"
           onmouseover="this.style.borderColor='<?= $color ?>';this.style.boxShadow='0 4px 16px rgba(0,0,0,.1)'"
           onmouseout="this.style.borderColor='#e8edf4';this.style.boxShadow=''">
          <i class="fa-solid <?= $icon ?>" style="font-size:1.3rem;color:<?= $color ?>;"></i>
          <span style="font-size:.85rem;font-weight:700;color:#1a1a2e;"><?= $title ?></span>
          <span style="font-size:.72rem;color:#888;"><?= $sub ?></span>
        </a>
        <?php endforeach; ?>
      </div>
    </div>

  </div>
  <div class="footer">eLearning Commons &copy; 2026</div>
</div>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script src="../js/dashboard.js"></script>
</body></html>
<?php $conn->close(); ?>
