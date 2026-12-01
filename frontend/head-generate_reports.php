<?php
// head-generate_report.php - Research Head Analytics UI (cross-department)
// ✅ Tabs + live filters
// ✅ Charts in ALL tabs (same style as Coordinator):
//   - Views tab: Bar chart (Top Viewed Abstracts) in its OWN card + table in a SEPARATE card BELOW
//   - Overview tab: Pie chart (Published vs Unpublished) + Bar chart (Totals by Program) + table

//   - Inventory tab: Donut chart (Published vs Unpublished) + table + pagination

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

$role     = $_SESSION['role']     ?? '';
$username = $_SESSION['username'] ?? '';
if (!$username || $role !== 'Research Head') { header('Location: login.php'); exit(); }

/* ---------- Helpers ---------- */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if (!function_exists('authors_et_al')) {
  function authors_et_al(string $authors): string {
    $authors = trim(preg_replace('/\s+/', ' ', $authors));
    if ($authors === '') return '';
    $authors = preg_replace('/\bet\.?\s*al\.?\b/i', '', $authors);
    $authors = trim(preg_replace('/\s+/', ' ', $authors));
    if ($authors === '') return '';
    $parts = array_values(array_filter(array_map('trim', explode(',', $authors)), fn($s) => $s !== ''));
    $first = trim($parts[0] ?? $authors);
    return ($first !== '') ? ($first . ' et al.') : '';
  }
}

function table_exists(mysqli $conn, string $table): bool {
  $like = $conn->real_escape_string($table);
  $res  = $conn->query("SHOW TABLES LIKE '{$like}'");
  return $res && $res->num_rows > 0;
}
function bind_params_ref(mysqli_stmt $stmt, string $types, array &$params): void {
  $refs = [];
  foreach ($params as $k => &$v) { $refs[$k] = &$v; }
  array_unshift($refs, $types);
  call_user_func_array([$stmt, 'bind_param'], $refs);
}
function fetch_departments(mysqli $conn): array {
  $sql  = "SELECT departmentID, departmentName FROM tbl_departments ORDER BY departmentName ASC";
  $rows = [];
  if ($res = $conn->query($sql)) {
    $rows = $res->fetch_all(MYSQLI_ASSOC);
    $res->close();
  }
  return $rows ?: [];
}
function fetch_programs_by_dept(mysqli $conn, int $deptId): array {
  if (!$deptId) return [];
  $ps = $conn->prepare("SELECT programID, programName FROM tbl_programs WHERE departmentID=? ORDER BY programName ASC");
  $ps->bind_param('i', $deptId);
  $ps->execute();
  $rows = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
  $ps->close();
  return $rows ?: [];
}
function fetch_program_name(mysqli $conn, int $programId): string {
  if (!$programId) return '';
  $ps = $conn->prepare("SELECT programName FROM tbl_programs WHERE programID=? LIMIT 1");
  $ps->bind_param('i', $programId);
  $ps->execute();
  $name = '';
  if ($r = $ps->get_result()->fetch_assoc()) $name = (string)$r['programName'];
  $ps->close();
  return $name;
}
/* keep URLs like activity logs (preserve filters) */
function self_url_with(array $overrides = []): string {
  $qs = array_merge($_GET, $overrides);
  unset($qs['apply_filters']);
  return basename(__FILE__) . '?' . http_build_query($qs);
}

/* ---------- Filters ---------- */
$departments = fetch_departments($conn);

$nowYear    = (int)date('Y');
$cutoffYear = $nowYear - 5;

/* Default window is LAST 5 YEARS */
$defaultYearFrom = max(2000, $nowYear - 4);

$fltDept     = (int)($_GET['department_id'] ?? 0);
$fltProgram  = (int)($_GET['program_id']    ?? 0);
$fltYearFrom = (int)($_GET['year_from']     ?? $defaultYearFrom);
$fltYearTo   = (int)($_GET['year_to']       ?? $nowYear);

if ($fltYearFrom < 2000) $fltYearFrom = 2000;
if ($fltYearTo   < $fltYearFrom) $fltYearTo = $fltYearFrom;

$fltStatusIn = trim($_GET['status'] ?? '');
$fltStatus   = '';
if (strcasecmp($fltStatusIn,'Published')===0 || strcasecmp($fltStatusIn,'Publish')===0)      $fltStatus = 'Publish';
if (strcasecmp($fltStatusIn,'Unpublished')===0 || strcasecmp($fltStatusIn,'Unpublish')===0) $fltStatus = 'Unpublish';

