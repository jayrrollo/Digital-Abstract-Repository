<?php
// includes/navbar.php - White theme + enhanced "My Profile" modal (view-only + settings + change password)
// Refactor: uses includes/activity_log.php consistently + PRG redirect after POST + cleaner helpers
// STRICT schema (no INFORMATION_SCHEMA). Uses your exact columns.

if (session_status() === PHP_SESSION_NONE) session_start();

/* Session data freshness: sync display_name, avatar_url, role from DB periodically */
if (!empty($_SESSION['username'])) {
  $freshInterval = 300;
  $now = time();
  if (empty($_SESSION['_freshness_checked_at']) || ($now - $_SESSION['_freshness_checked_at']) > $freshInterval) {
    $_SESSION['_freshness_checked_at'] = $now;
    if (!isset($conn)) {
      $dbPath = dirname(__DIR__) . '/db_connect.php';
      if (is_file($dbPath)) { require_once $dbPath; }
    }
    if (isset($conn) && $conn instanceof mysqli) {
      $st = $conn->prepare("SELECT userDisplayProfile, userRole, userStatus FROM tbl_users WHERE userName = ? LIMIT 1");
      if ($st) {
        $st->bind_param('s', $_SESSION['username']);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if ($row) {
          if (isset($row['userRole']) && $row['userRole'] !== ($_SESSION['role'] ?? '')) {
            $_SESSION['role'] = $row['userRole'];
          }
          $avatar = $row['userDisplayProfile'] ?? '';
          if ($avatar !== '' && $avatar !== ($_SESSION['avatar_url'] ?? '')) {
            $_SESSION['avatar_url'] = $avatar;
          }
        }
      }
    }
  }
}

