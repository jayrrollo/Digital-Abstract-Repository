<?php
// includes/activity_log.php
// STRICT schema (no autodetect).
// Expects EXACTLY:
//
//   tbl_userActivityLogs (activityID, userID, performedBy, activityType, activityDetails, activityAt TIMESTAMP DEFAULT CURRENT_TIMESTAMP)
//   tbl_researchLogs     (logID,      researchID, userID, action, details, loggedAt   TIMESTAMP DEFAULT CURRENT_TIMESTAMP)
//
// Primary keys (activityID, logID) are auto-incremented by MySQL.
// We only insert into the non-PK columns listed above.

if (!defined('ACTIVITY_LOG_HELPER')) {
  define('ACTIVITY_LOG_HELPER', 1);

  // Load change notifier for real-time reactivity hooks
  $__notifierPath = __DIR__ . '/change_notifier.php';
  if (is_file($__notifierPath)) { require_once $__notifierPath; }

  /* ------------ Session helper ------------ */
  if (!function_exists('app_current_user_id')) {
    function app_current_user_id(): int {
      return (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
    }
  }

  /* ------------ Change notification helper (fire-and-forget) ------------ */
  if (!function_exists('_record_change')) {
    function _record_change(mysqli $conn, string $type, ?int $id, string $action, ?int $actor = null, ?int $dept = null, ?string $meta = null): void {
      if (function_exists('record_change')) {
        record_change($conn, $type, $id, $action, $actor, $dept, $meta);
      }
    }
  }

  /* ------------ Resolve actor/department helper ------------ */
  if (!function_exists('_resolve_research_dept')) {
    function _resolve_research_dept(mysqli $conn, int $researchId): ?int {
      $d = null;
      if ($st = $conn->prepare("SELECT departmentID FROM tbl_research WHERE researchID=? LIMIT 1")) {
        $st->bind_param('i', $researchId);
        $st->execute();
        if ($r = $st->get_result()) { if ($row = $r->fetch_assoc()) $d = (int)$row['departmentID']; }
        $st->close();
      }
      return $d;
    }
  }
  if (!function_exists('_resolve_user_dept')) {
    function _resolve_user_dept(mysqli $conn, int $userId): ?int {
      $d = null;
      if ($st = $conn->prepare("SELECT departmentID FROM tbl_users WHERE userID=? LIMIT 1")) {
        $st->bind_param('i', $userId);
        $st->execute();
        if ($r = $st->get_result()) { if ($row = $r->fetch_assoc()) $d = (int)$row['departmentID']; }
        $st->close();
      }
      return $d;
    }
  }

  /* ------------ USER activity logs ------------ */
  if (!function_exists('app_log_user')) {
    /**
     * Log a user activity into tbl_userActivityLogs.
     * $userId  : subject user (the account the log is about)
     * $actorId : who performed the action (defaults to $userId if null)
     * $type    : e.g., LOGIN, LOGOUT, UPLOAD_RESEARCH, etc.
     * $details : free-form text
     */
    function app_log_user(mysqli $conn, int $userId, ?int $actorId, string $type, string $details=''): void {
      $type  = strtoupper(trim($type));
      $actor = $actorId ?? $userId;

      $sql = "INSERT INTO tbl_userActivityLogs
                (userID, performedBy, activityType, activityDetails, activityAt)
              VALUES
                (?, ?, ?, ?, NOW())";
      if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param('iiss', $userId, $actor, $type, $details);
        $stmt->execute();
        $stmt->close();
      }

      // Fire-and-forget change notification
      $dept = _resolve_user_dept($conn, $userId);
      _record_change($conn, 'user', $userId, $type, $actor, $dept, $details);
    }
  }

  // Common wrappers
  if (!function_exists('app_log_login')) {
    function app_log_login(mysqli $conn, int $userId): void {
      app_log_user($conn, $userId, $userId, 'LOGIN', 'Login successful');
    }
  }
  if (!function_exists('app_log_logout')) {
    function app_log_logout(mysqli $conn, int $userId): void {
      app_log_user($conn, $userId, $userId, 'LOGOUT', 'User logged out');
    }
  }
  if (!function_exists('app_log_profile_update')) {
    function app_log_profile_update(mysqli $conn, int $userId, string $details='Updated profile'): void {
      app_log_user($conn, $userId, app_current_user_id() ?: $userId, 'PROFILE_UPDATE', $details);
    }
  }
  if (!function_exists('app_log_password_change')) {
    function app_log_password_change(mysqli $conn, int $userId, string $details='Changed password'): void {
      app_log_user($conn, $userId, app_current_user_id() ?: $userId, 'PASSWORD_CHANGE', $details);
    }
  }

  /* ------------ Convenience lookups ------------ */
  if (!function_exists('app_fetch_user_id_by_username')) {
    function app_fetch_user_id_by_username(mysqli $conn, string $uname): int {
      $uid = 0;
      if ($st = $conn->prepare("SELECT userID FROM tbl_users WHERE userName=? LIMIT 1")) {
        $st->bind_param('s', $uname);
        $st->execute();
        $st->bind_result($uid);
        $st->fetch();
        $st->close();
      }
      return (int)$uid;
    }
  }
  if (!function_exists('app_log_user_by_username')) {
    function app_log_user_by_username(mysqli $conn, string $username, string $type, string $details=''): void {
      $uid = app_fetch_user_id_by_username($conn, $username);
      if ($uid) app_log_user($conn, $uid, app_current_user_id() ?: $uid, strtoupper(trim($type)), $details);
    }
  }

  /* ------------ RESEARCH logs ------------ */
  if (!function_exists('app_log_research')) {
    /**
     * Log a research activity into tbl_researchLogs.
     * $action : CREATE, UPDATE, PUBLISH, UNPUBLISH, ARCHIVE, RESTORE, etc.
     */
    function app_log_research(mysqli $conn, int $researchId, int $userId, string $action, string $details=''): void {
      $action = strtoupper(trim($action));

      $sql = "INSERT INTO tbl_researchLogs
                (researchID, userID, action, details, loggedAt)
              VALUES
                (?, ?, ?, ?, NOW())";
      if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param('iiss', $researchId, $userId, $action, $details);
        $stmt->execute();
        $stmt->close();
      }

      // Fire-and-forget change notification for real-time reactivity
      $dept = _resolve_research_dept($conn, $researchId);
      _record_change($conn, 'research', $researchId, $action, $userId, $dept, $details);
    }
  }

  /* ------------ Back-compat aliases ------------ */
  if (!function_exists('log_user_activity_safe')) {
    function log_user_activity_safe(mysqli $conn, int $subjectUserId, int $performedBy, string $action, string $details=''): void {
      app_log_user($conn, $subjectUserId, $performedBy, $action, $details);
    }
  }
  if (!function_exists('log_research_activity_safe')) {
    function log_research_activity_safe(mysqli $conn, int $researchId, int $userId, string $action, string $details=''): void {
      app_log_research($conn, $researchId, $userId, $action, $details);
    }
  }
}
