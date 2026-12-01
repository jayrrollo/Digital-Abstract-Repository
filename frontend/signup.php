<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/privacy.php'; // Data Privacy Act of 2012 (RA 10173)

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!rate_limit_check('signup_' . $ip, 3, 900)) {
        $_SESSION['flash'] = ['type'=>'danger','msg'=>'Too many signup attempts. Please try again later.'];
        session_write_close();
        header('Location: signup.php'); exit;
    }

    $firstname  = trim($_POST['firstname']  ?? '');
    $middlename = trim($_POST['middlename'] ?? '');
    $lastname   = trim($_POST['lastname']   ?? '');
    $email_raw  = trim($_POST['email']      ?? '');
    $username   = trim($_POST['username']   ?? '');
    $password   = $_POST['password']        ?? '';
    $confirm_pw = $_POST['confirm_password'] ?? '';
    $role       = trim($_POST['role']       ?? '');
    $department = isset($_POST['department']) && $_POST['department'] !== '' ? (int)$_POST['department'] : null;

    $errors = [];

    $school_domain = 'gmail.com';

    if ($firstname === '') {
        $errors['firstname'] = 'First name is required.';
    } elseif (preg_match('/\d/', $firstname)) {
        $errors['firstname'] = 'First name must not contain numbers.';
    }

    if ($lastname === '') {
        $errors['lastname'] = 'Last name is required.';
    } elseif (preg_match('/\d/', $lastname)) {
        $errors['lastname'] = 'Last name must not contain numbers.';
    }

    if ($middlename !== '' && preg_match('/\d/', $middlename)) {
        $errors['middlename'] = 'Middle name must not contain numbers.';
    }

    if ($email_raw === '') {
        $errors['email'] = 'Email is required.';
    } else {
        $normalized = strtolower(trim($email_raw));
        $parts = explode('@', $normalized);
        $local = $parts[0];
        $domain = $parts[1] ?? '';

        if ($role === 'Student' || $role === 'Research Coordinator') {
            if ($domain !== $school_domain) {
                $errors['email'] = "You must use your @{$school_domain} email address.";
            } else {
                $email = $local . '@' . $school_domain;
            }
        } else {
            $email = $normalized;
        }

        if (empty($errors['email'])) {
            $chk = $conn->prepare("SELECT 1 FROM tbl_users WHERE userEmail = ? LIMIT 1");
            $chk->bind_param('s', $email);
            $chk->execute();
            $chk->store_result();
            if ($chk->num_rows > 0) {
                $errors['email'] = 'Email is already registered.';
            }
            $chk->close();
        }
    }

    if ($username === '') {
        $errors['username'] = 'Username is required.';
    } else {
        $chk = $conn->prepare("SELECT 1 FROM tbl_users WHERE userName = ? LIMIT 1");
        $chk->bind_param('s', $username);
        $chk->execute();
        $chk->store_result();
        if ($chk->num_rows > 0) {
            $errors['username'] = 'Username is already taken.';
        }
        $chk->close();
    }

    if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/', $password)) {
        $errors['password'] = 'Password must be at least 8 characters and include lowercase, uppercase, number, and symbol.';
    }
    if ($password !== $confirm_pw) {
        $errors['confirm_password'] = 'Passwords do not match.';
    }

    $allowedRoles = ['Student', 'Research Coordinator'];
    if (!in_array($role, $allowedRoles, true)) {
        $errors['role'] = 'Please select a valid role.';
    }

    if ($role === 'Research Coordinator' && empty($department)) {
        $errors['department'] = 'Department is required for Research Coordinator.';
    }

    // RA 10173: consent must be freely given, specific and informed, evidenced
    // by an affirmative act (Sec. 3(b)). The box is never pre-ticked, and the
    // account is not created without it.
    $privacyConsent = (($_POST['privacy_consent'] ?? '') === '1');
    if (!$privacyConsent) {
        $errors['privacy_consent'] = 'You must read and agree to the Privacy Notice to create an account.';
    }

    if (empty($errors)) {
        $hashed = password_hash($password, PASSWORD_DEFAULT);
        $token = bin2hex(random_bytes(32));

        if ($role === 'Student') {
            $status = 'Inactive';
            $verificationToken = $token;
            $verificationExpires = date('Y-m-d H:i:s', strtotime('+5 minutes'));
            $message_type = 'student';
        } else {
            // For Research Head, Research Coordinator, Librarian
            $status = 'Inactive';
            $verificationToken = null;
            $verificationExpires = null;
            $message_type = 'other';
        }

        // Proof of consent is saved in the same INSERT as the account,
        // so an account can never exist without its consent record.
        $consentVersion = PRIVACY_NOTICE_VERSION;
        $consentIP      = privacy_client_ip();
        $consentMethod  = PRIVACY_CONSENT_SELF;

        $stmt = $conn->prepare("
            INSERT INTO tbl_users
            (userName, userPassword, userRole, userStatus, userFirstname, userMiddlename, userLastname, userEmail, departmentID, verificationToken, verificationExpires,
             privacyConsentAt, privacyConsentVersion, privacyConsentIP, privacyConsentMethod)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)
        ");
        $stmt->bind_param('ssssssssisssss',$username, $hashed, $role, $status, $firstname, $middlename, $lastname, $email, $department, $verificationToken, $verificationExpires,
            $consentVersion, $consentIP, $consentMethod);

        if ($stmt->execute()) {
            $newId = (int)$stmt->insert_id;
            $stmt->close();

            // Record change notification for real-time reactivity
            if (function_exists('record_change')) {
                record_change($conn, 'user', $newId, 'SIGNUP', $newId, $department, "New {$role} signup: {$username}");
            }

            if ($role === 'Student' && SMTP_USER && SMTP_PASS) {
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
                    $mail->addAddress($email, "$firstname $lastname");

                    $directory = dirname($_SERVER['SCRIPT_NAME']);
                    $directory = str_replace('\\', '/', $directory);
                    $directory = rtrim($directory, '/');
                    $verifyLink = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                        . "://{$_SERVER['HTTP_HOST']}" . $directory . "/verify.php?token=" . urlencode($token);

                    $mail->isHTML(true);
                    $mail->Subject = 'Verify Your Email - City College of Tagaytay Digital Thesis Repository';
                    $mail->Body    = "
                        <h2>Welcome to the Digital Thesis Repository!</h2>
                        <p>Hi <strong>" . htmlspecialchars($firstname) . "</strong>,</p>
                        <p>Thank you for registering. Please click the button below to verify your email address and activate your account:</p>
                        <p style='text-align:center;'>
                            <a href='{$verifyLink}' 
                               style='display:inline-block;padding:12px 30px;background:#007bff;color:#fff;text-decoration:none;border-radius:6px;font-size:16px;'>
                                Verify Email Address
                            </a>
                        </p>
                        <p>Or copy and paste this link in your browser:</p>
                        <p style='word-break:break-all;'>{$verifyLink}</p>
                        <p><small>This link will expire in 5 minutes. If you did not create an account, please ignore this email.</small></p>
                    ";
                    $mail->AltBody = "Welcome! Click this link to verify your email: {$verifyLink}";
                    $mail->send();
                } catch (Exception $e) {
                    error_log("PHPMailer error for user {$username}: " . $mail->ErrorInfo);
                    $phpMailerError = true;
                }
            }

            if ($role === 'Student') {
                // Always go through verify-prompt (required step 4)
                $_SESSION['verify_prompt_userid'] = $newId;
                if (isset($phpMailerError)) {
                    $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'Account created, but the verification email could not be sent. Please try resending from the next page, or contact the Research Head.'];
                } elseif (!SMTP_USER || !SMTP_PASS) {
                    $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'Account created! Email verification is not configured. Please contact the Research Head to activate your account.'];
                }
                session_write_close();
                header('Location: verify-prompt.php');
                exit;
            } else {
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Registration submitted! The Research Head will review and activate your account. You will be notified once approved.'];
                session_write_close();
                header('Location: signup.php');
                exit;
            }
        } else {
            $errors['general'] = 'An error occurred. Please try again.';
        }
        $stmt->close();
    }
}

