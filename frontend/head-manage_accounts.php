<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/privacy.php'; // Data Privacy Act of 2012 (RA 10173)

/* Optional: centralized activity log helper */
$activity_helper = __DIR__ . '/../backend/includes/activity_log.php';
if (is_file($activity_helper)) require_once $activity_helper;

/* Safe wrapper around app_log_user() */
function log_user_action(mysqli $conn, int $targetUserId, ?int $actorId, string $type, string $details=''): void {
  if (function_exists('app_log_user')) {
    app_log_user($conn, $targetUserId, $actorId ?? $targetUserId, strtoupper($type), $details);
  }
}

/* --------- Protect a default/backup Research Head account --------- */
const BACKUP_HEAD_USERNAME = 'admin';

/* --------- Schema mapping (supports new + old) --------- */
function columnExists(mysqli $c, string $t, string $col): bool {
  $r = $c->query("SHOW COLUMNS FROM `$t` LIKE '".$c->real_escape_string($col)."'");
  return $r && $r->num_rows > 0;
}

/* =========================
   AJAX: check username duplicate
   ========================= */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_username') {
  header('Content-Type: application/json; charset=utf-8');

  $uname = trim($_GET['username'] ?? '');
  $exists = false;

  if ($uname !== '') {
    if ($st = $conn->prepare("SELECT 1 FROM tbl_users WHERE userName=? LIMIT 1")) {
      $st->bind_param('s', $uname);
      $st->execute();
      $exists = (bool)$st->get_result()->fetch_row();
      $st->close();
    }
  }
  echo json_encode(['exists'=>$exists]);
  exit;
}

$USERS = 'tbl_users';
$DEPTS = 'tbl_departments';

$isNewUsers = columnExists($conn, $USERS, 'userName');
$isNewDepts = columnExists($conn, $DEPTS, 'departmentName');

$U_ID   = $isNewUsers ? 'userID'             : 'id';
$U_UN   = $isNewUsers ? 'userName'           : 'username';
$U_PW   = $isNewUsers ? 'userPassword'       : 'password';
$U_ROLE = $isNewUsers ? 'userRole'           : 'role';
$U_DEPT = $isNewUsers ? 'departmentID'       : 'department_id';
$U_STAT = $isNewUsers ? 'userStatus'         : 'user_Status';
$U_FN   = $isNewUsers ? 'userFirstname'      : 'firstname';
$U_LN   = $isNewUsers ? 'userLastname'       : 'lastname';

/* Optional middle name column */
if ($isNewUsers && columnExists($conn, $USERS, 'userMiddlename')) {
  $U_MN = 'userMiddlename';
} elseif (!$isNewUsers && columnExists($conn, $USERS, 'middlename')) {
  $U_MN = 'middlename';
} else {
  $U_MN = null;
}

$U_EMAIL= $isNewUsers ? 'userEmail'          : 'email';
$U_CONT = $isNewUsers ? 'userContact'        : 'contact_number';
$U_IMG  = $isNewUsers ? 'userDisplayProfile' : 'profile_pic';

$D_ID   = $isNewDepts ? 'departmentID'       : 'id';
$D_NAME = $isNewDepts ? 'departmentName'     : 'department_name';

/* New: column for forcing next-login password change */
$U_REQ = null;
if (columnExists($conn, $USERS, 'requirePasswordChange')) {
  $U_REQ = 'requirePasswordChange';
} elseif (columnExists($conn, $USERS, 'mustChangePassword')) {
  $U_REQ = 'mustChangePassword';
}

/* Static base URL for Apache alias (for profile images) */
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

/* Page meta + per-page CSS */
$page_title = 'Manage Research Accounts';
$extra_css  = ['css/pages/head-manage_accounts.css'];

/* =========================================================
   AJAX: Reset Password (temp)
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_password_ajax'])) {
  header('Content-Type: application/json; charset=utf-8');
  $token = $_POST['_csrf_token'] ?? '';
  if ($token === '' || !hash_equals($_SESSION['_csrf_token'] ?? '', $token)) {
    echo json_encode(['success'=>false,'message'=>'Invalid form token. Please refresh the page.']); exit;
  }

  if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Research Head') {
    echo json_encode(['success'=>false,'message'=>'Session expired. Please log in again.']); exit;
  }
  $actor_id = (int)($_SESSION['user_id'] ?? 0);
  $edit_id  = (int)($_POST['edit_id'] ?? 0);
  if ($edit_id <= 0) { echo json_encode(['success'=>false, 'message'=>'Invalid user id.']); exit; }

  $uname = '';
  if ($s = $conn->prepare("SELECT `$U_UN` AS uname FROM `$USERS` WHERE `$U_ID`=? LIMIT 1")) {
    $s->bind_param('i', $edit_id);
    $s->execute(); $s->bind_result($uname); $s->fetch(); $s->close();
  }
  if (!$uname) { echo json_encode(['success'=>false, 'message'=>'User not found.']); exit; }

  // Generate strong temp password
  $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789@#$%&*!?';
  do {
    $temp = '';
    for ($i=0; $i<12; $i++) { $temp .= $chars[random_int(0, strlen($chars)-1)]; }
  } while (!preg_match('/(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_])/', $temp));

  $hash = password_hash($temp, PASSWORD_DEFAULT);

  if ($U_REQ) {
    $stmt = $conn->prepare("UPDATE `$USERS` SET `$U_PW`=?, `$U_REQ`=1 WHERE `$U_ID`=?");
  } else {
    $stmt = $conn->prepare("UPDATE `$USERS` SET `$U_PW`=? WHERE `$U_ID`=?");
  }
  $stmt->bind_param('si', $hash, $edit_id);

  if ($stmt->execute()) {
    $flagMsg = $U_REQ ? " and set {$U_REQ}=1" : "";
    log_user_action($conn, $edit_id, $actor_id, 'PASSWORD_RESET', "Admin issued temporary password{$flagMsg}");
    echo json_encode(['success'=>true, 'username'=>$uname, 'temp_password'=>$temp]); exit;
  } else {
    echo json_encode(['success'=>false, 'message'=>'DB error while resetting password.']); exit;
  }
}

/* =========================================================
   Page access guard
   ========================================================= */
if (!isset($_SESSION['username']) || $_SESSION['role'] !== 'Research Head') {
  header("Location: login.php");
  exit();
}
$logged_username = $_SESSION['username'] ?? null;
$actor_id        = (int)($_SESSION['user_id'] ?? 0);

/* =========================================================
   Upload directory
   ========================================================= */
if (is_file(__DIR__ . '/../backend/includes/settings.php')) {
  require_once __DIR__ . '/../backend/includes/settings.php';
}
$profileDirRel = (function_exists('get_setting') && isset($conn)) ? rtrim(get_setting($conn, 'profile_pics_dir', 'uploads/profile_pics/'), '/') . '/' : 'uploads/profile_pics/';
$upload_dir_abs = __DIR__ . '/' . $profileDirRel;
$upload_dir_rel = $profileDirRel;

if (!is_dir($upload_dir_abs) || !is_writable($upload_dir_abs)) {
  $_SESSION['flash']['danger'] = "Upload directory missing or not writable: {$upload_dir_abs}";
}

/* Small helper: validate + move uploaded profile image */
function handle_profile_upload(string $field, string $dirAbs, string $dirRel): array {
  if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
    return ['ok'=>false, 'rel'=>'', 'err'=>'No file uploaded.'];
  }
  $f = $_FILES[$field];
  if ($f['error'] === UPLOAD_ERR_NO_FILE) return ['ok'=>true, 'rel'=>'', 'err'=>''];
  if ($f['error'] !== UPLOAD_ERR_OK)      return ['ok'=>false, 'rel'=>'', 'err'=>'Upload error code: ' . $f['error']];
  if (!empty($f['size']) && $f['size'] > 2 * 1024 * 1024) return ['ok'=>false, 'rel'=>'', 'err'=>'Image too large (max 2MB).'];

  $finfo = @finfo_open(FILEINFO_MIME_TYPE);
  $mime  = $finfo ? @finfo_file($finfo, $f['tmp_name']) : null;
  if ($finfo) @finfo_close($finfo);
  $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'];
  if (!$mime || !isset($allowed[$mime])) return ['ok'=>false, 'rel'=>'', 'err'=>'Invalid image type. Allowed: JPG, PNG, GIF, WEBP.'];

  try { $ext = $allowed[$mime]; $name = 'profile_' . bin2hex(random_bytes(6)) . '.' . $ext; }
  catch (Throwable $e) { $name = 'profile_' . uniqid('', true) . '.jpg'; }

  if (!is_dir($dirAbs) || !is_writable($dirAbs)) return ['ok'=>false, 'rel'=>'', 'err'=>'Upload directory not writable.'];
  $dest = rtrim($dirAbs, '/\\') . DIRECTORY_SEPARATOR . $name;
  if (!move_uploaded_file($f['tmp_name'], $dest)) return ['ok'=>false, 'rel'=>'', 'err'=>'Failed to move uploaded file.'];

  return ['ok'=>true, 'rel'=> rtrim($dirRel, '/\\') . '/' . $name, 'err'=>''];
}

/* ---- Limits ---- */
const MAX_HEADS = 2;
const MAX_COORDS_PER_DEPT = 1;

// Flash + helpers
function set_flash($type, $msg) { $_SESSION['flash'][$type] = $msg; }
function show_flash() {
  if (!empty($_SESSION['flash'])) {
    foreach ($_SESSION['flash'] as $type => $msg) {
      $cls = ($type === 'success') ? 'success' : (($type === 'warning') ? 'warning' : 'danger');
      echo '<div class="alert alert-' . $cls . ' alert-dismissible fade show" role="alert">'
          . htmlspecialchars($msg) .
          '<button type="button" class="close" data-dismiss="alert">&times;</button></div>';
    }
    unset($_SESSION['flash']);
  }
}
function dept_name(mysqli $conn, string $DEPTS, string $D_ID, string $D_NAME, int $id): ?string {
  $s = $conn->prepare("SELECT `$D_NAME` FROM `$DEPTS` WHERE `$D_ID`=?");
  $s->bind_param("i", $id);
  $s->execute();
  $s->bind_result($nm);
  $ok = $s->fetch();
  $s->close();
  return $ok ? $nm : null;
}
function set_old_and_errors_add(array $old, array $errors) {
  $_SESSION['old_add']    = $old;
  $_SESSION['errors_add'] = $errors;
  $_SESSION['open_modal'] = 'add';
}
function set_modal_feedback(int $userId, string $tab, string $type, string $msg): void {
  if (!in_array($tab, ['account', 'password'], true)) {
    $tab = 'account';
  }
  $_SESSION['modal_feedback'][$userId] = [
    'type' => $type,
    'tab'  => $tab,
    'msg'  => $msg,
  ];
  $_SESSION['open_general_modal'] = [
    'id'  => $userId,
    'tab' => $tab,
  ];
}

/**
 * Normalize PH contact numbers into +63XXXXXXXXXX (10 digits).
 */
function normalize_ph_contact(string $raw): string {
  $raw = trim($raw);
  if ($raw === '') return '';

  $digits = preg_replace('/\D+/', '', $raw);

  if (strlen($digits) < 10) {
    return '+63' . $digits;
  }

  if (strpos($raw, '+63') === 0 || strpos($digits, '63') === 0) {
    if (strpos($digits, '63') === 0) {
      $digits = substr($digits, 2);
    }
    $digits = substr($digits, -10);
    $digits = str_pad($digits, 10, '0', STR_PAD_LEFT);
    return '+63' . $digits;
  }

  if (strlen($digits) === 11 && $digits[0] === '0') {
    return '+63' . substr($digits, 1);
  }

  if (strlen($digits) === 10) {
    return '+63' . $digits;
  }

  $digits = substr($digits, -10);
  $digits = str_pad($digits, 10, '0', STR_PAD_LEFT);
  return '+63' . $digits;
}