$programs = fetch_programs_by_dept($conn, $fltDept);

/* Tab state persistence */
$pageName = basename(__FILE__);
$tab = $_GET['tab'] ?? session_tab_get($pageName, 'views');
if (isset($_GET['tab'])) {
  session_tab_set($pageName, $tab);
}
$allowedTabs = ['views','overview','inventory'];
if (!in_array($tab, $allowedTabs, true)) $tab = 'views';

/* Map Year range -> absolute date range for view analytics */
$fltDateFrom = sprintf('%d-01-01', max(2000, $fltYearFrom));
$fltDateTo   = sprintf('%d-12-31', max($fltYearFrom, $fltYearTo));

/* ---------- Page-size controls ---------- */
$vsAllowed        = [15, 30, 45];
$snapAllowed      = [10, 20, 50];
$allowedPageSizes = [25, 50, 75];

$vsLimit = (int)($_GET['vs_limit'] ?? 15);
if (!in_array($vsLimit, $vsAllowed, true)) $vsLimit = 15;

$snapPageSize = (int)($_GET['snap_page_size'] ?? 20);
if (!in_array($snapPageSize, $snapAllowed, true)) $snapPageSize = 20;

/* Inventory paging */
$perPage = (int)($_GET['page_size'] ?? 50);
if (!in_array($perPage, $allowedPageSizes, true)) $perPage = 50;
$page   = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

/* ---------- WHERE builders ---------- */
/* Base filters (NO status) for status charts so they stay meaningful */
$whereBase  = ["1=1"];
$typesBase  = "";
$paramsBase = [];

if ($fltDept)    { $whereBase[] = "r.departmentID = ?";  $typesBase.="i"; $paramsBase[]=$fltDept; }
if ($fltProgram) { $whereBase[] = "r.programID = ?";     $typesBase.="i"; $paramsBase[]=$fltProgram; }
/* always include year window */
$whereBase[] = "r.researchYear >= ?"; $typesBase.="i"; $paramsBase[]=$fltYearFrom;
$whereBase[] = "r.researchYear <= ?"; $typesBase.="i"; $paramsBase[]=$fltYearTo;

$whereBaseSql = implode(' AND ', $whereBase);

/* Full filters (includes status) for tables */
$where  = $whereBase;
$types  = $typesBase;
$params = $paramsBase;

if ($fltStatus) { $where[] = "r.researchStatus = ?"; $types.="s"; $params[]=$fltStatus; }
$whereSql = implode(' AND ', $where);

/* ---------- Labels for UI ---------- */
$deptLabel = 'All Departments';
if ($fltDept) {
  foreach ($departments as $d) {
    if ((int)$d['departmentID'] === $fltDept) { $deptLabel = (string)$d['departmentName']; break; }
  }
}
$programLabel = 'All Programs';
if ($fltProgram) {
  $found = false;
  foreach ($programs as $p) {
    if ((int)$p['programID'] === $fltProgram) { $programLabel = (string)$p['programName']; $found = true; break; }
  }
  if (!$found) {
    $tmp = fetch_program_name($conn, $fltProgram);
    if ($tmp !== '') $programLabel = $tmp;
  }
}

/* ---------- DATA + CHART DATA ---------- */

/* Views table name (robust for casing) */
$viewsTable = '';
if (table_exists($conn, 'tbl_abstractviews'))  $viewsTable = 'tbl_abstractviews';
if (!$viewsTable && table_exists($conn, 'tbl_abstractViews')) $viewsTable = 'tbl_abstractViews';
$hasViews = ($viewsTable !== '');

/* 1) Views: Top N (chart + table) - uses FULL filters + date window */
$topViews = [];
if ($hasViews) {
  $sql = "
    SELECT r.researchTitle, r.view_count AS views
    FROM tbl_research r
    WHERE $whereSql
      AND r.view_count > 0
    ORDER BY r.view_count DESC, r.researchTitle ASC
    LIMIT ?
  ";

  $t    = $types . 'i';
  $bind = array_merge($params, [$vsLimit]);

  $stmt = $conn->prepare($sql);
  bind_params_ref($stmt, $t, $bind);
  $stmt->execute();
  $topViews = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();
}

