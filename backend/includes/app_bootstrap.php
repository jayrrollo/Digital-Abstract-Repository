<?php
// includes/app_bootstrap.php (procedural bootstrap)
// v2 - Enhanced session management with idle timeout, regeneration, tab persistence

/* ---- Secure session config (MUST be set before session_start) ---- */
if (session_status() === PHP_SESSION_NONE) {
  session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
  session_start();
}

/* ---- Session idle timeout (30 min) ---- */
define('SESSION_IDLE_TIMEOUT', 1800);

/* Idle timeout check for authenticated users only (check BEFORE updating activity) */
if (!empty($_SESSION['username']) && !empty($_SESSION['_session_start'])) {
  $idle = time() - ($_SESSION['_session_activity'] ?? $_SESSION['_session_start']);

  if ($idle > SESSION_IDLE_TIMEOUT) {
    $page = basename($_SERVER['PHP_SELF'] ?? '');
    $isLogin = ($page === 'login.php');

    if (!$isLogin) {
      $_SESSION = [];
      if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
          'expires' => time()-42000,
          'path' => $p['path'] ?? '/',
          'domain' => $p['domain'] ?? '',
          'secure' => $p['secure'] ?? false,
          'httponly' => $p['httponly'] ?? true,
          'samesite' => $p['samesite'] ?? 'Lax',
        ]);
      }
      session_destroy();
      if (!headers_sent()) {
        header('Location: login.php?session_expired=1');
        exit;
      }
    }
  }
}

/* Update last-activity stamp after idle check */
$_SESSION['_session_activity'] = time();

