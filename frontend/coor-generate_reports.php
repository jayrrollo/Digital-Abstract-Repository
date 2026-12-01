<?php
// coor-generate_reports.php - Coordinator Generate Reports UI (dept-scoped)
// ✅ Tabs + live filters
// ✅ Charts in ALL tabs:
//   - Views tab: Bar chart (Top Viewed Abstracts) in its OWN card + table in SEPARATE card BELOW
//   - Overview tab: Pie chart (Published vs Unpublished) + Bar chart (Totals by Program) + table

//   - Inventory tab: Donut chart (Published vs Unpublished) + table + pagination (Removed Uploaded date column)

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

$role     = $_SESSION['role']     ?? '';
$username = $_SESSION['username'] ?? '';
if (!$username || $role !== 'Research Coordinator') { header('Location: login.php'); exit(); }

/* Resolve coordinator's department */
$coordDeptId = 0;
$u = $conn->prepare("SELECT departmentID FROM tbl_users WHERE userName=? LIMIT 1");
$u->bind_param('s', $username);
$u->execute();
if ($row=$u->get_result()->fetch_assoc()) $coordDeptId=(int)$row['departmentID'];
$u->close();
if (!$coordDeptId) { echo "<script>location.href='login.php';</script>"; exit(); }

/* ---------- Helpers ---------- */
function fetch_programs(mysqli $conn, int $deptId): array {
  $ps = $conn->prepare("SELECT programID, programName FROM tbl_programs WHERE departmentID=? ORDER BY programName ASC");
  $ps->bind_param('i', $deptId); $ps->execute();
  $rows = $ps->get_result()->fetch_all(MYSQLI_ASSOC); $ps->close();
  return $rows ?: [];
}
function table_exists(mysqli $conn, string $table): bool {
  $like = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$like}'");
  return $res && $res->num_rows > 0;
}
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* keep URLs like activity logs (preserve filters) */
function self_url_with(array $overrides = []): string {
  $qs = array_merge($_GET, $overrides);
  unset($qs['apply_filters']);
  return basename(__FILE__) . '?' . http_build_query($qs);            
}                         

/* Authors formatter (always "First Author et al.") */
if (!function_exists('authors_et_al')) {
  function authors_et_al(string $authors): string {
    $authors = trim(preg_replace('/\s+/', ' ', $authors));
    if ($authors === '') return '';

    $authors = preg_replace('/\bet\.?\s*al\.?\b/i', '', $authors);
    $authors = trim(preg_replace('/\s+/', ' ', $authors));
    if ($authors === '') return '';

    $parts = array_values(array_filter(array_map('trim', explode(',', $authors)), fn($s) => $s !== ''));
    $first = $parts[0] ?? $authors;
    $first = trim($first);

    return ($first !== '') ? ($first . ' et al.') : '';
  }
}

/* bind_param helper (needs references) */
function bind_params_ref(mysqli_stmt $stmt, string $types, array &$params): void {
  $refs = [];
  foreach ($params as $k => &$v) { $refs[$k] = &$v; }
  array_unshift($refs, $types);
  call_user_func_array([$stmt, 'bind_param'], $refs);
}

/* ---------- Load filter options ---------- */
$programs = fetch_programs($conn, $coordDeptId);

/* ---------- Read filters ---------- */
$nowYear    = (int)date('Y');
$cutoffYear = $nowYear - 5;

/* Default window is LAST 5 YEARS */
$defaultYearFrom = max(2000, $nowYear - 4);

/* Section page-size controls */
$vsAllowed        = [15, 30, 45];
$snapAllowed      = [10, 20, 50];
$allowedPageSizes = [25, 50, 75];

$fltProgram  = (int)($_GET['program_id'] ?? 0);
$fltYearFrom = (int)($_GET['year_from'] ?? $defaultYearFrom);
$fltYearTo   = (int)($_GET['year_to']   ?? $nowYear);

if ($fltYearFrom < 2000) $fltYearFrom = 2000;
if ($fltYearTo   < $fltYearFrom) $fltYearTo = $fltYearFrom;

$fltStatusIn = trim($_GET['status'] ?? ''); // UI: '', 'Published', 'Unpublished'
$fltStatus   = '';
if (strcasecmp($fltStatusIn,'Published')===0 || strcasecmp($fltStatusIn,'Publish')===0)      $fltStatus = 'Publish';
if (strcasecmp($fltStatusIn,'Unpublished')===0 || strcasecmp($fltStatusIn,'Unpublish')===0) $fltStatus = 'Unpublish';

/* Read current rows/page sizes from GET */
$vsLimit        = (int)($_GET['vs_limit'] ?? 15);
if (!in_array($vsLimit, $vsAllowed, true)) $vsLimit = 15;

$snapPageSize   = (int)($_GET['snap_page_size'] ?? 20);
if (!in_array($snapPageSize, $snapAllowed, true)) $snapPageSize = 20;


