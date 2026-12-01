<?php
// reset-password.php - PRG flow: validate token, set new password

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (isset($_SESSION['username'])) { header('Location: dashboard.php'); exit(); }

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$token = $_GET['token'] ?? '';

// Validate token on GET load
$tokenValid = false;
$tokenUser  = null;

if ($token !== '') {
    $stmt = $conn->prepare("SELECT userID, userFirstname FROM tbl_users WHERE passwordResetToken = ? AND passwordResetExpires IS NOT NULL AND passwordResetExpires > NOW() LIMIT 1");
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $res = $stmt->get_result();
    $tokenUser = $res->fetch_assoc();
    $stmt->close();

    if ($tokenUser) {
        $tokenValid = true;
    } else {
        $flash = ['type' => 'danger', 'msg' => 'Invalid or expired password reset link. Please request a new one.'];
    }
}

// Handle password reset POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $token = trim($_POST['token'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    $errors = [];

    if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/', $password)) {
        $errors['password'] = 'Password must be at least 8 characters and include lowercase, uppercase, number, and symbol.';
    }
    if ($password !== $confirm) {
        $errors['confirm_password'] = 'Passwords do not match.';
    }

    // Verify token again
    $vrfy = $conn->prepare("SELECT userID FROM tbl_users WHERE passwordResetToken = ? AND passwordResetExpires IS NOT NULL AND passwordResetExpires > NOW() LIMIT 1");
    $vrfy->bind_param('s', $token);
    $vrfy->execute();
    $vrfyRes = $vrfy->get_result();
    $userRow = $vrfyRes->fetch_assoc();
    $vrfy->close();

    if (!$userRow) {
        $errors['general'] = 'Invalid or expired password reset link. Please request a new one.';
    }

    if (empty($errors)) {
        $hashed = password_hash($password, PASSWORD_DEFAULT);
        $uid = (int)$userRow['userID'];

        $upd = $conn->prepare("UPDATE tbl_users SET userPassword = ?, passwordResetToken = NULL, passwordResetExpires = NULL WHERE userID = ?");
        $upd->bind_param('si', $hashed, $uid);

        if ($upd->execute()) {
            // Log the password change
            app_log_password_change($conn, $uid, 'Password reset via forgot-password flow');

            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Password reset successfully! You can now sign in with your new password.'];
            session_write_close();
            header('Location: login.php');
            exit;
        } else {
            $errors['general'] = 'An error occurred. Please try again.';
        }
        $upd->close();
    }

    // Re-fetch token user for display
    $tokenUser = $userRow ? ['userID' => $userRow['userID']] : null;
    $tokenValid = !empty($tokenUser);
}

