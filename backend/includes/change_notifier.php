<?php
// includes/change_notifier.php
// Lightweight change notification system for real-time reactivity.
// On every data mutation, call record_change(). The frontend polls
// api/check_updates.php to pick up new notifications.

if (!defined('CHANGE_NOTIFIER_LOADED')) {
  define('CHANGE_NOTIFIER_LOADED', 1);

  if (!function_exists('record_change')) {
    function record_change(
      mysqli $conn,
      string $entityType,
      ?int $entityId,
      string $action,
      ?int $actorId = null,
      ?int $departmentId = null,
      ?string $metadata = null
    ): void {
      $entityType = substr(trim($entityType), 0, 30);
      $action     = substr(strtoupper(trim($action)), 0, 30);
      $metadata   = $metadata !== null ? substr($metadata, 0, 500) : null;

      $sql = "INSERT INTO tbl_changenotifications
                (entity_type, entity_id, action, actor_id, department_id, metadata, created_at)
              VALUES (?, ?, ?, ?, ?, ?, NOW(3))";
      if ($st = $conn->prepare($sql)) {
        $st->bind_param('sisiis', $entityType, $entityId, $action, $actorId, $departmentId, $metadata);
        @$st->execute();
        $st->close();
      }
    }
  }

  if (!function_exists('fetch_changes_since')) {
    function fetch_changes_since(mysqli $conn, string $since, ?int $deptId = null, ?string $role = null, int $limit = 50): array {
      $since = $since ?: '2000-01-01 00:00:00';
      $where  = "created_at > ?";
      $types  = 's';
      $params = [$since];

      if ($deptId && $deptId > 0 && $role !== 'Research Head') {
        $where .= " AND (department_id = ? OR department_id IS NULL)";
        $types .= 'i';
        $params[] = $deptId;
      }

      $sql = "SELECT id, entity_type, entity_id, action, actor_id, department_id, metadata, created_at
              FROM tbl_changenotifications
              WHERE {$where}
              ORDER BY id ASC
              LIMIT ?";
      $types .= 'i';
      $params[] = $limit;

      $rows = [];
      if ($st = $conn->prepare($sql)) {
        $refs = [$types];
        foreach ($params as $k => $v) {
          $refs[] = &$params[$k];
        }
        call_user_func_array([$st, 'bind_param'], $refs);
        $st->execute();
        if ($res = $st->get_result()) {
          while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
          }
        }
        $st->close();
      }

      return $rows;
    }
  }

  if (!function_exists('prune_old_changes')) {
    function prune_old_changes(mysqli $conn, int $keepSeconds = 3600): void {
      $cutoff = date('Y-m-d H:i:s', time() - $keepSeconds);
      if ($st = $conn->prepare("DELETE FROM tbl_changenotifications WHERE created_at < ?")) {
        $st->bind_param('s', $cutoff);
        @$st->execute();
        $st->close();
      }
    }
  }
}