/* =========================
   School email suffix
   ========================= */
const SCHOOL_EMAIL_DOMAIN = 'citycollegeoftagaytay.edu.ph';

/**
 * Returns: [ok, email, error]
 * Accepts either "localpart" or "localpart@anything"
 * Always forces "@citycollegeoftagaytay.edu.ph"
 */
function build_school_email(string $raw, string $domain = SCHOOL_EMAIL_DOMAIN): array {
  $raw = trim($raw);

  // allow user to paste full email; we take only the local part
  if ($raw !== '' && strpos($raw, '@') !== false) {
    $raw = explode('@', $raw, 2)[0];
  }

  $local = strtolower(trim($raw));
  $local = preg_replace('/\s+/', '', $local);

  // Basic local-part validation (adjust if you want stricter/looser)
  // starts/ends with alnum, allows ., _, - in the middle
  if ($local === '') {
    return [false, '', 'Email is required (example: juandelacruz).'];
  }
  if (!preg_match('/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/', $local)) {
    return [false, '', 'Email local-part is invalid. Use letters/numbers and . _ - only.'];
  }

  $email = $local . '@' . $domain;
  return [true, $email, ''];
}

/** Extract local part for prefilling inputs */
function email_local_part(string $email): string {
  $email = trim($email);
  if ($email === '') return '';
  $parts = explode('@', $email, 2);
  return $parts[0] ?? '';
}

/* ✅ Name validation helper (NO numbers) */
function name_has_number(string $s): bool {
  return preg_match('/\d/', $s) === 1;
}

/* ✅ Safe string length (supports UTF-8 if mbstring is enabled) */
function safe_strlen(string $s): int {
  $s = trim($s);
  return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}


