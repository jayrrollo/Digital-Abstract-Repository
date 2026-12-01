<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/sdg_classifier.php';

/* Base URL for local PDFs (adjust if needed) */
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

/* ---------------------------
   Utilities
--------------------------- */

/* Helper to bind params safely on all PHP versions */
function bind_dynamic_params(mysqli_stmt $stmt, string $types, array $params): void {
  $bind = array_merge([$types], $params);
  foreach ($bind as $k => $v) { $bind[$k] = &$bind[$k]; } // refs for older PHP
  call_user_func_array([$stmt, 'bind_param'], $bind);
}

/* (Currently unused, but safe helpers if you need them later) */
function table_exists(mysqli $conn, string $table): bool {
  $table = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$table}'");
  return $res && $res->num_rows > 0;
}
function column_exists(mysqli $conn, string $table, string $column): bool {
  $table  = $conn->real_escape_string($table);
  $column = $conn->real_escape_string($column);
  $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
  return $res && $res->num_rows > 0;
}

/* =========================
   1) Get scope & filters
========================= */
$has_scope_param = isset($_GET['department_id']);

$department_id = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0; // tbl_departments.departmentID
$program_id    = isset($_GET['program_id'])    ? (int)$_GET['program_id']    : 0; // tbl_programs.programID

/* If All Departments is selected, ignore any program_id */
if ($department_id === 0) {
  $program_id = 0;
}

// Status filter from UI -> map to DB enum
$ui_status = isset($_GET['status']) ? trim($_GET['status']) : ''; // '' | Published | Unpublished
$db_status = ($ui_status === 'Published') ? 'Publish' : (($ui_status === 'Unpublished') ? 'Unpublish' : '');

// Tag filters (array of researchTagID)
$tag_ids = [];
if (!empty($_GET['tag_ids']) && is_array($_GET['tag_ids'])) {
  $tag_ids = array_values(array_unique(array_map('intval', $_GET['tag_ids'])));
}

/* Research scope dropdown (view=active|archived|[none]) */
$view_mode = isset($_GET['view']) ? trim($_GET['view']) : '';
if (!in_array($view_mode, ['','active','archived','all'], true)) $view_mode = '';
if ($view_mode === 'all') $view_mode = '';

$currentMonth         = (int)date('n');
$cutoff_months        = (int)date('Y') * 12 + $currentMonth - 60; // 5 years ago in months

$show_active_only    = ($view_mode === 'active');    // last 5 years
$show_archived_only  = ($view_mode === 'archived');  // <= cutoff year

/* =========================
   2) Fetch names for header
========================= */
$department = '';
$program    = '';

if ($department_id > 0) {
  if ($res = $conn->prepare("SELECT departmentName FROM tbl_departments WHERE departmentID=? LIMIT 1")) {
    $res->bind_param('i', $department_id);
    $res->execute();
    $row = $res->get_result()->fetch_assoc();
    $department = $row['departmentName'] ?? '';
    $res->close();
  }
}
if ($program_id > 0) {
  if ($res = $conn->prepare("SELECT programName FROM tbl_programs WHERE programID=? LIMIT 1")) {
    $res->bind_param('i', $program_id);
    $res->execute();
    $row = $res->get_result()->fetch_assoc();
    $program = $row['programName'] ?? '';
    $res->close();
  }
}

