<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

$env = parse_ini_file(__DIR__ . '/../backend/.env');

define('SMTP_HOST',   $env['SMTP_HOST']   ?? 'smtp.gmail.com');
define('SMTP_PORT',   (int)($env['SMTP_PORT'] ?? 587));
define('SMTP_USER',   $env['SMTP_USER']   ?? '');
define('SMTP_PASS',   $env['SMTP_PASS']   ?? '');
define('SMTP_FROM_EMAIL', $env['SMTP_FROM_EMAIL'] ?? 'noreply@citycollegeoftagaytay.edu.ph');
define('SMTP_FROM_NAME', $env['SMTP_FROM_NAME'] ?? 'City College of Tagaytay Digital Thesis Repository');

define('VERIFICATION_EXPIRY_MINUTES', 5);
define('MAX_RESEND_COUNT', 3);
define('RESEND_COOLDOWN_MINUTES', 5);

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
    if (!rate_limit_check('resend_verification_' . $ip, 3, 900)) {
        $_SESSION['flash'] = ['type'=>'danger','msg'=>'Too many requests. Please try again in 15 minutes.'];
        session_write_close();
        header('Location: resend-verification.php'); exit;
    }

    $email = trim($_POST['email'] ?? '');

    if ($email === '') {
        $_SESSION['flash'] = ['type'=>'danger','msg'=>'Please enter your email address.'];
        session_write_close();
        header('Location: resend-verification.php'); exit;
    }

    $stmt = $conn->prepare("SELECT userID, userName, userFirstname, userStatus, verificationResendCount, verificationLastSentAt FROM tbl_users WHERE LOWER(userEmail) = LOWER(?) LIMIT 1");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $res = $stmt->get_result();
    $user = $res->fetch_assoc();
    $stmt->close();

    // If no user or already active, show generic success (avoid enumeration)
    if (!$user || strcasecmp($user['userStatus'], 'Active') === 0) {
        $showSuccess = true;
    } elseif (!SMTP_USER || !SMTP_PASS) {
        $showSuccess = true;
    } else {
        // Check rate limits
        $resendCount = (int)($user['verificationResendCount'] ?? 0);
        $lastSentAt  = $user['verificationLastSentAt'] ?? null;

        if ($resendCount >= MAX_RESEND_COUNT) {
            $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'You have reached the maximum number of verification email resends. Please contact the Research Head to activate your account.'];
            session_write_close();
            header('Location: resend-verification.php');
            exit;
        }

        if ($lastSentAt !== null) {
            $cooldownEnd = strtotime($lastSentAt) + (RESEND_COOLDOWN_MINUTES * 60);
            if (time() < $cooldownEnd) {
                $remaining = $cooldownEnd - time();
                $minutes = ceil($remaining / 60);
                $_SESSION['flash'] = ['type' => 'warning', 'msg' => "Please wait {$minutes} minute(s) before requesting another verification email."];
                session_write_close();
                header('Location: resend-verification.php');
                exit;
            }
        }

        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+' . VERIFICATION_EXPIRY_MINUTES . ' minutes'));
        $newCount = $resendCount + 1;
        $now = date('Y-m-d H:i:s');

        $upd = $conn->prepare("UPDATE tbl_users SET verificationToken = ?, verificationExpires = ?, verificationResendCount = ?, verificationLastSentAt = ? WHERE userID = ?");
        $upd->bind_param('ssisi', $token, $expires, $newCount, $now, $user['userID']);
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
            $verifyLink = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                . "://{$_SERVER['HTTP_HOST']}" . $directory . "/verify.php?token=" . urlencode($token);

            $mail->isHTML(true);
            $mail->Subject = 'Verify Your Email - City College of Tagaytay Digital Thesis Repository';
            $mail->Body    = "
                <h2>Email Verification</h2>
                <p>Hi <strong>" . htmlspecialchars($user['userFirstname']) . "</strong>,</p>
                <p>You requested a new verification link. Please click the button below to verify your email address and activate your account:</p>
                <p style='text-align:center;'>
                    <a href='{$verifyLink}'
                       style='display:inline-block;padding:12px 30px;background:#007bff;color:#fff;text-decoration:none;border-radius:6px;font-size:16px;'>
                        Verify Email Address
                    </a>
                </p>
                <p>Or copy and paste this link in your browser:</p>
                <p style='word-break:break-all;'>{$verifyLink}</p>
                <p><small>This link will expire in " . VERIFICATION_EXPIRY_MINUTES . " minutes. If you did not request this, please ignore this email.</small></p>
            ";
            $mail->AltBody = "Click this link to verify your email: {$verifyLink} (expires in " . VERIFICATION_EXPIRY_MINUTES . " minutes)";
            $mail->send();

            // Log the resend event
            if (function_exists('record_change')) {
                record_change($conn, 'user', (int)$user['userID'], 'VERIFY_RESEND', (int)$user['userID'], null, "Verification email resent (attempt {$newCount})");
            }

            $showSuccess = true;
        } catch (Exception $e) {
            error_log("PHPMailer resend-verification error for user {$user['userName']}: " . $mail->ErrorInfo);
            $_SESSION['flash'] = ['type' => 'danger', 'msg' => 'Could not send the verification email. Please try again later.'];
            session_write_close();
            header('Location: resend-verification.php');
            exit;
        }
    }

    if ($showSuccess) {
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'If your account is unverified, a new verification email has been sent. Please check your email (including Spam).'];
    } else {
        $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'Email verification is currently unavailable. Please contact the Research Head to activate your account.'];
    }
    session_write_close();
    header('Location: resend-verification.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Resend Verification - Digital Thesis Repository</title>

  <link rel="stylesheet" href="bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="vendor/fontawesome-free/css/all.min.css">
  <link rel="stylesheet" href="css/pages/login.css">

  <style>
    .inline-link {
      color: var(--apple-blue);
      text-decoration: none;
    }
    .inline-link:hover {
      text-decoration: underline;
    }
  </style>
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
          <i class="fas fa-envelope"></i>
        </div>
        <h1 class="apple-title">Resend Verification</h1>
        <p class="apple-subtitle">Enter your email to receive a new verification link</p>
      </div>

      <form method="post" novalidate>
        <?= csrf_field() ?>
        <div class="apple-form-group">
          <label for="email" class="apple-form-label">Email Address</label>
          <input type="email" class="apple-input" id="email" name="email"
                 placeholder="your@citycollegeoftagaytay.edu.ph" required />
        </div>

        <button type="submit" class="apple-button apple-button-primary">
          <i class="fas fa-paper-plane me-2"></i>Send Verification Email
        </button>
      </form>

      <div class="apple-footer">
        <p class="apple-footer-text">
          <a href="login.php" class="inline-link">
            <i class="fas fa-arrow-left me-1"></i>Back to Sign In
          </a>
        </p>
        <p class="apple-footer-text">
          <a href="signup.php" class="inline-link">
            <i class="fas fa-user-plus me-1"></i>Create an Account
          </a>
        </p>
        <p class="apple-footer-text mt-2">&copy; <?= date('Y') ?> Digital Thesis Repository</p>
      </div>
    </div>
  </div>

  <script src="bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
