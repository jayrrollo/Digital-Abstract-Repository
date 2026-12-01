<?php
// logout.php - centralized via includes/app_bootstrap.php
// Logs LOGOUT (best-effort), ends session, keeps remember_username intact.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php'; // loads $conn + activity_log.php + no-cache headers

/** Grab user id BEFORE clearing session */
$uid = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);

/** Best-effort: write LOGOUT log */
try {
  if ($uid > 0 && function_exists('app_log_logout')) {
    app_log_logout($conn, $uid);
  }
} catch (Throwable $e) {
  // Never block logout if logging fails
}

/** Clear ALL session data */
$_SESSION = [];

/** Kill the session cookie (but DO NOT touch remember_username) */
if (ini_get('session.use_cookies')) {
  $p = session_get_cookie_params();

  if (PHP_VERSION_ID >= 70300) {
    $opts = [
      'expires'  => time() - 42000,
      'path'     => $p['path']     ?? '/',
      'domain'   => $p['domain']   ?? '',
      'secure'   => $p['secure']   ?? false,
      'httponly' => $p['httponly'] ?? true,
      'samesite' => $p['samesite'] ?? 'Lax',
    ];
    setcookie(session_name(), '', $opts);
  } else {
    setcookie(
      session_name(),
      '',
      time() - 42000,
      $p['path'] ?? '/',
      $p['domain'] ?? '',
      $p['secure'] ?? false,
      $p['httponly'] ?? true
    );
  }
}

/** Destroy server-side session */
session_destroy();

/** Extra no-cache safety */
if (!headers_sent()) {
  header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
  header('Pragma: no-cache');
  header('Expires: 0');
}

/** Redirect to login (force GET) */
$target = 'login.php?loggedout=1';
if (!headers_sent()) {
  header('Location: ' . $target, true, 303);
  exit;
}

// Fallback if headers already sent
echo '<!doctype html><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . '">';
echo '<script>location.replace(' . json_encode($target) . ');</script>';
exit;