/* ===========================================
   3) Load department tags (for Filter)
   Only when a specific department is selected
=========================================== */
$dept_tags    = [];
$tagIdNameMap = [];
if ($department_id > 0) {
  $tg = $conn->prepare("SELECT researchTagID AS id, researchTagName AS name
                        FROM tbl_researchTags
                        WHERE departmentID=?
                        ORDER BY researchTagName ASC");
  $tg->bind_param('i', $department_id);
  $tg->execute();
  $dept_tags = $tg->get_result()->fetch_all(MYSQLI_ASSOC);
  $tg->close();

  foreach ($dept_tags as $t) {
    $tagIdNameMap[(int)$t['id']] = $t['name'];
  }
}

/* ===========================================================
   4) Pull abstracts + authors + adviser + views
   Supports:
   - department_id = 0  => all departments
   - program_id    = 0  => all programs
   - Paginated (page parameter)
=========================================================== */
$abstracts   = [];
$total       = 0;
$total_pages = 1;
$page        = max(1, (int)($_GET['page'] ?? 1));
$per_page    = 20;
$offset      = ($page - 1) * $per_page;

if ($has_scope_param) {
  // Guarded: the SDG join table may not exist yet if the SDG schema
  // migration hasn't been applied on this install. Checking first keeps
  // the whole search page working either way, instead of every query on
  // this page failing outright if the table is missing.
  $sdgTableAvailable = table_exists($conn, 'tbl_researchSDG');

  $from_sql = "
    FROM tbl_research r
    JOIN tbl_programs    p   ON p.programID    = r.programID
    JOIN tbl_departments d   ON d.departmentID = r.departmentID
    LEFT JOIN tbl_researchTag     rt ON rt.researchID   = r.researchID
    LEFT JOIN tbl_researchTags     t ON t.researchTagID = rt.researchTagID
    LEFT JOIN tbl_researchauthor   a ON a.researchID    = r.researchID
  " . ($sdgTableAvailable ? " LEFT JOIN tbl_researchSDG rs ON rs.researchID = r.researchID " : "") . "
    WHERE 1=1
  ";

  $types  = '';
  $params = [];

  if ($department_id > 0) {
    $from_sql .= " AND r.departmentID = ? ";
    $types  .= 'i';
    $params []= $department_id;
  }

  if ($program_id > 0) {
    $from_sql .= " AND r.programID = ? ";
    $types  .= 'i';
    $params []= $program_id;
  }

  if ($db_status !== '') {
    $from_sql .= " AND r.researchStatus = ? ";
    $types  .= 's';
    $params []= $db_status;
  }

  if ($show_active_only) {
    $from_sql .= " AND (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) > ? ";
    $types  .= 'i';
    $params []= $cutoff_months;
  } elseif ($show_archived_only) {
    $from_sql .= " AND (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) <= ? ";
    $types  .= 'i';
    $params []= $cutoff_months;
  }

  if (!empty($tag_ids)) {
    $in      = implode(',', array_fill(0, count($tag_ids), '?'));
    $from_sql .= " AND rt.researchTagID IN ($in) ";
    $types  .= str_repeat('i', count($tag_ids));
    $params  = array_merge($params, $tag_ids);
  }

  $group_sql = "
    GROUP BY
      r.researchID, r.researchTitle, r.researchYear, r.abstractPDF, r.researchStatus, p.programName, r.adviserName
  ";
  $order_sql = "
    ORDER BY
      r.view_count DESC,
      r.researchYear DESC,
      COALESCE(NULLIF(r.researchTitle,''), CONCAT(p.programName, ' - ', r.researchYear)) ASC,
      (r.researchStatus = 'Publish') DESC
  ";

  /* Count total matching rows */
  $count_sql = "SELECT COUNT(*) AS cnt FROM (SELECT r.researchID $from_sql $group_sql) AS cnt_sub";
  $cstmt = $conn->prepare($count_sql);
  if ($cstmt) {
    if ($types !== '') bind_dynamic_params($cstmt, $types, $params);
    $cstmt->execute();
    $total = (int)$cstmt->get_result()->fetch_assoc()['cnt'];
    $cstmt->close();
  }

  $total_pages = max(1, (int)ceil($total / $per_page));
  if ($page > $total_pages) { $page = $total_pages; $offset = ($page - 1) * $per_page; }

  /* Fetch page of results */
  $select_sql = "
    SELECT
      r.researchID AS id,
      COALESCE(NULLIF(r.researchTitle,''), CONCAT(p.programName, ' - ', r.researchYear)) AS title,
      r.researchYear AS year,
      r.abstractPDF AS abstract_pdf,
      r.researchStatus AS research_status,
      p.programName AS program_name,
      GROUP_CONCAT(DISTINCT t.researchTagName ORDER BY t.researchTagName SEPARATOR ' | ') AS tag_list,
      GROUP_CONCAT(DISTINCT a.researchAuthorName ORDER BY a.researchAuthorName SEPARATOR ', ') AS authors,
      COALESCE(r.view_count, 0) AS view_count,
      r.adviserName AS adviser" . ($sdgTableAvailable ? ",
      GROUP_CONCAT(DISTINCT rs.sdgNumber ORDER BY rs.sdgNumber SEPARATOR ',') AS sdg_numbers" : "") . "
  ";

  $sql = "$select_sql $from_sql $group_sql $order_sql LIMIT ? OFFSET ?";
  $fetch_types = $types . 'ii';
  $fetch_params = array_merge($params, [$per_page, $offset]);

  $stmt = $conn->prepare($sql);
  if ($stmt) {
    if ($fetch_types !== '') {
      bind_dynamic_params($stmt, $fetch_types, $fetch_params);
    }
    $stmt->execute();
    $abstracts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
  }
}

/* ===================================
   5) URL helpers for chips/clearing
=================================== */
function current_base_qs(): string {
  $qs = [];
  if (isset($_GET['department_id'])) $qs['department_id'] = (int)$_GET['department_id'];
  if (isset($_GET['program_id']))    $qs['program_id']    = (int)$_GET['program_id'];
  return http_build_query($qs);
}
$base_qs = current_base_qs();

/* Build URL keeping all filters but changing view mode */
function build_view_href(string $newView): string {
  $qs = $_GET;
  if ($newView === '' || $newView === 'all') {
    unset($qs['view']);
  } else {
    $qs['view'] = $newView;
  }
  $url = basename(__FILE__);
  $qstr = http_build_query($qs);
  return $qstr ? ($url . '?' . $qstr) : $url;
}

/* ================================
   Helper: build absolute PDF URL
================================ */
function pdf_url(string $path, string $base_url): string {
  if ($path === '') return '';
  if (preg_match('#^https?://#i', $path)) return $path;
  return rtrim($base_url, '/') . '/' . ltrim($path, '/');
}

/* UI label for scope dropdown (NO hint text) */
$scope_label = 'All Research';
if ($view_mode === 'active')   $scope_label = 'Active Research';
if ($view_mode === 'archived') $scope_label = 'Archived Research';

/* For disabling Reset button (only enabled if there is something to reset) */
$has_any_filter = ($ui_status !== '' || !empty($tag_ids));

/* ✅ Endpoint used by JS for logging view (rewrite-safe).
   If you don't use rewrite yet, create /dtr/search-abstract_view.php and point to it.
*/
$log_view_endpoint = $base_url . 'search-abstract_view.php'; // explicit .php: works on Apache AND on PHP's built-in server (which ignores .htaccess)
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($department ?: 'Repository') ?> | Abstracts</title>

  <!-- Local CSS: Bootstrap + Font Awesome + Nunito -->
  <link rel="stylesheet" href="<?= $base_url ?>bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?= $base_url ?>vendor/fontawesome-free/css/all.min.css">
  <link rel="stylesheet" href="<?= $base_url ?>assets/fonts/nunito/nunito.css">
  <!-- Page-specific CSS -->
  <link rel="stylesheet" href="<?= $base_url ?>css/pages/search_abstracts.css">
  <link rel="stylesheet" href="<?= $base_url ?>css/brand.css?v=<?= @filemtime(__DIR__ . '/css/brand.css') ?: 1 ?>">
</head>
<body>

<nav class="navbar navbar-expand-lg">
  <div class="container">
    <?php require_once __DIR__ . '/../backend/includes/brand.php';
      echo cct_rde_brand($base_url, 'home.php',
        '<span class="brand-back-icon me-1"><i class="fas fa-arrow-left"></i></span>',
        'Back to Home – CCT-RDE Research Abstract Repository'); ?>

    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div id="navbarNav" class="collapse navbar-collapse">
    </div>
  </div>
</nav>

<div class="portal-container"
     id="searchAbstractPage"
     data-log-endpoint="<?= htmlspecialchars($log_view_endpoint) ?>"
     data-cutoff-months="<?= (int)$cutoff_months ?>">
  <nav aria-label="breadcrumb" class="dtr-breadcrumb-nav">
    <ol class="breadcrumb breadcrumb-dtr mb-2">
      <li class="breadcrumb-item">
        <a href="student_dashboard.php" class="text-decoration-none">Departments</a>
      </li>
      <li class="breadcrumb-item active" aria-current="page">Abstracts</li>
    </ol>
  </nav>

  <div class="page-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
      <div>
        <h1 class="h3 mb-1"><?= htmlspecialchars($department ?: 'All Departments') ?></h1>
        <p class="mb-0"><?= htmlspecialchars($program ?: 'All Programs') ?></p>
      </div>
      <div class="stats-card text-dark">
        <div class="stats-number"><?php if ($total > 0): ?><?= (min($offset + 1, $total)) ?>&ndash;<?= min($offset + count($abstracts), $total) ?> of <?= $total ?><?php else: ?>0<?php endif; ?></div>
        <div class="stats-label">
          Abstracts<?= $show_active_only ? ' (Active)' : ($show_archived_only ? ' (Archived)' : '') ?>
        </div>
      </div>
    </div>
  </div>

  <div class="searchbar-wrap search-lg">
    <div class="searchbox">
      <i class="fas fa-search search-icon"></i>
      <input type="text" id="searchInput" class="form-control" placeholder="Search title, adviser, author, or year...">
    </div>

    <div class="dropdown">
      <button
        class="btn btn-outline-campus btn-lg d-flex align-items-center gap-2 dropdown-toggle"
        type="button"
        id="scopeDropdownBtn"
        data-bs-toggle="dropdown"
        aria-expanded="false">
        <i class="fas fa-layer-group"></i>
        <span><?= htmlspecialchars($scope_label) ?></span>
      </button>

      <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="scopeDropdownBtn">
        <li>
          <a class="dropdown-item js-scope-item"
             href="<?= htmlspecialchars(build_view_href('active')) ?>"
             data-view="active">
            <i class="fas fa-bolt me-2"></i> Active Research
          </a>
        </li>
        <li>
          <a class="dropdown-item js-scope-item"
             href="<?= htmlspecialchars(build_view_href('archived')) ?>"
             data-view="archived">
            <i class="fas fa-archive me-2"></i> Archived Research
          </a>
        </li>
        <li>
          <a class="dropdown-item js-scope-item"
             href="<?= htmlspecialchars(build_view_href('')) ?>"
             data-view="">
            <i class="fas fa-layer-group me-2"></i> All Research
          </a>
        </li>
      </ul>
    </div>

    <div class="dropdown">
      <button class="btn btn-outline-campus btn-lg d-flex align-items-center gap-2"
              data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
        <i class="fas fa-sliders-h"></i> Filter
      </button>
      <div class="dropdown-menu dropdown-menu-end p-3 filter-menu">
        <form id="filterForm" method="get" action="<?= htmlspecialchars(basename(__FILE__)) ?>">
          <input type="hidden" name="department_id" value="<?= (int)$department_id ?>">
          <input type="hidden" name="program_id"    value="<?= (int)$program_id ?>">

          <?php if ($view_mode !== ''): ?>
            <input type="hidden" name="view" value="<?= htmlspecialchars($view_mode) ?>">
          <?php endif; ?>

          <div class="mb-3">
            <div class="fw-semibold mb-2">Status</div>
            <div class="d-flex flex-wrap gap-3">
              <div class="form-check">
                <input class="form-check-input" type="radio" name="status" id="status_all" value="" <?= $ui_status===''?'checked':'' ?>>
                <label class="form-check-label" for="status_all">All</label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="status" id="status_pub" value="Published" <?= $ui_status==='Published'?'checked':'' ?>>
                <label class="form-check-label" for="status_pub">Published</label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="status" id="status_unpub" value="Unpublished" <?= $ui_status==='Unpublished'?'checked':'' ?>>
                <label class="form-check-label" for="status_unpub">Unpublished</label>
              </div>
            </div>
          </div>

          <div class="mb-3">
            <div class="d-flex align-items-center mb-2">
              <div class="fw-semibold">Tags</div>
            </div>
            <?php if (!empty($dept_tags)): ?>
              <div class="tag-grid-wrap">
                <div class="tag-grid">
                  <?php foreach ($dept_tags as $tg): $checked = in_array((int)$tg['id'], $tag_ids, true) ? 'checked' : ''; ?>
                    <div class="form-check">
                      <input class="form-check-input tag-check" type="checkbox"
                             value="<?= (int)$tg['id'] ?>"
                             id="tag<?= (int)$tg['id'] ?>"
                             name="tag_ids[]" <?= $checked ?>>
                      <label class="form-check-label" for="tag<?= (int)$tg['id'] ?>">
                        <i class="fas fa-tag me-1"></i><?= htmlspecialchars($tg['name']) ?>
                      </label>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php else: ?>
              <div class="alert alert-light border d-flex align-items-center mb-0">
                <i class="fas fa-info-circle me-2"></i>
                <?= $department_id > 0 ? 'No tags set up for this department.' : 'Tag filters are available when a specific department is selected.' ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="d-flex justify-content-between align-items-center">
            <?php
              $reset_href = basename(__FILE__) . '?' . $base_qs;
              if ($view_mode !== '') $reset_href .= '&view=' . urlencode($view_mode);
              $resetDisabled = !$has_any_filter;
            ?>
            <a
              id="filterResetBtn"
              class="btn btn-outline-campus <?= $resetDisabled ? 'disabled' : '' ?>"
              href="<?= htmlspecialchars($reset_href) ?>"
              aria-disabled="<?= $resetDisabled ? 'true' : 'false' ?>"
              <?= $resetDisabled ? 'tabindex="-1"' : '' ?>
            >Reset</a>

            <button type="submit" class="btn btn-primary">
              <i class="fas fa-check me-1"></i>Apply Filters
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
    <?php if ($ui_status): ?>
      <?php
        $status_clear_href = basename(__FILE__) . '?' . $base_qs;
        if ($view_mode !== '') $status_clear_href .= '&view=' . urlencode($view_mode);
        if (!empty($tag_ids))  $status_clear_href .= '&' . http_build_query(['tag_ids' => $tag_ids]);
      ?>
      <span class="chip">
        <i class="fas fa-toggle-on"></i> <?= htmlspecialchars($ui_status) ?>
        <a class="x" href="<?= htmlspecialchars($status_clear_href) ?>" title="Remove status">&times;</a>
      </span>
    <?php endif; ?>

    <?php foreach ($tag_ids as $tid):
          $tn = $tagIdNameMap[$tid] ?? null;
          if ($tn === null) continue;
          $new_tag_ids = array_values(array_diff($tag_ids, [$tid]));
          $new_qs = basename(__FILE__) . '?' . $base_qs;
          if ($view_mode !== '') $new_qs .= '&view=' . urlencode($view_mode);
          if ($ui_status)        $new_qs .= '&status=' . urlencode($ui_status);
          if (!empty($new_tag_ids)) $new_qs .= '&' . http_build_query(['tag_ids' => $new_tag_ids]);
    ?>
      <span class="chip">
        <i class="fas fa-tag"></i> <?= htmlspecialchars($tn) ?>
        <a class="x" href="<?= htmlspecialchars($new_qs) ?>" title="Remove tag">&times;</a>
      </span>
    <?php endforeach; ?>

    <?php if ($ui_status || !empty($tag_ids)): ?>
      <?php
        $clear_all_href = basename(__FILE__) . '?' . $base_qs;
        if ($view_mode !== '') $clear_all_href .= '&view=' . urlencode($view_mode);
      ?>
      <a class="btn btn-outline-campus btn-sm" href="<?= htmlspecialchars($clear_all_href) ?>">
        Clear all
      </a>
    <?php endif; ?>
  </div>

  <div class="abstracts-scroll-wrapper">
    <div id="abstractResults">
      <?php if ($abstracts): foreach ($abstracts as $abs):
          $status = $abs['research_status'] ?? 'Unpublish';
          $label  = ($status === 'Publish') ? 'Published' : 'Unpublished';
          $badge  = ($status === 'Publish') ? 'success' : 'warning';
          $absUrl = pdf_url($abs['abstract_pdf'] ?? '', $base_url);
          $displayTitle = trim($abs['title'] ?? '') !== ''
              ? $abs['title']
              : (($abs['program_name'] ?? 'Program') . ' - ' . (int)($abs['year'] ?? 0));
          $authors  = trim((string)($abs['authors'] ?? ''));
          $adviser  = trim((string)($abs['adviser'] ?? ''));
      ?>
        <div class="abstract-card result-item">
          <div class="d-flex justify-content-between align-items-start mb-1">
            <span class="badge bg-<?= $badge ?> status-badge"><?= htmlspecialchars($label) ?></span>
            <small class="text-muted js-year"><?= (int)$abs['year'] ?></small>
          </div>
          <h3 class="abstract-title js-title"><?= htmlspecialchars($displayTitle) ?></h3>

          <div class="abstract-meta">
            <?php if ($authors !== ''): ?>
              <div class="small text-muted">
                <strong>Author(s):</strong>
                <span class="js-authors"><?= htmlspecialchars($authors) ?></span>
              </div>
            <?php endif; ?>
            <?php if ($adviser !== ''): ?>
              <div class="small text-muted">
                <strong>Adviser:</strong>
                <span class="js-adviser"><?= htmlspecialchars($adviser) ?></span>
              </div>
            <?php endif; ?>
          </div>

          <?php if (!empty($abs['tag_list'])): ?>
            <div class="mb-2 small text-muted">
              <i class="fas fa-tags me-1"></i><?= htmlspecialchars($abs['tag_list']) ?>
            </div>
          <?php endif; ?>

          <?php if (!empty($abs['sdg_numbers'])): ?>
            <div class="mb-2">
              <?= sdg_icon_badges_html($abs['sdg_numbers']) ?>
            </div>
          <?php endif; ?>

          <div class="mt-2">
            <?php if ($absUrl): ?>
              <button type="button" class="btn btn-view"
                      data-bs-toggle="modal"
                      data-bs-target="#pdfModal"
                      data-pdf="<?= htmlspecialchars($absUrl) ?>"
                      data-title="<?= htmlspecialchars($displayTitle) ?>"
                      data-id="<?= (int)$abs['id'] ?>">
                <i class="fas fa-file-pdf me-1"></i> View Abstract
              </button>
            <?php else: ?>
              <span class="text-muted">
                <i class="fas fa-exclamation-circle me-1"></i> No PDF available
              </span>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; else: ?>
        <div class="empty-state" id="noResultsMessageServer">
          <div class="empty-state-icon"><i class="fas fa-book"></i></div>
          <h3 class="h5 mb-2">No abstracts found</h3>
          <p class="text-muted mb-3">Try another department or program, or check back later.</p>
          <a class="btn btn-primary" href="student_dashboard.php">
            <i class="fas fa-arrow-left me-1"></i> Change selection
          </a>
        </div>
      <?php endif; ?>

      <?php if ($total_pages > 1):
        $qp = $_GET;
        unset($qp['page']);
        $page_url_base = basename(__FILE__) . '?' . http_build_query($qp) . '&page=';
      ?>
      <nav class="pagination-nav mt-4" aria-label="Abstracts pagination">
        <ul class="pagination justify-content-center">
          <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= htmlspecialchars($page_url_base . ($page - 1)) ?>">&laquo; Previous</a>
          </li>
          <?php for ($i = 1; $i <= $total_pages; $i++): ?>
            <li class="page-item <?= $i === $page ? 'active' : '' ?>">
              <a class="page-link" href="<?= htmlspecialchars($page_url_base . $i) ?>"><?= $i ?></a>
            </li>
          <?php endfor; ?>
          <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= htmlspecialchars($page_url_base . ($page + 1)) ?>">Next &raquo;</a>
          </li>
        </ul>
      </nav>
      <?php endif; ?>

      <div class="empty-state" id="noResultsMessage" style="display:none;">
        <div class="empty-state-icon"><i class="fas fa-search"></i></div>
        <h3 class="h5 mb-2">No results found</h3>
        <p class="text-muted mb-3">Try different search terms or filters</p>
        <button class="btn btn-outline-campus" id="clearSearchBtn">
          <i class="fas fa-times-circle me-1"></i> Clear search
        </button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="pdfModal" tabindex="-1" aria-labelledby="pdfModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered">
    <div class="modal-content border-0">
      <div class="modal-header pdf-modal-header border-bottom-0">
        <div class="flex-grow-1">
          <h5 class="modal-title" id="pdfModalLabel">
            <i class="fas fa-file-pdf me-2"></i>
            <span class="js-pdf-title">Abstract Preview</span>
          </h5>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-0">
        <div class="pdf-container-wrapper border-0">
          <div class="text-center p-4">
            <canvas id="pdfCanvas" class="shadow-lg"></canvas>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<footer class="sticky-footer bg-white">
  <div class="container my-auto">
    <div class="copyright text-center my-auto">
      <span>
        &copy; <?= date('Y') ?> DIGITAL THESIS REPOSITORY FOR THE CITY COLLEGE OF TAGAYTAY
      </span>
    </div>
  </div>
</footer>

<script src="<?= $base_url ?>bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>

<script src="<?= $base_url ?>vendor/pdf.js/pdf.min.js"></script>
<script>
  pdfjsLib.GlobalWorkerOptions.workerSrc = '<?= $base_url ?>vendor/pdf.js/pdf.worker.min.js';
</script>

<!-- ✅ Page JS -->
<script src="<?= $base_url ?>js/pages/search_abstract.js"></script>
</body>
</html>
