<?php
// login.php - PRG + auto-dismiss alerts + activity logging via includes/activity_log.php
// Username comparison is CASE-SENSITIVE via `BINARY` in the SQL WHERE clause.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

/* ---- rate limit check ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
  if (!rate_limit_check('login_' . $ip, 5, 900)) {
    $_SESSION['flash'] = ['type'=>'danger','msg'=>'Too many login attempts. Please try again in 15 minutes.'];
    session_write_close();
    header('Location: login.php'); exit;
  }
}

/* ---- bounce logged-in users ---- */
if (isset($_SESSION['username'])) { header('Location: dashboard.php'); exit(); }

/* ---- prevent caching ---- */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

/* ---- flash (read-once) ---- */
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/* ---- system notice (e.g., from dashboard.php redirect) ---- */
$sysNotice = (isset($_GET['deactivated']) && $_GET['deactivated'] === '1')
    ? 'Your account is currently deactivated. Please contact the Research Head.'
    : null;

/* ---- logout success banner ---- */
$sysSuccess = (isset($_GET['loggedout']) && $_GET['loggedout'] === '1')
    ? 'You have been logged out.'
    : null;

/* ---- session expired banner ---- */
$sysExpired = (isset($_GET['session_expired']) && $_GET['session_expired'] === '1')
    ? 'Your session has expired due to inactivity. Please sign in again.'
    : null;

$remembered_username = $_COOKIE['remember_username'] ?? '';

/* ---------- helpers: schema detection (cached per request) ---------- */
function tableExists(mysqli $c, string $t): bool {
  static $cache = [];
  $key = 'tab_' . $t;
  if (!array_key_exists($key, $cache)) {
    $r = $c->query("SHOW TABLES LIKE '".$c->real_escape_string($t)."'");
    $cache[$key] = $r && $r->num_rows > 0;
  }
  return $cache[$key];
}
function columnExists(mysqli $c, string $t, string $col): bool {
  static $cache = [];
  $key = $t . '.' . $col;
  if (!array_key_exists($key, $cache)) {
    $r = $c->query("SHOW COLUMNS FROM `$t` LIKE '".$c->real_escape_string($col)."'");
    $cache[$key] = $r && $r->num_rows > 0;
  }
  return $cache[$key];
}
function getColumnType(mysqli $c, string $t, string $col): ?string {
  static $cache = [];
  $key = 'type_' . $t . '.' . $col;
  if (!array_key_exists($key, $cache)) {
    $r = $c->query("SHOW COLUMNS FROM `$t` LIKE '".$c->real_escape_string($col)."'");
    $cache[$key] = ($r && ($row = $r->fetch_assoc())) ? ($row['Type'] ?? null) : null;
  }
  return $cache[$key];
}

/* ---------- detect users schema ---------- */
/* New: userID,userName,userPassword,userRole,departmentID,userStatus('Active'/'Inactive')
   Old: id,username,password,role,department_id,user_status (TINYINT 1/0 or similar) */
$USERS_TABLE = 'tbl_users';
$isNewUsers  = columnExists($conn, $USERS_TABLE, 'userName');

$col_user_id   = $isNewUsers ? 'userID'        : 'id';
$col_username  = $isNewUsers ? 'userName'      : 'username';
$col_password  = $isNewUsers ? 'userPassword'  : 'password';
$col_role      = $isNewUsers ? 'userRole'      : 'role';
$col_dept_id   = $isNewUsers ? 'departmentID'  : 'department_id';
$col_status    = $isNewUsers ? 'userStatus'    : 'user_status';
$statusType    = getColumnType($conn, $USERS_TABLE, $col_status);