if (!$tokenValid && $token !== '') {
    // Token was provided but invalid -> redirect to forgot-password with flash
    $_SESSION['flash'] = $flash ?? ['type' => 'danger', 'msg' => 'Invalid or expired password reset link. Please request a new one.'];
    session_write_close();
    header('Location: forgot-password.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Reset Password - Digital Thesis Repository</title>

  <link rel="stylesheet" href="bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="vendor/fontawesome-free/css/all.min.css">
  <link rel="stylesheet" href="css/pages/login.css">

  <style>
    .apple-password-wrap{ position:relative; }
    .apple-password-wrap .apple-input{ padding-right: 44px; }
    .apple-toggle-password{
      position:absolute;
      right:12px;
      top:50%;
      transform:translateY(-50%);
      border:0;
      background:transparent;
      padding:0;
      line-height:1;
      cursor:pointer;
      color: inherit;
      opacity:.75;
    }
    .apple-toggle-password:hover{ opacity:1; }
    .apple-toggle-password:focus{ outline: none; }

    .field-error {
      color: #dc3545;
      font-size: 12px;
      margin-top: 3px;
    }
    .apple-input.error {
      border-color: #dc3545;
    }
    .apple-input.error:focus {
      box-shadow: 0 0 0 3px rgba(220,53,69,.2);
    }
  </style>
</head>
<body>
  <div class="apple-container">
    <div class="apple-login-card">
      <?php if ($flash && $tokenValid): ?>
        <div id="flash" class="apple-alert apple-alert-<?= htmlspecialchars($flash['type'] ?? 'info') ?> fade show" role="alert">
          <?php if (($flash['type'] ?? '') === 'success'): ?>
            <i class="fas fa-check-circle me-2"></i>
          <?php elseif (($flash['type'] ?? '') === 'danger'): ?>
            <i class="fas fa-exclamation-circle me-2"></i>
          <?php else: ?>
            <i class="fas fa-info-circle me-2"></i>
          <?php endif; ?>
          <?= htmlspecialchars($flash['msg'] ?? '') ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($errors['general'])): ?>
        <div class="apple-alert apple-alert-danger fade show" role="alert">
          <i class="fas fa-exclamation-circle me-2"></i><?= htmlspecialchars($errors['general']) ?>
        </div>
      <?php endif; ?>

      <div class="apple-header">
        <div class="apple-logo">
          <i class="fas fa-lock-open"></i>
        </div>
        <h1 class="apple-title">Reset Password</h1>
        <p class="apple-subtitle">Choose a new password for your account</p>
      </div>

      <form method="post" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

        <div class="apple-form-group">
          <label for="password" class="apple-form-label">New Password</label>
          <div class="apple-password-wrap">
            <input type="password" class="apple-input<?= !empty($errors['password']) ? ' error' : '' ?>" id="password" name="password"
                   placeholder="New password" required />
            <button type="button" class="apple-toggle-password" id="togglePassword"
                    aria-label="Show password" title="Show password">
              <i class="fas fa-eye"></i>
            </button>
          </div>
          <?php if (!empty($errors['password'])): ?>
            <div class="field-error"><?= htmlspecialchars($errors['password']) ?></div>
          <?php endif; ?>
        </div>

        <div class="apple-form-group">
          <label for="confirm_password" class="apple-form-label">Confirm New Password</label>
          <div class="apple-password-wrap">
            <input type="password" class="apple-input<?= !empty($errors['confirm_password']) ? ' error' : '' ?>" id="confirm_password" name="confirm_password"
                   placeholder="Confirm new password" required />
            <button type="button" class="apple-toggle-password" id="toggleConfirmPassword"
                    aria-label="Show password" title="Show password">
              <i class="fas fa-eye"></i>
            </button>
          </div>
          <?php if (!empty($errors['confirm_password'])): ?>
            <div class="field-error"><?= htmlspecialchars($errors['confirm_password']) ?></div>
          <?php endif; ?>
        </div>

        <button type="submit" class="apple-button apple-button-primary">
          <i class="fas fa-check me-2"></i>Reset Password
        </button>
      </form>

      <div class="apple-footer">
        <p class="apple-footer-text">
          <a href="login.php" style="color:var(--apple-blue);font-weight:600;text-decoration:none;">
            <i class="fas fa-arrow-left me-1"></i>Back to Sign In
          </a>
        </p>
        <p class="apple-footer-text mt-2">&copy; <?= date('Y') ?> Digital Thesis Repository</p>
      </div>
    </div>
  </div>

  <script src="bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>
  <script>
    (function() {
      function setupToggle(btnId, inputId) {
        var btn = document.getElementById(btnId);
        var inp = document.getElementById(inputId);
        if (!btn || !inp) return;
        btn.addEventListener('click', function() {
          var type = inp.getAttribute('type') === 'password' ? 'text' : 'password';
          inp.setAttribute('type', type);
          var icon = this.querySelector('i');
          if (icon) {
            icon.className = type === 'password' ? 'fas fa-eye' : 'fas fa-eye-slash';
          }
          btn.setAttribute('aria-label', type === 'password' ? 'Show password' : 'Hide password');
          btn.setAttribute('title', type === 'password' ? 'Show password' : 'Hide password');
        });
      }
      setupToggle('togglePassword', 'password');
      setupToggle('toggleConfirmPassword', 'confirm_password');
    })();
  </script>
</body>
</html>