/* Views chart payload */
$viewsLabels = [];
$viewsData   = [];
foreach ($topViews as $r) {
  $viewsLabels[] = (string)$r['researchTitle'];
  $viewsData[]   = (int)$r['views'];
}

/* 2) Overview charts (Published vs Unpublished) - ignores Status dropdown */
$overviewStatus = ['published'=>0,'unpublished'=>0,'total'=>0];
$ovStatusSql = "
  SELECT
    COALESCE(SUM(CASE WHEN r.researchStatus='Publish'   THEN 1 ELSE 0 END),0) AS published,
    COALESCE(SUM(CASE WHEN r.researchStatus='Unpublish' THEN 1 ELSE 0 END),0) AS unpublished,
    COUNT(*) AS total
  FROM tbl_research r
  WHERE $whereBaseSql
";
$ovStmt = $conn->prepare($ovStatusSql);
$paramsBaseCopy1 = $paramsBase;
bind_params_ref($ovStmt, $typesBase, $paramsBaseCopy1);
$ovStmt->execute();
$overviewStatus = $ovStmt->get_result()->fetch_assoc() ?: $overviewStatus;
$ovStmt->close();

$ovPublished   = (int)($overviewStatus['published'] ?? 0);
$ovUnpublished = (int)($overviewStatus['unpublished'] ?? 0);
$ovTotal       = (int)($overviewStatus['total'] ?? 0);

/* 3) Overview program totals bar (ignores Status dropdown) */
$programTotals = [];
$progSql = "
  SELECT p.programName, COUNT(*) AS total
  FROM tbl_research r
  JOIN tbl_programs p ON p.programID = r.programID
  WHERE $whereBaseSql
  GROUP BY p.programName
  ORDER BY total DESC, p.programName ASC
";
$progStmt = $conn->prepare($progSql);
$paramsBaseCopy2 = $paramsBase;
bind_params_ref($progStmt, $typesBase, $paramsBaseCopy2);
$progStmt->execute();
$programTotals = $progStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$progStmt->close();

$progLabels = [];
$progData   = [];
foreach ($programTotals as $r) {
  $progLabels[] = (string)$r['programName'];
  $progData[]   = (int)$r['total'];
}

/* 4) Overview table - ALWAYS Compact Program Totals (follows FULL filters) */
$snapCompact = [];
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
  ORDER BY total DESC, p.programName ASC
";
$snapCompactStmt = $conn->prepare($snapCompactSql);
bind_params_ref($snapCompactStmt, $types, $params);
$snapCompactStmt->execute();
$snapCompact = $snapCompactStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$snapCompactStmt->close();

$snapRowsDisplay = array_slice($snapCompact, 0, $snapPageSize);
$headerModeLabel = 'Program Totals (Compact)';

/* 5) (Removed) Recent additions — it repeated the Research Uploads
      list, which already shows the newest uploads first. */

$minYearDB = 2000;
$trendEndYear = max(2000, (int)$fltYearTo);

/* 7) Inventory count + page (follows FULL filters) */
$invCountSql  = "SELECT COUNT(*) AS total FROM tbl_research r WHERE $whereSql";
$invCountStmt = $conn->prepare($invCountSql);
bind_params_ref($invCountStmt, $types, $params);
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
  LIMIT ?, ?
";
$invStmt   = $conn->prepare($invSql);
$typesInv  = $types . 'ii';
$paramsInv = array_merge($params, [$offset, $perPage]);
bind_params_ref($invStmt, $typesInv, $paramsInv);
$invStmt->execute();
$inventory = $invStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$invStmt->close();

/* 8) Inventory donut (Published vs Unpublished) - ignores Status dropdown, uses year window */
$invStatus = ['published'=>0,'unpublished'=>0,'total'=>0];
$invStatusSql = "
  SELECT
    COALESCE(SUM(CASE WHEN r.researchStatus='Publish'   THEN 1 ELSE 0 END),0) AS published,
    COALESCE(SUM(CASE WHEN r.researchStatus='Unpublish' THEN 1 ELSE 0 END),0) AS unpublished,
    COUNT(*) AS total
  FROM tbl_research r
  WHERE $whereBaseSql
";
$invStatusStmt = $conn->prepare($invStatusSql);
$paramsBaseCopy3 = $paramsBase;
bind_params_ref($invStatusStmt, $typesBase, $paramsBaseCopy3);
$invStatusStmt->execute();
$invStatus = $invStatusStmt->get_result()->fetch_assoc() ?: $invStatus;
$invStatusStmt->close();

