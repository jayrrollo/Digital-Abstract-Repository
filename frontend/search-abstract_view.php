<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

$rid = (int)($_POST['rid'] ?? $_GET['rid'] ?? 0);
if ($rid <= 0) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'err' => 'Missing/invalid rid']);
  exit;
}

$uid = (int)($_SESSION['user_id'] ?? $_SESSION['userID'] ?? 0);

// The view_count on tbl_research is what drives the "most viewed" sort
// on student_dashboard.php, so it must increment on its own, independent
// of the detailed per-user log below. Previously this only ran if the
// tbl_abstractviews insert succeeded first, so a missing/broken log table
// silently prevented the dashboard sort from ever updating.
$upd = $conn->prepare("UPDATE tbl_research SET view_count = view_count + 1 WHERE researchID = ?");
$countOk = false;
$countErr = '';
if ($upd) {
  $upd->bind_param('i', $rid);
  $countOk = $upd->execute();
  $countErr = $upd->error;
  $upd->close();
} else {
  $countErr = 'Prepare: ' . $conn->error;
}

// Detailed per-view log (who viewed what, when) — best effort, doesn't
// block the count above if this table is missing or fails.
$logOk = false;
$logErr = '';
if ($uid > 0) {
  $stmt = $conn->prepare("INSERT INTO tbl_abstractviews (researchID, userID, viewedAt) VALUES (?, ?, NOW())");
  if ($stmt) {
    $stmt->bind_param('ii', $rid, $uid);
    $logOk = $stmt->execute();
    $logErr = $stmt->error;
    $stmt->close();
  } else {
    $logErr = 'Prepare: ' . $conn->error;
  }
} else {
  $stmt = $conn->prepare("INSERT INTO tbl_abstractviews (researchID, viewedAt) VALUES (?, NOW())");
  if ($stmt) {
    $stmt->bind_param('i', $rid);
    $logOk = $stmt->execute();
    $logErr = $stmt->error;
    $stmt->close();
  } else {
    $logErr = 'Prepare: ' . $conn->error;
  }
}

if (!$countOk) {
  http_response_code(500);
}
echo json_encode([
  'ok'        => $countOk,       // overall success now reflects the count update, the part that matters for the dashboard
  'err'       => $countErr,
  'log_ok'    => $logOk,         // informational: did the detailed per-view log also succeed?
  'log_err'   => $logErr,
]);