<?php
// api/check_updates.php
// Lightweight polling endpoint for real-time reactivity.
// Returns JSON with changes since the given timestamp.
// Also supports SSE mode for EventSource connections.

require_once __DIR__ . '/../../backend/includes/app_bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

require_once __DIR__ . '/../../backend/includes/change_notifier.php';

// Prune old notifications periodically (keep last hour)
prune_old_changes($conn, 3600);

$since   = $_GET['since'] ?? '';
$deptId  = isset($_SESSION['department_id']) ? (int)$_SESSION['department_id'] : 0;
$role    = $_SESSION['role'] ?? '';

if ($since === '') {
  $since = date('Y-m-d H:i:s', time() - 30);
}

$changes = fetch_changes_since($conn, $since, $deptId, $role, 100);

echo json_encode([
  'server_time' => date('Y-m-d\TH:i:s.v'),
  'changes'     => $changes,
]);