/* Year grouping for detailed view */
$yearGrouping = $_GET['year_grouping'] ?? 'individual';
if (!in_array($yearGrouping, ['individual', 'ranges', 'all_archived'], true)) $yearGrouping = 'individual';

/* Inventory paging */
$perPage = (int)($_GET['page_size'] ?? 50);
if (!in_array($perPage, $allowedPageSizes, true)) $perPage = 50;
$page   = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

/* Map Year range -> absolute date range for analytics (views) */
$fltDateFrom = sprintf('%d-01-01', max(2000, $fltYearFrom));
$fltDateTo   = sprintf('%d-12-31', max($fltYearFrom, $fltYearTo));

/* ---------- WHERE (dept-scoped) ---------- */
/* Base filters (no status) for “status charts” so they stay meaningful */
$whereBase  = ["r.departmentID = ?"];
$typesBase  = "i";
$paramsBase = [$coordDeptId];

if ($fltProgram)  { $whereBase[] = "r.programID = ?";      $typesBase.="i"; $paramsBase[]=$fltProgram; }
if ($fltYearFrom) { $whereBase[] = "r.researchYear >= ?";  $typesBase.="i"; $paramsBase[]=$fltYearFrom; }
if ($fltYearTo)   { $whereBase[] = "r.researchYear <= ?";  $typesBase.="i"; $paramsBase[]=$fltYearTo; }

$whereBaseSql = implode(' AND ', $whereBase);

/* Full filters (includes status) for tables */
$where  = $whereBase;
$types  = $typesBase;
$params = $paramsBase;

if ($fltStatus) { $where[] = "r.researchStatus = ?"; $types.="s"; $params[]=$fltStatus; }
$whereSql = implode(' AND ', $where);

/* View modes */
$snapView = $_GET['snap_view'] ?? 'compact'; // 'compact' | 'detailed'
if (!in_array($snapView, ['compact','detailed'], true)) $snapView = 'compact';

/* Tab state persistence */
$pageName = basename(__FILE__);
$tab = $_GET['tab'] ?? session_tab_get($pageName, 'views');
if (isset($_GET['tab'])) {
  session_tab_set($pageName, $tab);
}
$allowedTabs = ['views','overview','inventory'];
if (!in_array($tab, $allowedTabs, true)) $tab = 'views';

/* ---------- CHART DATA: OVERVIEW (Published vs Unpublished) ---------- */
$overviewStatus = ['published'=>0,'unpublished'=>0,'total'=>0];
$ovStatusSql = "
  SELECT
    COALESCE(SUM(CASE WHEN r.researchStatus='Publish'   THEN 1 ELSE 0 END),0) AS published,
    COALESCE(SUM(CASE WHEN r.researchStatus='Unpublish' THEN 1 ELSE 0 END),0) AS unpublished,
    COUNT(*) AS total
  FROM tbl_research r
  WHERE $whereBaseSql";
$ovStmt = $conn->prepare($ovStatusSql);
$paramsBaseCopy1 = $paramsBase;
bind_params_ref($ovStmt, $typesBase, $paramsBaseCopy1);
$ovStmt->execute();
$overviewStatus = $ovStmt->get_result()->fetch_assoc() ?: $overviewStatus;
$ovStmt->close();

$ovPublished   = (int)($overviewStatus['published'] ?? 0);
$ovUnpublished = (int)($overviewStatus['unpublished'] ?? 0);
$ovTotal       = (int)($overviewStatus['total'] ?? 0);

/* ---------- CHART DATA: OVERVIEW (Totals by Program) ---------- */
$programTotals = [];
$progSql = "
  SELECT p.programName, COUNT(*) AS total
  FROM tbl_research r
  JOIN tbl_programs p ON p.programID = r.programID
  WHERE $whereBaseSql
  GROUP BY p.programName
  ORDER BY total DESC, p.programName ASC";
$progStmt = $conn->prepare($progSql);
$paramsBaseCopy2 = $paramsBase;
bind_params_ref($progStmt, $typesBase, $paramsBaseCopy2);
$progStmt->execute();
$programTotals = $progStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$progStmt->close();

/* ---------- DATA FOR OVERVIEW TABLES ---------- */
$snap = [];
if ($snapView === 'detailed') {
  $snapSql = "
    SELECT p.programID, p.programName, r.researchYear, r.researchStatus, COUNT(*) AS total
    FROM tbl_research r
    JOIN tbl_programs p ON p.programID = r.programID
    WHERE $whereSql
    GROUP BY p.programID, p.programName, r.researchYear, r.researchStatus
    ORDER BY p.programName, r.researchYear DESC";
  $snapStmt = $conn->prepare($snapSql);
  if (!empty($params)) bind_params_ref($snapStmt, $types, $params);
  $snapStmt->execute();
  $snap = $snapStmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $snapStmt->close();
}