// Fetch active departments for Registration Coordinator role
$departments = [];
if ($result = $conn->query("SELECT departmentID, departmentName FROM tbl_departments WHERE departmentStatus = 'Active' ORDER BY departmentName ASC")) {
    while ($row = $result->fetch_assoc()) {
        $departments[] = $row;
    }
    $result->free();
}

// After a failed submit, reopen the form on the first step that has an error
// (otherwise errors on step 3, like the privacy consent, would be hidden).
$errors = $errors ?? [];
$errorStep = 1;
if (!empty($errors)) {
    if (array_intersect_key($errors, array_flip(['firstname', 'middlename', 'lastname']))) {
        $errorStep = 1;
    } elseif (array_intersect_key($errors, array_flip(['username', 'email', 'password', 'confirm_password']))) {
        $errorStep = 2;
    } else {
        $errorStep = 3;
    }
}
$consentChecked = (($_POST['privacy_consent'] ?? '') === '1');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Sign Up - Digital Thesis Repository</title>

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

    .role-selector {
      display: flex;
      gap: 12px;
      margin-bottom: 8px;
    }
    .role-option {
      flex: 1;
      text-align: center;
      padding: 14px 8px;
      border: 2px solid #d1d5db;
      border-radius: 12px;
      cursor: pointer;
      transition: all .15s ease;
      background: #fff;
      user-select: none;
    }
    .role-option:hover {
      border-color: #0071e3;
      background: #f5f7fa;
    }
    .role-option.selected {
      border-color: #0071e3;
      background: #e8f0fe;
    }
    .role-option i {
      font-size: 24px;
      color: #1d1d1f;
      display: block;
      margin-bottom: 6px;
    }
    .role-option .role-label {
      font-weight: 600;
      font-size: 14px;
      color: #1d1d1f;
    }
    .role-option .role-desc {
      font-size: 11px;
      color: #86868b;
      margin-top: 2px;
    }
    .role-option.selected i,
    .role-option.selected .role-label {
      color: #0071e3;
    }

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

    .success-card {
      text-align: center;
      padding: 30px 20px;
    }
    .success-card .icon-wrap {
      width: 72px;
      height: 72px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      margin: 0 auto 16px;
    }
    .success-card .icon-wrap.student {
      background: #e8f5e9;
      color: #2e7d32;
    }
    .success-card .icon-wrap.other {
      background: #fff3e0;
      color: #e65100;
    }
    .success-card .icon-wrap i {
      font-size: 32px;
    }
    .success-card h2 {
      font-size: 20px;
      margin-bottom: 8px;
    }
    .success-card p {
      color: #6c757d;
      font-size: 14px;
      margin-bottom: 6px;
    }

    .inline-link {
      color: #0071e3;
      text-decoration: none;
    }
    .inline-link:hover {
      text-decoration: underline;
    }

    /* Step wizard */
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
      transition: all .2s;
    }
    .signup-steps .step.active .step-num {
      background: #0071e3;
      color: #fff;
    }
    .signup-steps .step.completed .step-num {
      background: #28a745;
      color: #fff;
    }
    .signup-steps .step.active,
    .signup-steps .step.completed {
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
    .form-step { transition: opacity .15s ease; }
    .apple-button-secondary {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 10px 20px; border-radius: 8px; font-size: 14px;
      font-weight: 500; border: 1px solid #d1d5db; background: #fff;
      color: #1d1d1f; cursor: pointer; transition: all .15s ease;
      text-decoration: none;
    }
    .apple-button-secondary:hover { background: #f5f5f7; border-color: #0071e3; }

    /* Data Privacy Act (RA 10173) */
    .privacy-callout {
      display: flex; gap: 10px; align-items: flex-start;
      background: #fdf3f3; border: 1px solid var(--apple-border, #e0cfd0);
      border-radius: 12px; padding: 10px 12px; margin-bottom: 18px;
      font-size: 12.5px; line-height: 1.45; color: #4a4a4f;
    }
    .privacy-callout i { color: var(--apple-blue, #800000); font-size: 16px; margin-top: 2px; }
    .privacy-callout a, .privacy-link { color: var(--apple-blue, #800000); font-weight: 600; text-decoration: none; }
    .privacy-callout a:hover, .privacy-link:hover { text-decoration: underline; }
    .privacy-consent-box {
      border: 1px solid var(--apple-border, #e0cfd0); border-radius: 12px;
      padding: 12px 14px; background: #fff; margin-bottom: 18px;
    }
    .privacy-consent-box.error { border-color: #dc3545; }
    .privacy-consent-box label { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; margin: 0; font-size: 13px; line-height: 1.5; }
    .privacy-consent-box input[type="checkbox"] { width: 18px; height: 18px; margin-top: 2px; flex-shrink: 0; accent-color: var(--apple-blue, #800000); }
    .privacy-notice { font-size: 14px; line-height: 1.6; }
    .privacy-notice h6 { font-weight: 700; color: var(--apple-blue, #800000); }
    .privacy-notice ul { padding-left: 1.2rem; }
    .privacy-notice li { margin-bottom: 4px; }
    #privacyModal .modal-header { background: var(--apple-blue, #800000); color: #fff; }
    #privacyModal .btn-agree { background: var(--apple-blue, #800000); border-color: var(--apple-blue, #800000); color: #fff; }
    #privacyModal .btn-agree:hover { background: var(--apple-blue-hover, #a01b1b); }
    button[type="submit"]:disabled { opacity: .55; cursor: not-allowed; }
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
            <i class="fas fa-user-plus"></i>
          </div>
          <h1 class="apple-title">Create Account</h1>
          <p class="apple-subtitle">Join the Digital Capstone/Thesis Repository</p>
        </div>

        <?php if (!empty($errors['general'])): ?>
          <div class="apple-alert apple-alert-danger fade show" role="alert">
            <i class="fas fa-exclamation-circle me-2"></i><?= htmlspecialchars($errors['general']) ?>
          </div>
        <?php endif; ?>

        <form method="post" novalidate>
          <?= csrf_field() ?>

          <!-- Progress Steps -->
          <div class="signup-steps">
            <div class="step active" data-step="1">
              <span class="step-num">1</span>
              <span>Name</span>
            </div>
            <div class="connector"></div>
            <div class="step" data-step="2">
              <span class="step-num">2</span>
              <span>Credentials</span>
            </div>
            <div class="connector"></div>
            <div class="step" data-step="3">
              <span class="step-num">3</span>
              <span>Role</span>
            </div>
          </div>

          <!-- =========== STEP 1: Name =========== -->
          <div class="form-step" id="step1">
            <!-- RA 10173 Sec. 16(a)-(b): inform the data subject before collecting data -->
            <div class="privacy-callout" role="note">
              <i class="fas fa-user-shield"></i>
              <div>
                The information you enter is collected by City College of Tagaytay to create and manage your account,
                in line with the <strong>Data Privacy Act of 2012 (RA 10173)</strong>.
                <a href="privacy-notice.php" data-bs-toggle="modal" data-bs-target="#privacyModal">Read the Privacy Notice</a>.
              </div>
            </div>

            <div class="row g-2">
              <div class="col-md-4">
                <div class="apple-form-group">
                  <label for="firstname" class="apple-form-label">First Name</label>
                  <input type="text" class="apple-input<?= !empty($errors['firstname']) ? ' error' : '' ?>" id="firstname" name="firstname"
                         placeholder="Juan" value="<?= htmlspecialchars($_POST['firstname'] ?? '') ?>" required />
                  <?php if (!empty($errors['firstname'])): ?>
                    <div class="field-error"><?= htmlspecialchars($errors['firstname']) ?></div>
                  <?php endif; ?>
                </div>
              </div>
              <div class="col-md-4">
                <div class="apple-form-group">
                  <label for="middlename" class="apple-form-label">Middle Name</label>
                  <input type="text" class="apple-input<?= !empty($errors['middlename']) ? ' error' : '' ?>" id="middlename" name="middlename"
                         placeholder="(Optional)" value="<?= htmlspecialchars($_POST['middlename'] ?? '') ?>" />
                  <?php if (!empty($errors['middlename'])): ?>
                    <div class="field-error"><?= htmlspecialchars($errors['middlename']) ?></div>
                  <?php endif; ?>
                </div>
              </div>
              <div class="col-md-4">
                <div class="apple-form-group">
                  <label for="lastname" class="apple-form-label">Last Name</label>
                  <input type="text" class="apple-input<?= !empty($errors['lastname']) ? ' error' : '' ?>" id="lastname" name="lastname"
                         placeholder="Dela Cruz" value="<?= htmlspecialchars($_POST['lastname'] ?? '') ?>" required />
                  <?php if (!empty($errors['lastname'])): ?>
                    <div class="field-error"><?= htmlspecialchars($errors['lastname']) ?></div>
                  <?php endif; ?>
                </div>
              </div>
            </div>
            <button type="button" class="apple-button apple-button-primary" onclick="goToStep(2)">
              Next <i class="fas fa-arrow-right ms-1"></i>
            </button>
          </div>

          <!-- =========== STEP 2: Credentials =========== -->
          <div class="form-step d-none" id="step2">
            <div class="apple-form-group">
              <label for="username" class="apple-form-label">Username</label>
              <input type="text" class="apple-input<?= !empty($errors['username']) ? ' error' : '' ?>" id="username" name="username"
                     placeholder="Choose a username" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required />
              <?php if (!empty($errors['username'])): ?>
                <div class="field-error"><?= htmlspecialchars($errors['username']) ?></div>
              <?php endif; ?>
            </div>

            <div class="apple-form-group">
              <label for="email" class="apple-form-label">Email</label>
              <input type="email" class="apple-input<?= !empty($errors['email']) ? ' error' : '' ?>" id="email" name="email"
                     placeholder="juandelacruz@citycollegeoftagaytay.edu.ph"
                     value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required />
              <small id="emailHelp" class="form-text text-muted" style="font-size:11px;margin-top:2px;">
                Use your @citycollegeoftagaytay.edu.ph email
              </small>
              <?php if (!empty($errors['email'])): ?>
                <div class="field-error"><?= htmlspecialchars($errors['email']) ?></div>
              <?php endif; ?>
            </div>

            <div class="apple-form-group">
              <label for="password" class="apple-form-label">Password</label>
              <div class="apple-password-wrap">
                <input type="password" class="apple-input<?= !empty($errors['password']) ? ' error' : '' ?>" id="password" name="password"
                       placeholder="Create a strong password" required />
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
              <label for="confirm_password" class="apple-form-label">Confirm Password</label>
              <div class="apple-password-wrap">
                <input type="password" class="apple-input<?= !empty($errors['confirm_password']) ? ' error' : '' ?>" id="confirm_password" name="confirm_password"
                       placeholder="Confirm your password" required />
                <button type="button" class="apple-toggle-password" id="toggleConfirmPassword"
                        aria-label="Show password" title="Show password">
                  <i class="fas fa-eye"></i>
                </button>
              </div>
              <?php if (!empty($errors['confirm_password'])): ?>
                <div class="field-error"><?= htmlspecialchars($errors['confirm_password']) ?></div>
              <?php endif; ?>
            </div>

            <div class="d-flex justify-content-between">
              <button type="button" class="apple-button apple-button-secondary" onclick="goToStep(1)">
                <i class="fas fa-arrow-left me-1"></i> Back
              </button>
              <button type="button" class="apple-button apple-button-primary" onclick="goToStep(3)">
                Next <i class="fas fa-arrow-right ms-1"></i>
              </button>
            </div>
          </div>

          <!-- =========== STEP 3: Role + Department =========== -->
          <div class="form-step d-none" id="step3">
            <div class="apple-form-group">
              <label class="apple-form-label">I am a...</label>
              <div class="role-selector">
                <div class="role-option<?= (isset($_POST['role']) && $_POST['role'] === 'Student') ? ' selected' : '' ?>" data-role="Student">
                  <i class="fas fa-graduation-cap"></i>
                  <div class="role-label">Student</div>
                  <div class="role-desc">Institutional email required</div>
                </div>
                <div class="role-option<?= (isset($_POST['role']) && $_POST['role'] === 'Research Coordinator') ? ' selected' : '' ?>" data-role="Research Coordinator">
                  <i class="fas fa-user-tie"></i>
                  <div class="role-label">Research Coordinator</div>
                  <div class="role-desc">Requires admin approval</div>
                </div>
              </div>
              <input type="hidden" name="role" id="roleInput" value="<?= htmlspecialchars($_POST['role'] ?? '') ?>">
              <?php if (!empty($errors['role'])): ?>
                <div class="field-error"><?= htmlspecialchars($errors['role']) ?></div>
              <?php endif; ?>
            </div>

            <div class="apple-form-group" id="deptContainer">
              <label for="department" class="apple-form-label">Department</label>
              <select id="department" name="department" class="apple-input form-select">
                <option value="">-- Select Department --</option>
                <?php foreach ($departments as $d): ?>
                  <option value="<?= $d['departmentID'] ?>" <?= (isset($_POST['department']) && (int)$_POST['department'] === (int)$d['departmentID']) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($d['departmentName']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <?php if (!empty($errors['department'])): ?>
                <div class="field-error"><?= htmlspecialchars($errors['department']) ?></div>
              <?php endif; ?>
            </div>

            <!-- RA 10173 Sec. 3(b) & 12(a): specific, informed, freely given consent (never pre-ticked) -->
            <div class="privacy-consent-box<?= !empty($errors['privacy_consent']) ? ' error' : '' ?>">
              <label for="privacyConsent">
                <input type="checkbox" id="privacyConsent" name="privacy_consent" value="1"
                       <?= $consentChecked ? 'checked' : '' ?> required>
                <span>
                  I have read and understood the
                  <a href="privacy-notice.php" class="privacy-link" data-bs-toggle="modal" data-bs-target="#privacyModal">Privacy Notice</a>,
                  and I consent to City College of Tagaytay collecting and processing my personal information for the
                  purposes stated in it, in accordance with the Data Privacy Act of 2012 (RA 10173).
                </span>
              </label>
              <?php if (!empty($errors['privacy_consent'])): ?>
                <div class="field-error mt-2"><?= htmlspecialchars($errors['privacy_consent']) ?></div>
              <?php endif; ?>
            </div>

            <div class="d-flex justify-content-between">
              <button type="button" class="apple-button apple-button-secondary" onclick="goToStep(2)">
                <i class="fas fa-arrow-left me-1"></i> Back
              </button>
              <button type="submit" class="apple-button apple-button-primary" id="createAccountBtn"<?= $consentChecked ? '' : ' disabled' ?>>
                <i class="fas fa-user-plus me-2"></i>Create Account
              </button>
            </div>
          </div>
        </form>

        <div class="apple-footer">
          <p class="apple-footer-text">
            Already have an account? <a href="login.php" class="inline-link">Sign In</a>
          </p>
          <p class="apple-footer-text" style="font-size:12px;">
            <a href="privacy-notice.php" class="privacy-link" target="_blank" rel="noopener">
              <i class="fas fa-user-shield me-1"></i>Privacy Notice (RA 10173)
            </a>
          </p>
        </div>
    </div>
  </div>

  <!-- Privacy Notice modal (RA 10173) -->
  <div class="modal fade" id="privacyModal" tabindex="-1" aria-labelledby="privacyModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="privacyModalLabel">
            <i class="fas fa-user-shield me-2"></i>Privacy Notice &mdash; Data Privacy Act of 2012 (RA 10173)
          </h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <?php include __DIR__ . '/../backend/includes/privacy_notice_content.php'; ?>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
          <button type="button" class="btn btn-agree" id="privacyAgreeBtn">
            <i class="fas fa-check me-1"></i>I have read this and I agree
          </button>
        </div>
      </div>
    </div>
  </div>

  <script src="bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>
  <script>
    // Step navigation
    var currentStep = 1;
    var totalSteps = 3;

    function goToStep(step) {
      if (step < 1 || step > totalSteps) return;
      document.querySelectorAll('.form-step').forEach(function(el) { el.classList.add('d-none'); });
      document.getElementById('step' + step).classList.remove('d-none');

      document.querySelectorAll('.signup-steps .step').forEach(function(el) {
        var s = parseInt(el.dataset.step);
        el.classList.remove('active', 'completed');
        if (s === step) el.classList.add('active');
        else if (s < step) el.classList.add('completed');
      });
      document.querySelectorAll('.signup-steps .connector').forEach(function(el, i) {
        el.classList.toggle('done', i + 1 < step);
      });
      currentStep = step;
    }

    // Role selector
    (function() {
      var roleInput = document.getElementById('roleInput');
      var options = document.querySelectorAll('.role-option');

      options.forEach(function(opt) {
        opt.addEventListener('click', function() {
          options.forEach(function(o) { o.classList.remove('selected'); });
          this.classList.add('selected');
          roleInput.value = this.dataset.role;
        });
      });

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
        });
      }

      setupToggle('togglePassword', 'password');
      setupToggle('toggleConfirmPassword', 'confirm_password');
    })();

    // Data Privacy Act (RA 10173): "Create Account" stays disabled until the
    // user ticks the consent box (the server also rejects it without consent).
    (function() {
      var consent = document.getElementById('privacyConsent');
      var submit  = document.getElementById('createAccountBtn');
      var agree   = document.getElementById('privacyAgreeBtn');
      var modalEl = document.getElementById('privacyModal');
      if (!consent || !submit) return;

      function sync() { submit.disabled = !consent.checked; }
      consent.addEventListener('change', sync);
      sync();

      if (agree && modalEl) {
        agree.addEventListener('click', function() {
          consent.checked = true;
          sync();
          bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        });
      }
    })();

    // Reopen the step that has the first validation error
    goToStep(<?= (int)$errorStep ?>);
  </script>
</body>
</html>