/* =========================================================
   ACTIVATE / DEACTIVATE (NO DELETE)
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['deactivate_account'])) {
  csrf_verify();
  $edit_id = intval($_POST['edit_id']);

  // ✅ Load username + role + dept + status of the target account
  $uname  = '';
  $roleDb = '';
  $deptId = null;
  $statDb = null;

  $chk = $conn->prepare("
    SELECT `$U_UN` AS username, `$U_ROLE` AS role, `$U_DEPT` AS department_id, `$U_STAT` AS status_val
    FROM `$USERS`
    WHERE `$U_ID`=? LIMIT 1
  ");
  $chk->bind_param("i", $edit_id);
  $chk->execute();
  $chk->bind_result($uname, $roleDb, $deptId, $statDb);
  $chk->fetch();
  $chk->close();

  $isActiveTarget = $isNewUsers ? ($statDb === 'Active') : ((int)$statDb === 1);

  if ($uname === BACKUP_HEAD_USERNAME) {
    set_flash('danger', 'The default backup account cannot be deactivated.');
    header("Location: head-manage_accounts.php"); exit();
  }

  $stmt = $isNewUsers
    ? $conn->prepare("UPDATE `$USERS` SET `$U_STAT`='Inactive' WHERE `$U_ID`=?")
    : $conn->prepare("UPDATE `$USERS` SET `$U_STAT`=0 WHERE `$U_ID`=?");
  $stmt->bind_param("i", $edit_id);
  if ($stmt->execute()) {
    set_flash('success', 'Account deactivated!');
    log_user_action($conn, $edit_id, $actor_id, 'UPDATE', 'Account deactivated');
  } else {
    set_flash('danger', 'Error deactivating account.');
  }
  header("Location: head-manage_accounts.php"); exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['activate_account'])) {
  csrf_verify();
  $edit_id = (int)($_POST['edit_id'] ?? 0);
  if ($edit_id <= 0) {
    set_flash('danger', 'Invalid user id.');
    header("Location: head-manage_accounts.php"); exit();
  }

  // Look up role + department of the target
  $roleDb = '';
  $deptId = null;

  if ($s = $conn->prepare("SELECT `$U_ROLE` AS role, `$U_DEPT` AS department_id FROM `$USERS` WHERE `$U_ID`=? LIMIT 1")) {
    $s->bind_param("i", $edit_id);
    $s->execute();
    $s->bind_result($roleDb, $deptId);
    $s->fetch();
    $s->close();
  }

  if ($roleDb === '') {
    set_flash('danger', 'User not found.');
    header("Location: head-manage_accounts.php"); exit();
  }

  // ✅ Transaction: deactivate others (if needed) + activate target as ONE atomic action
  $conn->begin_transaction();

  try {
    // If activating a Research Coordinator -> auto-deactivate other ACTIVE coordinators in same dept
    if ($roleDb === 'Research Coordinator' && !empty($deptId)) {

      if ($isNewUsers) {
        $sqlDeactOthers = "
          UPDATE `$USERS`
          SET `$U_STAT`='Inactive'
          WHERE `$U_ROLE`='Research Coordinator'
            AND `$U_DEPT`=?
            AND `$U_STAT`='Active'
            AND `$U_ID`<>?
        ";
        $st = $conn->prepare($sqlDeactOthers);
        $st->bind_param("ii", $deptId, $edit_id);
        $st->execute();
        $st->close();

      } else {
        $sqlDeactOthers = "
          UPDATE `$USERS`
          SET `$U_STAT`=0
          WHERE `$U_ROLE`='Research Coordinator'
            AND `$U_DEPT`=?
            AND `$U_STAT`=1
            AND `$U_ID`<>?
        ";
        $st = $conn->prepare($sqlDeactOthers);
        $st->bind_param("ii", $deptId, $edit_id);
        $st->execute();
        $st->close();
      }
    }

    // Activate the chosen account (also clear verification fields)
    if ($isNewUsers) {
      $stmt = $conn->prepare("UPDATE `$USERS` SET `$U_STAT`='Active', verificationToken = NULL, verificationExpires = NULL, verificationResendCount = 0, verificationLastSentAt = NULL WHERE `$U_ID`=?");
    } else {
      $stmt = $conn->prepare("UPDATE `$USERS` SET `$U_STAT`=1 WHERE `$U_ID`=?");
    }
    $stmt->bind_param("i", $edit_id);
    $stmt->execute();
    $stmt->close();

    $conn->commit();

    set_flash('success', 'Account activated!');

    if ($roleDb === 'Research Coordinator' && !empty($deptId)) {
      $dname = dept_name($conn, $DEPTS, $D_ID, $D_NAME, (int)$deptId) ?? '';
      log_user_action(
        $conn,
        $edit_id,
        $actor_id,
        'UPDATE',
        'Account activated' . ($dname ? " (auto-deactivated other active coordinator(s) in {$dname})" : " (auto-deactivated other active coordinator(s) in same department)")
      );
    } else {
      log_user_action($conn, $edit_id, $actor_id, 'UPDATE', 'Account activated');
    }

  } catch (Throwable $e) {
    $conn->rollback();
    if (isset($stmt) && $stmt instanceof mysqli_stmt) { @$stmt->close(); }
    set_flash('danger', 'Error activating account. Please try again.');
  }

  header("Location: head-manage_accounts.php"); exit();
}

/* =========================================================
   ADD ACCOUNT ✅ updated block + NO numbers in names
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_account'])) {
  csrf_verify();

  $errors = [];

  $username   = trim($_POST['username'] ?? '');
  $password   = $_POST['password'] ?? '';
  $confirm_pw = $_POST['confirm_password'] ?? '';
  if ($confirm_pw === '') $confirm_pw = $password;

  $firstname_in  = trim($_POST['firstname'] ?? '');
  $middlename_in = trim($_POST['middlename'] ?? '');
  $lastname_in   = trim($_POST['lastname'] ?? '');

  // ✅ Name fields: First/Last required, min 2 chars, NO numbers
  if ($firstname_in === '') {
    $errors['firstname'] = 'First name is required.';
  } elseif (safe_strlen($firstname_in) < 2) {
    $errors['firstname'] = 'First name must be at least 2 characters.';
  } elseif (name_has_number($firstname_in)) {
    $errors['firstname'] = 'First name must not contain numbers.';
  }

  if ($lastname_in === '') {
    $errors['lastname'] = 'Last name is required.';
  } elseif (safe_strlen($lastname_in) < 2) {
    $errors['lastname'] = 'Last name must be at least 2 characters.';
  } elseif (name_has_number($lastname_in)) {
    $errors['lastname'] = 'Last name must not contain numbers.';
  }

  // Middle name optional, but still NO numbers
  if ($middlename_in !== '' && name_has_number($middlename_in)) {
    $errors['middlename'] = 'Middle name must not contain numbers.';
  }

  $firstname  = $firstname_in;
  $middlename = $middlename_in;
  $lastname   = $lastname_in;

  $email_raw = trim($_POST['email'] ?? '');

  // Build forced school email
  $email = '';
  [$okEmail, $email, $emailErr] = build_school_email($email_raw);
  if (!$okEmail) {
    $errors['email'] = $emailErr;
  }

  $contactRaw = trim($_POST['contact_number'] ?? '');
  $role       = trim($_POST['role'] ?? '');
  $department = isset($_POST['department']) && $_POST['department'] !== "" ? (int)$_POST['department'] : null;

  $contact = normalize_ph_contact($contactRaw);

  // Password validation
  if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/', $password)) {
    $errors['password'] = 'Password must be at least 8 characters and include a lowercase letter, uppercase letter, number, and symbol.';
  }
  if ($password !== $confirm_pw) {
    $errors['confirm_password'] = 'Passwords do not match.';
  }

  // Contact validation
  if (!preg_match('/^\+63\d{10}$/', $contact)) {
    $errors['contact_number'] = 'Contact number must be in the format +63XXXXXXXXXX (10 digits).';
  }

  // Department requirement
  if ($role === 'Research Coordinator' && empty($department)) {
    $errors['department'] = 'Department is required for Research Coordinator.';
  }

  // Username validation + duplicate check
  if ($username === '') {
    $errors['username'] = 'Username is required.';
  } else {
    $check = $conn->prepare("SELECT `$U_ID` FROM `$USERS` WHERE `$U_UN` = ? LIMIT 1");
    $check->bind_param("s", $username);
    $check->execute();
    $check->store_result();
    if ($check->num_rows > 0) $errors['username'] = 'Username is already taken.';
    $check->close();
  }

  // ✅ Email duplicate check
  if (empty($errors['email'])) {
    $checkE = $conn->prepare("SELECT `$U_ID` FROM `$USERS` WHERE `$U_EMAIL` = ? LIMIT 1");
    $checkE->bind_param("s", $email);
    $checkE->execute();
    $checkE->store_result();
    if ($checkE->num_rows > 0) $errors['email'] = 'Email is already in use.';
    $checkE->close();
  }

  // RA 10173: the account holder is not the one filling in this form, so the
  // Research Head must confirm the person was given the Privacy Notice and
  // agreed to the processing of their personal information.
  if (($_POST['privacy_attest'] ?? '') !== '1') {
    $errors['privacy_attest'] = 'Please confirm that the account holder was informed of the Privacy Notice and gave consent.';
  }

  // Stop on validation errors
  if (!empty($errors)) {
    $old = [
      'username'       => $username,
      'firstname'      => $firstname,
      'middlename'     => $middlename,
      'lastname'       => $lastname,
      'email'          => $email_raw,
      'contact_number' => $contactRaw,
      'role'           => $role,
      'department'     => $department
    ];
    set_old_and_errors_add($old, $errors);
    set_flash('danger', 'Please correct the highlighted fields.');
    header("Location: head-manage_accounts.php"); exit();
  }

  // Limit Research Heads
  if ($role === 'Research Head') {
    $c = $conn->query("SELECT COUNT(*) AS c FROM `$USERS` WHERE `$U_ROLE`='Research Head'");
    $row = $c ? $c->fetch_assoc() : ['c'=>0];
    if ((int)$row['c'] >= MAX_HEADS) {
      $old = [
        'username'       => $username,
        'firstname'      => $firstname,
        'middlename'     => $middlename,
        'lastname'       => $lastname,
        'email'          => $email_raw,
        'contact_number' => $contactRaw,
        'role'           => $role,
        'department'     => $department
      ];
      set_old_and_errors_add($old, ['role'=>'Limit reached: only 2 Research Heads are allowed (main + backup).']);
      set_flash('warning', 'Limit reached: only 2 Research Heads are allowed (main + backup).');
      header("Location: head-manage_accounts.php"); exit();
    }
  }

  // Limit Research Coordinators: only 1 ACTIVE coordinator per department.
  // Instead of silently deactivating the existing one, block the creation
  // and ask the Head to deactivate the current active coordinator first.
  if ($role === 'Research Coordinator' && !empty($department)) {
    $statusActive = $isNewUsers ? 'Active' : 1;

    if ($isNewUsers) {
      $s = $conn->prepare("
        SELECT COUNT(*) FROM `$USERS`
        WHERE `$U_ROLE`='Research Coordinator' AND `$U_DEPT`=? AND `$U_STAT`=?
      ");
      $s->bind_param("is", $department, $statusActive);
    } else {
      $s = $conn->prepare("
        SELECT COUNT(*) FROM `$USERS`
        WHERE `$U_ROLE`='Research Coordinator' AND `$U_DEPT`=? AND `$U_STAT`=?
      ");
      $s->bind_param("ii", $department, $statusActive);
    }
    $s->execute();
    $s->bind_result($activeCoordCount);
    $s->fetch();
    $s->close();

    if ((int)$activeCoordCount >= MAX_COORDS_PER_DEPT) {
      $dname = dept_name($conn, $DEPTS, $D_ID, $D_NAME, (int)$department) ?? 'this department';
      $old = [
        'username'       => $username,
        'firstname'      => $firstname,
        'middlename'     => $middlename,
        'lastname'       => $lastname,
        'email'          => $email_raw,
        'contact_number' => $contactRaw,
        'role'           => $role,
        'department'     => $department
      ];
      $msg = "Limit reached: only 1 active Research Coordinator is allowed for {$dname}. Deactivate the current active coordinator first before adding a new one.";
      set_old_and_errors_add($old, ['department' => $msg]);
      set_flash('warning', $msg);
      header("Location: head-manage_accounts.php"); exit();
    }
  }

  // Profile upload
  $profile_pic = '';
  if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] !== UPLOAD_ERR_NO_FILE) {
    $up = handle_profile_upload('profile_pic', $upload_dir_abs, $upload_dir_rel);
    if (!$up['ok']) {
      $old = [
        'username'       => $username,
        'firstname'      => $firstname,
        'middlename'     => $middlename,
        'lastname'       => $lastname,
        'email'          => $email_raw,
        'contact_number' => $contactRaw,
        'role'           => $role,
        'department'     => $department
      ];
      set_old_and_errors_add($old, ['profile_pic'=>$up['err']]);
      set_flash('danger', $up['err']);
      header("Location: head-manage_accounts.php"); exit();
    }
    $profile_pic = $up['rel'];
  }

  $hashed_password = password_hash($password, PASSWORD_DEFAULT);
  $statusVal = $isNewUsers ? 'Active' : 1;

  // INSERT
  if ($U_MN) {
    $cols = [$U_UN,$U_PW,$U_ROLE,$U_DEPT,$U_FN,$U_MN,$U_LN,$U_EMAIL,$U_CONT,$U_IMG,$U_STAT];
    $placeholders = implode(',', array_fill(0, count($cols), '?'));
    $sql = "INSERT INTO `$USERS` (`".implode('`,`',$cols)."`) VALUES ($placeholders)";
    $stmt = $conn->prepare($sql);

    $types = 'sss' . 'i' . 'ssssss' . ($isNewUsers ? 's' : 'i');
    $stmt->bind_param(
      $types,
      $username, $hashed_password, $role,
      $department,
      $firstname, $middlename, $lastname, $email, $contact, $profile_pic,
      $statusVal
    );
  } else {
    $cols = [$U_UN,$U_PW,$U_ROLE,$U_DEPT,$U_FN,$U_LN,$U_EMAIL,$U_CONT,$U_IMG,$U_STAT];
    $placeholders = implode(',', array_fill(0, count($cols), '?'));
    $sql = "INSERT INTO `$USERS` (`".implode('`,`',$cols)."`) VALUES ($placeholders)";
    $stmt = $conn->prepare($sql);

    $types = 'sss' . 'i' . 'sssss' . ($isNewUsers ? 's' : 'i');
    $stmt->bind_param(
      $types,
      $username, $hashed_password, $role,
      $department,
      $firstname, $lastname, $email, $contact, $profile_pic,
      $statusVal
    );
  }

  // ✅ Transaction for ADD (deactivate old + insert new) so it can’t end up inconsistent
  $conn->begin_transaction();

  try {
    // Note: the 1-active-coordinator-per-department rule is now enforced
    // BEFORE this point (see the block-and-ask check above) — no
    // auto-deactivation happens here anymore. If an active coordinator
    // already exists for this department, execution never reaches here.

    // ✅ Now do the INSERT (your existing $stmt is already prepared above)
    if (!$stmt->execute()) {
      throw new Exception('Insert failed: ' . $stmt->error);
    }

    $newUserId = (int)$stmt->insert_id;

    $stmt->close();

    // RA 10173: save proof of consent in the same transaction as the account
    if ($isNewUsers && !privacy_record_consent($conn, $newUserId, PRIVACY_CONSENT_ADMIN)) {
      throw new Exception('Could not record privacy consent.');
    }

    $conn->commit();

    // Flash + logs (same as your existing success flow)
    $deptName  = $department ? (dept_name($conn, $DEPTS, $D_ID, $D_NAME, (int)$department) ?? '') : '';
    $detail    = "Created account '{$username}' as {$role}" . ($deptName ? " ({$deptName})" : "");

    if ($role === 'Research Coordinator' && $deptName) {
      set_flash('success', "Account created successfully for {$deptName}." . ($profile_pic ? ' Profile image uploaded successfully.' : ''));
    } else {
      set_flash('success', 'Account created successfully!' . ($profile_pic ? ' Profile image uploaded successfully.' : ''));
    }

    log_user_action($conn, $newUserId, $actor_id, 'CREATE', $detail);
    header("Location: head-manage_accounts.php"); exit();

  } catch (Throwable $e) {
    $conn->rollback();
    set_flash('danger', 'Error creating account. Please try again.');
    header("Location: head-manage_accounts.php"); exit();
  }
}

/* =========================================================
   EDIT ACCOUNT (General Settings)
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_account'])) {
  csrf_verify();
  $edit_id = intval($_POST['edit_id']);

  // Raw inputs (validate first)
  $username_in   = trim($_POST['username'] ?? '');
  $firstname_in  = trim($_POST['firstname'] ?? '');
  $middlename_in = trim($_POST['middlename'] ?? '');
  $lastname_in   = trim($_POST['lastname'] ?? '');

  // ✅ Block digits in names
  $badNameFields = [];
  if ($firstname_in !== '' && name_has_number($firstname_in))  $badNameFields[] = 'First Name';
  if ($lastname_in !== '' && name_has_number($lastname_in))    $badNameFields[] = 'Last Name';
  if ($middlename_in !== '' && name_has_number($middlename_in)) $badNameFields[] = 'Middle Name';

  if (!empty($badNameFields)) {
    set_modal_feedback(
      $edit_id,
      'account',
      'danger',
      'Numbers are not allowed in: ' . implode(', ', $badNameFields) . '.'
    );
    header("Location: head-manage_accounts.php"); exit();
  }

  // Keep your existing style (even though prepared statements already protect)
  $username   = $conn->real_escape_string($username_in);
  $firstname  = $conn->real_escape_string($firstname_in);
  $middlename = $conn->real_escape_string($middlename_in);
  $lastname   = $conn->real_escape_string($lastname_in);

  // ✅ force school email domain (accept localpart or full email)
  $email_raw = trim($_POST['email'] ?? '');
  [$okEmail, $emailBuilt, $emailErr] = build_school_email($email_raw);
  if (!$okEmail) {
    set_modal_feedback($edit_id, 'account', 'danger', $emailErr);
    header("Location: head-manage_accounts.php"); exit();
  }
  $email = $emailBuilt;

  $contactRaw= trim($_POST['contact_number'] ?? '');
  $role      = $conn->real_escape_string(trim($_POST['role'] ?? ''));
  $department= isset($_POST['department']) && $_POST['department'] !== "" ? intval($_POST['department']) : null;

  // ✅ email duplicate check (exclude current user)
  if ($chkE = $conn->prepare("SELECT `$U_ID` FROM `$USERS` WHERE `$U_EMAIL`=? AND `$U_ID`<>? LIMIT 1")) {
    $chkE->bind_param('si', $email, $edit_id);
    $chkE->execute();
    $chkE->store_result();
    if ($chkE->num_rows > 0) {
      $chkE->close();
      set_modal_feedback($edit_id, 'account', 'danger', 'Email is already in use.');
      header("Location: head-manage_accounts.php"); exit();
    }
    $chkE->close();
  }

  $contact = normalize_ph_contact($contactRaw);
  if (!preg_match('/^\+63\d{10}$/', $contact)) {
    set_modal_feedback($edit_id, 'account', 'danger', 'Contact number must be in the format +63XXXXXXXXXX (10 digits).');
    header("Location: head-manage_accounts.php"); exit();
  }

  if ($username === $logged_username) { $role = 'Research Head'; $department = null; }

  $currentlyActive = true;
  if ($st = $conn->prepare("SELECT `$U_STAT` FROM `$USERS` WHERE `$U_ID`=? LIMIT 1")) {
    $st->bind_param("i", $edit_id);
    $st->execute();
    $st->bind_result($statusVal);
    if ($st->fetch()) {
      if ($isNewUsers) $currentlyActive = ($statusVal === 'Active');
      else $currentlyActive = ((int)$statusVal === 1);
    }
    $st->close();
  }

  if ($role === 'Research Head') {
    $s = $conn->prepare("SELECT COUNT(*) FROM `$USERS` WHERE `$U_ROLE`='Research Head' AND `$U_ID`<>?");
    $s->bind_param("i", $edit_id); $s->execute(); $s->bind_result($cnt); $s->fetch(); $s->close();
    if ((int)$cnt >= MAX_HEADS) {
      set_modal_feedback($edit_id, 'account', 'warning', 'Limit reached: only 2 Research Heads are allowed (main + backup).');
      header("Location: head-manage_accounts.php"); exit();
    }
  }

  if ($role === 'Research Coordinator') {
    if (empty($department)) {
      set_modal_feedback($edit_id, 'account', 'danger', 'Department is required for Research Coordinator.');
      header("Location: head-manage_accounts.php"); exit();
    }

    if ($currentlyActive) {
      $statusActive = $isNewUsers ? 'Active' : 1;

      if ($isNewUsers) {
        $s = $conn->prepare("
          SELECT COUNT(*)
          FROM `$USERS`
          WHERE `$U_ROLE`='Research Coordinator'
            AND `$U_DEPT`=?
            AND `$U_STAT`=?
            AND `$U_ID`<>?
        ");
        $s->bind_param("isi", $department, $statusActive, $edit_id);
      } else {
        $s = $conn->prepare("
          SELECT COUNT(*)
          FROM `$USERS`
          WHERE `$U_ROLE`='Research Coordinator'
            AND `$U_DEPT`=?
            AND `$U_STAT`=?
            AND `$U_ID`<>?
        ");
        $s->bind_param("iii", $department, $statusActive, $edit_id);
      }

      $s->execute();
      $s->bind_result($cnt);
      $s->fetch();
      $s->close();

      if ((int)$cnt >= MAX_COORDS_PER_DEPT) {
        $dname = dept_name($conn, $DEPTS, $D_ID, $D_NAME, (int)$department) ?? 'this department';
        set_modal_feedback(
          $edit_id,
          'account',
          'warning',
          "Limit reached: only 1 active Research Coordinator is allowed for {$dname}. Deactivate or reassign the other coordinator first."
        );
        header("Location: head-manage_accounts.php"); exit();
      }
    }
  }

  $oldData = null;
  if ($U_MN) {
    $sqlOld = "
      SELECT
        `$U_UN`   AS username,
        `$U_FN`   AS firstname,
        `$U_MN`   AS middlename,
        `$U_LN`   AS lastname,
        `$U_EMAIL` AS email,
        `$U_CONT` AS contact_number,
        `$U_ROLE` AS role,
        `$U_DEPT` AS department_id,
        `$U_IMG`  AS profile_pic
      FROM `$USERS`
      WHERE `$U_ID`=?
      LIMIT 1
    ";
  } else {
    $sqlOld = "
      SELECT
        `$U_UN`   AS username,
        `$U_FN`   AS firstname,
        `$U_LN`   AS lastname,
        `$U_EMAIL` AS email,
        `$U_CONT` AS contact_number,
        `$U_ROLE` AS role,
        `$U_DEPT` AS department_id,
        `$U_IMG`  AS profile_pic
      FROM `$USERS`
      WHERE `$U_ID`=?
      LIMIT 1
    ";
  }
  if ($stmtOld = $conn->prepare($sqlOld)) {
    $stmtOld->bind_param("i", $edit_id);
    $stmtOld->execute();
    $resOld = $stmtOld->get_result();
    if ($resOld && $resOld->num_rows) $oldData = $resOld->fetch_assoc();
    $stmtOld->close();
  }

  $profile_pic     = $oldData['profile_pic'] ?? '';
  $profile_changed = false;

  if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] !== UPLOAD_ERR_NO_FILE) {
    $up = handle_profile_upload('profile_pic', $upload_dir_abs, $upload_dir_rel);
    if (!$up['ok']) {
      set_modal_feedback($edit_id, 'account', 'danger', $up['err']);
      header("Location: head-manage_accounts.php"); exit();
    }
    if ($up['rel'] !== '') {
      if ($profile_pic && strpos($profile_pic, $upload_dir_rel) === 0) {
        $oldFs = __DIR__ . '/' . $profile_pic;
        if (is_file($oldFs)) @unlink($oldFs);
      }
      $profile_pic     = $up['rel'];
      $profile_changed = true;
    }
  }

  if ($U_MN) {
    $sql = "UPDATE `$USERS`
            SET `$U_UN`=?, `$U_FN`=?, `$U_MN`=?, `$U_LN`=?, `$U_EMAIL`=?, `$U_CONT`=?, `$U_ROLE`=?, `$U_DEPT`=?, `$U_IMG`=?
            WHERE `$U_ID`=?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param(
      "sssssssisi",
      $username, $firstname, $middlename, $lastname, $email, $contact, $role, $department, $profile_pic, $edit_id
    );
  } else {
    $sql = "UPDATE `$USERS`
            SET `$U_UN`=?, `$U_FN`=?, `$U_LN`=?, `$U_EMAIL`=?, `$U_CONT`=?, `$U_ROLE`=?, `$U_DEPT`=?, `$U_IMG`=?
            WHERE `$U_ID`=?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param(
      "ssssssisi",
      $username, $firstname, $lastname, $email, $contact, $role, $department, $profile_pic, $edit_id
    );
  }

  if ($stmt->execute()) {
    log_user_action($conn, $edit_id, $actor_id, 'UPDATE', "Updated account '{$username}'");
    set_modal_feedback($edit_id, 'account', 'success', 'Account updated successfully!' . ($profile_changed ? ' Profile image uploaded successfully.' : ''));
  } else {
    set_modal_feedback($edit_id, 'account', 'danger', 'Error updating account! ' . $stmt->error);
  }
  header("Location: head-manage_accounts.php"); exit();
}

/* =========================================================
   CHANGE PASSWORD (from General Settings modal)
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password_account'])) {
  csrf_verify();
  $edit_id = (int)($_POST['edit_id'] ?? 0);
  $current = $_POST['current_password'] ?? '';
  $new     = $_POST['new_password'] ?? '';
  $confirm = $_POST['confirm_password'] ?? '';

  if ($edit_id <= 0) {
    set_flash('danger','Invalid target account.');
    header("Location: head-manage_accounts.php"); exit();
  }

  if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/', $new)) {
    set_modal_feedback($edit_id, 'password', 'danger', 'New password must be at least 8 characters and include lowercase, uppercase, number, and symbol.');
    header("Location: head-manage_accounts.php"); exit();
  }
  if ($new !== $confirm) {
    set_modal_feedback($edit_id, 'password', 'danger', 'New passwords do not match.');
    header("Location: head-manage_accounts.php"); exit();
  }

  $oldHash = null;
  if ($st = $conn->prepare("SELECT `$U_PW` FROM `$USERS` WHERE `$U_ID`=? LIMIT 1")) {
    $st->bind_param('i', $edit_id);
    $st->execute();
    $st->bind_result($oldHash);
    $st->fetch();
    $st->close();
  }

  if (!$oldHash) {
    set_modal_feedback($edit_id, 'password', 'danger', 'Account not found.');
    header("Location: head-manage_accounts.php"); exit();
  }

  if (!password_verify($current, $oldHash)) {
    set_modal_feedback($edit_id, 'password', 'danger', 'Current password is incorrect for this account.');
    header("Location: head-manage_accounts.php"); exit();
  }

  if (password_verify($new, $oldHash)) {
    set_modal_feedback($edit_id, 'password', 'danger', 'New password must be different from the current password.');
    header("Location: head-manage_accounts.php"); exit();
  }

  $newHash = password_hash($new, PASSWORD_DEFAULT);
  if ($U_REQ) $sql = "UPDATE `$USERS` SET `$U_PW`=?, `$U_REQ`=0 WHERE `$U_ID`=? LIMIT 1";
  else        $sql = "UPDATE `$USERS` SET `$U_PW`=? WHERE `$U_ID`=? LIMIT 1";

  if ($st = $conn->prepare($sql)) {
    $st->bind_param('si', $newHash, $edit_id);
    $ok = $st->execute();
    $st->close();

    if ($ok) {
      set_modal_feedback($edit_id, 'password', 'success', 'Password changed successfully for this account.');
      log_user_action($conn, $edit_id, $actor_id, 'PASSWORD_CHANGE', 'Password changed via Manage Accounts > General Settings');
    } else {
      set_modal_feedback($edit_id, 'password', 'danger', 'Error updating password.');
    }
  } else {
    set_modal_feedback($edit_id, 'password', 'danger', 'Database error while updating password.');
  }
  header("Location: head-manage_accounts.php"); exit();
}

/* =========================================================
   FETCH LISTS
   ========================================================= */