$invPublishedCount   = (int)($invStatus['published'] ?? 0);
$invUnpublishedCount = (int)($invStatus['unpublished'] ?? 0);
$invStatusTotal      = (int)($invStatus['total'] ?? 0);

/* ---------- PDF URL (mirrors filters) ---------- */
$qs = [
  'date_from'     => $fltDateFrom,
  'date_to'       => $fltDateTo,
  'department_id' => $fltDept,
  'program_id'    => $fltProgram,
];
$pdfUrl = 'head-generate_report_pdf.php?' . http_build_query($qs);

/* ---------- UI includes ---------- */
$page_title = 'Research Head | Institutional Analytics';
$extra_css[] = 'css/pages/head-generate_report.css';

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>
<style>
  #inventoryTable { table-layout: auto !important; width: 100% !important; }
  #inventoryTable th, #inventoryTable td { width: auto !important; }
  #inventoryTable td:nth-child(1) { white-space: normal; }
  #inventoryTable td:nth-child(2) { white-space: nowrap; }

  .chart-wrap-sm { position: relative; height: 220px; }
  .chart-wrap-md { position: relative; height: 280px; }
  .chart-wrap-lg { position: relative; height: 360px; } /* little taller for multi-line labels */
</style>

<div id="mainContentScroll">
  <div class="container-fluid">

    <div class="d-flex justify-content-between align-items-center mb-4">
      <div class="mb-0">
        <h1 class="h3 font-weight-bold text-dark">
          <i class="fas fa-chart-line mr-2 text-primary"></i>Generate Report
        </h1>
        <p class="text-muted mb-0">Cross-department insights and exports.</p>
      </div>
      <div class="text-right">
        <a class="btn btn-danger" href="<?= h($pdfUrl) ?>" target="_blank">
          <i class="fas fa-file-pdf mr-1"></i> Generate PDF
        </a>
      </div>
    </div>

    <!-- Filters -->
    <div class="card shadow mb-3">
      <div class="card-header py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary">
          <i class="fas fa-filter mr-2"></i>Filter Reports
        </h6>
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

            <div class="col-md-3">
              <label class="form-label fw-bold">Department</label>
              <select name="department_id" id="departmentSelect" class="form-control js-auto-submit"
                      onchange="var p=document.getElementById('programSelect'); if(p) p.value='0'; var pg=document.getElementById('pageInput'); if(pg) pg.value='1'; this.form.submit();">
                <option value="0">All Departments</option>
                <?php foreach ($departments as $d): ?>
                  <option value="<?= (int)$d['departmentID'] ?>" <?= $fltDept===(int)$d['departmentID']?'selected':'' ?>>
                    <?= h($d['departmentName']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-3">
              <label class="form-label fw-bold">Program</label>
              <select name="program_id" id="programSelect" class="form-control js-auto-submit"
                      onchange="var pg=document.getElementById('pageInput'); if(pg) pg.value='1'; this.form.submit();">
                <option value="0">
                  <?= $fltDept ? 'All Programs in Department' : 'Select a Department first' ?>
                </option>
                <?php if ($fltDept): foreach ($programs as $p): ?>
                  <option value="<?= (int)$p['programID'] ?>" <?= $fltProgram===(int)$p['programID']?'selected':'' ?>>
                    <?= h($p['programName']) ?>
                  </option>
                <?php endforeach; endif; ?>
              </select>
            </div>

            <div class="col-md-2">
              <label class="form-label fw-bold">Year From</label>
              <select name="year_from" class="form-control js-auto-submit" id="yearFrom">
                <?php for ($y=$nowYear; $y>=2000; $y--): ?>
                  <option value="<?= (int)$y ?>" <?= $fltYearFrom===$y ? 'selected' : '' ?>><?= (int)$y ?></option>
                <?php endfor; ?>
              </select>
            </div>

            <div class="col-md-2">
              <label class="form-label fw-bold">Year To</label>
              <select name="year_to" class="form-control js-auto-submit" id="yearTo">
                <?php for ($y=$nowYear; $y>=2000; $y--): ?>
                  <option value="<?= (int)$y ?>" <?= $fltYearTo===$y ? 'selected' : '' ?>><?= (int)$y ?></option>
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

            <div class="col-md-12 d-flex justify-content-end mt-2">
              <a href="<?= h(basename(__FILE__)) ?>" class="btn btn-outline-secondary">Reset</a>
              <button type="submit" class="d-none">Apply</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Tabs -->
    <div class="card mb-3">
      <div class="card-header d-flex align-items-center justify-content-between">
        <div class="nav nav-tabs card-header-tabs">
          <a class="nav-item nav-link <?= $tab==='views'?'active':'' ?>"
             href="<?= h(self_url_with(['tab'=>'views','page'=>1])) ?>">
            <i class="fas fa-eye mr-2"></i>Abstract View Statistics
          </a>
          <a class="nav-item nav-link <?= $tab==='overview'?'active':'' ?>"
             href="<?= h(self_url_with(['tab'=>'overview','page'=>1])) ?>">
            <i class="fas fa-chart-pie mr-2"></i>Research Overview
          </a>
          <a class="nav-item nav-link <?= $tab==='inventory'?'active':'' ?>"
             href="<?= h(self_url_with(['tab'=>'inventory','page'=>1])) ?>">
            <i class="fas fa-list-alt mr-2"></i>Research Uploads
          </a>
        </div>
      </div>
    </div>

    <!-- ========================= TAB CONTENT ========================= -->

    <?php if ($tab==='views'): ?>

      <!-- ✅ CARD 1: CHART ONLY -->
      <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
          <h6 class="m-0 font-weight-bold text-primary">
            <i class="fas fa-eye mr-2"></i>Top Viewed Abstracts
          </h6>

          <form method="GET" class="form-inline m-0">
            <input type="hidden" name="tab"            value="<?= h($tab) ?>">
            <input type="hidden" name="department_id"  value="<?= (int)$fltDept ?>">
            <input type="hidden" name="program_id"     value="<?= (int)$fltProgram ?>">
            <input type="hidden" name="year_from"      value="<?= (int)$fltYearFrom ?>">
            <input type="hidden" name="year_to"        value="<?= (int)$fltYearTo ?>">
            <input type="hidden" name="status"         value="<?= h($fltStatusIn) ?>">

            <input type="hidden" name="snap_page_size"   value="<?= (int)$snapPageSize ?>">
            <input type="hidden" name="page_size"        value="<?= (int)$perPage ?>">
            <input type="hidden" name="page"             value="1">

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
              <?= h($deptLabel) ?> • <?= h($programLabel) ?> • <?= (int)$fltYearFrom ?>-<?= (int)$fltYearTo ?>
            </div>
            <div class="chart-wrap-lg">
              <canvas id="viewsBarChart"></canvas>
            </div>
            <div class="small text-muted mt-2">
              Labels are auto-wrapped + truncated so they don’t overlap.
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- ✅ CARD 2: TABLE ONLY -->
      <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
          <h6 class="m-0 font-weight-bold text-primary">
            <i class="fas fa-table mr-2"></i>Top Viewed Abstracts (Table)
          </h6>
          <div class="small text-muted">
            <?= h($fltDateFrom) ?> to <?= h($fltDateTo) ?>
          </div>
        </div>

        <div class="card-body">
          <?php if (!$hasViews): ?>
            <div class="text-muted">No view table available.</div>
          <?php else: ?>
            <div class="table-responsive">
              <table class="table table-bordered table-sm mb-0">
                <thead class="thead-light">
                  <tr>
                    <th>Title</th>
                    <th class="text-center" style="width:18%">Views</th>
                  </tr>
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
              Chart and table use your Department/Program/Status filters + view-date window.
            </div>
          <?php endif; ?>
        </div>
      </div>

    <?php elseif ($tab==='overview'): ?>
      <!-- (UNCHANGED) -->
      <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
          <h6 class="m-0 font-weight-bold text-primary">
            Research Overview <span class="text-muted small">- <?= h($headerModeLabel) ?></span>
          </h6>

          <form method="GET" class="form-inline m-0">
            <input type="hidden" name="tab"            value="<?= h($tab) ?>">
            <input type="hidden" name="department_id"  value="<?= (int)$fltDept ?>">
            <input type="hidden" name="program_id"     value="<?= (int)$fltProgram ?>">
            <input type="hidden" name="year_from"      value="<?= (int)$fltYearFrom ?>">
            <input type="hidden" name="year_to"        value="<?= (int)$fltYearTo ?>">
            <input type="hidden" name="status"         value="<?= h($fltStatusIn) ?>">

            <input type="hidden" name="vs_limit"         value="<?= (int)$vsLimit ?>">
            <input type="hidden" name="page_size"        value="<?= (int)$perPage ?>">
            <input type="hidden" name="page"             value="1">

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
              <div class="border rounded p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-2">
                  <div class="font-weight-bold text-primary">Published vs Unpublished</div>
                  <div class="small text-muted"><?= h($deptLabel) ?> • <?= h($programLabel) ?> • <?= (int)$fltYearFrom ?>-<?= (int)$fltYearTo ?></div>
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
              <div class="border rounded p-3 h-100">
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
            <table class="table table-bordered table-sm">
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
          </div>

          <?php if (count($snapCompact) > $snapPageSize): ?>
            <div class="small text-muted">
              Showing first <?= (int)$snapPageSize ?> rows of <?= (int)count($snapCompact) ?>.
            </div>
          <?php endif; ?>

          <?php if ($fltStatusIn !== ''): ?>
            <div class="mt-2 small">
              <span class="badge badge-light border">
                Note: Status filter is <b><?= h($fltStatusIn) ?></b> - charts still show BOTH statuses.
              </span>
            </div>
          <?php endif; ?>
        </div>
      </div>

    <?php else: ?>
      <!-- (UNCHANGED inventory tab) -->
      <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
          <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-list-alt mr-2"></i>Research Uploads</h6>

          <div class="d-flex align-items-center">
            <span class="mr-3 text-primary fw-bold">
              Page <?= (int)$page ?> of <?= (int)$invTotalPages ?>
              • Showing <?= (int)$perPage ?>/page
              • Total <?= number_format($invTotal) ?>
            </span>

            <form method="GET" class="form-inline">
              <input type="hidden" name="tab"            value="<?= h($tab) ?>">
              <input type="hidden" name="department_id"  value="<?= (int)$fltDept ?>">
              <input type="hidden" name="program_id"     value="<?= (int)$fltProgram ?>">
              <input type="hidden" name="year_from"      value="<?= (int)$fltYearFrom ?>">
              <input type="hidden" name="year_to"        value="<?= (int)$fltYearTo ?>">
              <input type="hidden" name="status"         value="<?= h($fltStatusIn) ?>">
              <input type="hidden" name="page"           value="1">

              <input type="hidden" name="vs_limit"         value="<?= (int)$vsLimit ?>">
              <input type="hidden" name="snap_page_size"   value="<?= (int)$snapPageSize ?>">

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
              <div class="border rounded p-3 h-100">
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
                    Dept: <b><?= h($deptLabel) ?></b><br>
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
              <div class="border rounded p-3 h-100">
                <div class="font-weight-bold text-dark mb-2">
                  <i class="fas fa-info-circle text-primary mr-1"></i>Research Uploads
                </div>
                <ul class="small text-muted mb-0">
                  <li>Research Uploads table follows your full filters (including Status).</li>
<li>Donut stays useful by ignoring Status, but uses Dept/Program + Year range.</li>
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
                  <th class="text-center">Uploaded</th>
                </tr>
              </thead>
              <tbody>
                <?php if ($inventory): foreach ($inventory as $r): ?>
                  <?php
                    $fullAuthors  = (string)($r['authors'] ?? '');
                    $authorsShort = authors_et_al($fullAuthors);
                  ?>
                  <tr>
                    <td><?= h($r['researchTitle']) ?></td>
                    <td><span title="<?= h($fullAuthors) ?>"><?= h($authorsShort) ?></span></td>
                    <td><?= h($r['programName']) ?></td>
                    <td class="text-center"><?= (int)$r['researchYear'] ?></td>
                    <td><?= h($r['adviserName']) ?></td>
                    <td class="text-center">
                      <?php $statusDisplay = (strcasecmp($r['researchStatus'],'Publish')===0) ? 'Published' : 'Unpublished'; ?>
                      <span class="fw-bold <?= ($statusDisplay==='Published'?'text-success':'text-warning') ?>">
                        <?= $statusDisplay ?>
                      </span>
                    </td>
                    <td class="text-center"><?= h(date('Y-m-d', strtotime($r['researchCreatedAt']))) ?></td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td colspan="7" class="text-center text-muted">No research entries found.</td></tr>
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
              <li class="page-item <?= $page<=1?'disabled':'' ?>">
                <a class="page-link" href="<?= $page<=1 ? '#' : h($prevUrl) ?>">Prev</a>
              </li>
              <li class="page-item disabled">
                <span class="page-link">Page <?= (int)$page ?> of <?= (int)$invTotalPages ?></span>
              </li>
              <li class="page-item <?= $page>=$invTotalPages?'disabled':'' ?>">
                <a class="page-link" href="<?= $page>= $invTotalPages ? '#' : h($nextUrl) ?>">Next</a>
              </li>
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
<script src="<?= $base_url ?? '' ?>js/pages/report-autorefresh.js"></script>

<script>
// ✅ Live filter submit (no Apply button) + Year To rebuild (same as Coordinator)
(function(){
  var form = document.getElementById('reportFilterForm');
  if (!form) return;

  var nowYear = parseInt(form.getAttribute('data-now-year') || '<?= (int)$nowYear ?>', 10);
  var minYear = 2000;

  var pageInput = document.getElementById('pageInput');
  var yearFrom  = document.getElementById('yearFrom');
  var yearTo    = document.getElementById('yearTo');

  var timer;

  function resetPage(){
    if (pageInput) pageInput.value = '1';
  }

  function scheduleSubmit(){
    resetPage();
    clearTimeout(timer);
    timer = setTimeout(function(){ form.submit(); }, 350);
  }

  function rebuildYearTo(){
    if (!yearFrom || !yearTo) return;

    var from = parseInt(yearFrom.value || String(minYear), 10);
    if (isNaN(from)) from = minYear;

    var prevTo = parseInt(yearTo.value || String(nowYear), 10);
    if (isNaN(prevTo)) prevTo = nowYear;

    yearTo.innerHTML = '';
    for (var y = nowYear; y >= from; y--) {
      var opt = document.createElement('option');
      opt.value = String(y);
      opt.textContent = String(y);
      yearTo.appendChild(opt);
    }

    var nextTo = (prevTo >= from) ? prevTo : from;
    yearTo.value = String(nextTo);
  }

  rebuildYearTo();

  if (yearFrom) {
    yearFrom.addEventListener('change', function(){
      rebuildYearTo();
      scheduleSubmit();
    });
  }
  if (yearTo) yearTo.addEventListener('change', scheduleSubmit);

  var autos = form.querySelectorAll('.js-auto-submit');
  autos.forEach(function(el){
    if (el === yearFrom || el === yearTo) return;
    // Dept/Program already submit immediately via inline onchange (to reset program)
    if (el.id === 'departmentSelect' || el.id === 'programSelect') return;
    el.addEventListener('change', scheduleSubmit);
  });
})();

/* ============ CHARTS (ALL TABS) ============ */
document.addEventListener('DOMContentLoaded', function(){
  if (typeof Chart === 'undefined') {
    console.warn('Chart.js is not loaded. Check vendor/chart.js/Chart.min.js path or includes/scripts.php.');
    return;
  }

  // SB Admin 2 font defaults (safe for Chart.js v2)
  if (Chart.defaults && Chart.defaults.global) {
    Chart.defaults.global.defaultFontFamily = 'Nunito, -apple-system,system-ui,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif';
    Chart.defaults.global.defaultFontColor = '#858796';
  }

  function truncate(str, n){
    str = String(str || '');
    return (str.length > n) ? (str.slice(0, n-1) + '…') : str;
  }

  // ✅ Wrap label into 1–2 lines to avoid overlapping (Chart.js v2 supports array labels)
  function wrapLabel(str, maxPerLine, maxLines){
    str = String(str || '').trim();
    if (!str) return '';
    maxPerLine = maxPerLine || 18;
    maxLines = maxLines || 2;

    if (str.length <= maxPerLine) return str;

    var words = str.split(/\s+/);
    var lines = [];
    var line = '';

    for (var i=0; i<words.length; i++){
      var w = words[i];
      var test = line ? (line + ' ' + w) : w;

      if (test.length <= maxPerLine) {
        line = test;
      } else {
        if (line) lines.push(line);
        line = w;
        if (lines.length >= maxLines - 1) break;
      }
    }
    if (line && lines.length < maxLines) lines.push(line);

    for (var j=0; j<lines.length; j++){
      if (lines[j].length > maxPerLine) lines[j] = truncate(lines[j], maxPerLine);
    }

    var joined = lines.join(' ');
    if (joined.length < str.length) {
      lines[lines.length - 1] = truncate(lines[lines.length - 1], maxPerLine);
    }
    return lines.length === 1 ? lines[0] : lines;
  }

  /* Views Bar Chart */
  var viewsCanvas = document.getElementById('viewsBarChart');
  if (viewsCanvas) {
    var vLabels = <?= json_encode($viewsLabels, JSON_UNESCAPED_UNICODE) ?>;
    var vData   = <?= json_encode($viewsData, JSON_UNESCAPED_UNICODE) ?>;

    new Chart(viewsCanvas.getContext('2d'), {
      type: 'bar',
      data: {
        labels: vLabels.map(function(s){
          return wrapLabel(truncate(s, 70), 18, 2);
        }),
        datasets: [{
          label: 'Views',
          data: vData,
          backgroundColor: 'rgba(139, 28, 28, 0.15)',
          borderColor: 'rgba(139, 28, 28, 1)',
          borderWidth: 1
        }]
      },
      options: {
        maintainAspectRatio: false,
        layout: { padding: { bottom: 8 } },
        scales: {
          yAxes: [{ ticks: { beginAtZero: true, precision: 0 } }],
          xAxes: [{
            ticks: {
              autoSkip: false,
              maxRotation: 0,
              minRotation: 0,
              fontSize: 10
            }
          }]
        },
        tooltips: {
          callbacks: { title: function(items){ return vLabels[items[0].index] || ''; } }
        },
        legend: { display: false }
      }
    });
  }

  /* Overview Pie Chart (Published vs Unpublished) */
  var ovPie = document.getElementById('overviewPieChart');
  if (ovPie) {
    var pub = <?= (int)$ovPublished ?>;
    var unp = <?= (int)$ovUnpublished ?>;

    new Chart(ovPie.getContext('2d'), {
      type: 'pie',
      data: {
        labels: ['Published', 'Unpublished'],
        datasets: [{
          data: [pub, unp],
          backgroundColor: ['rgba(28, 200, 138, 0.85)', 'rgba(246, 194, 62, 0.85)'],
          borderColor: ['rgba(28, 200, 138, 1)', 'rgba(246, 194, 62, 1)'],
          borderWidth: 1
        }]
      },
      options: {
        maintainAspectRatio: false,
        legend: { display: true, position: 'bottom' }
      }
    });
  }

  /* Program Totals Bar Chart */
  var progBar = document.getElementById('programBarChart');
  if (progBar) {
    var pLabels = <?= json_encode($progLabels, JSON_UNESCAPED_UNICODE) ?>;
    var pData   = <?= json_encode($progData, JSON_UNESCAPED_UNICODE) ?>;

    new Chart(progBar.getContext('2d'), {
      type: 'bar',
      data: {
        labels: pLabels.map(function(s){
          return wrapLabel(truncate(s, 60), 18, 2);
        }),
        datasets: [{
          label: 'Total Research',
          data: pData,
          backgroundColor: 'rgba(139, 28, 28, 0.45)',
          borderColor: 'rgba(139, 28, 28, 1)',
          borderWidth: 1
        }]
      },
      options: {
        maintainAspectRatio: false,
        layout: { padding: { bottom: 8 } },
        scales: {
          yAxes: [{ ticks: { beginAtZero: true, precision: 0 } }],
          xAxes: [{ ticks: { autoSkip: true, maxTicksLimit: 10, fontSize: 10 } }]
        },
        legend: { display: false },
        tooltips: { callbacks: { title: function(items){ return pLabels[items[0].index] || ''; } } }
      }
    });
  }

  /* Inventory Donut */
  var invDonut = document.getElementById('invStatusDonut');
  if (invDonut) {
    var pub2 = <?= (int)$invPublishedCount ?>;
    var unp2 = <?= (int)$invUnpublishedCount ?>;

    if ((pub2 + unp2) > 0) {
      new Chart(invDonut.getContext('2d'), {
        type: 'doughnut',
        data: {
          labels: ['Published', 'Unpublished'],
          datasets: [{
            data: [pub2, unp2],
            backgroundColor: ['rgba(28, 200, 138, 0.85)', 'rgba(246, 194, 62, 0.85)'],
            borderColor: ['rgba(28, 200, 138, 1)', 'rgba(246, 194, 62, 1)'],
            borderWidth: 1
          }]
        },
        options: {
          maintainAspectRatio: false,
          cutoutPercentage: 70, // Chart.js v2
          legend: { display: true, position: 'bottom' }
        }
      });
    }
  }
});
</script>
