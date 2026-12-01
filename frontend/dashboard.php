<?php
// dashboard.php - SB Admin 2 + role-aware cards + charts + scrollable content (footer kept)
// Charts:
//  1) Top Viewed Abstracts (tbl_abstractViews)


require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/db_helpers.php';
require_once __DIR__ . '/../backend/includes/user_helpers.php';
require_once __DIR__ . '/../backend/includes/sdg_classifier.php';
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

require_login();
ensure_active_account($conn);

/* redirect Students to their dashboard */
if (($_SESSION['role'] ?? '') === 'Student') {
    header('Location: student_dashboard.php');
    exit;
}

/* flash (read-once) */
$flash = flash_get();

$username      = (string)($_SESSION['username'] ?? '');
$role          = (string)($_SESSION['role'] ?? '');
$department_id = isset($_SESSION['department_id']) ? (int)$_SESSION['department_id'] : 0;

/* header label with role */
$roleLabel = ($role === 'Research Head') ? 'Research Head' : 'Research Coordinator';

/* display name (stored for navbar reuse) */
$display_name = resolve_display_name($conn, $username);
$_SESSION['display_name'] = $display_name;

/* dept label */
$department_name = ($role === 'Research Coordinator' && $department_id)
  ? resolve_department_name($conn, $department_id)
  : 'Department';

/* Years */
$currentYear     = (int)date('Y');
$currentMonth    = (int)date('n');
$cutoffMonths    = $currentYear * 12 + $currentMonth - 60; // 5 years ago in months
$minActiveYear   = $currentYear - 4;
$cutoffYear      = $currentYear - 5;
$allFromYear     = 2000;

/* Metrics - consolidated into a single query */
$total = $published = $unpublished = $archived = $activeRecent = 0;

$deptCond = ($role === 'Research Coordinator' && $department_id) ? "r.departmentID = ?" : "1=1";
$deptParam = ($role === 'Research Coordinator' && $department_id) ? [$department_id] : [];
$deptTypes = ($role === 'Research Coordinator' && $department_id) ? 'i' : '';

$consolidated_sql = "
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

$c_types = 'iiiiii' . $deptTypes;
$c_params = array_merge([$allFromYear, $currentYear, $allFromYear, $currentYear, $cutoffMonths, $cutoffMonths], $deptParam);

$cstmt = $conn->prepare($consolidated_sql);
if ($cstmt) {
  if ($c_types !== '') {
    $cstmt->bind_param($c_types, ...$c_params);
  }
  $cstmt->execute();
  $crow = $cstmt->get_result()->fetch_assoc();
  if ($crow) {
    $total        = (int)$crow['total'];
    $published    = (int)$crow['published'];
    $unpublished  = (int)$crow['unpublished'];
    $archived     = (int)$crow['archived'];
    $activeRecent = (int)$crow['active_recent'];
  }
  $cstmt->close();
}

