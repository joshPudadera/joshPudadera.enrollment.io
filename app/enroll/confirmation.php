<?php
session_start();
$ref = $_SESSION['enroll_ref'] ?? null;
if (!$ref) { header('Location: index.php'); exit; }

$cred_username = $_SESSION['enroll_username'] ?? '';
$cred_pass     = $_SESSION['enroll_pass']     ?? '';
$cred_email_ok = $_SESSION['enroll_email_ok'] ?? false;
$cred_error   = $_SESSION['enroll_error']    ?? '';

unset($_SESSION['enroll_ref'], $_SESSION['enroll_username'], $_SESSION['enroll_pass'],
      $_SESSION['enroll_email_ok'], $_SESSION['enroll_error']);

$current_step = 7;
include __DIR__ . '/header.php';
$logged_in = !empty($_SESSION['user_id']);
?>

<div class="enroll-body">
  <div class="enroll-card" style="text-align:center;">

    <div class="success-icon">
      <i class="fa-solid fa-circle-check"></i>
    </div>

    <div class="success-title">Application Submitted!</div>

    <p class="success-sub">
      Your enrollment application has been received and is now
      <strong>pending review</strong>. Please keep your reference number.
    </p>

    <div class="ref-number">
      Reference No: <?= htmlspecialchars($ref) ?>
    </div>

    <?php if ($cred_username): ?>
    <!-- ── Credentials box ── -->
    <div style="background:#f0fdf4;border:1.5px solid #86efac;border-radius:10px;
                padding:20px 24px;margin:0 auto 24px;max-width:460px;text-align:left;">
      <div style="display:flex;align-items:flex-start;gap:14px;">
        <i class="fa-solid fa-id-card"
           style="font-size:1.4rem;color:#16a34a;flex-shrink:0;margin-top:3px;"></i>
        <div style="width:100%;">
          <div style="font-size:.9rem;font-weight:700;color:#15803d;margin-bottom:10px;">
            Your student account is ready
          </div>
          <table style="font-size:.85rem;width:100%;border-collapse:collapse;">
            <tr>
              <td style="color:#555;padding:4px 12px 4px 0;white-space:nowrap;">Username</td>
              <td><code style="background:#dcfce7;padding:3px 8px;border-radius:5px;font-size:.85rem;color:#166534;"><?= htmlspecialchars($cred_username) ?></code></td>
            </tr>
            <tr>
              <td style="color:#555;padding:4px 12px 4px 0;white-space:nowrap;">Temp Password</td>
              <td><code style="background:#dcfce7;padding:3px 8px;border-radius:5px;font-size:.85rem;color:#166534;"><?= htmlspecialchars($cred_pass) ?></code></td>
            </tr>
          </table>
          <p style="font-size:.78rem;color:#555;margin:10px 0 0;line-height:1.6;">
            You will be prompted to change your password on first login.
            <?php if ($cred_email_ok): ?>
              A copy has been sent to your email.
            <?php else: ?>
              <strong>Save these credentials now</strong> — the email could not be sent at this time.
            <?php endif; ?>
          </p>
        </div>
      </div>
    </div>
    <?php else: ?>
    <!-- ── Fallback: account creation failed, show email notice ── -->
    <div style="background:<?= $cred_error ? '#fff1f2' : '#eff6ff' ?>;
                border:1.5px solid <?= $cred_error ? '#fca5a5' : '#bfdbfe' ?>;
                border-radius:10px;padding:20px 24px;margin:0 auto 24px;max-width:440px;text-align:left;">
      <div style="display:flex;align-items:flex-start;gap:14px;">
        <i class="fa-solid <?= $cred_error ? 'fa-triangle-exclamation' : 'fa-envelope' ?>"
           style="font-size:1.4rem;color:<?= $cred_error ? '#dc2626' : '#2563eb' ?>;flex-shrink:0;margin-top:3px;"></i>
        <div style="width:100%;">
          <div style="font-size:.9rem;font-weight:700;color:<?= $cred_error ? '#b91c1c' : '#1a3a8c' ?>;margin-bottom:6px;">
            <?= $cred_error ? 'Account could not be created' : 'Account setup pending' ?>
          </div>
          <div style="font-size:.82rem;color:#555;line-height:1.65;">
            <?php if ($cred_error): ?>
            Your application was saved, but the account creation step failed.<br><br>
            <span style="display:block;background:#fee2e2;border-radius:6px;padding:8px 12px;
                         font-size:.72rem;color:#7f1d1d;font-family:monospace;
                         word-break:break-word;margin-bottom:10px;">
              <?= htmlspecialchars($cred_error) ?>
            </span>
            <span style="color:#888;">Please report this message to the administrator.</span>
            <?php else: ?>
            Your application was submitted. An admin will process your account shortly.<br><br>
            <span style="color:#888;">
              <i class="fa-solid fa-clock"></i>
              Review typically takes <strong>1–3 business days</strong>.
            </span>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <p style="font-size:.8rem;color:#888;margin-bottom:24px;">
      While waiting for approval, you can already log in and submit your required documents.
    </p>

    <div class="enroll-actions" style="justify-content:center;flex-wrap:wrap;gap:12px;">
      <a href="index.php" class="btn-back">
        <i class="fa-solid fa-rotate-left"></i> Apply Again
      </a>
      <?php if ($logged_in): ?>
      <a href="../requirements/index.php" class="btn-proceed">
        <i class="fa-solid fa-upload"></i> Submit Requirements
      </a>
      <?php else: ?>
      <a href="../requirements/index.php" class="btn-proceed">
        <i class="fa-solid fa-upload"></i> Submit Requirements
      </a>
      <?php endif; ?>
    </div>

  </div>
</div>

</body>
</html>
