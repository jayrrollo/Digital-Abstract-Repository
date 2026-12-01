<?php
// api/dashboard_kpi.php
// Returns KPI data for reactive dashboard refresh.
// Used by realtime.js to update dashboard cards without full page reload.

require_once __DIR__ . '/../../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../../backend/includes/db_helpers.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_login();

$role          = (string)($_SESSION['role'] ?? '');
$department_id = isset($_SESSION['department_id']) ? (int)$_SESSION['department_id'] : 0;
$currentYear   = (int)date('Y');
$currentMonth  = (int)date('n');
$cutoffMonths  = $currentYear * 12 + $currentMonth - 60;
$allFromYear   = 2000;

$deptCond = ($role === 'Research Coordinator' && $department_id) ? "r.departmentID = ?" : "1=1";
$deptParam = ($role === 'Research Coordinator' && $department_id) ? [$department_id] : [];
$deptTypes = ($role === 'Research Coordinator' && $department_id) ? 'i' : '';

$sql = "
SELECT
  COUNT(*) AS total,
  SUM(CASE WHEN r.researchStatus = 'Publish' AND r.researchYear BETWEEN ? AND ? THEN 1 ELSE 0 END) AS published,
  SUM(CASE WHEN r.researchStatus = 'Unpublish' AND r.researchYear BETWEEN ? AND ? THEN 1 ELSE 0 END) AS unpublished,
  SUM(CASE WHEN (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) <= ? THEN 1 ELSE 0 END) AS archived,
  SUM(CASE WHEN (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) > ? THEN 1 ELSE 0 END) AS active_recent
FROM tbl_research r
WHERE $deptCond
  AND r.researchYear IS NOT NULL
";

$types = 'iiiiii' . $deptTypes;
$params = array_merge([$allFromYear, $currentYear, $allFromYear, $currentYear, $cutoffMonths, $cutoffMonths], $deptParam);

$data = ['total'=>0,'published'=>0,'unpublished'=>0,'archived'=>0,'active_recent'=>0];

if ($st = $conn->prepare($sql)) {
  if ($types !== '') {
    $st->bind_param($types, ...$params);
  }
  $st->execute();
  if ($r = $st->get_result()) {
    if ($row = $r->fetch_assoc()) {
      $data = [
        'total'         => (int)$row['total'],
        'published'     => (int)$row['published'],
        'unpublished'   => (int)$row['unpublished'],
        'archived'      => (int)$row['archived'],
        'active_recent' => (int)$row['active_recent'],
      ];
    }
  }
  $st->close();
}

// Coordinator count for Head
$coorCount = 0;
if ($role === 'Research Head') {
  $coorCount = fetch_count($conn, "SELECT COUNT(*) FROM tbl_users WHERE userRole='Research Coordinator' AND userStatus='Active'");
  $data['coorCount'] = $coorCount;
}

echo json_encode($data);