/* Head-only: coordinator count */
$coorCount = 0;
if ($role === 'Research Head') {
  $coorCount = fetch_count($conn, "
    SELECT COUNT(*)
    FROM tbl_users
    WHERE userRole='Research Coordinator'
      AND userStatus='Active'
  ");
}

/* URL builder */
function build_url(string $file, array $qs): string {
  return $file . '?' . http_build_query($qs);
}

/* Fixed file names */
$headReportsFile = 'head-generate_reports.php';
$coorReportsFile = 'coor-generate_reports.php';
$headBrowseFile  = 'head-research_by_departments.php';

/* LINKS (ROLE-AWARE) */
if ($role === 'Research Head') {
  $totalBrowseUrl = build_url($headBrowseFile, [
    'page'=>1,'page_size'=>50,'department_id'=>0,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$currentYear,'status'=>'','q'=>''
  ]);
} else {
  $totalBrowseUrl = build_url($coorReportsFile, [
    'tab'=>'inventory','page'=>1,'page_size'=>50,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$currentYear,'status'=>''
  ]);
}

$activeInventoryUrl = ($role === 'Research Head')
  ? build_url($headReportsFile, ['tab'=>'inventory','page'=>1,'year_from'=>$minActiveYear,'year_to'=>$currentYear])
  : build_url($coorReportsFile, ['tab'=>'inventory','page'=>1,'year_from'=>$minActiveYear,'year_to'=>$currentYear]);

if ($role === 'Research Head') {
  $publishedBrowseUrl = build_url($headBrowseFile, [
    'page'=>1,'page_size'=>50,'department_id'=>0,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$currentYear,'status'=>'Published','q'=>''
  ]);
  $unpublishedBrowseUrl = build_url($headBrowseFile, [
    'page'=>1,'page_size'=>50,'department_id'=>0,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$currentYear,'status'=>'Unpublished','q'=>''
  ]);
  $archivedBrowseUrl = build_url($headBrowseFile, [
    'page'=>1,'page_size'=>50,'department_id'=>0,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$cutoffYear,'status'=>'','q'=>''
  ]);
} else {
  $publishedBrowseUrl = build_url($coorReportsFile, [
    'tab'=>'inventory','page'=>1,'page_size'=>50,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$currentYear,'status'=>'Published'
  ]);
  $unpublishedBrowseUrl = build_url($coorReportsFile, [
    'tab'=>'inventory','page'=>1,'page_size'=>50,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$currentYear,'status'=>'Unpublished'
  ]);
  $archivedBrowseUrl = build_url($coorReportsFile, [
    'tab'=>'inventory','page'=>1,'page_size'=>50,'program_id'=>0,
    'year_from'=>$allFromYear,'year_to'=>$cutoffYear,'status'=>''
  ]);
}

$manageAccountsUrl = 'head-manage_accounts.php';

/* =========================
   TOP VIEWED ABSTRACTS DATA
   ========================= */
function dashboard_table_exists(mysqli $conn, string $table): bool {
  $t = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$t}'");
  return $res && $res->num_rows > 0;
}
function dash_short_label(string $s, int $max = 28): string {
  $s = trim(preg_replace('/\s+/', ' ', $s));
  if ($s === '') return '';
  if (mb_strlen($s, 'UTF-8') <= $max) return $s;
  return mb_substr($s, 0, $max - 1, 'UTF-8') . '…';
}
function dashboard_column_exists(mysqli $conn, string $table, string $column): bool {
  $table  = $conn->real_escape_string($table);
  $column = $conn->real_escape_string($column);
  $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
  return $res && $res->num_rows > 0;
}

// view_count on tbl_research is the authoritative, always-incrementing
// counter (same one student_dashboard.php sorts by, and the same one your
// report pages already read from). Previously this chart instead counted
// rows in tbl_abstractViews, a separate per-view log table that can lag
// behind or stay empty even while view_count updates correctly, so the
// chart could show nothing despite real views happening.
$topViewLabels = [];
$topViewCounts = [];
$topViewFull   = [];

$viewsLimit = 10;

if ($role === 'Research Coordinator' && $department_id) {
  $sql = "
    SELECT r.researchTitle AS title, r.view_count AS views
    FROM tbl_research r
    WHERE r.departmentID = ?
      AND r.view_count > 0
    ORDER BY r.view_count DESC, r.researchTitle ASC
    LIMIT ?
  ";
  if ($st = $conn->prepare($sql)) {
    $st->bind_param('ii', $department_id, $viewsLimit);
    $st->execute();
    $rs = $st->get_result();
    while ($row = $rs->fetch_assoc()) {
      $title = (string)$row['title'];
      $views = (int)$row['views'];
      $topViewFull[]   = $title;
      $topViewLabels[] = dash_short_label($title, 32);
      $topViewCounts[] = $views;
    }
    $st->close();
  }
} else {
  $sql = "
    SELECT r.researchTitle AS title, r.view_count AS views
    FROM tbl_research r
    WHERE r.view_count > 0
    ORDER BY r.view_count DESC, r.researchTitle ASC
    LIMIT ?
  ";
  if ($st = $conn->prepare($sql)) {
    $st->bind_param('i', $viewsLimit);
    $st->execute();
    $rs = $st->get_result();
    while ($row = $rs->fetch_assoc()) {
      $title = (string)$row['title'];
      $views = (int)$row['views'];
      $topViewFull[]   = $title;
      $topViewLabels[] = dash_short_label($title, 32);
      $topViewCounts[] = $views;
    }
    $st->close();
  }
}