if (!function_exists('h')) {
  function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

$role        = $_SESSION['role'] ?? '';
$username    = $_SESSION['username'] ?? '';
$currentPage = basename($_SERVER['PHP_SELF']);

/* ---------------- DB bootstrap (safe) ---------------- */
$conn = $conn ?? null;
if (!$conn) {
  $dbPath = dirname(__DIR__) . '/db_connect.php';
  if (is_file($dbPath)) require_once $dbPath; // defines $conn (mysqli)
}

/* ---------- Central activity log helper (safe require) ---------- */
$__log_helper = __DIR__ . '/activity_log.php';
if (is_file($__log_helper)) require_once $__log_helper;

/* ---------- Settings helper (for dynamic paths) ---------- */
$__settings_helper = __DIR__ . '/settings.php';
if (is_file($__settings_helper)) require_once $__settings_helper;

/* ---------------- helpers ---------------- */
function web_base(): string {
  $d = rtrim(dirname($_SERVER['PHP_SELF']), '/');
  return ($d ? $d : '') . '/';
}
function starts_with(string $haystack, string $needle): bool {
  return substr($haystack, 0, strlen($needle)) === $needle;
}
function resolve_avatar_url(string $stored): string {
  if ($stored === '') return 'img/undraw_profile.svg';
  if (preg_match('#^https?://#i', $stored) || starts_with($stored, 'data:') || starts_with($stored, '/')) return $stored;
  return '/' . ltrim($stored, '/');
}

/** PRG redirect back to same page (prevents POST resubmission). */
function nav_prg_redirect_back(): void {
  $target = $_SERVER['REQUEST_URI'] ?? 'dashboard.php';

  if (!headers_sent()) {
    header('Location: ' . $target, true, 303);
    exit;
  }

  echo '<!doctype html><meta http-equiv="refresh" content="0;url=' . h($target) . '">';
  echo '<script>location.replace(' . json_encode($target) . ');</script>';
  exit;
}

/* ---------------- defaults ---------------- */
$displayName = $_SESSION['display_name'] ?? ($username ?: 'Profile');
$avatarUrl   = $_SESSION['avatar_url']   ?? 'img/undraw_profile.svg';

$uDetails = [
  'userID'     => '',
  'username'   => $username,
  'firstname'  => '',
  'middlename' => '',
  'lastname'   => '',
  'role'       => $role,
  'dept'       => '',
  'email'      => '',
  'contact'    => ''
];

/* -------- Resolve current user id -------- */
$currentUserId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
if (!$currentUserId && $conn instanceof mysqli && $username !== '') {
  if ($st = $conn->prepare("SELECT userID FROM tbl_users WHERE userName=? LIMIT 1")) {
    $st->bind_param('s', $username);
    $st->execute();
    $st->bind_result($currentUserId);
    $st->fetch();
    $st->close();
    $currentUserId = (int)$currentUserId;
  }
}

/* -------- Handle POST actions (Account update / Password change) -------- */
if ($conn instanceof mysqli && $_SERVER['REQUEST_METHOD'] === 'POST' && $username !== '') {

  /* ---- Account settings update ---- */
  if (isset($_POST['self_update_account'])) {

    $fn = trim($_POST['firstname']   ?? '');
    $mn = trim($_POST['middlename']  ?? '');
    $ln = trim($_POST['lastname']    ?? '');
    $em = trim($_POST['email']       ?? '');
    $ct = trim($_POST['contact']     ?? '');

    // Before snapshot for diff logging
    $before = [
      'userFirstname'      => '',
      'userMiddlename'     => '',
      'userLastname'       => '',
      'userEmail'          => '',
      'userContact'        => '',
      'userDisplayProfile' => ''
    ];

    if ($stb = $conn->prepare("
      SELECT userFirstname,userMiddlename,userLastname,userEmail,userContact,userDisplayProfile
      FROM tbl_users
      WHERE userName=? LIMIT 1
    ")) {
      $stb->bind_param('s', $username);
      $stb->execute();
      $res = $stb->get_result();
      if ($res && ($row = $res->fetch_assoc())) $before = $row;
      $stb->close();
    }

    // Optional profile image upload (max 2MB)
    $setImg = null;
    if (isset($_FILES['profile_pic']) && ($_FILES['profile_pic']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
      $maxBytes = 2 * 1024 * 1024;

      if (($_FILES['profile_pic']['size'] ?? 0) > $maxBytes) {
        $_SESSION['nav_flash'] = ['type'=>'danger', 'msg'=>'Profile image exceeds 2MB limit.'];
        $_SESSION['nav_profile_tab'] = 'account';
        nav_prg_redirect_back();
      }

      $ext = strtolower(pathinfo($_FILES['profile_pic']['name'] ?? '', PATHINFO_EXTENSION));
      if (!in_array($ext, ['jpg','jpeg','png','gif'], true)) {
        $_SESSION['nav_flash'] = ['type'=>'danger', 'msg'=>'Invalid image type. Allowed: JPG, PNG, GIF.'];
        $_SESSION['nav_profile_tab'] = 'account';
        nav_prg_redirect_back();
      }

      $profileDirRel = (function_exists('get_setting') && isset($conn)) ? rtrim(get_setting($conn, 'profile_pics_dir', 'uploads/profile_pics/'), '/') . '/' : 'uploads/profile_pics/';
      $dirAbs = dirname(__DIR__, 2) . '/frontend/' . $profileDirRel;
      if (!is_dir($dirAbs)) @mkdir($dirAbs, 0777, true);

      $newName = uniqid('profile_', true) . '.' . $ext;
      if (move_uploaded_file($_FILES['profile_pic']['tmp_name'], $dirAbs . $newName)) {
        $setImg = $profileDirRel . $newName;
      }
    }

    // Update current user by userName
    $sql = "UPDATE tbl_users SET
              userFirstname = ?,
              userMiddlename = ?,
              userLastname = ?,
              userEmail = ?,
              userContact = ?"
            . ($setImg ? ", userDisplayProfile = ?" : "")
            . " WHERE userName = ? LIMIT 1";

    if ($stmt = $conn->prepare($sql)) {
      if ($setImg) $stmt->bind_param('sssssss', $fn, $mn, $ln, $em, $ct, $setImg, $username);
      else         $stmt->bind_param('ssssss',  $fn, $mn, $ln, $em, $ct, $username);

      $ok = $stmt->execute();
      $stmt->close();

      if ($ok) {
        // Consistent activity logging
        if ($currentUserId > 0) {
          $changes = [];
          if ($fn !== (string)$before['userFirstname'])  $changes[] = 'First Name: "'.$before['userFirstname'].'" → "'.$fn.'"';
          if ($mn !== (string)$before['userMiddlename']) $changes[] = 'Middle Name: "'.$before['userMiddlename'].'" → "'.$mn.'"';
          if ($ln !== (string)$before['userLastname'])   $changes[] = 'Last Name: "'.$before['userLastname'].'" → "'.$ln.'"';
          if ($em !== (string)$before['userEmail'])      $changes[] = 'Email: "'.$before['userEmail'].'" → "'.$em.'"';
          if ($ct !== (string)$before['userContact'])    $changes[] = 'Contact: "'.$before['userContact'].'" → "'.$ct.'"';

          $detail = 'Updated personal info';
          if ($changes) $detail .= ' - ' . implode('; ', $changes);

          if (function_exists('app_log_profile_update')) {
            app_log_profile_update($conn, $currentUserId, $detail);
          } elseif (function_exists('app_log_user')) {
            app_log_user($conn, $currentUserId, $currentUserId, 'PROFILE_UPDATE', $detail);
          }

          if ($setImg && $setImg !== (string)$before['userDisplayProfile']) {
            $imgDetail = 'New image: ' . basename($setImg);
            if (function_exists('app_log_user')) {
              app_log_user($conn, $currentUserId, $currentUserId, 'PROFILE_IMAGE_CHANGE', $imgDetail);
            }
          }
        }

        $_SESSION['nav_flash'] = ['type'=>'success', 'msg'=>'Account settings updated.'];
      } else {
        $_SESSION['nav_flash'] = ['type'=>'danger', 'msg'=>'Failed to update account settings.'];
        $_SESSION['nav_profile_tab'] = 'account';
      }
    } else {
      $_SESSION['nav_flash'] = ['type'=>'danger', 'msg'=>'Database error.'];
      $_SESSION['nav_profile_tab'] = 'account';
    }

    nav_prg_redirect_back();
  }

  /* ---- Password change ---- */
  if (isset($_POST['change_password'])) {

    $current = $_POST['current_password'] ?? '';
    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    $setPwMsg = function(string $type, string $msg, bool $reopen = true) {
      if ($reopen) {
        // ✅ ERROR case: show ONLY inside modal
        $_SESSION['nav_pw_local']    = ['type' => $type, 'msg' => $msg];
        $_SESSION['nav_profile_tab'] = 'password';

        // ✅ kill any page-top flash so nothing shows in the background
        unset($_SESSION['nav_flash']);
        return;
      }

      // ✅ SUCCESS case: you can keep this outside (or change to modal if you want)
      $_SESSION['nav_flash'] = ['type' => $type, 'msg' => $msg];
      unset($_SESSION['nav_pw_local'], $_SESSION['nav_profile_tab']);
    };

    // Strength checks
    $uppercase    = preg_match('@[A-Z]@', $new);
    $lowercase    = preg_match('@[a-z]@', $new);
    $number       = preg_match('@[0-9]@', $new);
    $specialChars = preg_match('@[^\w]@', $new);

    if (!$uppercase || !$lowercase || !$number || !$specialChars || strlen($new) < 8) {
      $setPwMsg('danger', 'Password must be at least 8 characters and include uppercase, lowercase, number, and special character.');
      nav_prg_redirect_back();
    }
    if ($new !== $confirm) {
      $setPwMsg('danger', 'New passwords do not match.');
      nav_prg_redirect_back();
    }

    // Fetch stored password (supports hashed or legacy plaintext)
    $stored = '';
    $sql = "SELECT userPassword FROM tbl_users WHERE userName = ? LIMIT 1";
    if ($stmt = $conn->prepare($sql)) {
      $stmt->bind_param('s', $username);
      $stmt->execute();
      $stmt->bind_result($stored);
      $stmt->fetch();
      $stmt->close();
    } else {
      $setPwMsg('danger', 'Database error while checking current password.');
      nav_prg_redirect_back();
    }

    $isCurrentOK = password_verify($current, $stored) || $current === $stored;
    if (!$isCurrentOK) {
      $setPwMsg('danger', 'Current password is incorrect.');
      nav_prg_redirect_back();
    }

    // Prevent same password (hashed or plaintext)
    $isSame = password_verify($new, $stored) || $new === $stored;
    if ($isSame) {
      $setPwMsg('danger', 'New password must be different from your current password.');
      nav_prg_redirect_back();
    }

    // Update to hashed always
    $newHashed = password_hash($new, PASSWORD_DEFAULT);

    $sql = "UPDATE tbl_users
            SET userPassword = ?, requirePasswordChange = 0
            WHERE userName = ? LIMIT 1";

    if ($stmt = $conn->prepare($sql)) {
      $stmt->bind_param('ss', $newHashed, $username);
      $ok = $stmt->execute();
      $stmt->close();

      if ($ok) {
        if ($currentUserId > 0) {
          if (function_exists('app_log_password_change')) {
            app_log_password_change($conn, $currentUserId, 'User changed their password');
          } elseif (function_exists('app_log_user')) {
            app_log_user($conn, $currentUserId, $currentUserId, 'PASSWORD_CHANGE', 'User changed their password');
          }
        }
        // success: do NOT reopen modal
        $setPwMsg('success', 'Password changed successfully.', false);
      } else {
        $setPwMsg('danger', 'Failed to update password.');
      }
    } else {
      $setPwMsg('danger', 'Database error while updating password.');
    }

    nav_prg_redirect_back();
  }
}

/* -------- Load user details for display + modal -------- */
if ($conn instanceof mysqli && $username !== '') {
  $sql = "SELECT u.*, d.departmentName
          FROM tbl_users u
          LEFT JOIN tbl_departments d ON d.departmentID = u.departmentID
          WHERE u.userName=? LIMIT 1";
  $st = $conn->prepare($sql);

  $row = null;
  if ($st) {
    $st->bind_param('s', $username);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
  }

  if ($row) {
    $fn   = trim((string)($row['userFirstname']  ?? ''));
    $mn   = trim((string)($row['userMiddlename'] ?? ''));
    $ln   = trim((string)($row['userLastname']   ?? ''));
    $full = trim($fn . ' ' . ($mn !== '' ? $mn . ' ' : '') . $ln);

    $displayName = $full ?: (string)($row['userName'] ?? $displayName);

    $uDetails = [
      'userID'     => (string)($row['userID'] ?? ''),
      'username'   => (string)($row['userName'] ?? $username),
      'firstname'  => $fn,
      'middlename' => $mn,
      'lastname'   => $ln,
      'role'       => (string)($row['userRole'] ?? $role),
      'dept'       => (string)($row['departmentName'] ?? ''),
      'email'      => (string)($row['userEmail'] ?? ''),
      'contact'    => (string)($row['userContact'] ?? '')
    ];

    $avatarUrl = resolve_avatar_url((string)($row['userDisplayProfile'] ?? ''));
    $_SESSION['display_name'] = $displayName;
    $_SESSION['avatar_url']   = $avatarUrl;
  }
}
?>

<!-- Sidebar -->
<ul class="navbar-nav sidebar accordion" id="accordionSidebar">
  <a class="sidebar-brand sidebar-brand--stacked d-flex" href="dashboard.php" id="sidebarBrandLogo"
     aria-label="CCT-RDE Research Abstract Repository - Dashboard">
    <div class="sidebar-brand-icon">
      <img src="img/Logos/CCT_LOGO.png" alt="City College of Tagaytay"
           class="brand-logo brand-logo-cct" width="60" height="60" loading="lazy" decoding="async">
      <img src="img/Logos/RDE_LOGO.png" alt="Research, Development and Extension Services"
           class="brand-logo brand-logo-rde" width="60" height="60" loading="lazy" decoding="async">
    </div>
    <div class="sidebar-brand-text sidebar-brand-title">
      <div class="brand-kicker">City College of Tagaytay</div>
      <div class="brand-name">DIGITAL ABSTRACT REPOSITORY</div>
    </div>
  </a>

  <?php if ($role === 'Research Head'): ?>
  <script>
    // Hidden entry point to Data Backup & Restore: no visible nav link (by
    // design — it's a sensitive, rarely-used tool, not a day-to-day item),
    // reached instead by clicking the sidebar logo 5 times quickly. A
    // normal single click still goes straight to the dashboard as usual —
    // this only intercepts a deliberate rapid-click burst, and only ever
    // renders for the Research Head role to begin with.
    (function () {
      var brand = document.getElementById('sidebarBrandLogo');
      if (!brand) return;
      var SECRET_CLICKS = 5;
      var CLICK_WINDOW_MS = 600;
      var count = 0;
      var timer = null;

      brand.addEventListener('click', function (e) {
        e.preventDefault();
        count++;

        if (count >= SECRET_CLICKS) {
          clearTimeout(timer);
          count = 0;
          window.location.href = 'head-data_backup_restore.php';
          return;
        }

        clearTimeout(timer);
        timer = setTimeout(function () {
          count = 0;
          window.location.href = 'dashboard.php';
        }, CLICK_WINDOW_MS);
      });
    })();
  </script>
  <?php endif; ?>

  <hr class="sidebar-divider my-0">

  <li class="nav-item <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">
    <a class="nav-link <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>" href="dashboard.php">
      <i class="fas fa-tachometer-alt"></i>
      <span> Overview (Dashboard)</span>
    </a>
  </li>

  <hr class="sidebar-divider">

  <?php if (($role ?? '') === "Research Head"): ?>
    <div class="sidebar-heading">Research</div>
    <li class="nav-item <?= $currentPage === 'head-research_by_departments.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-research_by_departments.php' ? 'active' : '' ?>" href="head-research_by_departments.php">
        <i class="fas fa-building"></i><span> Research by Departments</span>
      </a>
    </li>
    <li class="nav-item <?= $currentPage === 'adviser_management.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'adviser_management.php' ? 'active' : '' ?>" href="adviser_management.php">
        <i class="fas fa-chalkboard-teacher"></i><span> Adviser Profiles</span>
      </a>
    </li>
    <li class="nav-item <?= $currentPage === 'head-similarity_check.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-similarity_check.php' ? 'active' : '' ?>" href="head-similarity_check.php">
        <i class="fas fa-copy"></i><span> Similarity Check</span>
      </a>
    </li>
    <li class="nav-item <?= $currentPage === 'ip_potential.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'ip_potential.php' ? 'active' : '' ?>" href="ip_potential.php">
        <i class="fas fa-lightbulb"></i><span> IP Potential</span>
      </a>
    </li>

    <div class="sidebar-heading">Reports and Logs</div>
    <li class="nav-item <?= $currentPage === 'head-generate_reports.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-generate_reports.php' ? 'active' : '' ?>" href="head-generate_reports.php">
        <i class="fas fa-chart-bar"></i><span> Generate Reports</span>
      </a>
    </li>
	<li class="nav-item <?= $currentPage === 'head-activity_logs.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-activity_logs.php' ? 'active' : '' ?>" href="head-activity_logs.php">
        <i class="fas fa-clipboard-list"></i><span> Activity Logs</span>
      </a>
    </li>

    <div class="sidebar-heading">Administration</div>
    <li class="nav-item <?= $currentPage === 'head-manage_accounts.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-manage_accounts.php' ? 'active' : '' ?>" href="head-manage_accounts.php">
        <i class="fas fa-users"></i><span> Manage Accounts</span>
      </a>
    </li>
	<li class="nav-item <?= $currentPage === 'head-department_manage.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-department_manage.php' ? 'active' : '' ?>" href="head-department_manage.php">
        <i class="fas fa-sitemap"></i><span> Department Management</span>
      </a>
    </li>
	    <?php /* Data Backup & Restore intentionally has no sidebar link — it can
             restore/overwrite the live database, so it isn't left one
             misclick away in the sidebar. Reached instead by clicking the
             sidebar logo 5 times quickly (see the hidden-trigger script
             near the top of this file), for Research Head accounts only. */ ?>
    <li class="nav-item <?= $currentPage === 'head-system_settings.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-system_settings.php' ? 'active' : '' ?>" href="head-system_settings.php">
        <i class="fas fa-cog"></i><span> System Settings</span>
      </a>
    </li>
	
	<?php /* Re-index Research: maintenance tool that re-runs text extraction,
       categorization and SDG tagging for stored studies (new uploads are
       already processed automatically). Listed here so it can be found. */ ?>
    <li class="nav-item <?= $currentPage === 'head-reindex_research.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'head-reindex_research.php' ? 'active' : '' ?>" href="head-reindex_research.php">
        <i class="fas fa-sync-alt"></i><span> Re-index Research</span>
      </a>
    </li>
   


  <?php elseif (($role ?? '') === "Research Coordinator"): ?>
    <div class="sidebar-heading">Research</div>

    <li class="nav-item <?= $currentPage === 'coor-upload_research.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'coor-upload_research.php' ? 'active' : '' ?>" href="coor-upload_research.php">
        <i class="fas fa-upload"></i><span> Upload Research</span>
      </a>
    </li>

    <li class="nav-item <?= $currentPage === 'coor-manage_research.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'coor-manage_research.php' ? 'active' : '' ?>" href="coor-manage_research.php">
        <i class="fas fa-database"></i><span> Manage Research</span>
      </a>
    </li>

    <li class="nav-item <?= $currentPage === 'adviser_management.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'adviser_management.php' ? 'active' : '' ?>" href="adviser_management.php">
        <i class="fas fa-chalkboard-teacher"></i><span> Adviser Profiles</span>
      </a>
    </li>

    <li class="nav-item <?= $currentPage === 'ip_potential.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'ip_potential.php' ? 'active' : '' ?>" href="ip_potential.php">
        <i class="fas fa-lightbulb"></i><span> IP Potential</span>
      </a>
    </li>
    <div class="sidebar-heading">Reports and Logs</div>
    <li class="nav-item <?= $currentPage === 'coor-generate_reports.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'coor-generate_reports.php' ? 'active' : '' ?>" href="coor-generate_reports.php">
        <i class="fas fa-chart-bar"></i><span> Generate Report</span>
      </a>
    </li>

    <li class="nav-item <?= $currentPage === 'coor-activity_logs.php' ? 'active' : '' ?>">
      <a class="nav-link <?= $currentPage === 'coor-activity_logs.php' ? 'active' : '' ?>" href="coor-activity_logs.php">
        <i class="fas fa-clipboard-list"></i><span> Activity Logs</span>
      </a>
    </li>
  <?php endif; ?>

  <hr class="sidebar-divider d-none d-md-block">
  <div class="text-center d-none d-md-inline">
    <button class="rounded-circle border-0" id="sidebarToggle" title="Toggle Sidebar"></button>
  </div>
</ul>
<!-- End of Sidebar -->

<!-- Content Wrapper -->
<div id="content-wrapper" class="d-flex flex-column">
  <div id="content">
    <!-- Topbar -->
    <nav class="navbar navbar-expand topbar navbar-light mb-4 static-top shadow" style="background:#fff;">
      <button id="sidebarToggleTop" class="btn btn-link d-md-none rounded-circle mr-3" title="Toggle Sidebar">
        <i class="fas fa-bars" style="color:#000;"></i>
      </button>

      <ul class="navbar-nav ml-auto">
        <div class="topbar-divider d-none d-sm-block"></div>

        <li class="nav-item dropdown no-arrow">
          <a class="nav-link dropdown-toggle" href="#" id="userDropdown" role="button"
             data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
            <span class="mr-2 d-none d-lg-inline small" style="color:#000;"><?= h($displayName) ?></span>
            <img class="img-profile rounded-circle"
                 src="<?= h($avatarUrl) ?>"
                 alt="<?= h($displayName) ?>"
                 onerror="this.onerror=null;this.src='img/undraw_profile.svg';">
          </a>
          <div class="dropdown-menu dropdown-menu-right shadow animated--grow-in" aria-labelledby="userDropdown">
            <a class="dropdown-item" href="#" data-toggle="modal" data-target="#myProfileModal">
              <i class="fas fa-id-badge mr-2"></i>My Profile
            </a>
            <div class="dropdown-divider" style="border-top:1px solid #eee;"></div>
            <a class="dropdown-item" href="#" data-toggle="modal" data-target="#logoutModal">
              <i class="fas fa-sign-out-alt mr-2"></i>Logout
            </a>
          </div>
        </li>
      </ul>
    </nav>
    <!-- End of Topbar -->

    <!-- Flash -->
    <?php if (!empty($_SESSION['nav_flash']) && empty($_SESSION['nav_profile_tab'])): $nf = $_SESSION['nav_flash']; unset($_SESSION['nav_flash']); ?>
      <div class="nav-flash alert alert-<?= h($nf['type'] ?? 'info') ?> alert-dismissible fade show" role="alert">
        <?= h($nf['msg'] ?? '') ?>
        <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
      </div>
      <script>
        setTimeout(function () {
          try { $('.nav-flash').alert('close'); }
          catch (e) { document.querySelectorAll('.nav-flash').forEach(n => n.remove()); }
        }, 2000);
      </script>
    <?php endif; ?>

    <?php
      // Auto reopen My Profile modal on tab (for error cases)
      $profileTab = $_SESSION['nav_profile_tab'] ?? null;
      if ($profileTab) {
        unset($_SESSION['nav_profile_tab']);
    ?>
      <script>
        document.addEventListener('DOMContentLoaded', function () {
          try { $('#myProfileModal').modal('show'); } catch (e) {}

          var tabSelector = (<?= json_encode($profileTab) ?> === 'account') ? '#account-tab' : '#password-tab';
          var tabLink = document.querySelector(tabSelector);

          if (tabLink) {
            try {
              if (window.jQuery && typeof jQuery(tabLink).tab === 'function') jQuery(tabLink).tab('show');
              else tabLink.click();
            } catch (e) { tabLink.click(); }
          }
        });
      </script>
    <?php } ?>

    <!-- My Profile Modal -->
    <div class="modal fade" id="myProfileModal" tabindex="-1" aria-labelledby="myProfileLabel" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="myProfileLabel"><i class="fas fa-user mr-2 text-primary"></i>My Profile</h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
              <span aria-hidden="true">&times;</span>
            </button>
          </div>

          <div class="modal-body">
            <div class="profile-header">
              <img class="profile-avatar" src="<?= h($avatarUrl) ?>" alt="<?= h($displayName) ?>"
                   onerror="this.onerror=null;this.src='img/undraw_profile.svg';" id="profileAvatar">
              <div class="profile-info">
                <div class="profile-name"><?= h($displayName) ?></div>
                <div class="profile-role">
                  <?= h($uDetails['role'] ?: 'User') ?>
                  <?php if (!empty($uDetails['dept'])): ?>&nbsp;•&nbsp;<?= h($uDetails['dept']) ?><?php endif; ?>
                </div>
              </div>
            </div>

            <ul class="nav nav-tabs" id="profileTabs" role="tablist">
              <li class="nav-item" role="presentation">
                <a class="nav-link active" id="profile-tab" data-toggle="tab" href="#profile" role="tab">
                  <i class="fas fa-eye mr-1"></i>View Profile
                </a>
              </li>
              <li class="nav-item" role="presentation">
                <a class="nav-link" id="account-tab" data-toggle="tab" href="#account" role="tab">
                  <i class="fas fa-cog mr-1"></i>Account Settings
                </a>
              </li>
              <li class="nav-item" role="presentation">
                <a class="nav-link" id="password-tab" data-toggle="tab" href="#password" role="tab">
                  <i class="fas fa-lock mr-1"></i>Change Password
                </a>
              </li>
            </ul>

            <div class="tab-content" id="profileTabsContent">
              <!-- View Profile -->
              <div class="tab-pane fade show active" id="profile" role="tabpanel">
                <div class="row">
                  <div class="col-md-6">
                    <div class="mb-3">
                      <label class="form-label">Username</label>
                      <input type="text" class="form-control" value="<?= h($uDetails['username'] ?: '-') ?>" disabled>
                    </div>
                  </div>
                  <div class="col-md-6">
                    <div class="mb-3">
                      <label class="form-label">Role</label>
                      <input type="text" class="form-control" value="<?= h($uDetails['role'] ?: '-') ?>" disabled>
                    </div>
                  </div>
                </div>

                <div class="row">
                  <div class="col-md-4">
                    <div class="mb-3">
                      <label class="form-label">First Name</label>
                      <input type="text" class="form-control" value="<?= h($uDetails['firstname']) ?>" disabled>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="mb-3">
                      <label class="form-label">Middle Name</label>
                      <input type="text" class="form-control" value="<?= h($uDetails['middlename']) ?>" disabled>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="mb-3">
                      <label class="form-label">Last Name</label>
                      <input type="text" class="form-control" value="<?= h($uDetails['lastname']) ?>" disabled>
                    </div>
                  </div>
                </div>

                <div class="row">
                  <div class="col-md-6">
                    <div class="mb-3">
                      <label class="form-label">Email</label>
                      <input type="email" class="form-control" value="<?= h($uDetails['email']) ?>" disabled>
                    </div>
                  </div>
                  <div class="col-md-6">
                    <div class="mb-3">
                      <label class="form-label">Contact Number</label>
                      <input type="text" class="form-control" value="<?= h($uDetails['contact']) ?>" disabled>
                    </div>
                  </div>
                </div>

                <div class="mb-3">
                  <label class="form-label">Department</label>
                  <input type="text" class="form-control" value="<?= h($uDetails['dept'] ?: '-') ?>" disabled>
                </div>

                <div class="alert alert-info">
                  <small><i class="fas fa-info-circle mr-1"></i>This is view-only. Use “Account Settings” to edit.</small>
                </div>
              </div>

              <!-- Account Settings -->
              <div class="tab-pane fade" id="account" role="tabpanel">
                <form method="POST" enctype="multipart/form-data" id="accountSettingsForm" novalidate>
                  <input type="hidden" name="self_update_account" value="1">

                  <div class="row">
                    <div class="col-md-4">
                      <div class="mb-3">
                        <label class="form-label"><span class="text-danger mr-1">*</span>First Name</label>
                        <!-- ✅ no numbers -->
                        <input
                          name="firstname"
                          type="text"
                          class="form-control js-name-only"
                          value="<?= h($uDetails['firstname']) ?>"
                          required
                          maxlength="60"
                          autocomplete="given-name"
                          pattern="[A-Za-z\s\.\'\-]+"
                          title="Letters only (spaces, dot, apostrophe, hyphen allowed)">
                      </div>
                    </div>
                    <div class="col-md-4">
                      <div class="mb-3">
                        <label class="form-label">Middle Name</label>
                        <!-- ✅ no numbers -->
                        <input
                          name="middlename"
                          type="text"
                          class="form-control js-name-only"
                          value="<?= h($uDetails['middlename']) ?>"
                          maxlength="60"
                          autocomplete="additional-name"
                          pattern="[A-Za-z\s\.\'\-]*"
                          title="Letters only (spaces, dot, apostrophe, hyphen allowed)">
                      </div>
                    </div>
                    <div class="col-md-4">
                      <div class="mb-3">
                        <label class="form-label"><span class="text-danger mr-1">*</span>Last Name</label>
                        <!-- ✅ no numbers -->
                        <input
                          name="lastname"
                          type="text"
                          class="form-control js-name-only"
                          value="<?= h($uDetails['lastname']) ?>"
                          required
                          maxlength="60"
                          autocomplete="family-name"
                          pattern="[A-Za-z\s\.\'\-]+"
                          title="Letters only (spaces, dot, apostrophe, hyphen allowed)">
                      </div>
                    </div>
                  </div>

                  <div class="row">
                    <div class="col-md-6">
                      <div class="mb-3">
                        <label class="form-label">Email</label>
                        <input name="email" type="email" class="form-control" value="<?= h($uDetails['email']) ?>" autocomplete="email">
                      </div>
                    </div>
                    <div class="col-md-6">
                      <div class="mb-3">
                        <label class="form-label">Contact Number</label>
                        <!-- ✅ no letters -->
                        <input
                          name="contact"
                          type="text"
                          class="form-control js-number-only"
                          value="<?= h($uDetails['contact']) ?>"
                          inputmode="numeric"
                          autocomplete="tel"
                          maxlength="15"
                          pattern="[0-9]*"
                          title="Numbers only">
                      </div>
                    </div>
                  </div>

                  <div class="mb-3">
                    <label class="form-label">Department</label>
                    <input type="text" class="form-control" value="<?= h($uDetails['dept'] ?: '-') ?>" disabled>
                  </div>

                  <div class="avatar-upload">
                    <img src="<?= h($avatarUrl) ?>" class="avatar-preview" alt="Profile"
                         onerror="this.onerror=null;this.src='img/undraw_profile.svg';" id="avatarPreviewImg">
                    <div class="avatar-controls">
                      <label class="form-label">Profile Image</label>
                      <div class="custom-file">
                        <input type="file" class="custom-file-input" name="profile_pic" id="profilePicUnified" accept="image/*">
                        <label class="custom-file-label" for="profilePicUnified">Choose new profile image</label>
                      </div>
                      <small class="form-text text-muted">Recommended: JPG, PNG or GIF (Max 2MB)</small>
                    </div>
                  </div>

                  <div class="text-right mt-4">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save Account Settings</button>
                  </div>
                </form>
              </div>

              <!-- Password -->
              <div class="tab-pane fade" id="password" role="tabpanel">
                <?php
                  $pw_local_flash = $_SESSION['nav_pw_local'] ?? null;
                  if ($pw_local_flash) unset($_SESSION['nav_pw_local']);
                  if ($pw_local_flash):
                ?>
                  <div class="alert alert-<?= h($pw_local_flash['type']) ?> mb-3 pw-local-alert">
                    <?= h($pw_local_flash['msg']) ?>
                  </div>
                <?php endif; ?>

                <form method="POST" id="passwordForm">
                  <input type="hidden" name="change_password" value="1">

                  <div class="mb-3">
                    <label class="form-label">Current Password</label>
                    <input type="password" class="form-control" name="current_password" required>
                  </div>

                  <div class="mb-3">
                    <label class="form-label">New Password</label>
                    <input type="password" class="form-control" name="new_password" id="newPassword" required>

                    <div class="password-strength">
                      <div class="strength-bar">
                        <div class="strength-bar-inner" id="strengthBar"></div>
                      </div>
                      <div class="strength-text" id="strengthText">Password strength</div>
                    </div>

                    <div class="password-requirements">
                      <ul class="list-unstyled">
                        <li id="req-length" class="requirement-unmet">At least 8 characters</li>
                        <li id="req-upper" class="requirement-unmet">One uppercase letter</li>
                        <li id="req-lower" class="requirement-unmet">One lowercase letter</li>
                        <li id="req-number" class="requirement-unmet">One number</li>
                        <li id="req-special" class="requirement-unmet">One special character</li>
                      </ul>
                    </div>
                  </div>

                  <div class="mb-3">
                    <label class="form-label">Confirm New Password</label>
                    <input type="password" class="form-control" name="confirm_password" id="confirmPassword" required>
                    <small id="confirmStatus" class="form-text"></small>
                  </div>

                  <div class="text-right mt-4">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-key mr-1"></i>Change Password</button>
                  </div>
                </form>
              </div>

            </div><!-- tab-content -->
          </div><!-- modal-body -->
        </div><!-- modal-content -->
      </div><!-- modal-dialog -->
    </div><!-- modal -->

    <!-- Logout Modal -->
    <div class="modal fade" id="logoutModal" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title"><i class="fas fa-sign-out-alt mr-2"></i>Ready to Leave?</h5>
            <button class="close" type="button" data-dismiss="modal" aria-label="Close">
              <span aria-hidden="true">×</span>
            </button>
          </div>
          <div class="modal-body">Select “Logout” below if you are ready to end your current session.</div>
          <div class="modal-footer">
            <button class="btn btn-outline-secondary" type="button" data-dismiss="modal">Cancel</button>
            <a class="btn btn-primary" href="logout.php">Logout</a>
          </div>
        </div>
      </div>
    </div>

    <script>
      (function () {
        /* ✅ Input filters:
           - Name fields: block numbers/symbols (allow letters, spaces, dot, apostrophe, hyphen)
           - Contact: block letters (digits only)
        */
        function cleanName(v) {
          v = (v || '').replace(/[^A-Za-z\s\.\'\-]/g, '');
          v = v.replace(/\s{2,}/g, ' ');
          return v;
        }
        function cleanDigits(v) {
          return (v || '').replace(/[^0-9]/g, '');
        }

        document.querySelectorAll('.js-name-only').forEach(function (el) {
          el.addEventListener('input', function () {
            var nv = cleanName(this.value);
            if (this.value !== nv) this.value = nv;
          });
          el.addEventListener('paste', function () {
            var self = this;
            setTimeout(function () {
              var nv = cleanName(self.value);
              if (self.value !== nv) self.value = nv;
            }, 0);
          });
        });

        document.querySelectorAll('.js-number-only').forEach(function (el) {
          el.addEventListener('input', function () {
            var nv = cleanDigits(this.value);
            if (this.value !== nv) this.value = nv;
          });
          el.addEventListener('paste', function () {
            var self = this;
            setTimeout(function () {
              var nv = cleanDigits(self.value);
              if (self.value !== nv) self.value = nv;
            }, 0);
          });
        });

        // file input label + preview
        var fileInput = document.getElementById('profilePicUnified');
        if (fileInput) {
          fileInput.addEventListener('change', function () {
            var label = this.nextElementSibling;
            if (label) label.textContent = this.files[0] ? this.files[0].name : 'Choose file';

            var preview = document.getElementById('avatarPreviewImg');
            if (preview && this.files && this.files[0]) {
              var reader = new FileReader();
              reader.onload = function (e) {
                preview.src = e.target.result;
                var pa = document.getElementById('profileAvatar');
                if (pa) pa.src = e.target.result;
              };
              reader.readAsDataURL(this.files[0]);
            }
          });
        }

        // password strength
        var newPassword = document.getElementById('newPassword');
        var strengthBar = document.getElementById('strengthBar');
        var strengthText = document.getElementById('strengthText');

        if (newPassword) {
          newPassword.addEventListener('input', function () {
            var password = this.value;

            var req = {
              length: password.length >= 8,
              upper: /[A-Z]/.test(password),
              lower: /[a-z]/.test(password),
              number: /[0-9]/.test(password),
              special: /[^A-Za-z0-9]/.test(password)
            };

            Object.keys(req).forEach(function (k) {
              var el = document.getElementById('req-' + k);
              if (!el) return;
              if (req[k]) { el.classList.add('requirement-met'); el.classList.remove('requirement-unmet'); }
              else        { el.classList.add('requirement-unmet'); el.classList.remove('requirement-met'); }
            });

            var met = Object.values(req).filter(Boolean).length;
            var strength = (met >= 5) ? 4 : (met >= 4) ? 3 : (met >= 3) ? 2 : (met >= 1) ? 1 : 0;

            var cls = ['', 'strength-weak', 'strength-fair', 'strength-good', 'strength-strong'];
            var txt = ['', 'Weak Password', 'Fair Password', 'Good Password', 'Strong Password'];
            var col = ['', '#dc3545', '#fd7e14', '#ffc107', '#28a745'];

            if (strengthBar) strengthBar.className = 'strength-bar-inner ' + cls[strength];
            if (strengthText) {
              strengthText.textContent = txt[strength] || 'Password strength';
              strengthText.style.color = col[strength] || '#6c757d';
            }
          });
        }

        // confirm password match
        var confirmPassword = document.getElementById('confirmPassword');
        var confirmStatus = document.getElementById('confirmStatus');

        function syncConfirm() {
          if (!confirmPassword || !newPassword) return;
          var a = newPassword.value || '';
          var b = confirmPassword.value || '';

          if (!b && !a) {
            confirmPassword.classList.remove('is-invalid', 'is-valid');
            if (confirmStatus) { confirmStatus.textContent = ''; confirmStatus.className = 'form-text'; }
            return;
          }

          if (b === a && b !== '') {
            confirmPassword.classList.remove('is-invalid');
            confirmPassword.classList.add('is-valid');
            if (confirmStatus) { confirmStatus.textContent = 'Passwords match'; confirmStatus.className = 'form-text text-success'; }
          } else if (b !== '') {
            confirmPassword.classList.remove('is-valid');
            confirmPassword.classList.add('is-invalid');
            if (confirmStatus) { confirmStatus.textContent = 'Passwords do not match'; confirmStatus.className = 'form-text text-danger'; }
          } else {
            confirmPassword.classList.remove('is-invalid', 'is-valid');
            if (confirmStatus) { confirmStatus.textContent = ''; confirmStatus.className = 'form-text'; }
          }
        }

        if (confirmPassword && newPassword) {
          confirmPassword.addEventListener('input', syncConfirm);
          newPassword.addEventListener('input', syncConfirm);
        }

        // reset on close
        if (window.jQuery) {
          $('#myProfileModal').on('hidden.bs.modal', function () {
            var lbl = document.querySelector('label[for="profilePicUnified"].custom-file-label');
            if (lbl) lbl.textContent = 'Choose new profile image';

            var pf = document.getElementById('passwordForm');
            if (pf) pf.reset();

            if (strengthBar) strengthBar.className = 'strength-bar-inner';
            if (strengthText) { strengthText.textContent = 'Password strength'; strengthText.style.color = '#6c757d'; }

            ['length', 'upper', 'lower', 'number', 'special'].forEach(function (r) {
              var el = document.getElementById('req-' + r);
              if (!el) return;
              el.classList.add('requirement-unmet');
              el.classList.remove('requirement-met');
            });

            if (confirmPassword) confirmPassword.classList.remove('is-invalid', 'is-valid');
            if (confirmStatus) { confirmStatus.textContent = ''; confirmStatus.className = 'form-text'; }
          });
        }
      })();

      setTimeout(function () {
        var el = document.querySelector('#myProfileModal .pw-local-alert');
        if (!el) return;

        try {
          if (window.jQuery && typeof jQuery(el).alert === 'function') jQuery(el).alert('close');
          else el.remove();
        } catch (e) { el.remove(); }
      }, 2000);
    </script>
