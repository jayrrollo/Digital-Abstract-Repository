<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

if (empty($_SESSION['username']) || $_SESSION['role'] !== 'Student') {
  echo json_encode(['ok' => false, 'suggestions' => []]);
  exit;
}

$q = trim($_GET['q'] ?? '');
if ($q === '') {
  echo json_encode(['ok' => true, 'suggestions' => []]);
  exit;
}

/* Same scope as the dashboard list: selected department / program
   (defaults to the student's own department). */
$department_id = isset($_GET['department_id'])
  ? (int)$_GET['department_id']
  : (int)($_SESSION['department_id'] ?? 0);
$program_id = isset($_GET['program_id']) ? (int)$_GET['program_id'] : 0;
if ($department_id === 0) $program_id = 0;

$limit = 8;

/* Escape LIKE wildcards in what the student typed (escape char = !) */
function like_escape(string $s): string {
  return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
}

/* Every typed word must appear in the uploaded research title */
$words = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
$words = array_slice($words, 0, 6);

$where  = ["r.researchTitle IS NOT NULL", "TRIM(r.researchTitle) <> ''"];
$types  = '';
$params = [];

foreach ($words as $w) {
  $where[]  = "r.researchTitle LIKE ? ESCAPE '!'";
  $types   .= 's';
  $params[] = '%' . like_escape($w) . '%';
}
if ($department_id > 0) { $where[] = "r.departmentID = ?"; $types .= 'i'; $params[] = $department_id; }
if ($program_id    > 0) { $where[] = "r.programID = ?";    $types .= 'i'; $params[] = $program_id; }

/* Ranking: title starts with the text, then a word starts with it, then anywhere;
   within each group the most viewed research comes first, then newest */
$full = like_escape($q);
$order_params = [$full . '%', '% ' . $full . '%'];
$types .= 'ss';
$params = array_merge($params, $order_params);

$types   .= 'i';
$params[] = $limit;

$sql = "
  SELECT
    r.researchID   AS id,
    r.researchTitle AS title,
    r.researchYear AS year,
    GROUP_CONCAT(DISTINCT a.researchAuthorName ORDER BY a.researchAuthorName SEPARATOR ', ') AS authors
  FROM tbl_research r
  LEFT JOIN tbl_researchauthor a ON a.researchID = r.researchID
  WHERE " . implode(' AND ', $where) . "
  GROUP BY r.researchID, r.researchTitle, r.researchYear
  ORDER BY
    CASE
      WHEN r.researchTitle LIKE ? ESCAPE '!' THEN 0
      WHEN r.researchTitle LIKE ? ESCAPE '!' THEN 1
      ELSE 2
    END,
    r.view_count DESC,
    r.researchYear DESC,
    r.researchTitle ASC
  LIMIT ?
";

$stmt = $conn->prepare($sql);
if (!$stmt) {
  echo json_encode(['ok' => false, 'suggestions' => []]);
  exit;
}

$bind = array_merge([$types], $params);
foreach ($bind as $k => $v) { $bind[$k] = &$bind[$k]; }
call_user_func_array([$stmt, 'bind_param'], $bind);

$stmt->execute();
$suggestions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

echo json_encode(['ok' => true, 'suggestions' => $suggestions]);