/* =========================
   ANALYTICS: SDG distribution, Category distribution,
   Year-over-year trend, Department breakdown (Head only).
   All scoped by $deptCond/$deptParam/$deptTypes, same as the KPI cards
   above — a Research Coordinator only ever sees their own department's
   data, a Research Head sees everything.
   ========================= */
$sdgAvailable      = dashboard_table_exists($conn, 'tbl_researchSDG');
$categoryAvailable = dashboard_column_exists($conn, 'tbl_research', 'autoCategory');

/* ---- SDG distribution ---- */
$sdgChartLabels = []; $sdgChartFull = []; $sdgChartCounts = []; $sdgChartColors = [];
if ($sdgAvailable) {
  $sql = "
    SELECT rs.sdgNumber AS num, rs.sdgName AS name, COUNT(DISTINCT rs.researchID) AS cnt
    FROM tbl_researchSDG rs
    JOIN tbl_research r ON r.researchID = rs.researchID
    WHERE $deptCond
    GROUP BY rs.sdgNumber, rs.sdgName
    ORDER BY rs.sdgNumber ASC
  ";
  if ($st = $conn->prepare($sql)) {
    if ($deptTypes !== '') $st->bind_param($deptTypes, ...$deptParam);
    $st->execute();
    $rs = $st->get_result();
    while ($row = $rs->fetch_assoc()) {
      $num  = (int)$row['num'];
      $info = sdg_goal_info($num);
      $sdgChartLabels[] = 'SDG ' . $num;
      $sdgChartFull[]   = (string)$row['name'];
      $sdgChartCounts[] = (int)$row['cnt'];
      $sdgChartColors[] = $info ? $info['color'] : '#800000';
    }
    $st->close();
  }
}

/* ---- Category distribution ---- */
$categoryChartLabels = []; $categoryChartCounts = [];
if ($categoryAvailable) {
  $sql = "
    SELECT r.autoCategory AS category, COUNT(*) AS cnt
    FROM tbl_research r
    WHERE $deptCond AND r.autoCategory IS NOT NULL AND r.autoCategory <> '' AND r.autoCategory <> 'Uncategorized'
    GROUP BY r.autoCategory
    ORDER BY cnt DESC
  ";
  if ($st = $conn->prepare($sql)) {
    if ($deptTypes !== '') $st->bind_param($deptTypes, ...$deptParam);
    $st->execute();
    $rs = $st->get_result();
    while ($row = $rs->fetch_assoc()) {
      $categoryChartLabels[] = dash_short_label((string)$row['category'], 26);
      $categoryChartCounts[] = (int)$row['cnt'];
    }
    $st->close();
  }
}

/* ---- Year-over-year trend ----
   Each tbl_research row is one abstract + one manuscript uploaded
   together, so "research per year" and "abstracts/manuscripts per
   year" are the same count here. */
$yearChartLabels = []; $yearChartCounts = [];
{
  $sql = "
    SELECT r.researchYear AS yr, COUNT(*) AS cnt
    FROM tbl_research r
    WHERE $deptCond AND r.researchYear IS NOT NULL
    GROUP BY r.researchYear
    ORDER BY r.researchYear ASC
  ";
  if ($st = $conn->prepare($sql)) {
    if ($deptTypes !== '') $st->bind_param($deptTypes, ...$deptParam);
    $st->execute();
    $rs = $st->get_result();
    while ($row = $rs->fetch_assoc()) {
      $yearChartLabels[] = (string)(int)$row['yr'];
      $yearChartCounts[] = (int)$row['cnt'];
    }
    $st->close();
  }
}

