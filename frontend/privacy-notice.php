<?php
// privacy-notice.php — public Privacy Notice page (RA 10173). No login required.
require_once __DIR__ . '/../backend/includes/privacy.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Privacy Notice - Digital Thesis Repository</title>
  <link rel="stylesheet" href="bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="vendor/fontawesome-free/css/all.min.css">
  <link rel="stylesheet" href="css/pages/login.css">
  <style>
    .apple-login-card.privacy-card { max-width: 820px; }
    .privacy-notice { font-size: 14px; line-height: 1.6; }
    .privacy-notice h6 { font-weight: 700; color: var(--apple-blue); }
    .privacy-notice ul { padding-left: 1.2rem; }
    .privacy-notice li { margin-bottom: 4px; }
  </style>
</head>
<body>
  <div class="apple-container">
    <div class="apple-login-card privacy-card">
      <div class="apple-header" style="margin-bottom:1.5rem;">
        <div class="apple-logo"><i class="fas fa-user-shield"></i></div>
        <h1 class="apple-title" style="font-size:1.6rem;">Privacy Notice</h1>
        <p class="apple-subtitle">Data Privacy Act of 2012 (RA 10173)</p>
      </div>

      <?php include __DIR__ . '/../backend/includes/privacy_notice_content.php'; ?>

      <div class="apple-footer mt-4">
        <p class="apple-footer-text">
          <a href="signup.php" class="inline-link" style="color:var(--apple-blue);">Back to Sign Up</a>
          &nbsp;&middot;&nbsp;
          <a href="login.php" class="inline-link" style="color:var(--apple-blue);">Sign In</a>
        </p>
      </div>
    </div>
  </div>
</body>
</html>
