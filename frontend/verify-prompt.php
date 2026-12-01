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

$userId = $_SESSION['verify_prompt_userid'] ?? null;

if (!$userId) {
    header('Location: signup.php');
    exit;
}

$user = null;
$stmt = $conn->prepare("SELECT userID, userFirstname, userEmail, userStatus, verificationToken, verificationExpires, verificationResendCount, verificationLastSentAt FROM tbl_users WHERE userID = ? LIMIT 1");
$stmt->bind_param('i', $userId);
$stmt->execute();
$res = $stmt->get_result();
$user = $res->fetch_assoc();
$stmt->close();

if (!$user) {
    unset($_SESSION['verify_prompt_userid']);
    header('Location: signup.php');
    exit;
}

// If already active, redirect to login
if (strcasecmp($user['userStatus'], 'Active') === 0) {
    unset($_SESSION['verify_prompt_userid']);
    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Your account is already verified. Please sign in.'];
    header('Location: login.php');
    exit;
}

$isVerified = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action = $_POST['action'] ?? '';

    // Check verification status
    if ($action === 'check_status') {
        // Re-fetch user status to check if verified
        $chk = $conn->prepare("SELECT userStatus FROM tbl_users WHERE userID = ? LIMIT 1");
        $chk->bind_param('i', $userId);
        $chk->execute();
        $chkRes = $chk->get_result();
        $chkUser = $chkRes->fetch_assoc();
        $chk->close();

        if ($chkUser && strcasecmp($chkUser['userStatus'], 'Active') === 0) {
            unset($_SESSION['verify_prompt_userid']);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Email verified successfully! You can now sign in.'];
            header('Location: login.php');
            exit;
        } else {
            $flash = ['type' => 'info', 'msg' => 'We have not detected verification yet. Please check your email and click the verification link.'];
        }
    }

    // Resend verification email
    if ($action === 'resend') {
        if (!SMTP_USER || !SMTP_PASS) {
            $flash = ['type' => 'warning', 'msg' => 'Email verification is currently unavailable. Please contact the Research Head to activate your account.'];
        } else {
            $resendCount = (int)($user['verificationResendCount'] ?? 0);
            $lastSentAt  = $user['verificationLastSentAt'] ?? null;

            if ($resendCount >= MAX_RESEND_COUNT) {
                $flash = ['type' => 'warning', 'msg' => 'You have reached the maximum number of verification email resends. Please contact the Research Head to activate your account.'];
            } elseif ($lastSentAt !== null && time() < strtotime($lastSentAt) + (RESEND_COOLDOWN_MINUTES * 60)) {
                $remaining = strtotime($lastSentAt) + (RESEND_COOLDOWN_MINUTES * 60) - time();
                $minutes = ceil($remaining / 60);
                $flash = ['type' => 'warning', 'msg' => "Please wait {$minutes} minute(s) before requesting another verification email."];
            } else {
                $token = bin2hex(random_bytes(32));
                $expires = date('Y-m-d H:i:s', strtotime('+' . VERIFICATION_EXPIRY_MINUTES . ' minutes'));
                $newCount = $resendCount + 1;
                $now = date('Y-m-d H:i:s');

                $upd = $conn->prepare("UPDATE tbl_users SET verificationToken = ?, verificationExpires = ?, verificationResendCount = ?, verificationLastSentAt = ? WHERE userID = ?");
                $upd->bind_param('ssisi', $token, $expires, $newCount, $now, $userId);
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
                    $mail->addAddress($user['userEmail'], $user['userFirstname']);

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
                        <p><small>This link will expire in " . VERIFICATION_EXPIRY_MINUTES . " minutes.</small></p>
                    ";
                    $mail->AltBody = "Click this link to verify your email: {$verifyLink} (expires in " . VERIFICATION_EXPIRY_MINUTES . " minutes)";
                    $mail->send();

                    if (function_exists('record_change')) {
                        record_change($conn, 'user', (int)$userId, 'VERIFY_RESEND', (int)$userId, null, "Verification email resent (attempt {$newCount})");
                    }

                    $flash = ['type' => 'success', 'msg' => 'A new verification email has been sent. Please check your email (including Spam).'];

                    // Refresh user data
                    $user['verificationResendCount'] = $newCount;
                    $user['verificationLastSentAt'] = $now;
                } catch (Exception $e) {
                    error_log("PHPMailer verify-prompt error for user {$user['userFirstname']}: " . $mail->ErrorInfo);
                    $flash = ['type' => 'danger', 'msg' => 'Could not send the verification email. Please try again later.'];
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Verify Your Email - Digital Thesis Repository</title>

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

    .signup-steps {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 0;
      margin-bottom: 24px;
    }
    .signup-steps .step {
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: 13px;
      color: #86868b;
    }
    .signup-steps .step .step-num {
      width: 28px;
      height: 28px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-weight: 600;
      font-size: 13px;
      background: #e9ecef;
      color: #86868b;
    }
    .signup-steps .step.completed .step-num {
      background: #28a745;
      color: #fff;
    }
    .signup-steps .step.active .step-num {
      background: var(--apple-blue);
      color: #fff;
    }
    .signup-steps .step.completed,
    .signup-steps .step.active {
      color: #1d1d1f;
    }
    .signup-steps .connector {
      width: 40px;
      height: 2px;
      background: #d1d5db;
      margin: 0 8px;
    }
    .signup-steps .connector.done {
      background: #28a745;
    }

    .verify-icon-wrap {
      width: 72px;
      height: 72px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      margin: 0 auto 16px;
      background: #e8f0fe;
      color: var(--apple-blue);
    }
    .verify-icon-wrap i {
      font-size: 32px;
    }

    .email-display {
      font-size: 14px;
      color: var(--apple-text-secondary);
      text-align: center;
      margin-bottom: 4px;
    }
    .email-display strong {
      color: var(--apple-text);
    }

    .resend-info {
      font-size: 12px;
      color: var(--apple-text-secondary);
      text-align: center;
      margin-top: 12px;
    }

    .btn-verify-check {
      display: inline-flex; align-items: center; gap: 8px;
      padding: 12px 28px; border-radius: 12px; font-size: 15px;
      font-weight: 600; border: none; cursor: pointer;
      background: var(--apple-blue); color: #fff;
      transition: all 0.3s ease; font-family: inherit;
    }
    .btn-verify-check:hover {
      background: var(--apple-blue-hover);
      transform: translateY(-1px);
      box-shadow: 0 8px 20px rgba(80, 0, 0, 0.30);
    }
    .btn-verify-check:disabled {
      opacity: 0.6;
      cursor: not-allowed;
      transform: none;
      box-shadow: none;
    }

    .btn-resend {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 10px 20px; border-radius: 8px; font-size: 14px;
      font-weight: 500; border: 1px solid #d1d5db; background: #fff;
      color: #1d1d1f; cursor: pointer; transition: all 0.15s ease;
      font-family: inherit; text-decoration: none;
    }
    .btn-resend:hover {
      background: #f5f5f7; border-color: var(--apple-blue);
    }

    .spinner-border-sm {
      width: 1rem;
      height: 1rem;
      border-width: 2px;
    }
  </style>
</head>
<body>
  <div class="apple-container">
    <div class="apple-login-card">
      <!-- Progress Steps -->
      <div class="signup-steps">
        <div class="step completed">
          <span class="step-num">1</span>
          <span>Name</span>
        </div>
        <div class="connector done"></div>
        <div class="step completed">
          <span class="step-num">2</span>
          <span>Credentials</span>
        </div>
        <div class="connector done"></div>
        <div class="step completed">
          <span class="step-num">3</span>
          <span>Role</span>
        </div>
        <div class="connector done"></div>
        <div class="step active">
          <span class="step-num">4</span>
          <span>Verify</span>
        </div>
      </div>

      <?php if ($flash): ?>
        <div id="flash" class="apple-alert apple-alert-<?= htmlspecialchars($flash['type'] ?? 'info') ?> fade show" role="alert">
          <?php if (($flash['type'] ?? '') === 'success'): ?>
            <i class="fas fa-check-circle me-2"></i>
          <?php elseif (($flash['type'] ?? '') === 'danger'): ?>
            <i class="fas fa-exclamation-circle me-2"></i>
          <?php else: ?>
            <i class="fas fa-info-circle me-2"></i>
          <?php endif; ?>
          <?= $flash['msg'] ?? '' ?>
        </div>
      <?php endif; ?>

      <div style="text-align:center;">
        <div class="verify-icon-wrap">
          <i class="fas fa-envelope-open-text"></i>
        </div>

        <h1 class="apple-title" style="font-size:1.6rem;">Verify Your Email</h1>
        <p class="apple-subtitle" style="font-size:0.95rem;">
          Almost done! We sent a verification link to:
        </p>
        <p class="email-display">
          <strong><?= htmlspecialchars($user['userEmail']) ?></strong>
        </p>

        <div style="margin:24px 0; text-align:left; background:#f8f9fa; border-radius:12px; padding:16px 20px; font-size:13px; color:#555;">
          <p class="mb-1"><i class="fas fa-envelope text-primary me-2"></i> Open your inbox (and check Spam)</p>
          <p class="mb-1"><i class="fas fa-mouse-pointer text-primary me-2"></i> Click the verification link in the email</p>
          <p class="mb-0"><i class="fas fa-check-circle text-success me-2"></i> Come back here and click "I've Verified"</p>
        </div>

        <form method="post" style="display:inline-block;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="check_status">
          <button type="submit" class="btn-verify-check" id="checkBtn">
            <i class="fas fa-check-circle"></i> I've Verified — Check Status
          </button>
        </form>

        <div style="margin-top:20px;">
          <form method="post" style="display:inline;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resend">
            <button type="submit" class="btn-resend">
              <i class="fas fa-redo"></i> Resend Email
            </button>
          </form>

          <?php $resendCount = (int)($user['verificationResendCount'] ?? 0); ?>
          <p class="resend-info">
            Resends used: <?= $resendCount ?> / <?= MAX_RESEND_COUNT ?>
            <?php if ($resendCount >= MAX_RESEND_COUNT): ?>
              <br><span class="text-danger">No resends remaining. Contact the Research Head for assistance.</span>
            <?php endif; ?>
          </p>
        </div>

        <!-- Countdown Timer -->
        <?php
          $expiresTs = $user['verificationExpires'] ? strtotime($user['verificationExpires']) : 0;
          $nowTs = time();
          $remaining = max(0, $expiresTs - $nowTs);
        ?>
        <div id="countdown-wrap" style="margin-top:20px; padding:14px 16px; border-radius:12px; background:#f8f9fa; text-align:center; <?= $remaining <= 0 ? 'display:none;' : '' ?>">
          <div style="font-size:12px; color:var(--apple-text-secondary); margin-bottom:4px;">
            <i class="fas fa-hourglass-half me-1"></i>Link expires in
          </div>
          <div id="countdown" style="font-size:22px; font-weight:700; font-variant-numeric:tabular-nums; letter-spacing:1px; color:var(--apple-text);"></div>
          <div style="font-size:11px; color:var(--apple-text-secondary); margin-top:2px;">
            After expiry, request a new link below
          </div>
        </div>
        <div id="countdown-expired" style="margin-top:20px; padding:14px 16px; border-radius:12px; background:#fff3e0; text-align:center; <?= $remaining > 0 ? 'display:none;' : '' ?>">
          <div style="font-size:14px; font-weight:600; color:#e65100;">
            <i class="fas fa-clock me-1"></i>Verification link has expired
          </div>
          <div style="font-size:12px; color:#bf360c; margin-top:4px;">
            Request a new verification email below
          </div>
        </div>
      </div>

      <div class="apple-footer">
        <p class="apple-footer-text">
          <a href="logout.php" class="inline-link" onclick="return confirm('Leave without verifying? You can verify later from the login page.');">
            <i class="fas fa-sign-out-alt me-1"></i>Leave
          </a>
        </p>
        <p class="apple-footer-text mt-2">&copy; <?= date('Y') ?> Digital Thesis Repository</p>
      </div>
    </div>
  </div>

  <script src="bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>
  <script>
    (function() {
      var checkBtn = document.getElementById('checkBtn');
      if (checkBtn) {
        checkBtn.addEventListener('click', function() {
          this.disabled = true;
          this.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Checking...';
        });
      }

      // Live countdown timer
      var expiresAt = <?= json_encode($user['verificationExpires'] ? date('c', $expiresTs) : null) ?>;
      if (expiresAt) {
        var countdownEl = document.getElementById('countdown');
        var wrapEl = document.getElementById('countdown-wrap');
        var expiredEl = document.getElementById('countdown-expired');

        function pad(n) { return n < 10 ? '0' + n : '' + n; }

        function tick() {
          var diff = new Date(expiresAt).getTime() - Date.now();
          if (diff <= 0) {
            if (countdownEl) countdownEl.textContent = '00:00:00';
            if (wrapEl) wrapEl.style.display = 'none';
            if (expiredEl) expiredEl.style.display = 'block';
            return;
          }
          var totalSec = Math.floor(diff / 1000);
          var h = Math.floor(totalSec / 3600);
          var m = Math.floor((totalSec % 3600) / 60);
          var s = totalSec % 60;
          if (countdownEl) countdownEl.textContent = pad(h) + ':' + pad(m) + ':' + pad(s);
        }

        tick();
        setInterval(tick, 1000);
      }
    })();
  </script>
</body>
</html>