/* ---- Department breakdown (Research Head only) ----
   A Research Coordinator only ever sees their own department's
   records, so a cross-department breakdown wouldn't show them
   anything they don't already know. */
$deptChartLabels = []; $deptChartCounts = [];
if ($role === 'Research Head') {
  $sql = "
    SELECT d.departmentName AS dept, COUNT(*) AS cnt
    FROM tbl_research r
    JOIN tbl_departments d ON d.departmentID = r.departmentID
    GROUP BY d.departmentName
    ORDER BY cnt DESC
  ";
  if ($rs = $conn->query($sql)) {
    while ($row = $rs->fetch_assoc()) {
      $deptChartLabels[] = dash_short_label((string)$row['dept'], 22);
      $deptChartCounts[] = (int)$row['cnt'];
    }
  }
}

/* page meta */
$page_title = ($role === 'Research Head') ? 'Research Head | Dashboard' : 'Coordinator | Dashboard';
$extra_css  = ['css/pages/dashboard.css'];
?>
<?php include(__DIR__ . '/../backend/includes/header.php'); ?>
<?php include(__DIR__ . '/../backend/includes/navbar.php'); ?>

<style>
  .dashboard-card-link { cursor:pointer; transition:transform .12s ease, box-shadow .12s ease; }
  .dashboard-card-link:hover { transform:translateY(-1px); box-shadow:0 0.25rem 1rem rgba(0,0,0,.08)!important; }

  .chart-area { position:relative; height:340px; width:100%; }
  .chart-area-lg { position:relative; height:360px; width:100%; }
  .chart-pie  { position:relative; height:320px; width:100%; }

  /* ✅ Scroll layout: content scrolls, footer stays */
  #pageWrapper {
    height: calc(100vh - 70px);
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }
  #mainContentScroll {
    flex: 1 1 auto;
    overflow-y: auto;
    overflow-x: hidden;
    padding-bottom: 1rem;
  }
  .sticky-footer { flex: 0 0 auto; }
</style>