$requireSelect = $U_REQ ? "u.`$U_REQ` AS require_flag" : "0 AS require_flag";
$nameSelectMid = $U_MN ? "      u.`$U_MN`   AS middlename,\n" : "      '' AS middlename,\n";

$backupEsc  = $conn->real_escape_string(BACKUP_HEAD_USERNAME);
/* Tab state persistence */
$accPageName = basename(__FILE__);
$accTab = $_GET['acc_tab'] ?? session_tab_get($accPageName, 'all');
if (isset($_GET['acc_tab'])) {
  session_tab_set($accPageName, $accTab);
}
$allowedAccTabs = ['all', 'staff', 'students'];
if (!in_array($accTab, $allowedAccTabs, true)) $accTab = 'all';

$roleFilter = '';
switch ($accTab) {
  case 'staff':
    $roleFilter = "AND u.`$U_ROLE` IN ('Research Head','Research Coordinator','Librarian')";
    break;
  case 'students':
    $roleFilter = "AND u.`$U_ROLE` = 'Student'";
    break;
  default:
    $roleFilter = '';
}

$pageAcc   = max(1, (int)($_GET['acc_page'] ?? 1));
$perPageAcc = 20;
$offsetAcc  = ($pageAcc - 1) * $perPageAcc;

$countSql = "
  SELECT COUNT(*) AS total
  FROM `$USERS` u
  WHERE u.`$U_UN` <> '{$backupEsc}'
  $roleFilter
";
$countRes = $conn->query($countSql);
$totalAcc = ($countRes && $row = $countRes->fetch_assoc()) ? (int)$row['total'] : 0;
$totalPagesAcc = max(1, (int)ceil($totalAcc / $perPageAcc));

$accountsSql = "
  SELECT 
    u.`$U_ID`   AS id,
    u.`$U_UN`   AS username,
    u.`$U_ROLE` AS role,
    u.`$U_DEPT` AS department_id,
    d.`$D_NAME` AS department,
    u.`$U_FN`   AS firstname,
" . $nameSelectMid . "
    u.`$U_LN`   AS lastname,
    u.`$U_EMAIL` AS email,
    u.`$U_CONT` AS contact_number,
    u.`$U_IMG`  AS profile_pic,
    " . ($isNewUsers ? "CASE WHEN u.`$U_STAT`='Active' THEN 1 ELSE 0 END" : "u.`$U_STAT`") . " AS user_Status,
    $requireSelect
  FROM `$USERS` u
  LEFT JOIN `$DEPTS` d ON u.`$U_DEPT` = d.`$D_ID`
  WHERE u.`$U_UN` <> '{$backupEsc}'
  $roleFilter
  ORDER BY u.`$U_ROLE` ASC, u.`$U_UN` ASC
  LIMIT $perPageAcc OFFSET $offsetAcc
";
$accounts = $conn->query($accountsSql);