/* ---- Session initialization (first visit after login) ---- */
if (empty($_SESSION['_session_start'])) {
  $_SESSION['_session_start'] = time();
  $_SESSION['_user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
} elseif (!empty($_SESSION['username'])) {
  /* User-agent check (hijacking protection) - skip AJAX/API */
  $isAjax = !empty($_GET['ajax']) || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');
  if (!$isAjax) {
    $currentUA = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (!empty($_SESSION['_user_agent']) && $_SESSION['_user_agent'] !== $currentUA) {
      $_SESSION = [];
      session_destroy();
      if (!headers_sent()) {
        header('Location: login.php');
        exit;
      }
    }
  }
}

/* ---- Periodic session ID regeneration (every 5 min, skip AJAX) ---- */
$isAjax = !empty($_GET['ajax']) || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');
if (!$isAjax && !empty($_SESSION['username'])) {
  $regenInterval = 300;
  if (empty($_SESSION['_regenerated_at'])) {
    $_SESSION['_regenerated_at'] = time();
  } elseif ((time() - $_SESSION['_regenerated_at']) > $regenInterval) {
    session_regenerate_id(true);
    $_SESSION['_regenerated_at'] = time();
  }
}

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/activity_log.php';

/* ---- Verification gate: redirect unverified users back to verify-prompt ---- */
if (!empty($_SESSION['verify_prompt_userid']) && !empty($_SESSION['username']) === false) {
  $allowedPages = ['verify-prompt.php', 'verify.php', 'logout.php', 'resend-verification.php'];
  $currentPage = basename($_SERVER['PHP_SELF'] ?? '');
  if (!in_array($currentPage, $allowedPages, true)) {
    header('Location: verify-prompt.php');
    exit;
  }
}

/* ---- Security headers ---- */
if (!headers_sent()) {
  header('X-Frame-Options: DENY');
  header('X-Content-Type-Options: nosniff');
  header('Referrer-Policy: strict-origin-when-cross-origin');
  header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https:; style-src 'self' 'unsafe-inline' https:; img-src 'self' data:; font-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
  header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

/* ---- Prevent caching (public-access friendly) ---- */
if (!headers_sent()) {
  header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
  header('Pragma: no-cache');
  header('Expires: 0');
}

/* ---- Helpers ---- */
if (!function_exists('h')) {
  function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('redirect')) {
  function redirect(string $to): void { header("Location: $to"); exit; }
}

/* ---- CSRF protection ---- */
if (!function_exists('csrf_token')) {
  function csrf_token(): string {
    if (empty($_SESSION['_csrf_token'])) {
      $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
  }
}
if (!function_exists('csrf_field')) {
  function csrf_field(): string {
    return '<input type="hidden" name="_csrf_token" value="' . csrf_token() . '">';
  }
}
if (!function_exists('csrf_verify')) {
  function csrf_verify(): void {
    $token = $_POST['_csrf_token'] ?? '';
    if ($token === '' || !hash_equals($_SESSION['_csrf_token'] ?? '', $token)) {
      if (!empty($_SESSION['username'])) {
        session_unset(); session_destroy();
      }
      http_response_code(403);
      die('Invalid or expired form token. Please go back and try again.');
    }
  }
}

/* ---- Flash (PRG) ---- */
if (!function_exists('flash_set')) {
  function flash_set(string $type, string $msg): void {
    $_SESSION['flash'] = ['type'=>$type, 'msg'=>$msg];
  }
}
if (!function_exists('flash_get')) {
  function flash_get(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
  }
}

/* ---- Auth ---- */
if (!function_exists('require_login')) {
  function require_login(): void {
    if (empty($_SESSION['username'])) redirect('login.php');
  }
}

/* ---- Active account check ---- */
if (!function_exists('ensure_active_account')) {
  function ensure_active_account(mysqli $conn): void {
    $uname = (string)($_SESSION['username'] ?? '');
    if ($uname === '') redirect('login.php');

    $chk = $conn->prepare("SELECT userStatus FROM tbl_users WHERE userName = ? LIMIT 1");
    if (!$chk) {
      session_unset(); session_destroy();
      redirect('login.php');
    }
    $chk->bind_param('s', $uname);
    $chk->execute();
    $res = $chk->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $chk->close();

    if (!$row || strcasecmp($row['userStatus'] ?? '', 'Active') !== 0) {
      session_unset(); session_destroy();
      redirect('login.php?deactivated=1');
    }
  }
}

/* ---- Rate limiting (login attempts) ---- */
if (!function_exists('rate_limit_check')) {
  function rate_limit_check(string $key, int $maxAttempts = 5, int $windowSeconds = 900): bool {
    $now = time();
    $window = $_SESSION['_rate'][$key] ?? [];
    $window = array_filter($window, function($t) use ($now, $windowSeconds) {
      return $t > ($now - $windowSeconds);
    });
    if (count($window) >= $maxAttempts) {
      return false;
    }
    $window[] = $now;
    $_SESSION['_rate'][$key] = $window;
    return true;
  }
}
if (!function_exists('rate_limit_reset')) {
  function rate_limit_reset(string $key): void {
    unset($_SESSION['_rate'][$key]);
  }
}

/* ---- Tab state persistence helpers ---- */
if (!function_exists('session_tab_get')) {
  function session_tab_get(string $page, string $default = ''): string {
    return $_SESSION['_tabs'][$page] ?? $default;
  }
}
if (!function_exists('session_tab_set')) {
  function session_tab_set(string $page, string $tab): void {
    $_SESSION['_tabs'][$page] = $tab;
  }
}

/* ---- Session data freshness (refresh display_name, avatar_url, role from DB) ---- */
if (!function_exists('session_freshness_check')) {
  function session_freshness_check(mysqli $conn): void {
    if (empty($_SESSION['username'])) return;

    $interval = 300;
    $now = time();

    if (!empty($_SESSION['_freshness_checked_at']) && ($now - $_SESSION['_freshness_checked_at']) < $interval) {
      return;
    }

    $_SESSION['_freshness_checked_at'] = $now;

    $st = $conn->prepare("SELECT userDisplayProfile, userRole, userStatus FROM tbl_users WHERE userName = ? LIMIT 1");
    if (!$st) return;
    $st->bind_param('s', $_SESSION['username']);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$row) return;

    if (strcasecmp($row['userStatus'] ?? '', 'Active') !== 0) {
      session_unset(); session_destroy();
      if (!headers_sent()) {
        header('Location: login.php?deactivated=1');
        exit;
      }
    }

    if (isset($row['userRole']) && $row['userRole'] !== ($_SESSION['role'] ?? '')) {
      $_SESSION['role'] = $row['userRole'];
    }

    $avatar = $row['userDisplayProfile'] ?? '';
    if ($avatar !== '' && $avatar !== ($_SESSION['avatar_url'] ?? '')) {
      $_SESSION['avatar_url'] = $avatar;
    }
  }
}