<div id="pageWrapper">

  <div id="mainContentScroll">
    <div class="container-fluid">

      <?php if ($flash): ?>
        <div id="flash" class="alert alert-<?= h($flash['type'] ?? 'info') ?> fade show header-flash mb-3" role="alert">
          <?= h($flash['msg'] ?? '') ?>
        </div>
      <?php endif; ?>

      <div class="page-header mb-4">
        <div class="d-flex align-items-center w-100">
          <div>
            <?php if ($role === 'Research Coordinator'): ?>
              <div class="dept-pill mb-2">
                <i class="fas fa-building mr-1"></i><?= h($department_name) ?>
              </div>
            <?php endif; ?>

            <h1 class="h3 mb-1">
              <i class="fas fa-tachometer-alt mr-2"></i><?= h($roleLabel) ?> Dashboard Overview
            </h1>
            <p class="mb-0">Welcome, <strong><?= h($display_name) ?></strong>! Here is your system overview.</p>
          </div>
        </div>
      </div>

      <!-- CARDS ROW 1 -->
      <div class="row mb-4">
        <div class="col-xl-3 col-md-6 mb-4">
          <div class="card border-left-primary shadow h-100 py-2 position-relative dashboard-card-link"
               onclick="location.href='<?= h($totalBrowseUrl) ?>'">
            <div class="card-body">
              <div class="row no-gutters align-items-center">
                <div class="col mr-2">
                  <div class="text-xs font-weight-bold text-primary text-uppercase mb-1 kpi-label">Total Research</div>
                  <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($total) ?></div>
                </div>
                <div class="col-auto"><i class="fas fa-database fa-2x text-gray-300"></i></div>
              </div>
              <a class="stretched-link" href="<?= h($totalBrowseUrl) ?>"></a>
            </div>
          </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-4">
          <div class="card border-left-info shadow h-100 py-2 position-relative dashboard-card-link"
               onclick="location.href='<?= h($activeInventoryUrl) ?>'">
            <div class="card-body">
              <div class="row no-gutters align-items-center">
                <div class="col mr-2">
                  <div class="text-xs font-weight-bold text-info text-uppercase mb-1 kpi-label">Active Research</div>
                  <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($activeRecent) ?></div>
                </div>
                <div class="col-auto"><i class="fas fa-stream fa-2x text-gray-300"></i></div>
              </div>
              <a class="stretched-link" href="<?= h($activeInventoryUrl) ?>"></a>
            </div>
          </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-4">
          <div class="card border-left-success shadow h-100 py-2 position-relative dashboard-card-link"
               onclick="location.href='<?= h($publishedBrowseUrl) ?>'">
            <div class="card-body">
              <div class="row no-gutters align-items-center">
                <div class="col mr-2">
                  <div class="text-xs font-weight-bold text-success text-uppercase mb-1 kpi-label">Published Research</div>
                  <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($published) ?></div>
                </div>
                <div class="col-auto"><i class="fas fa-check-circle fa-2x text-gray-300"></i></div>
              </div>
              <a class="stretched-link" href="<?= h($publishedBrowseUrl) ?>"></a>
            </div>
          </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-4">
          <div class="card border-left-warning shadow h-100 py-2 position-relative dashboard-card-link"
               onclick="location.href='<?= h($unpublishedBrowseUrl) ?>'">
            <div class="card-body">
              <div class="row no-gutters align-items-center">
                <div class="col mr-2">
                  <div class="text-xs font-weight-bold text-warning text-uppercase mb-1 kpi-label">Unpublished Research</div>
                  <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($unpublished) ?></div>
                </div>
                <div class="col-auto"><i class="fas fa-clock fa-2x text-gray-300"></i></div>
              </div>
              <a class="stretched-link" href="<?= h($unpublishedBrowseUrl) ?>"></a>
            </div>
          </div>
        </div>
      </div>

      <!-- CARDS ROW 2 -->
      <div class="row mb-4">
        <div class="col-xl-3 col-md-6 mb-4">
          <div class="card border-left-secondary shadow h-100 py-2 position-relative dashboard-card-link"
               onclick="location.href='<?= h($archivedBrowseUrl) ?>'">
            <div class="card-body">
              <div class="row no-gutters align-items-center">
                <div class="col mr-2">
                  <div class="text-xs font-weight-bold text-secondary text-uppercase mb-1 kpi-label">Archived Research</div>
                  <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($archived) ?></div>
                </div>
                <div class="col-auto"><i class="fas fa-archive fa-2x text-gray-300"></i></div>
              </div>
              <a class="stretched-link" href="<?= h($archivedBrowseUrl) ?>"></a>
            </div>
          </div>
        </div>

        <?php if ($role === 'Research Head'): ?>
          <div class="col-xl-3 col-md-6 mb-4">
            <div class="card border-left-dark shadow h-100 py-2 position-relative dashboard-card-link"
                 onclick="location.href='<?= h($manageAccountsUrl) ?>'">
              <div class="card-body">
                <div class="row no-gutters align-items-center">
                  <div class="col mr-2">
                    <div class="text-xs font-weight-bold text-dark text-uppercase mb-1 kpi-label">Research Coordinators</div>
                    <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($coorCount) ?></div>
                  </div>
                  <div class="col-auto"><i class="fas fa-users fa-2x text-gray-300"></i></div>
                </div>
                <a class="stretched-link" href="<?= h($manageAccountsUrl) ?>"></a>
              </div>
            </div>
          </div>
        <?php endif; ?>
      </div>

      <!-- CHARTS ROW 1 -->
      <div class="row">
        <!-- Top Viewed Abstracts -->
        <div class="col-xl-8 col-lg-7 mb-4">
          <div class="card shadow h-100">
            <div class="card-header py-3 d-flex align-items-center justify-content-between">
              <h6 class="m-0 font-weight-bold text-primary">
                <i class="fas fa-eye mr-2"></i>Top Viewed Abstracts
              </h6>
              <span class="small text-muted">Top <?= (int)$viewsLimit ?></span>
            </div>
            <div class="card-body">
              <?php if (empty($topViewCounts)): ?>
                <div class="alert alert-light border mb-0">
                  <i class="fas fa-info-circle text-primary mr-2"></i>
                  No abstract views recorded yet.
                </div>
              <?php else: ?>
                <div class="chart-area">
                  <canvas id="topViewsChart"></canvas>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- Doughnut Breakdown -->
        <div class="col-xl-4 col-lg-5 mb-4">
          <div class="card shadow h-100">
            <div class="card-header py-3">
              <h6 class="m-0 font-weight-bold text-primary">
                <i class="fas fa-chart-pie mr-2"></i>Dashboard Breakdown
              </h6>
            </div>
            <div class="card-body">
              <div class="chart-pie pt-2">
                <canvas id="statusBreakdownChart"></canvas>
              </div>
              <div class="mt-3 small text-muted text-center">
                Publish/Unpublish (all years) • Active/Archived (year-based)
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- CHARTS ROW 2: Year-over-year trend -->
      <div class="row">
        <div class="col-12 mb-4">
          <div class="card shadow h-100">
            <div class="card-header py-3">
              <h6 class="m-0 font-weight-bold text-primary">
                <i class="fas fa-chart-line mr-2"></i>Research Uploads per Year
              </h6>
            </div>
            <div class="card-body">
              <?php if (empty($yearChartCounts)): ?>
                <div class="alert alert-light border mb-0">
                  <i class="fas fa-info-circle text-primary mr-2"></i>
                  No research records with a year yet.
                </div>
              <?php else: ?>
                <div class="chart-area">
                  <canvas id="yearTrendChart"></canvas>
                </div>
                <div class="mt-2 small text-muted text-center">
                  Each research record is one abstract + one manuscript upload, grouped by its own research year (the same year its files are organized into on disk).
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- CHARTS ROW 3: SDG alignment + Category breakdown -->
      <div class="row">
        <div class="col-xl-6 mb-4">
          <div class="card shadow h-100">
            <div class="card-header py-3">
              <h6 class="m-0 font-weight-bold text-primary">
                <i class="fas fa-bullseye mr-2"></i>SDG Alignment
              </h6>
            </div>
            <div class="card-body">
              <?php if (!$sdgAvailable): ?>
                <div class="alert alert-light border mb-0">
                  <i class="fas fa-info-circle text-primary mr-2"></i>
                  SDG tagging isn't set up yet on this install — run <code>sdg_schema_migration.sql</code> first.
                </div>
              <?php elseif (empty($sdgChartCounts)): ?>
                <div class="alert alert-light border mb-0">
                  <i class="fas fa-info-circle text-primary mr-2"></i>
                  No SDG-tagged research yet.
                </div>
              <?php else: ?>
                <div class="chart-area-lg">
                  <canvas id="sdgChart"></canvas>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <div class="col-xl-6 mb-4">
          <div class="card shadow h-100">
            <div class="card-header py-3">
              <h6 class="m-0 font-weight-bold text-primary">
                <i class="fas fa-tags mr-2"></i>Research Category Breakdown
              </h6>
            </div>
            <div class="card-body">
              <?php if (!$categoryAvailable): ?>
                <div class="alert alert-light border mb-0">
                  <i class="fas fa-info-circle text-primary mr-2"></i>
                  Auto-categorization isn't set up yet on this install — run <code>nlp_schema_migration.sql</code> first.
                </div>
              <?php elseif (empty($categoryChartCounts)): ?>
                <div class="alert alert-light border mb-0">
                  <i class="fas fa-info-circle text-primary mr-2"></i>
                  No categorized research yet.
                </div>
              <?php else: ?>
                <div class="chart-area-lg">
                  <canvas id="categoryChart"></canvas>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <?php if ($role === 'Research Head'): ?>
      <!-- CHARTS ROW 4: Department breakdown (Research Head only) -->
      <div class="row">
        <div class="col-12 mb-4">
          <div class="card shadow h-100">
            <div class="card-header py-3">
              <h6 class="m-0 font-weight-bold text-primary">
                <i class="fas fa-building mr-2"></i>Research by Department
              </h6>
            </div>
            <div class="card-body">
              <?php if (empty($deptChartCounts)): ?>
                <div class="alert alert-light border mb-0">
                  <i class="fas fa-info-circle text-primary mr-2"></i>
                  No research records yet.
                </div>
              <?php else: ?>
                <div class="chart-area">
                  <canvas id="deptChart"></canvas>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /.container-fluid -->
  </div><!-- /#mainContentScroll -->

  <!-- ✅ FOOTER KEPT + STICKY -->
  <?php include(__DIR__ . '/../backend/includes/footer.php'); ?>

