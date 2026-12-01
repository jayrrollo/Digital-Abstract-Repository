<?php
// forgot-password.php - PRG flow: user enters email, receives a password-reset link

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

$env = parse_ini_file(__DIR__ . '/../backend/.env');

define('SMTP_HOST',   $env['SMTP_HOST']   ?? 'smtp.gmail.com');
define('SMTP_PORT',   (int)($env['SMTP_PORT'] ?? 587));
define('SMTP_USER',   $env['SMTP_USER']   ?? '');
define('SMTP_PASS',   $env['SMTP_PASS']   ?? '');
define('SMTP_FROM_EMAIL', $env['SMTP_FROM_EMAIL'] ?? 'noreply@citycollegeoftagaytay.edu.ph');
define('SMTP_FROM_NAME', $env['SMTP_FROM_NAME'] ?? 'City College of Tagaytay Digital Thesis Repository');

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (isset($_SESSION['username'])) { header('Location: dashboard.php'); exit(); }

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$showSuccess = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!rate_limit_check('forgotpw_' . $ip, 3, 900)) {
        $_SESSION['flash'] = ['type'=>'danger','msg'=>'Too many password reset requests. Please try again in 15 minutes.'];
        session_write_close();
        header('Location: forgot-password.php'); exit;
    }

    $email = trim($_POST['email'] ?? '');

    if ($email === '') {
        $_SESSION['flash'] = ['type'=>'danger','msg'=>'Please enter your email address.'];
        session_write_close();
        header('Location: forgot-password.php'); exit;
    }

    // Look up the user by email (case-insensitive via lowercase comparison)
    $stmt = $conn->prepare("SELECT userID, userName, userFirstname, userStatus FROM tbl_users WHERE LOWER(userEmail) = LOWER(?) LIMIT 1");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $res = $stmt->get_result();
    $user = $res->fetch_assoc();
    $stmt->close();

    if (!$user) {
        // Don't reveal whether email exists; show generic success
        $showSuccess = true;
    } elseif (strcasecmp($user['userStatus'], 'Inactive') === 0) {
        // Account inactive - still show generic success to avoid enumeration
        $showSuccess = true;
    } elseif (!SMTP_USER || !SMTP_PASS) {
        // SMTP not configured — still show generic success
        $showSuccess = true;
    } else {
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', time() + 3600); // 1 hour expiry

        $upd = $conn->prepare("UPDATE tbl_users SET passwordResetToken = ?, passwordResetExpires = ? WHERE userID = ?");
        $upd->bind_param('ssi', $token, $expires, $user['userID']);
        $upd->execute();
        $upd->close();

        require_once __DIR__ . '/../backend/libs/PHPMailer/PHPMailer.php';
        require_once __DIR__ . '/../backend/libs/PHPMailer/SMTP.php';
        require_once __DIR__ . '/../backend/libs/PHPMailer/Exception.php';

        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = SMTP_HOST;
            $mail->SMTPAuth   = true;
            $mail->Username   = SMTP_USER;
            $mail->Password   = SMTP_PASS;
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = SMTP_PORT;

            $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
            $mail->addAddress($email, $user['userFirstname']);

            $directory = dirname($_SERVER['SCRIPT_NAME']);
            $directory = str_replace('\\', '/', $directory);
            $directory = rtrim($directory, '/');
            $resetLink = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                . "://{$_SERVER['HTTP_HOST']}" . $directory . "/reset-password.php?token=" . urlencode($token);

            $mail->isHTML(true);
            $mail->Subject = 'Password Reset - City College of Tagaytay Digital Thesis Repository';
            $mail->Body    = "
                <h2>Password Reset Request</h2>
                <p>Hi <strong>" . htmlspecialchars($user['userFirstname']) . "</strong>,</p>
                <p>We received a request to reset your password. Click the button below to set a new password:</p>
                <p style='text-align:center;'>
                    <a href='{$resetLink}'
                       style='display:inline-block;padding:12px 30px;background:#800000;color:#fff;text-decoration:none;border-radius:6px;font-size:16px;'>
                        Reset Password
                    </a>
                </p>
                <p>Or copy and paste this link in your browser:</p>
                <p style='word-break:break-all;'>{$resetLink}</p>
                <p><small>This link will expire in 1 hour. If you did not request a password reset, please ignore this email.</small></p>
            ";
            $mail->AltBody = "Reset your password here: {$resetLink} (expires in 1 hour)";
            $mail->send();
        } catch (Exception $e) {
            error_log("PHPMailer forgot-password error: " . $mail->ErrorInfo);
        }

        $showSuccess = true;
    }

    if ($showSuccess) {
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'If an account with that email exists, a password reset link has been sent. Please check your email (including Spam).'];
    } else {
        // SMTP not configured — different message
        $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'Password reset is currently unavailable. Please contact the Research Head to reset your password.'];
    }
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
  <title>Forgot Password - Digital Thesis Repository</title>

  <link rel="stylesheet" href="bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="vendor/fontawesome-free/css/all.min.css">
  <link rel="stylesheet" href="css/pages/login.css">
</head>
<body>
  <div class="apple-container">
    <div class="apple-login-card">
      <?php if ($flash): ?>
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

      <div class="apple-header">
        <div class="apple-logo">
          <i class="fas fa-key"></i>
        </div>
        <h1 class="apple-title">Forgot Password</h1>
        <p class="apple-subtitle">Enter your email to receive a reset link</p>
      </div>

      <form method="post" novalidate>
        <?= csrf_field() ?>
        <div class="apple-form-group">
          <label for="email" class="apple-form-label">Email Address</label>
          <input type="email" class="apple-input" id="email" name="email"
                 placeholder="your@email.com" required />
        </div>

        <button type="submit" class="apple-button apple-button-primary">
          <i class="fas fa-paper-plane me-2"></i>Send Reset Link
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
  <script src="js/pages/forgot-password.js"></script>
</body>
</html>