$snapCompact = [];
if ($snapView === 'compact') {
  $snapCompactSql = "
    SELECT
      p.programID,
      p.programName,
      SUM(CASE WHEN r.researchStatus='Publish'   THEN 1 ELSE 0 END) AS published,
      SUM(CASE WHEN r.researchStatus='Unpublish' THEN 1 ELSE 0 END) AS unpublished,
      COUNT(*) AS total
    FROM tbl_research r
    JOIN tbl_programs p ON p.programID = r.programID
    WHERE $whereSql
    GROUP BY p.programID, p.programName
    ORDER BY total DESC, p.programName ASC";
  $snapCompactStmt = $conn->prepare($snapCompactSql);
  if (!empty($params)) bind_params_ref($snapCompactStmt, $types, $params);
  $snapCompactStmt->execute();
  $snapCompact = $snapCompactStmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $snapCompactStmt->close();
}

/* ---------- Inventory count + page ---------- */
$invCountSql = "SELECT COUNT(*) AS total FROM tbl_research r WHERE $whereSql";
$invCountStmt = $conn->prepare($invCountSql);
if (!empty($params)) bind_params_ref($invCountStmt, $types, $params);
$invCountStmt->execute();
$invTotal = (int)$invCountStmt->get_result()->fetch_assoc()['total'];
$invCountStmt->close();
$invTotalPages = max(1, (int)ceil($invTotal / $perPage));

$invSql = "
  SELECT r.researchID, r.researchTitle,
         GROUP_CONCAT(DISTINCT a.researchAuthorName ORDER BY a.researchAuthorID SEPARATOR ', ') AS authors,
         p.programName, r.researchYear, r.adviserName, r.researchStatus, r.researchCreatedAt
  FROM tbl_research r
  JOIN tbl_programs p            ON p.programID = r.programID
  LEFT JOIN tbl_researchAuthor a ON a.researchID = r.researchID
  WHERE $whereSql
  GROUP BY r.researchID, r.researchTitle, p.programName, r.researchYear, r.adviserName, r.researchStatus, r.researchCreatedAt
  ORDER BY r.researchCreatedAt DESC, r.researchTitle ASC
  LIMIT ?, ?";
$invStmt = $conn->prepare($invSql);
$typesInv = $types . 'ii';
$paramsInv = array_merge($params, [$offset, $perPage]);
bind_params_ref($invStmt, $typesInv, $paramsInv);
$invStmt->execute();
$inventory = $invStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$invStmt->close();

/* ---------- CHART DATA: INVENTORY donut (Published vs Unpublished) ---------- */
$invStatus = ['published'=>0,'unpublished'=>0,'total'=>0];
$invStatusSql = "
  SELECT
    COALESCE(SUM(CASE WHEN r.researchStatus='Publish'   THEN 1 ELSE 0 END),0) AS published,
    COALESCE(SUM(CASE WHEN r.researchStatus='Unpublish' THEN 1 ELSE 0 END),0) AS unpublished,
    COUNT(*) AS total
  FROM tbl_research r
  WHERE $whereBaseSql";
$invStatusStmt = $conn->prepare($invStatusSql);
$paramsBaseCopy3 = $paramsBase;
bind_params_ref($invStatusStmt, $typesBase, $paramsBaseCopy3);
$invStatusStmt->execute();
$invStatus = $invStatusStmt->get_result()->fetch_assoc() ?: $invStatus;
$invStatusStmt->close();

$invPublishedCount   = (int)($invStatus['published'] ?? 0);
$invUnpublishedCount = (int)($invStatus['unpublished'] ?? 0);
$invStatusTotal      = (int)($invStatus['total'] ?? 0);

/* ---------- Views table detection (supports both tbl_abstractViews / tbl_abstractviews) ---------- */
$viewsTable = '';
if (table_exists($conn, 'tbl_abstractviews'))  $viewsTable = 'tbl_abstractviews';
if (!$viewsTable && table_exists($conn, 'tbl_abstractViews')) $viewsTable = 'tbl_abstractViews';
$hasViews = ($viewsTable !== '');

/* ---------- Views (Top N) + chart data ---------- */
$topViews = [];
if ($hasViews) {
  $sql = "
    SELECT r.researchTitle, r.view_count AS views
    FROM tbl_research r
    WHERE r.departmentID = ?
      ".($fltProgram ? "AND r.programID = ? " : "")."
      ".($fltStatus ? "AND r.researchStatus = ? " : "")."
      AND r.researchYear >= ? AND r.researchYear <= ?
      AND r.view_count > 0
    ORDER BY r.view_count DESC, r.researchTitle ASC
    LIMIT ?";

  $t = 'i' . ($fltProgram?'i':'') . ($fltStatus?'s':'') . 'iii';
  $bind = [$coordDeptId];
  if ($fltProgram) $bind[] = $fltProgram;
  if ($fltStatus)  $bind[] = $fltStatus;

  $bind[] = (int)$fltYearFrom; $bind[] = (int)$fltYearTo;
  $bind[] = $vsLimit;

  $stmt=$conn->prepare($sql);
  bind_params_ref($stmt, $t, $bind);
  $stmt->execute();
  $topViews = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();
}