$departments = $conn->query("
  SELECT `$D_ID` AS id, `$D_NAME` AS department_name
  FROM `$DEPTS`
  ORDER BY `$D_NAME` ASC
");

$old_add    = $_SESSION['old_add']    ?? [];
$errors_add = $_SESSION['errors_add'] ?? [];
$open_modal = $_SESSION['open_modal'] ?? null;

$modal_feedback     = $_SESSION['modal_feedback']     ?? [];
$open_general_modal = $_SESSION['open_general_modal'] ?? null;

unset(
  $_SESSION['old_add'],
  $_SESSION['errors_add'],
  $_SESSION['open_modal'],
  $_SESSION['modal_feedback'],
  $_SESSION['open_general_modal']
);

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>

<!-- SCROLL WRAPPER -->
<div id="mainContentScroll">
  <div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
      <div class="mb-2">
        <h1 class="h3 font-weight-bold text-dark">
          <i class="fas fa-users-cog mr-2 text-primary"></i>Manage Research Accounts
        </h1>
        <p class="text-muted mb-0">
          Create, edit, and activate/deactivate accounts.
        </p>
      </div>
      <button class="btn btn-primary" data-toggle="modal" data-target="#addAccountModal">
        <i class="fas fa-user-plus"></i> Add Account
      </button>
    </div>

    <?php show_flash(); ?>

    <div class="card shadow mb-4">
      <div class="card-header bg-white py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
          <h5 class="m-0 font-weight-bold text-dark">
            <i class="fas fa-users mr-2"></i>Account Management
          </h5>
          <div class="small text-muted">Create, update, or control user access for all accounts.</div>
        </div>
        <ul class="nav nav-tabs card-header-tabs mt-2" id="accountTab" role="tablist">
          <li class="nav-item">
            <a class="nav-link <?= $accTab === 'all' ? 'active' : '' ?>" href="?acc_tab=all&amp;acc_page=1">
              <i class="fas fa-list mr-1"></i>All Accounts
            </a>
          </li>
          <li class="nav-item">
            <a class="nav-link <?= $accTab === 'staff' ? 'active' : '' ?>" href="?acc_tab=staff&amp;acc_page=1">
              <i class="fas fa-user-tie mr-1"></i>Staff Accounts
            </a>
          </li>
          <li class="nav-item">
            <a class="nav-link <?= $accTab === 'students' ? 'active' : '' ?>" href="?acc_tab=students&amp;acc_page=1">
              <i class="fas fa-user-graduate mr-1"></i>Student Accounts
            </a>
          </li>
        </ul>
      </div>
      <div class="card-body">
        <div class="table-responsive">
          <table class="table table-bordered table-hover mb-0 responsive-table">
            <thead class="thead-light">
              <tr>
                <th>Profile</th>
                <th class="d-none d-lg-table-cell">Name</th>
                <th class="d-none d-md-table-cell">Department</th>
                <th>Username</th>
                <th class="d-none d-sm-table-cell">Role</th>
                <th class="d-none d-xl-table-cell">Email</th>
                <th class="text-center">Status</th>
                <th class="text-center" style="width:140px;">Actions</th>
              </tr>
            </thead>
            <tbody>
            <?php
            $edit_modals = '';
            if ($accounts && $accounts->num_rows):
              while ($acc = $accounts->fetch_assoc()):
                $mid         = isset($acc['middlename']) ? trim($acc['middlename']) : '';
                $displayName = trim($acc['firstname'] . ' ' . ($mid !== '' ? $mid . ' ' : '') . $acc['lastname']);
            ?>
              <tr class="row-card">
                <td data-label="Profile">
                  <?php if ($acc['profile_pic']): ?>
                    <img src="<?= htmlspecialchars($base_url . ltrim($acc['profile_pic'], '/')) ?>"
                        class="profile-thumb"
                        alt="Profile"
                        width="40"
                        height="40"
                        style="border-radius:50%;object-fit:cover;">
                  <?php else: ?>
                    <span class="text-muted">No image</span>
                  <?php endif; ?>
                </td>

                <td class="d-none d-lg-table-cell" data-label="Name">
                  <?= htmlspecialchars($displayName ?: '-') ?>
                </td>

                <td class="d-none d-md-table-cell" data-label="Department">
                  <?= htmlspecialchars($acc['department'] ?: '-') ?>
                </td>

                <td data-label="Username">
                  <?= htmlspecialchars($acc['username']) ?>
                </td>

                <td class="d-none d-sm-table-cell" data-label="Role">
                  <?= htmlspecialchars($acc['role']) ?>
                </td>

                <td class="d-none d-xl-table-cell" data-label="Email">
                  <?= htmlspecialchars($acc['email']) ?>
                </td>

                <td data-label="Status" class="text-center align-middle">
                  <?php if ($acc['user_Status']): ?>
                    <span class="badge badge-success">Active</span>
                  <?php else: ?>
                    <span class="badge badge-danger">Deactivated</span>
                  <?php endif; ?>
                  <?php if (!empty($acc['require_flag'])): ?>
                    <span class="badge badge-warning ml-1">Reset pending</span>
                  <?php endif; ?>
                </td>

                <td data-label="Actions" class="text-center align-middle">
                  <div class="dropdown d-inline-block">
                    <button class="btn btn-sm btn-primary dropdown-toggle btn-manage"
                            type="button"
                            id="dropdownMenu<?= $acc['id'] ?>"
                            data-toggle="dropdown"
                            aria-haspopup="true"
                            aria-expanded="false">
                      Manage
                    </button>
                    <div class="dropdown-menu dropdown-menu-right menu-wide" aria-labelledby="dropdownMenu<?= $acc['id'] ?>">
                      <button type="button" class="dropdown-item item-flex"
                              data-toggle="modal" data-target="#modalGeneral<?= $acc['id'] ?>">
                        <i class="fas fa-user-cog fa-fw"></i><span>General Settings</span>
                      </button>

                      <button type="button"
                              class="dropdown-item item-flex text-warning js-reset-temp"
                              data-user-id="<?= (int)$acc['id'] ?>"
                              data-username="<?= htmlspecialchars($acc['username'], ENT_QUOTES) ?>">
                        <i class="fas fa-undo-alt fa-fw"></i><span>Reset Password (temp)</span>
                      </button>

                      <?php if ($acc['user_Status']): ?>
                        <button type="button" class="dropdown-item item-flex text-danger"
                                data-toggle="modal" data-target="#modalDeactivate<?= $acc['id'] ?>">
                          <i class="fas fa-user-slash fa-fw"></i><span>Deactivate Account</span>
                        </button>
                      <?php else: ?>
                        <button type="button" class="dropdown-item item-flex text-success"
                                data-toggle="modal" data-target="#modalActivate<?= $acc['id'] ?>">
                          <i class="fas fa-user-check fa-fw"></i><span>Activate Account</span>
                        </button>
                      <?php endif; ?>
                    </div>
                  </div>
                </td>
              </tr>

              <?php
              // Build modals per row
              $departments->data_seek(0);
              $uid         = (int)$acc['id'];
              $accFeedback = $modal_feedback[$uid] ?? null;
              $fullName   = $displayName ?: $acc['username'];
              $roleLabel  = $acc['role'] ?: 'User';
              $deptLabel  = $acc['department'] ?: '';
              $profileSrc = $acc['profile_pic']
                ? ($base_url . ltrim($acc['profile_pic'], '/'))
                : 'img/undraw_profile.svg';

              ob_start();
              ?>

              <!-- General Settings Modal (My Profile-style) -->
              <div class="modal fade" id="modalGeneral<?= $acc['id'] ?>" tabindex="-1" aria-labelledby="generalModalLabel<?= $acc['id'] ?>" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered modal-lg">
                  <div class="modal-content head-general-modal">
                    <div class="modal-header">
                      <h5 class="modal-title" id="generalModalLabel<?= $acc['id'] ?>">
                        <i class="fas fa-id-badge mr-2 text-primary"></i>Account Profile
                      </h5>
                      <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                      </button>
                    </div>

                    <div class="modal-body">
                      <?php if ($accFeedback):
                        $cls = 'danger';
                        if (($accFeedback['type'] ?? '') === 'success') $cls = 'success';
                        elseif (($accFeedback['type'] ?? '') === 'warning') $cls = 'warning';
                      ?>
                        <div class="alert alert-<?= $cls ?> alert-dismissible fade show mb-3">
                          <?= htmlspecialchars($accFeedback['msg'] ?? '') ?>
                          <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                          </button>
                        </div>
                      <?php endif; ?>

                      <div class="profile-header">
                        <img class="profile-avatar"
                             src="<?= htmlspecialchars($profileSrc) ?>"
                             alt="<?= htmlspecialchars($fullName) ?>"
                             onerror="this.onerror=null;this.src='img/undraw_profile.svg';">
                        <div class="profile-info">
                          <div class="profile-name"><?= htmlspecialchars($fullName) ?></div>
                          <div class="profile-role">
                            <?= htmlspecialchars($roleLabel) ?>
                            <?php if (!empty($deptLabel)): ?>
                              &nbsp;•&nbsp;<?= htmlspecialchars($deptLabel) ?>
                            <?php endif; ?>
                          </div>
                          <div class="small text-muted">@<?= htmlspecialchars($acc['username']) ?></div>
                        </div>
                      </div>

                      <ul class="nav nav-tabs" id="userProfileTabs<?= $acc['id'] ?>" role="tablist">
                        <li class="nav-item" role="presentation">
                          <a class="nav-link active"
                             id="user-profile-tab<?= $acc['id'] ?>"
                             data-toggle="tab"
                             href="#user-profile<?= $acc['id'] ?>"
                             role="tab"
                             aria-controls="user-profile<?= $acc['id'] ?>"
                             aria-selected="true">
                            <i class="fas fa-eye mr-1"></i>View Profile
                          </a>
                        </li>
                        <li class="nav-item" role="presentation">
                          <a class="nav-link"
                             id="user-account-tab<?= $acc['id'] ?>"
                             data-toggle="tab"
                             href="#user-account<?= $acc['id'] ?>"
                             role="tab"
                             aria-controls="user-account<?= $acc['id'] ?>"
                             aria-selected="false">
                            <i class="fas fa-cog mr-1"></i>Account Settings
                          </a>
                        </li>
                        <li class="nav-item" role="presentation">
                          <a class="nav-link"
                             id="user-password-tab<?= $acc['id'] ?>"
                             data-toggle="tab"
                             href="#user-password<?= $acc['id'] ?>"
                             role="tab"
                             aria-controls="user-password<?= $acc['id'] ?>"
                             aria-selected="false">
                            <i class="fas fa-lock mr-1"></i>Change Password
                          </a>
                        </li>
                      </ul>

                      <div class="tab-content" id="userProfileTabsContent<?= $acc['id'] ?>">
                        <!-- View Profile -->
                        <div class="tab-pane fade show active"
                             id="user-profile<?= $acc['id'] ?>"
                             role="tabpanel"
                             aria-labelledby="user-profile-tab<?= $acc['id'] ?>">

                          <div class="row">
                            <div class="col-md-6">
                              <div class="mb-3">
                                <label class="form-label">Username</label>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($acc['username']) ?>" disabled>
                              </div>
                            </div>
                            <div class="col-md-6">
                              <div class="mb-3">
                                <label class="form-label">Role</label>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($acc['role'] ?: '-') ?>" disabled>
                              </div>
                            </div>
                          </div>

                          <div class="row">
                            <div class="col-md-4">
                              <div class="mb-3">
                                <label class="form-label">First Name</label>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($acc['firstname']) ?>" disabled>
                              </div>
                            </div>
                            <div class="col-md-4">
                              <div class="mb-3">
                                <label class="form-label">Middle Name</label>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($acc['middlename']) ?>" disabled>
                              </div>
                            </div>
                            <div class="col-md-4">
                              <div class="mb-3">
                                <label class="form-label">Last Name</label>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($acc['lastname']) ?>" disabled>
                              </div>
                            </div>
                          </div>

                          <div class="row">
                            <div class="col-md-6">
                              <div class="mb-3">
                                <label class="form-label">Email</label>
                                <div class="input-group w-100 flex-nowrap">
                                  <input
                                    type="text"
                                    class="form-control"
                                    value="<?= htmlspecialchars(email_local_part($acc['email'] ?? '')) ?>"
                                    disabled
                                  >
                                  <div class="input-group-append">
                                    <span class="input-group-text">@<?= htmlspecialchars(SCHOOL_EMAIL_DOMAIN) ?></span>
                                  </div>
                                </div>
                              </div>
                            </div>

                            <div class="col-md-6">
                              <div class="mb-3">
                                <label class="form-label">Contact Number</label>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($acc['contact_number']) ?>" disabled>
                              </div>
                            </div>
                          </div>

                          <div class="mb-3">
                            <label class="form-label">Department</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($acc['department'] ?: '-') ?>" disabled>
                          </div>

                          <div class="alert alert-info">
                            <small>
                              <i class="fas fa-info-circle mr-1"></i>
                              This is a view-only profile. To make changes, use the "Account Settings" or "Change Password" tabs.
                            </small>
                          </div>
                        </div>

                        <!-- Account Settings -->
                        <div class="tab-pane fade"
                             id="user-account<?= $acc['id'] ?>"
                             role="tabpanel"
                             aria-labelledby="user-account-tab<?= $acc['id'] ?>">

                          <form method="POST" enctype="multipart/form-data">
                            <?= csrf_field() ?>
                            <input type="hidden" name="edit_account" value="1">
                            <input type="hidden" name="edit_id" value="<?= $acc['id'] ?>">

                            <div class="row">
                              <div class="col-md-6">
                                <div class="mb-3">
                                  <label class="form-label"><span class="text-danger mr-1">*</span>Username</label>
                                  <input
                                    name="username"
                                    type="text"
                                    class="form-control"
                                    value="<?= htmlspecialchars($acc['username']) ?>"
                                    required
                                    <?= ($acc['username'] === $logged_username) ? 'readonly' : '' ?>>
                                </div>
                              </div>
                              <div class="col-md-6">
                                <div class="mb-3">
                                  <label class="form-label"><span class="text-danger mr-1">*</span>Role</label>
                                  <?php if ($acc['username'] === $logged_username): ?>
                                    <input type="text" class="form-control" value="Research Head" disabled>
                                    <input type="hidden" name="role" value="Research Head">
                                  <?php else: ?>
                                    <select
                                      name="role"
                                      class="form-control"
                                      id="role-<?= $acc['id'] ?>"
                                      onchange="toggleDept('<?= $acc['id'] ?>')"
                                      required>
                                      <option value="Research Coordinator" <?= $acc['role'] === 'Research Coordinator' ? 'selected' : '' ?>>Research Coordinator</option>
                                      <option value="Research Head" <?= $acc['role'] === 'Research Head' ? 'selected' : '' ?>>Research Head</option>
                                    </select>
                                  <?php endif; ?>
                                </div>
                              </div>
                            </div>

                            <div class="row">
                              <div class="col-md-12">
                                <div class="mb-3" id="dept-group-<?= $acc['id'] ?>" <?= $acc['role'] === 'Research Head' ? 'style="display:none"' : '' ?>>
                                  <label class="form-label"><span class="text-danger mr-1">*</span>Department</label>
                                  <select name="department" class="form-control">
                                    <option value="">-- Select Department --</option>
                                    <?php foreach ($departments as $d): ?>
                                      <option value="<?= $d['id'] ?>" <?= ($acc['department_id'] == $d['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($d['department_name']) ?>
                                      </option>
                                    <?php endforeach; ?>
                                  </select>
                                </div>
                              </div>
                            </div>

                            <div class="row">
                              <div class="col-md-4">
                                <div class="mb-3">
                                  <label class="form-label"><span class="text-danger mr-1">*</span>First Name</label>
                                  <input
                                    name="firstname"
                                    type="text"
                                    class="form-control js-no-digits"
                                    pattern="^[^0-9]*$"
                                    title="Numbers are not allowed in names."
                                    oninput="this.value=this.value.replace(/[0-9]/g,'');"
                                    value="<?= htmlspecialchars($acc['firstname']) ?>"
                                    required>
                                </div>
                              </div>
                              <div class="col-md-4">
                                <div class="mb-3">
                                  <label class="form-label">Middle Name</label>
                                  <input
                                    name="middlename"
                                    type="text"
                                    class="form-control js-no-digits"
                                    pattern="^[^0-9]*$"
                                    title="Numbers are not allowed in names."
                                    oninput="this.value=this.value.replace(/[0-9]/g,'');"
                                    value="<?= htmlspecialchars($acc['middlename']) ?>">
                                </div>
                              </div>
                              <div class="col-md-4">
                                <div class="mb-3">
                                  <label class="form-label"><span class="text-danger mr-1">*</span>Last Name</label>
                                  <input
                                    name="lastname"
                                    type="text"
                                    class="form-control js-no-digits"
                                    pattern="^[^0-9]*$"
                                    title="Numbers are not allowed in names."
                                    oninput="this.value=this.value.replace(/[0-9]/g,'');"
                                    value="<?= htmlspecialchars($acc['lastname']) ?>"
                                    required>
                                </div>
                              </div>
                            </div>

                            <div class="row">
                              <div class="col-md-6">
                                <div class="mb-3">
                                  <label class="form-label"><span class="text-danger mr-1">*</span>Email</label>
                                  <div class="input-group">
                                    <input
                                      name="email"
                                      type="text"
                                      class="form-control js-email-local"
                                      value="<?= htmlspecialchars(email_local_part($acc['email'] ?? '')) ?>"
                                      placeholder="username"
                                      autocomplete="email"
                                    >
                                    <div class="input-group-append">
                                      <span class="input-group-text">@<?= htmlspecialchars(SCHOOL_EMAIL_DOMAIN) ?></span>
                                    </div>
                                  </div>
                                </div>
                              </div>
                              <div class="col-md-6">
                                <div class="mb-3">
                                  <label class="form-label"><span class="text-danger mr-1">*</span>Contact Number</label>
                                  <input name="contact_number" type="tel" inputmode="numeric"
                                         pattern="^\+63\d{10}$" maxlength="13"
                                         class="form-control js-phone"
                                         value="<?= htmlspecialchars($acc['contact_number']) ?>" required>
                                  <div class="invalid-feedback">
                                    Contact number must be in the format +63XXXXXXXXXX (10 digits).
                                  </div>
                                </div>
                              </div>
                            </div>

                            <div class="avatar-upload">
                              <img src="<?= htmlspecialchars($profileSrc) ?>" class="avatar-preview" alt="Profile"
                                   onerror="this.onerror=null;this.src='img/undraw_profile.svg';">
                              <div class="avatar-controls">
                                <label class="form-label">Profile Image</label>
                                <div class="custom-file">
                                  <input type="file" class="custom-file-input" name="profile_pic"
                                         id="profilePic<?= $acc['id'] ?>" accept="image/*">
                                  <label class="custom-file-label text-truncate" for="profilePic<?= $acc['id'] ?>">Choose new profile image</label>
                                </div>
                                <small class="form-text text-muted">Recommended: JPG, PNG or GIF (Max 2MB)</small>
                              </div>
                            </div>

                            <div class="text-right mt-4">
                              <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save mr-1"></i>Save Account Settings
                              </button>
                            </div>
                          </form>
                        </div>

                        <!-- Change Password -->
                        <div class="tab-pane fade"
                             id="user-password<?= $acc['id'] ?>"
                             role="tabpanel"
                             aria-labelledby="user-password-tab<?= $acc['id'] ?>">

                          <form method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="change_password_account" value="1">
                            <input type="hidden" name="edit_id" value="<?= $acc['id'] ?>">

                            <div class="mb-3">
                              <label class="form-label">Current Password</label>
                              <div class="input-group">
                                <input type="password" class="form-control" name="current_password" id="currPw<?= $acc['id'] ?>" autocomplete="current-password" required>
                                <div class="input-group-append">
                                  <button class="btn btn-outline-secondary btn-sm toggle-password" type="button" data-target="currPw<?= $acc['id'] ?>" tabindex="-1">
                                    <i class="fas fa-eye"></i>
                                  </button>
                                </div>
                              </div>
                            </div>

                            <div class="mb-3">
                              <label class="form-label">New Password</label>
                              <div class="input-group">
                                <input type="password" class="form-control js-pw-change" name="new_password"
                                       id="newPw<?= $acc['id'] ?>" autocomplete="new-password" required>
                                <div class="input-group-append">
                                  <button class="btn btn-outline-secondary btn-sm toggle-password" type="button" data-target="newPw<?= $acc['id'] ?>" tabindex="-1">
                                    <i class="fas fa-eye"></i>
                                  </button>
                                </div>
                              </div>

                              <div class="password-strength mt-2">
                                <div class="strength-bar">
                                  <div class="strength-bar-inner" data-strength-inner></div>
                                </div>
                                <div class="strength-text small text-muted" data-strength-text>Password strength</div>
                              </div>

                              <div class="password-hints mt-2" data-pw-hints>
                                <div class="pw-label text-muted" data-pw-label>Weak Password</div>
                                <ul class="mb-0 pl-3 small">
                                  <li data-rule="length" class="text-muted">At least 8 characters</li>
                                  <li data-rule="upper" class="text-muted">One uppercase letter</li>
                                  <li data-rule="lower" class="text-muted">One lowercase letter</li>
                                  <li data-rule="number" class="text-muted">One number</li>
                                  <li data-rule="special" class="text-muted">One special character</li>
                                </ul>
                              </div>
                            </div>

                            <div class="mb-3">
                              <label class="form-label">Confirm New Password</label>
                              <div class="input-group">
                                <input type="password" class="form-control" name="confirm_password"
                                       id="confirmPw<?= $acc['id'] ?>" autocomplete="new-password" required>
                                <div class="input-group-append">
                                  <button class="btn btn-outline-secondary btn-sm toggle-password" type="button" data-target="confirmPw<?= $acc['id'] ?>" tabindex="-1">
                                    <i class="fas fa-eye"></i>
                                  </button>
                                </div>
                              </div>
                              <div class="invalid-feedback">Passwords do not match</div>
                            </div>

                            <div class="text-right mt-4">
                              <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">
                                <i class="fas fa-times mr-1"></i>Cancel
                              </button>
                              <button type="submit" class="btn btn-primary">
                                <i class="fas fa-key mr-1"></i>Change Password
                              </button>
                            </div>
                          </form>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Deactivate Modal -->
              <div class="modal fade" id="modalDeactivate<?= $acc['id'] ?>" tabindex="-1" aria-labelledby="deactivateLabel<?= $acc['id'] ?>" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                  <form method="POST" class="modal-content">
                    <?= csrf_field() ?>
                    <input type="hidden" name="deactivate_account" value="1">
                    <input type="hidden" name="edit_id" value="<?= $acc['id'] ?>">
                    <div class="modal-header bg-warning text-dark">
                      <h5 class="modal-title" id="deactivateLabel<?= $acc['id'] ?>"><i class="fas fa-user-slash mr-2"></i>Deactivate Account</h5>
                      <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    </div>
                    <div class="modal-body">
                      Deactivate <strong><?= htmlspecialchars($acc['username']) ?></strong>? They won't be able to sign in until reactivated.
                    </div>
                    <div class="modal-footer bg-light">
                      <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
                      <button type="submit" class="btn btn-warning">Deactivate</button>
                    </div>
                  </form>
                </div>
              </div>

              <!-- Activate Modal -->
              <div class="modal fade" id="modalActivate<?= $acc['id'] ?>" tabindex="-1" aria-labelledby="activateLabel<?= $acc['id'] ?>" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                  <form method="POST" class="modal-content">
                    <?= csrf_field() ?>
                    <input type="hidden" name="activate_account" value="1">
                    <input type="hidden" name="edit_id" value="<?= $acc['id'] ?>">
                    <div class="modal-header bg-success text-white">
                      <h5 class="modal-title" id="activateLabel<?= $acc['id'] ?>"><i class="fas fa-user-check mr-2"></i>Activate Account</h5>
                      <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    </div>
                    <div class="modal-body">
                      Activate <strong><?= htmlspecialchars($acc['username']) ?></strong> so they can sign in again?
                    </div>
                    <div class="modal-footer bg-light">
                      <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
                      <button type="submit" class="btn btn-success">Activate</button>
                    </div>
                  </form>
                </div>
              </div>

              <?php
              $edit_modals .= ob_get_clean();
              endwhile;
            else: ?>
              <tr><td colspan="8" class="text-center">No accounts found.</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
<?php if ($totalPagesAcc > 1): ?>
<?php $tabQuery = $accTab !== 'all' ? "acc_tab=$accTab&amp;" : ''; ?>
<div class="d-flex justify-content-between align-items-center mt-3 px-2">
  <small class="text-muted"><?= $totalAcc ?> account(s)</small>
  <nav>
    <ul class="pagination pagination-sm mb-0">
      <li class="page-item <?= $pageAcc <= 1 ? 'disabled' : '' ?>">
        <a class="page-link" href="?<?= $tabQuery ?>acc_page=<?= $pageAcc - 1 ?>">Prev</a>
      </li>
      <?php for ($p = 1; $p <= $totalPagesAcc; $p++): ?>
        <li class="page-item <?= $p === $pageAcc ? 'active' : '' ?>">
          <a class="page-link" href="?<?= $tabQuery ?>acc_page=<?= $p ?>"><?= $p ?></a>
        </li>
      <?php endfor; ?>
      <li class="page-item <?= $pageAcc >= $totalPagesAcc ? 'disabled' : '' ?>">
        <a class="page-link" href="?<?= $tabQuery ?>acc_page=<?= $pageAcc + 1 ?>">Next</a>
      </li>
    </ul>
  </nav>
</div>
<?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ADD ACCOUNT MODAL (WIZARD) -->
<div class="modal fade" id="addAccountModal" tabindex="-1" aria-labelledby="addAccountModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <form method="POST" class="modal-content" enctype="multipart/form-data" onsubmit="return validateFormSubmit(this)">
      <?= csrf_field() ?>
      <input type="hidden" name="add_account" value="1">

      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title" id="addAccountModalLabel">
          <i class="fas fa-user-plus mr-2"></i>Add New Account
        </h5>
        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
          <span class="sr-only">Close</span><span aria-hidden="true">&times;</span>
        </button>
      </div>

      <div class="modal-body">
        <div class="container-fluid">

          <!-- Progress Steps -->
          <div class="form-progress mb-4">
            <div class="d-flex justify-content-between position-relative">
              <div class="progress-bar bg-primary position-absolute" style="height:3px; top:14px; left:40px; right:40px; z-index:1;"></div>

              <div class="progress-step active" data-step="1">
                <div class="step-circle bg-primary text-white">1</div>
                <div class="step-label small mt-1">Name</div>
              </div>

              <div class="progress-step" data-step="2">
                <div class="step-circle">2</div>
                <div class="step-label small mt-1">Credentials</div>
              </div>

              <div class="progress-step" data-step="3">
                <div class="step-circle">3</div>
                <div class="step-label small mt-1">Role</div>
              </div>
            </div>
          </div>

          <!-- Error box (generator / step validation) -->
          <div class="alert alert-danger d-none mb-3" id="genAccountError"></div>

          <!-- =======================
               STEP 1: Name + Contact
               ======================= -->
          <div class="form-step" id="accStep1">
            <div class="mb-3">
              <label class="mb-1"><span class="text-danger mr-1">*</span>FIRST NAME</label>
              <input id="addFirstname" name="firstname" type="text"
                class="form-control form-control-sm rounded-0 js-no-digits<?= isset($errors_add['firstname']) ? ' is-invalid' : '' ?>"
                pattern="^[^0-9]*$"
                title="Numbers are not allowed in names."
                oninput="this.value=this.value.replace(/[0-9]/g,'');"
                value="<?= htmlspecialchars($old_add['firstname'] ?? '') ?>" required>
              <div class="invalid-feedback"><?= htmlspecialchars($errors_add['firstname'] ?? '') ?></div>
            </div>

            <div class="mb-3">
              <label class="mb-1">MIDDLE NAME</label>
              <input id="addMiddlename" name="middlename" type="text"
                class="form-control form-control-sm rounded-0 js-no-digits<?= isset($errors_add['middlename']) ? ' is-invalid' : '' ?>"
                pattern="^[^0-9]*$"
                title="Numbers are not allowed in names."
                oninput="this.value=this.value.replace(/[0-9]/g,'');"
                value="<?= htmlspecialchars($old_add['middlename'] ?? '') ?>">
              <div class="invalid-feedback"><?= htmlspecialchars($errors_add['middlename'] ?? '') ?></div>
            </div>

            <div class="mb-3">
              <label class="mb-1"><span class="text-danger mr-1">*</span>LAST NAME</label>
              <input id="addLastname" name="lastname" type="text"
                class="form-control form-control-sm rounded-0 js-no-digits<?= isset($errors_add['lastname']) ? ' is-invalid' : '' ?>"
                pattern="^[^0-9]*$"
                title="Numbers are not allowed in names."
                oninput="this.value=this.value.replace(/[0-9]/g,'');"
                value="<?= htmlspecialchars($old_add['lastname'] ?? '') ?>" required>
              <div class="invalid-feedback"><?= htmlspecialchars($errors_add['lastname'] ?? '') ?></div>
            </div>

            <div class="form-row mb-2">
              <div class="col-md-4 mb-3 mb-md-0">
                <label class="mb-1"><span class="text-danger mr-1">*</span>CONTACT NUMBER</label>
                <input
                  id="addContact"
                  name="contact_number"
                  type="tel"
                  inputmode="numeric"
                  pattern="^\+63\d{10}$"
                  maxlength="13"
                  class="form-control form-control-sm rounded-0 js-phone<?= isset($errors_add['contact_number']) ? ' is-invalid' : '' ?>"
                  value="<?= htmlspecialchars($old_add['contact_number'] ?? '+63') ?>"
                  required
                >
                <div class="invalid-feedback">
                  <?= htmlspecialchars($errors_add['contact_number'] ?? 'Contact number must be in the format +63XXXXXXXXXX (10 digits).'); ?>
                </div>
              </div>
            </div>

            <div class="text-right mt-3">
              <button type="button" class="btn btn-primary btn-sm acc-next" data-next="2">
                Next <i class="fas fa-arrow-right ml-1"></i>
              </button>
            </div>
          </div>

          <!-- =======================
               STEP 2: Credentials + Email (MANUAL)
               ======================= -->
          <div class="form-step d-none" id="accStep2">

            <div class="mb-3">
              <label class="mb-1"><span class="text-danger mr-1">*</span>USER NAME</label>
              <input
                id="addUsername"
                name="username"
                type="text"
                class="form-control form-control-sm rounded-0<?= isset($errors_add['username']) ? ' is-invalid' : '' ?>"
                value="<?= htmlspecialchars($old_add['username'] ?? '') ?>"
                placeholder="Enter username"
                required
              >
              <small id="usernameDuplicateMsg" class="form-text text-danger d-none">
                Username already exists.
              </small>
              <div class="invalid-feedback"><?= htmlspecialchars($errors_add['username'] ?? '') ?></div>
            </div>

            <div class="mb-3">
              <label class="mb-1"><span class="text-danger mr-1">*</span>PASSWORD</label>
              <div class="input-group input-group-sm">
                <input
                  name="password"
                  id="addPasswordManual"
                  type="password"
                  class="form-control rounded-0 js-pw<?= isset($errors_add['password']) ? ' is-invalid' : '' ?>"
                  required
                  autocomplete="new-password"
                  placeholder="Enter password"
                >
                <div class="input-group-append">
                  <button class="btn btn-outline-secondary btn-sm toggle-password rounded-0" type="button" data-target="addPasswordManual" tabindex="-1">
                    <i class="fas fa-eye"></i>
                  </button>
                </div>
              </div>

              <div class="invalid-feedback d-block">
                <?= htmlspecialchars($errors_add['password'] ?? 'Password must be at least 8 characters and include a lowercase letter, uppercase letter, number, and symbol.'); ?>

              <!-- Password strength meter (same style as My Profile) -->
              <div class="password-strength mt-2">
                <div class="strength-bar">
                  <div class="strength-bar-inner" id="addStrengthBar"></div>
                </div>
                <div class="strength-text small text-muted" id="addStrengthText">Password strength</div>
              </div>

              <div class="password-requirements mt-2">
                <ul class="mb-0 pl-3 small">
                  <li id="add-req-length" class="text-muted">At least 8 characters</li>
                  <li id="add-req-upper" class="text-muted">One uppercase letter</li>
                  <li id="add-req-lower" class="text-muted">One lowercase letter</li>
                  <li id="add-req-number" class="text-muted">One number</li>
                  <li id="add-req-special" class="text-muted">One special character</li>
                </ul>
              </div>
              </div>
            </div>

            <div class="mb-3">
              <label class="mb-1"><span class="text-danger mr-1">*</span>CONFIRM PASSWORD</label>
              <div class="input-group input-group-sm">
                <input
                  name="confirm_password"
                  id="addConfirmPasswordManual"
                  type="password"
                  class="form-control rounded-0"
                  required
                  autocomplete="new-password"
                  placeholder="Re-type password"
                >
                <div class="input-group-append">
                  <button class="btn btn-outline-secondary btn-sm toggle-password rounded-0" type="button" data-target="addConfirmPasswordManual" tabindex="-1">
                    <i class="fas fa-eye"></i>
                  </button>
                </div>
              </div>
              <?php if (!empty($errors_add['confirm_password'])): ?>
                <div class="text-danger small mt-1"><?= htmlspecialchars($errors_add['confirm_password']) ?></div>
              <?php endif; ?>
              <small id="addConfirmStatusManual" class="form-text"></small>
            </div>

            <div class="mb-3">
              <label class="mb-1"><span class="text-danger mr-1">*</span>EMAIL</label>
              <div class="input-group input-group-sm">
                <input
                  id="addEmailLocal"
                  name="email"
                  type="text"
                  class="form-control rounded-0 js-email-local<?= isset($errors_add['email']) ? ' is-invalid' : '' ?>"
                  value="<?= htmlspecialchars(email_local_part($old_add['email'] ?? '')) ?>"
                  autocomplete="email"
                >
                <div class="input-group-append">
                  <span class="input-group-text rounded-0">@<?= htmlspecialchars(SCHOOL_EMAIL_DOMAIN) ?></span>
                </div>
                <div class="invalid-feedback"><?= htmlspecialchars($errors_add['email'] ?? ''); ?></div>
              </div>
              <small class="text-muted">Enter the email local-part (e.g., juandelacruz).</small>
            </div>

            <div class="d-flex justify-content-between mt-3">
              <button type="button" class="btn btn-outline-secondary btn-sm acc-prev" data-prev="1">
                <i class="fas fa-arrow-left mr-1"></i> Back
              </button>
              <button type="button" class="btn btn-primary btn-sm acc-next" data-next="3">
                Next <i class="fas fa-arrow-right ml-1"></i>
              </button>
            </div>
          </div>

          <!-- =======================
               STEP 3: Role + Department + Profile
               ======================= -->
          <div class="form-step d-none" id="accStep3">

            <div class="form-row mb-3">
              <div class="col-md-6 mb-3">
                <label class="mb-1"><span class="text-danger mr-1">*</span>ROLE</label>
                <?php $old_role = $old_add['role'] ?? 'Research Coordinator'; ?>
                <select name="role" id="role-add"
                  class="form-control form-control-sm rounded-0<?= isset($errors_add['role']) ? ' is-invalid' : '' ?>"
                  onchange="toggleDept('add')" required>
                  <option value="Research Coordinator" <?= $old_role === 'Research Coordinator' ? 'selected' : '' ?>>Research Coordinator</option>
                  <option value="Research Head" <?= $old_role === 'Research Head' ? 'selected' : '' ?>>Research Head</option>
                </select>
                <div class="invalid-feedback"><?= htmlspecialchars($errors_add['role'] ?? ''); ?></div>
              </div>

              <div class="col-md-6 mb-3" id="dept-group-add" <?= $old_role === 'Research Head' ? 'style="display:none"' : '' ?>>
                <label class="mb-1"><span class="text-danger mr-1">*</span>DEPARTMENT</label>
                <select name="department" id="dept-add"
                  class="form-control form-control-sm rounded-0<?= isset($errors_add['department']) ? ' is-invalid' : '' ?>">
                  <option value="">-- Select Department --</option>
                  <?php
                  $departments->data_seek(0);
                  foreach ($departments as $d): ?>
                    <option value="<?= $d['id'] ?>" <?= (($old_add['department'] ?? '') == $d['id']) ? 'selected' : '' ?>>
                      <?= htmlspecialchars($d['department_name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <div class="invalid-feedback"><?= htmlspecialchars($errors_add['department'] ?? ''); ?></div>
              </div>
            </div>

            <div>
              <label>Profile Image</label>
              <div class="d-flex align-items-center">
                <div class="img-thumbnail rounded-circle border-secondary d-flex align-items-center justify-content-center mr-4" style="width: 100px; height: 100px; background: #f8f9fa;">
                  <i class="fas fa-user fa-3x text-secondary"></i>
                </div>
                <div class="flex-grow-1">
                  <div class="custom-file">
                    <input type="file"
                      class="custom-file-input<?= isset($errors_add['profile_pic']) ? ' is-invalid' : '' ?>"
                      name="profile_pic" id="profilePicAdd" accept="image/*">
                    <label class="custom-file-label text-truncate" for="profilePicAdd">Choose profile image</label>
                    <div class="invalid-feedback"><?= htmlspecialchars($errors_add['profile_pic'] ?? ''); ?></div>
                  </div>
                  <small class="form-text text-muted">Max 2MB • JPG/PNG/GIF/WEBP</small>
                </div>
              </div>
            </div>

            <?php if (!empty($errors_add['_db'])): ?>
              <div class="alert alert-danger mt-3"><?= htmlspecialchars($errors_add['_db']); ?></div>
            <?php endif; ?>

            <!-- RA 10173: Research Head attests the account holder was informed and consented -->
            <div class="border rounded-0 p-3 mt-4<?= isset($errors_add['privacy_attest']) ? ' border-danger' : '' ?>" style="background:#fdf7f7;">
              <div class="small font-weight-bold mb-2" style="color:#800000;">
                <i class="fas fa-user-shield mr-1"></i>DATA PRIVACY ACT OF 2012 (RA 10173)
              </div>
              <div class="custom-control custom-checkbox">
                <input type="checkbox" class="custom-control-input<?= isset($errors_add['privacy_attest']) ? ' is-invalid' : '' ?>"
                       id="privacyAttestAdd" name="privacy_attest" value="1" required>
                <label class="custom-control-label small" for="privacyAttestAdd">
                  I confirm that the account holder was given the
                  <a href="privacy-notice.php" target="_blank" rel="noopener">Privacy Notice</a>
                  and consented to City College of Tagaytay collecting and processing their personal information
                  (name, email, contact number and profile photo) for the purposes stated in it.
                </label>
                <div class="invalid-feedback"><?= htmlspecialchars($errors_add['privacy_attest'] ?? 'This confirmation is required.'); ?></div>
              </div>
            </div>

            <div class="d-flex justify-content-between mt-4">
              <button type="button" class="btn btn-outline-secondary btn-sm acc-prev" data-prev="2">
                <i class="fas fa-arrow-left mr-1"></i> Back
              </button>
              <button type="submit" class="btn btn-dark btn-sm rounded-0">
                <i class="fas fa-save mr-2"></i>Create Account
              </button>
            </div>
          </div>

        </div>
      </div>

      <div class="modal-footer bg-light">
        <button type="button" class="btn btn-outline-dark rounded-0" data-dismiss="modal" id="addAccCancelBtn">
          <i class="fas fa-times mr-2"></i>Cancel
        </button>
      </div>
    </form>
  </div>
</div>

<?= $edit_modals; ?>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Confirm Reset Password Modal -->
<div class="modal fade" id="confirmResetTempModal" tabindex="-1" aria-labelledby="confirmResetTempLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-dark">
        <h5 class="modal-title" id="confirmResetTempLabel">
          <i class="fas fa-exclamation-triangle mr-2"></i>Confirm Reset
        </h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <div class="modal-body">
        <p class="mb-2">
          Reset password (temp) for <strong id="confirmResetTempUsername">-</strong>?
        </p>
        <small class="text-muted">
          This will generate a new temporary password and the user will be required to change it on next login.
        </small>
      </div>

      <div class="modal-footer bg-light">
        <button type="button" class="btn btn-outline-secondary" data-dismiss="modal" id="btnResetTempNo">
          No
        </button>
        <button type="button" class="btn btn-warning" id="btnResetTempYes">
          <i class="fas fa-undo-alt mr-1"></i>Yes, reset
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Temp Password Display Modal (for Reset Password temp) -->
<div class="modal fade" id="tempPwModal" tabindex="-1" aria-labelledby="tempPwLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-dark">
        <h5 class="modal-title" id="tempPwLabel"><i class="fas fa-undo-alt mr-2"></i>Temporary Password</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <p class="mb-2">
          Temporary password for <strong id="tempPwUsername">-</strong>. They will be <strong>required to change it</strong> on next login.
        </p>
        <div class="input-group mb-2">
          <input type="password" class="form-control font-monospace" id="tempPwInput" readonly>
          <div class="input-group-append">
            <button type="button" class="btn btn-outline-secondary" id="btnTogglePw" aria-label="Show/Hide"><i class="fas fa-eye"></i></button>
            <button type="button" class="btn btn-dark" id="btnCopyPw"><i class="fas fa-copy mr-1"></i>Copy</button>
          </div>
        </div>
        <small class="text-muted" id="tempPwHint">Keep this password safe and share it securely with the user.</small>
        <div class="alert alert-danger d-none mt-2" id="tempPwError"></div>
      </div>
      <div class="modal-footer bg-light">
        <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script>
  window.HEAD_MANAGE_ACCOUNTS = {
    openGeneral: <?= json_encode($open_general_modal) ?>,
    shouldOpenAddModal: <?= json_encode(!empty($errors_add) || $open_modal === 'add') ?>,
    ajax: {
      usernameCheck: 'head-manage_accounts.php',
      resetTemp: 'head-manage_accounts.php',
      generator: ''
    }
  };
</script>

<script src="<?= htmlspecialchars($base_url) ?>js/pages/head-manage_accounts.js?v=<?= @filemtime(__DIR__ . '/js/pages/head-manage_accounts.js') ?: time() ?>"></script>
<style>
  /* Password strength (used in Add Account modal) */
  .password-strength .strength-bar{height:6px;background:#e9ecef;border-radius:4px;overflow:hidden;}
  .password-strength .strength-bar-inner{height:100%;width:0%;transition:width .2s ease;}
  .strength-weak{background:#dc3545;width:25%;}
  .strength-fair{background:#fd7e14;width:50%;}
  .strength-good{background:#ffc107;width:75%;}
  .strength-strong{background:#28a745;width:100%;}
  .req-met{color:#28a745;}
  .req-unmet{color:#6c757d;}
</style>

<script>
  (function () {
    function setReq(id, ok) {
      var el = document.getElementById(id);
      if (!el) return;
      el.classList.toggle('req-met', !!ok);
      el.classList.toggle('req-unmet', !ok);
    }

    function updateAddPwUI() {
      var pw = document.getElementById('addPasswordManual');
      var bar = document.getElementById('addStrengthBar');
      var txt = document.getElementById('addStrengthText');
      if (!pw) return;

      var v = pw.value || '';

      var req = {
        length: v.length >= 8,
        upper: /[A-Z]/.test(v),
        lower: /[a-z]/.test(v),
        number: /[0-9]/.test(v),
        special: /[^A-Za-z0-9]/.test(v)
      };

      setReq('add-req-length', req.length);
      setReq('add-req-upper',  req.upper);
      setReq('add-req-lower',  req.lower);
      setReq('add-req-number', req.number);
      setReq('add-req-special',req.special);

      var met = Object.keys(req).reduce(function (a,k){ return a + (req[k] ? 1 : 0); }, 0);
      var strength = (met >= 5) ? 4 : (met >= 4) ? 3 : (met >= 3) ? 2 : (met >= 1) ? 1 : 0;

      if (bar) {
        bar.className = 'strength-bar-inner';
        if (strength === 1) bar.classList.add('strength-weak');
        if (strength === 2) bar.classList.add('strength-fair');
        if (strength === 3) bar.classList.add('strength-good');
        if (strength === 4) bar.classList.add('strength-strong');
      }

      if (txt) {
        txt.textContent = strength === 4 ? 'Strong Password'
                      : strength === 3 ? 'Good Password'
                      : strength === 2 ? 'Fair Password'
                      : strength === 1 ? 'Weak Password'
                      : 'Password strength';
        txt.className = 'strength-text small ' + (strength >= 3 ? 'text-success' : strength === 2 ? 'text-warning' : strength === 1 ? 'text-danger' : 'text-muted');
      }
    }

    function syncAddConfirm() {
      var pw = document.getElementById('addPasswordManual');
      var cf = document.getElementById('addConfirmPasswordManual');
      var st = document.getElementById('addConfirmStatusManual');
      if (!pw || !cf) return;

      var a = pw.value || '';
      var b = cf.value || '';

      if (!a && !b) {
        cf.classList.remove('is-valid', 'is-invalid');
        if (st) { st.textContent = ''; st.className = 'form-text'; }
        return;
      }

      if (b && b === a) {
        cf.classList.add('is-valid');
        cf.classList.remove('is-invalid');
        if (st) { st.textContent = 'Passwords match'; st.className = 'form-text text-success'; }
      } else if (b) {
        cf.classList.add('is-invalid');
        cf.classList.remove('is-valid');
        if (st) { st.textContent = 'Passwords do not match'; st.className = 'form-text text-danger'; }
      } else {
        cf.classList.remove('is-valid', 'is-invalid');
        if (st) { st.textContent = ''; st.className = 'form-text'; }
      }
    }

    document.addEventListener('DOMContentLoaded', function () {
      var pw = document.getElementById('addPasswordManual');
      var cf = document.getElementById('addConfirmPasswordManual');
      if (pw) {
        pw.addEventListener('input', function () { updateAddPwUI(); syncAddConfirm(); });
        updateAddPwUI();
      }
      if (cf) {
        cf.addEventListener('input', syncAddConfirm);
      }

      // Reset UI when Add Account modal closes
      if (window.jQuery) {
        $('#addAccountModal').on('hidden.bs.modal', function () {
          try {
            if (pw) pw.value = '';
            if (cf) cf.value = '';
          } catch(e){}
          updateAddPwUI();
          syncAddConfirm();
        });
      }
    });
  })();
</script>



<script>
  // ✅ Show instant feedback when selecting profile images (Add Account + General Settings)
  (function () {
    function ensureNote(input) {
      var wrap = input.closest('.custom-file');
      if (!wrap) return null;
      var note = wrap.querySelector('.upload-feedback');
      if (!note) {
        note = document.createElement('small');
        note.className = 'upload-feedback form-text text-success';
        note.style.display = 'none';
        wrap.appendChild(note);
      }
      return note;
    }

    function onChange(e) {
      var input = e.target;
      if (!input || !input.files) return;

      // Update label text
      var label = input.parentNode ? input.parentNode.querySelector('.custom-file-label') : null;
      if (label) label.textContent = input.files[0] ? input.files[0].name : 'Choose file';

      // Show feedback
      var note = ensureNote(input);
      if (note) {
        if (input.files[0]) {
          note.textContent = 'Selected: ' + input.files[0].name;
          note.style.display = '';
        } else {
          note.textContent = '';
          note.style.display = 'none';
        }
      }
    }

    document.addEventListener('DOMContentLoaded', function () {
      document.querySelectorAll('input[type="file"][name="profile_pic"].custom-file-input').forEach(function (inp) {
        inp.addEventListener('change', onChange);
      });
    });
  })();
</script>