/* ---------- handle POST (PRG) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $remember = isset($_POST['remember']);

    // CASE-SENSITIVE username match using BINARY
    $sql  = "SELECT `$col_user_id` AS uid, `$col_username` AS uname, `$col_password` AS upass,
                    `$col_role` AS urole, `$col_status` AS ustatus, `$col_dept_id` AS udept,
                    verificationToken
             FROM `$USERS_TABLE`
             WHERE BINARY `$col_username` = ?
             LIMIT 1";

    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($res && $res->num_rows === 1) {
            $u = $res->fetch_assoc();

            $isActive = ($statusType && stripos($statusType,'enum(')===0)
                        ? (strcasecmp($u['ustatus'], 'Active')===0)
                        : ((int)$u['ustatus']===1);
            $isRoleOK = ($u['urole']==='Research Head' || $u['urole']==='Research Coordinator' || $u['urole']==='Student');

            // Password check - hashed only
            $isPassOK = password_verify($password, $u['upass']);

            // Check if account is unverified (inactive with a verification token)
            $isUnverified = !$isActive && !empty($u['verificationToken']);

            if ($isActive && $isRoleOK && $isPassOK) {
                session_regenerate_id(true);
                $_SESSION['user_id']       = (int)$u['uid'];  // keep legacy key
                $_SESSION['userID']        = (int)$u['uid'];  // for app_log_me() compatibility
                $_SESSION['username']      = $u['uname'];
                $_SESSION['role']          = $u['urole'];
                $_SESSION['department_id'] = $u['udept'];

                // Remember username only (no passwords stored)
                if ($remember) {
                    setcookie('remember_username', $u['uname'], time()+86400*30, "/");
                } elseif (isset($_COOKIE['remember_username'])) {
                    setcookie('remember_username','',time()-3600,"/");
                }

                // Reset rate limit on successful login
                rate_limit_reset('login_' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));

                // ✅ Write LOGIN success to account logs using the centralized helper
                app_log_login($conn, (int)$u['uid']);

                // redirect based on role
                $redirect = ($u['urole'] === 'Student') ? 'student_dashboard.php' : 'dashboard.php';
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Signed in successfully. Welcome back!'];
                session_write_close();
                header("Location: $redirect");
                exit;
            }
        }

        // failed login -> set flash + redirect (PRG)
        if ($isUnverified) {
            $_SESSION['flash'] = [
                'type' => 'warning',
                'msg' => 'Your account is not yet verified. Please check your email or <a href="resend-verification.php" style="color:inherit;text-decoration:underline;font-weight:600;">request a new verification link</a>.'
            ];
        } else {
            $_SESSION['flash'] = ['type'=>'danger','msg'=>'Invalid credentials or account inactive.'];
        }
        session_write_close();
        header('Location: login.php'); exit;
    } else {
        $_SESSION['flash'] = ['type'=>'danger','msg'=>'Server error. Please try again.'];
        session_write_close();
        header('Location: login.php'); exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Login - Digital Thesis Repository</title>

  <!-- Local CSS -->
  <link rel="stylesheet" href="bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="vendor/fontawesome-free/css/all.min.css">
  <!-- Page-specific CSS -->
  <link rel="stylesheet" href="css/pages/login.css">

  <style>
    /* ✅ show/hide password button inside the input (right side) */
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
  </style>
</head>
<body>
  <div class="apple-container">
    <div class="apple-login-card">
      <div class="apple-header">
        <div class="apple-logo">
          <i class="fas fa-lock"></i>
        </div>
        <h1 class="apple-title">Sign In</h1>
        <p class="apple-subtitle">Access your research dashboard</p>
      </div>

      <?php if ($sysNotice): ?>
        <div id="sys-note" class="apple-alert apple-alert-warning fade show" role="alert">
          <i class="fas fa-exclamation-triangle me-2"></i><?= htmlspecialchars($sysNotice) ?>
        </div>
      <?php endif; ?>

      <?php if ($sysSuccess): ?>
        <div id="sys-ok" class="apple-alert apple-alert-success fade show" role="alert">
          <i class="fas fa-check-circle me-2"></i><?= htmlspecialchars($sysSuccess) ?>
        </div>
      <?php endif; ?>

      <?php if ($sysExpired): ?>
        <div id="sys-expired" class="apple-alert apple-alert-warning fade show" role="alert">
          <i class="fas fa-clock me-2"></i><?= htmlspecialchars($sysExpired) ?>
        </div>
      <?php endif; ?>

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

      <form method="post" novalidate>
        <?= csrf_field() ?>
        <div class="apple-form-group">
          <label for="username" class="apple-form-label">Username</label>
          <input type="text" class="apple-input" id="username" name="username"
                 placeholder="Enter your username"
                 value="<?= htmlspecialchars($remembered_username) ?>" required />
        </div>

        <div class="apple-form-group">
          <label for="password" class="apple-form-label">Password</label>

          <div class="apple-password-wrap">
            <input type="password" class="apple-input" id="password" name="password"
                   placeholder="Enter your password" required />
            <button type="button" class="apple-toggle-password" id="togglePassword"
                    aria-label="Show password" title="Show password">
              <i class="fas fa-eye"></i>
            </button>
          </div>
        </div>

        <div class="d-flex justify-content-between mb-3" style="margin-top:-0.5rem;font-size:0.85rem;">
          <a href="resend-verification.php" style="color:var(--apple-blue);font-weight:500;text-decoration:none;">
            Not verified?
          </a>
          <a href="forgot-password.php" style="color:var(--apple-blue);font-weight:500;text-decoration:none;">
            Forgot Password?
          </a>
        </div>

        <label class="apple-checkbox" title="Stores only your username in a cookie for 30 days">
          <input type="checkbox" id="remember" name="remember" <?= $remembered_username ? 'checked' : '' ?>>
          <span class="apple-checkbox-label">Remember my username</span>
        </label>

        <button type="submit" class="apple-button apple-button-primary">
          <i class="fas fa-arrow-right-to-bracket me-2"></i>Sign In
        </button>
      </form>

      <div class="apple-footer">
        <p class="apple-footer-text">
          Don't have an account? <a href="signup.php" style="color:var(--apple-blue);font-weight:600;text-decoration:none;">Sign Up</a>
        </p>
        <p class="apple-footer-text">
          <a href="resend-verification.php" style="color:var(--apple-blue);font-weight:500;text-decoration:none;">
            <i class="fas fa-envelope me-1"></i>Resend Verification Email
          </a>
        </p>
        <p class="apple-footer-text mt-2">&copy; <?= date('Y') ?> Digital Thesis Repository</p>
      </div>
    </div>
  </div>

  <!-- Local JS -->
  <script src="bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>

  <!-- ✅ Page JS (external) -->
  <script src="<?= $base_url ?>js/pages/login.js"></script>
</body>
</html>