/* ---------- (Removed) Recent additions — it repeated the Research
   Uploads list, which already shows the newest uploads first. ---------- */

$minYearDB = 2000;
$trendEndYear = max(2000, (int)$fltYearTo);

/* ---- Build rows for Department Research Overview table ---- */
$snapRowsDisplay = [];
$headerModeLabel = ($snapView === 'compact') ? 'Program Totals (Compact)' : 'Program × Year (Detailed)';

if ($snapView === 'compact') {
  $snapRowsDisplay = array_slice($snapCompact, 0, $snapPageSize);
} else {
  $rows = [];

  foreach ($snap as $r) {
    $pid   = (int)$r['programID'];
    $pname = $r['programName'];
    $yr    = (int)$r['researchYear'];
    $stat  = (strcasecmp($r['researchStatus'],'Publish')===0) ? 'Published' : 'Unpublished';

    if ($yearGrouping === 'all_archived') {
      $yearKey = ($yr <= $cutoffYear) ? "Archived (≤ $cutoffYear)" : (string)$yr;
    } elseif ($yearGrouping === 'ranges') {
      $rangeStart = floor($yr / 3) * 3;
      $rangeEnd = $rangeStart + 2;
      $yearKey = "{$rangeStart}-{$rangeEnd}";
      if ($rangeEnd <= $cutoffYear) $yearKey = "Archived {$yearKey}";
    } else {
      $yearKey = ($yr <= $cutoffYear) ? "Archived {$yr}" : (string)$yr;
    }

    $key = $pid.'|'.$yearKey;

    if (!isset($rows[$key])) {
      $rows[$key] = [
        'programID' => $pid,
        'program' => $pname,
        'yearLabel' => $yearKey,
        'Published' => 0,
        'Unpublished' => 0,
        'sortYear' => $yr
      ];
    }
    $rows[$key][$stat] += (int)$r['total'];
  }

  $list = array_values($rows);
  usort($list, function($a, $b) {
    $c = strcasecmp($a['program'], $b['program']);
    if ($c !== 0) return $c;
    return $b['sortYear'] <=> $a['sortYear'];
  });

  $snapRowsDisplay = array_slice($list, 0, $snapPageSize);
}

/* ===== UI includes ===== */
$page_title  = 'Coordinator | Generate Reports';
$extra_css   = ['css/pages/coor-generate_reports.css'];

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');

/* Build a PDF link that forwards current filters */
$qs = [
  'date_from'  => $fltDateFrom,
  'date_to'    => $fltDateTo,
  'program_id' => $fltProgram,
  'snap_view'  => $snapView,
  'year_grouping' => $yearGrouping
];
$pdfUrl = 'coor-generate_report_pdf.php?' . http_build_query($qs);

/* Program label */
$programLabel = 'All Programs';
if ($fltProgram) {
  foreach ($programs as $p) {
    if ((int)$p['programID'] === $fltProgram) { $programLabel = $p['programName']; break; }
  }
}

/* Chart payloads (JS) */
$viewsLabels = [];
$viewsData   = [];
foreach ($topViews as $r) {
  $viewsLabels[] = (string)$r['researchTitle'];
  $viewsData[]   = (int)$r['views'];
}

$progLabels = [];
$progData   = [];
foreach ($programTotals as $r) {
  $progLabels[] = (string)$r['programName'];
  $progData[]   = (int)$r['total'];
}

/* ✅ Payload for external JS */
$coorReportsPayload = [
  'nowYear' => (int)$nowYear,
  'cutoffYear' => (int)$cutoffYear,

  'viewsLabels' => $viewsLabels,
  'viewsData'   => $viewsData,

  'ovPublished' => (int)$ovPublished,
  'ovUnpublished' => (int)$ovUnpublished,

  'progLabels' => $progLabels,
  'progData'   => $progData,

  'invPublishedCount' => (int)$invPublishedCount,
  'invUnpublishedCount' => (int)$invUnpublishedCount
];
?>
<style>
  #inventoryTable { table-layout: auto !important; width: 100% !important; }
  #inventoryTable th, #inventoryTable td { width: auto !important; }
  #inventoryTable td:nth-child(1) { white-space: normal; }
  #inventoryTable td:nth-child(2) { white-space: nowrap; }

  .chart-wrap-sm { position: relative; height: 220px; }
  .chart-wrap-md { position: relative; height: 280px; }
  .chart-wrap-lg { position: relative; height: 360px; } /* more room for wrapped titles */
  .chart-card { border:1px solid rgba(0,0,0,.08); border-radius:.35rem; padding:1rem; height:100%; }
</style>