</div><!-- /#pageWrapper -->

<?php $extra_js_chart = true; include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Payload + External JS -->
<script>
  window.DashboardPage = {
    viewsLimit: <?= (int)$viewsLimit ?>,
    topViewLabelsShort: <?= json_encode($topViewLabels, JSON_UNESCAPED_SLASHES) ?>,
    topViewCounts: <?= json_encode(array_map('intval', $topViewCounts), JSON_UNESCAPED_SLASHES) ?>,
    topViewLabelsFull: <?= json_encode($topViewFull, JSON_UNESCAPED_SLASHES) ?>,
    published: <?= (int)$published ?>,
    unpublished: <?= (int)$unpublished ?>,
    activeRecent: <?= (int)$activeRecent ?>,
    archived: <?= (int)$archived ?>,

    yearChartLabels: <?= json_encode($yearChartLabels, JSON_UNESCAPED_SLASHES) ?>,
    yearChartCounts: <?= json_encode(array_map('intval', $yearChartCounts), JSON_UNESCAPED_SLASHES) ?>,

    sdgChartLabels: <?= json_encode($sdgChartLabels, JSON_UNESCAPED_SLASHES) ?>,
    sdgChartFull: <?= json_encode($sdgChartFull, JSON_UNESCAPED_SLASHES) ?>,
    sdgChartCounts: <?= json_encode(array_map('intval', $sdgChartCounts), JSON_UNESCAPED_SLASHES) ?>,
    sdgChartColors: <?= json_encode($sdgChartColors, JSON_UNESCAPED_SLASHES) ?>,

    categoryChartLabels: <?= json_encode($categoryChartLabels, JSON_UNESCAPED_SLASHES) ?>,
    categoryChartCounts: <?= json_encode(array_map('intval', $categoryChartCounts), JSON_UNESCAPED_SLASHES) ?>,

    deptChartLabels: <?= json_encode($deptChartLabels, JSON_UNESCAPED_SLASHES) ?>,
    deptChartCounts: <?= json_encode(array_map('intval', $deptChartCounts), JSON_UNESCAPED_SLASHES) ?>,
  };
</script>
<script src="<?= $base_url ?>js/pages/dashboard.js"></script>
<!-- Auto-refresh (same behaviour as Generate Reports): reloads on research changes and every 30 s -->
<script src="<?= $base_url ?>js/pages/report-autorefresh.js?v=<?= @filemtime(__DIR__ . '/js/pages/report-autorefresh.js') ?: time() ?>"></script>