<div id="mainContentScroll">
<div class="container-fluid">
  <div class="d-flex justify-content-between align-items-center mb-4">
    <div class="mb-0">
      <h1 class="h3 font-weight-bold text-dark">
        <i class="fas fa-chart-pie mr-2 text-primary"></i>Generate Reports
      </h1>
      <p class="text-muted mb-0">Generate department research reports and summaries.</p>
    </div>
    <div>
      <a class="btn btn-danger" href="<?= h($pdfUrl) ?>" target="_blank"><i class="fas fa-file-pdf mr-1"></i> Generate PDF</a>
    </div>
  </div>

  <div class="card shadow mb-3">
    <div class="card-header py-3 d-flex justify-content-between align-items-center">
      <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-filter mr-2"></i>Filter Reports</h6>
      <button class="btn btn-sm btn-link text-primary" type="button" data-toggle="collapse" data-target="#filterCollapse" aria-expanded="true">
        <i class="fas fa-chevron-down"></i>
      </button>
    </div>
    <div class="collapse show" id="filterCollapse">
      <div class="card-body">
        <form method="GET" id="reportFilterForm" action="<?= h(basename(__FILE__)) ?>"
              class="row g-3 align-items-end" data-now-year="<?= (int)$nowYear ?>">

          <input type="hidden" name="tab" value="<?= h($tab) ?>">
          <input type="hidden" name="vs_limit" value="<?= (int)$vsLimit ?>">
          <input type="hidden" name="snap_page_size" value="<?= (int)$snapPageSize ?>">
          <input type="hidden" name="page_size" value="<?= (int)$perPage ?>">
          <input type="hidden" name="page" id="pageInput" value="<?= (int)$page ?>">
          <input type="hidden" name="snap_view" value="<?= h($snapView) ?>">
          <input type="hidden" name="year_grouping" value="<?= h($yearGrouping) ?>">

          <div class="col-md-3">
            <label class="form-label fw-bold">Program</label>
            <select name="program_id" class="form-control js-auto-submit" id="programSelect">
              <option value="0">All Programs</option>
              <?php foreach ($programs as $p): ?>
                <option value="<?= (int)$p['programID'] ?>" <?= $fltProgram===(int)$p['programID']?'selected':'' ?>>
                  <?= h($p['programName']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-md-2">
            <label class="form-label fw-bold">Year From</label>
            <select name="year_from" class="form-control js-auto-submit" id="yearFrom">
              <?php for ($y=$nowYear; $y>=2000; $y--): ?>
                <option value="<?= $y ?>" <?= $fltYearFrom===$y ? 'selected' : '' ?>><?= $y ?></option>
              <?php endfor; ?>
            </select>
          </div>

          <div class="col-md-2">
            <label class="form-label fw-bold">Year To</label>
            <select name="year_to" class="form-control js-auto-submit" id="yearTo">
              <?php
                $minTo = max(2000, $fltYearFrom);
                for ($y=$nowYear; $y>=$minTo; $y--):
              ?>
                <option value="<?= $y ?>" <?= $fltYearTo===$y ? 'selected' : '' ?>><?= $y ?></option>
              <?php endfor; ?>
            </select>
          </div>

          <div class="col-md-2">
            <label class="form-label fw-bold">Status</label>
            <select name="status" class="form-control js-auto-submit" id="statusSelect">
              <option value="">All</option>
              <option value="Published"   <?= (strcasecmp($fltStatusIn,'Published')===0 || strcasecmp($fltStatusIn,'Publish')===0) ? 'selected' : '' ?>>Published</option>
              <option value="Unpublished" <?= (strcasecmp($fltStatusIn,'Unpublished')===0 || strcasecmp($fltStatusIn,'Unpublish')===0) ? 'selected' : '' ?>>Unpublished</option>
            </select>
          </div>

          <div class="col-md-3 d-flex justify-content-end">
            <a href="<?= h(basename(__FILE__)) ?>" class="btn btn-outline-secondary">Reset</a>
            <button type="submit" class="d-none">Apply</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-between">
      <div class="nav nav-tabs card-header-tabs">
        <a class="nav-item nav-link <?= $tab==='views'?'active':'' ?>"
           href="<?= h(self_url_with(['tab'=>'views','page'=>1])) ?>">
          <i class="fas fa-eye mr-2"></i>Abstract View Statistics
        </a>
        <a class="nav-item nav-link <?= $tab==='overview'?'active':'' ?>"
           href="<?= h(self_url_with(['tab'=>'overview','page'=>1])) ?>">
          <i class="fas fa-chart-pie mr-2"></i>Department Overview
        </a>
        <a class="nav-item nav-link <?= $tab==='inventory'?'active':'' ?>"
           href="<?= h(self_url_with(['tab'=>'inventory','page'=>1])) ?>">
          <i class="fas fa-list-alt mr-2"></i>Research Uploads
        </a>
      </div>
    </div>
  </div>

  <!-- =========================
       TAB CONTENT
       ========================= -->

  <?php if ($tab==='views'): ?>

    <!-- ✅ CARD 1: CHART ONLY (top) -->
    <div class="card shadow mb-4">
      <div class="card-header py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-eye mr-2"></i>Top Viewed Abstracts</h6>

        <form method="GET" class="form-inline m-0">
          <input type="hidden" name="tab" value="<?= h($tab) ?>">
          <input type="hidden" name="program_id" value="<?= (int)$fltProgram ?>">
          <input type="hidden" name="year_from"  value="<?= (int)$fltYearFrom ?>">
          <input type="hidden" name="year_to"    value="<?= (int)$fltYearTo ?>">
          <input type="hidden" name="status"     value="<?= h($fltStatusIn) ?>">
          <input type="hidden" name="snap_view"  value="<?= h($snapView) ?>">
          <input type="hidden" name="year_grouping" value="<?= h($yearGrouping) ?>">
          <input type="hidden" name="snap_page_size" value="<?= (int)$snapPageSize ?>">
          <input type="hidden" name="page_size" value="<?= (int)$perPage ?>">
          <input type="hidden" name="page" value="1">

          <span class="text-muted small mr-2">Top <?= (int)$vsLimit ?></span>
          <select name="vs_limit" class="form-control form-control-sm" onchange="this.form.submit()">
            <?php foreach ($vsAllowed as $opt): ?>
              <option value="<?= $opt ?>" <?= $vsLimit===$opt?'selected':'' ?>><?= $opt ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <div class="card-body">
        <?php if (!$hasViews): ?>
          <div class="alert alert-light border mb-0">
            <i class="fas fa-info-circle text-primary mr-2"></i>
            Create <b>tbl_abstractViews</b> (or <b>tbl_abstractviews</b>) to enable this section.
          </div>
        <?php else: ?>
          <div class="small text-muted mb-2">
            <?= h($programLabel) ?> • <?= (int)$fltYearFrom ?>-<?= (int)$fltYearTo ?>
          </div>
          <div class="chart-wrap-lg">
            <canvas id="viewsBarChart"></canvas>
          </div>
          <div class="small text-muted mt-2">
            Titles are auto-wrapped + truncated to avoid overlap.
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- ✅ CARD 2: TABLE ONLY (bottom) -->
    <div class="card shadow mb-4">
      <div class="card-header py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-table mr-2"></i>Top Viewed Abstracts (Table)</h6>
        <div class="small text-muted"><?= h($fltDateFrom) ?> to <?= h($fltDateTo) ?></div>
      </div>

      <div class="card-body">
        <?php if (!$hasViews): ?>
          <div class="text-muted">No view table available.</div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-bordered table-sm mb-0">
              <thead class="thead-light">
                <tr><th>Title</th><th class="text-center" style="width:18%">Views</th></tr>
              </thead>
              <tbody>
                <?php if ($topViews): foreach ($topViews as $r): ?>
                  <tr>
                    <td><?= h($r['researchTitle']) ?></td>
                    <td class="text-center font-weight-bold"><?= (int)$r['views'] ?></td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td colspan="2" class="text-center text-muted">No views for the selected date range.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
          <div class="small text-muted mt-2">
            Table uses your Program/Status filters + view-date window.
          </div>
        <?php endif; ?>
      </div>
    </div>

  <?php elseif ($tab==='overview'): ?>
    <div class="card shadow mb-4">
      <div class="card-header py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary">
          Department Overview
          <span class="text-muted small">- <?= h($headerModeLabel) ?></span>
        </h6>

        <form method="GET" class="form-inline m-0">
          <input type="hidden" name="tab" value="<?= h($tab) ?>">
          <input type="hidden" name="program_id" value="<?= (int)$fltProgram ?>">
          <input type="hidden" name="year_from"  value="<?= (int)$fltYearFrom ?>">
          <input type="hidden" name="year_to"    value="<?= (int)$fltYearTo ?>">
          <input type="hidden" name="status"     value="<?= h($fltStatusIn) ?>">
          <input type="hidden" name="vs_limit"   value="<?= (int)$vsLimit ?>">
          <input type="hidden" name="page_size" value="<?= (int)$perPage ?>">
          <input type="hidden" name="page" value="1">

          <?php if ($snapView === 'detailed'): ?>
            <label class="mr-2 mb-0">Year Display</label>
            <select name="year_grouping" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
              <option value="individual" <?= $yearGrouping==='individual'?'selected':'' ?>>Individual Years</option>
              <option value="ranges" <?= $yearGrouping==='ranges'?'selected':'' ?>>3-Year Ranges</option>
              <option value="all_archived" <?= $yearGrouping==='all_archived'?'selected':'' ?>>Group Archived</option>
            </select>
          <?php endif; ?>

          <label class="mr-2 mb-0">View</label>
          <select name="snap_view" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
            <option value="compact"  <?= $snapView==='compact' ? 'selected' : '' ?>>Compact</option>
            <option value="detailed" <?= $snapView==='detailed'? 'selected' : '' ?>>Detailed</option>
          </select>

          <label class="mr-2 mb-0">Rows</label>
          <select name="snap_page_size" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
            <?php foreach ($snapAllowed as $opt): ?>
              <option value="<?= $opt ?>" <?= $snapPageSize===$opt?'selected':'' ?>><?= $opt ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <div class="card-body">
        <div class="row">
          <div class="col-lg-4 mb-3">
            <div class="chart-card">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="font-weight-bold text-primary">Published vs Unpublished</div>
                <div class="small text-muted"><?= h($programLabel) ?> • <?= (int)$fltYearFrom ?>-<?= (int)$fltYearTo ?></div>
              </div>
              <div class="chart-wrap-sm">
                <canvas id="overviewPieChart"></canvas>
              </div>
              <div class="small text-muted mt-2">
                Pie ignores the Status dropdown so it stays meaningful.
              </div>
            </div>
          </div>

          <div class="col-lg-8 mb-3">
            <div class="chart-card">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="font-weight-bold text-primary">Totals by Program</div>
                <div class="small text-muted"><?= (int)$fltYearFrom ?>-<?= (int)$fltYearTo ?></div>
              </div>
              <div class="chart-wrap-sm">
                <canvas id="programBarChart"></canvas>
              </div>
              <div class="small text-muted mt-2">
                Program names are wrapped + truncated.
              </div>
            </div>
          </div>
        </div>

        <div class="table-responsive mt-2">
          <?php if ($snapView==='compact'): ?>
            <table class="table table-bordered table-sm" id="snapshotTable">
              <thead class="thead-light">
                <tr>
                  <th>Program</th>
                  <th class="text-center" style="width:15%">Published</th>
                  <th class="text-center" style="width:15%">Unpublished</th>
                  <th class="text-center" style="width:15%">Total</th>
                </tr>
              </thead>
              <tbody>
                <?php if ($snapRowsDisplay): foreach ($snapRowsDisplay as $r): ?>
                  <tr>
                    <td><?= h($r['programName']) ?></td>
                    <td class="text-center"><?= (int)$r['published'] ?></td>
                    <td class="text-center"><?= (int)$r['unpublished'] ?></td>
                    <td class="text-center font-weight-bold"><?= (int)$r['total'] ?></td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td colspan="4" class="text-center text-muted">No data available.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          <?php else: ?>
            <table class="table table-bordered table-sm" id="snapshotTable">
              <thead class="thead-light">
                <tr>
                  <th>Program</th>
                  <th class="text-center">Year / Period</th>
                  <th class="text-center">Published</th>
                  <th class="text-center">Unpublished</th>
                  <th class="text-center">Total</th>
                </tr>
              </thead>
              <tbody>
                <?php if ($snapRowsDisplay): foreach ($snapRowsDisplay as $r):
                  $tot = ((int)$r['Published']) + ((int)$r['Unpublished']);
                ?>
                  <tr>
                    <td><?= h($r['program']) ?></td>
                    <td class="text-center"><?= h($r['yearLabel']) ?></td>
                    <td class="text-center"><?= (int)$r['Published'] ?></td>
                    <td class="text-center"><?= (int)$r['Unpublished'] ?></td>
                    <td class="text-center font-weight-bold"><?= (int)$tot ?></td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td colspan="5" class="text-center text-muted">No data available.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>

        <?php
          $totalRows = ($snapView==='compact') ? count($snapCompact) : (isset($list) ? count($list) : 0);
          if ($totalRows > $snapPageSize):
        ?>
          <div class="small text-muted">Showing first <?= (int)$snapPageSize ?> rows of <?= (int)$totalRows ?>.</div>
        <?php endif; ?>
      </div>
    </div>

  <?php else: ?>
    <!-- Inventory + donut -->
    <div class="card shadow mb-4">
      <div class="card-header py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-list-alt mr-2"></i>Research Uploads</h6>
        <div class="d-flex align-items-center">
          <span class="mr-3 text-primary fw-bold">
            Page <?= (int)$page ?> of <?= (int)$invTotalPages ?> • Showing <?= (int)$perPage ?>/page • Total <?= number_format($invTotal) ?>
          </span>
          <form method="GET" class="form-inline">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <input type="hidden" name="program_id" value="<?= (int)$fltProgram ?>">
            <input type="hidden" name="year_from"  value="<?= (int)$fltYearFrom ?>">
            <input type="hidden" name="year_to"    value="<?= (int)$fltYearTo ?>">
            <input type="hidden" name="status"     value="<?= h($fltStatusIn) ?>">
            <input type="hidden" name="vs_limit"   value="<?= (int)$vsLimit ?>">
            <input type="hidden" name="snap_page_size" value="<?= (int)$snapPageSize ?>">
            <input type="hidden" name="snap_view"  value="<?= h($snapView) ?>">
            <input type="hidden" name="year_grouping" value="<?= h($yearGrouping) ?>">
            <input type="hidden" name="page"       value="1">

            <label class="mr-2 mb-0">Page size</label>
            <select name="page_size" class="form-control form-control-sm" onchange="this.form.submit()">
              <?php foreach ($allowedPageSizes as $opt): ?>
                <option value="<?= $opt ?>" <?= $perPage===$opt?'selected':'' ?>><?= $opt ?></option>
              <?php endforeach; ?>
            </select>
          </form>
        </div>
      </div>

      <div class="card-body">
        <div class="row">
          <div class="col-lg-4 mb-3">
            <div class="chart-card">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="font-weight-bold text-primary">Status Breakdown</div>
                <div class="small text-muted">Filtered</div>
              </div>

              <?php if ($invStatusTotal <= 0): ?>
                <div class="text-muted small">No records found for your current filters.</div>
              <?php else: ?>
                <div class="chart-wrap-sm">
                  <canvas id="invStatusDonut"></canvas>
                </div>

                <div class="d-flex justify-content-between mt-2 small">
                  <span class="text-success font-weight-bold">Published: <?= number_format($invPublishedCount) ?></span>
                  <span class="text-warning font-weight-bold">Unpublished: <?= number_format($invUnpublishedCount) ?></span>
                </div>

                <div class="small text-muted mt-2">
                  Program: <b><?= h($programLabel) ?></b><br>
                  Years: <b><?= (int)$fltYearFrom ?></b> to <b><?= (int)$fltYearTo ?></b><br>
                  <?php if ($fltStatusIn !== ''): ?>
                    <span class="badge badge-light border">
                      Note: Status filter is <b><?= h($fltStatusIn) ?></b> - donut still shows BOTH statuses.
                    </span>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <div class="col-lg-8 mb-3">
            <div class="chart-card">
              <div class="font-weight-bold text-dark mb-2">
                <i class="fas fa-info-circle text-primary mr-1"></i>Upload Notes
              </div>
              <ul class="small text-muted mb-0">
                <li>Upload table follows your full filters (including Status).</li>
<li>Donut stays useful by ignoring Status, but uses Program + Year range.</li>
              </ul>
            </div>
          </div>
        </div>

        <hr class="my-3">

        <div class="table-responsive">
          <table class="table table-bordered table-hover" id="inventoryTable">
            <thead class="thead-light">
              <tr>
                <th>Title</th>
                <th>Authors</th>
                <th>Program</th>
                <th class="text-center">Year</th>
                <th>Adviser</th>
                <th class="text-center">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($inventory): foreach ($inventory as $r): ?>
                <tr>
                  <td><?= h($r['researchTitle']) ?></td>
                  <?php
                    $fullAuthors = (string)($r['authors'] ?? '');
                    $authorsShort = authors_et_al($fullAuthors);
                  ?>
                  <td><span title="<?= h($fullAuthors) ?>"><?= h($authorsShort) ?></span></td>
                  <td><?= h($r['programName']) ?></td>
                  <td class="text-center"><?= (int)$r['researchYear'] ?></td>
                  <td><?= h($r['adviserName']) ?></td>
                  <td class="text-center">
                    <?php $statusDisplay = (strcasecmp($r['researchStatus'],'Publish')===0) ? 'Published' : 'Unpublished'; ?>
                    <span class="fw-bold <?= ($statusDisplay==='Published'?'text-success':'text-warning') ?>"><?= $statusDisplay ?></span>
                  </td>
                </tr>
              <?php endforeach; else: ?>
                <tr><td colspan="6" class="text-center text-muted">No research entries found.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php
          $qs = $_GET;
          $qs['tab'] = $tab;
          $qs['page_size'] = $perPage;

          $qs['page'] = max(1, $page - 1);
          $prevUrl = basename(__FILE__) . '?' . http_build_query($qs);

          $qs['page'] = min($invTotalPages, $page + 1);
          $nextUrl = basename(__FILE__) . '?' . http_build_query($qs);
        ?>
        <nav class="mt-3">
          <ul class="pagination justify-content-end mb-0">
            <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="<?= $page<=1 ? '#' : h($prevUrl) ?>">Prev</a></li>
            <li class="page-item disabled"><span class="page-link">Page <?= (int)$page ?> of <?= (int)$invTotalPages ?></span></li>
            <li class="page-item <?= $page>=$invTotalPages?'disabled':'' ?>"><a class="page-link" href="<?= $page>= $invTotalPages ? '#' : h($nextUrl) ?>">Next</a></li>
          </ul>
        </nav>
      </div>
    </div>
  <?php endif; ?>

</div>
</div>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- Chart.js (SB Admin 2 path). If scripts.php already loads it, this is still okay. -->
<script src="vendor/chart.js/Chart.min.js"></script>

<!-- ✅ Payload + external JS -->
<script>
  window.CoorReports = <?= json_encode($coorReportsPayload, JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= $base_url ?>js/pages/coor-generate_reports.js"></script>
<script src="<?= $base_url ?? '' ?>js/pages/report-autorefresh.js"></script>
