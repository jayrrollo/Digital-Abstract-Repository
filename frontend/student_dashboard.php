<?php
require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/sdg_classifier.php';
require_once __DIR__ . '/../backend/includes/keyword_extractor.php';
require_once __DIR__ . '/../backend/includes/adviser_engine.php';

/* Base URL for local PDFs */
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

if (empty($_SESSION['username']) || $_SESSION['role'] !== 'Student') {
    header("Location: login.php");
    exit;
}

/* ── Utilities ──────────────────────────────────────── */
function bind_dynamic_params(mysqli_stmt $stmt, string $types, array $params): void {
  $bind = array_merge([$types], $params);
  foreach ($bind as $k => $v) { $bind[$k] = &$bind[$k]; }
  call_user_func_array([$stmt, 'bind_param'], $bind);
}

/* Guarded existence check (same pattern used in search_abstracts.php etc.)
   so this page still works even if sdg_schema_migration.sql hasn't been
   run on a given install. */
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

/* ── Filters ────────────────────────────────────────── */
$default_dept  = (int)($_SESSION['department_id'] ?? 0);
$department_id = isset($_GET['department_id']) ? (int)$_GET['department_id'] : $default_dept;
$program_id    = isset($_GET['program_id'])    ? (int)$_GET['program_id']    : 0;
if ($department_id === 0) $program_id = 0;

$ui_status = isset($_GET['status']) ? trim($_GET['status']) : '';
$db_status = ($ui_status === 'Published') ? 'Publish' : (($ui_status === 'Unpublished') ? 'Unpublish' : '');

$tag_ids = [];
if (!empty($_GET['tag_ids']) && is_array($_GET['tag_ids'])) {
  $tag_ids = array_values(array_unique(array_map('intval', $_GET['tag_ids'])));
}

$view_mode = isset($_GET['view']) ? trim($_GET['view']) : '';
if (!in_array($view_mode, ['','active','archived','all'], true)) $view_mode = '';
if ($view_mode === 'all') $view_mode = '';

$currentMonth         = (int)date('n');
$cutoff_months        = (int)date('Y') * 12 + $currentMonth - 60; // 5 years ago in months
$show_active_only    = ($view_mode === 'active');
$show_archived_only  = ($view_mode === 'archived');

/* ── Departments ────────────────────────────────────── */
$departments = [];
if ($res = $conn->query("SELECT departmentID AS id, departmentName AS name FROM tbl_departments ORDER BY departmentName ASC")) {
  $departments = $res->fetch_all(MYSQLI_ASSOC);
  $res->close();
}

$programs = [];
if ($department_id > 0) {
  if ($ps = $conn->prepare("SELECT programID AS id, programName AS name FROM tbl_programs WHERE departmentID = ? ORDER BY programName ASC")) {
      $ps->bind_param("i", $department_id);
      $ps->execute();
      $programs = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
      $ps->close();
  }
}

$dept_tags    = [];
$tagIdNameMap = [];
if ($department_id > 0) {
  $tg = $conn->prepare("SELECT researchTagID AS id, researchTagName AS name FROM tbl_researchTags WHERE departmentID=? ORDER BY researchTagName ASC");
  $tg->bind_param('i', $department_id);
  $tg->execute();
  $dept_tags = $tg->get_result()->fetch_all(MYSQLI_ASSOC);
  $tg->close();
  foreach ($dept_tags as $t) $tagIdNameMap[(int)$t['id']] = $t['name'];
}

/* ── Pagination ───────────────────────────────────────── */
$page     = max(1, (int)($_GET['page'] ?? 1));
$per_page = 12;
$offset   = ($page - 1) * $per_page;

/* ── Abstracts Query ────────────────────────────────── */
$sdgTableAvailable  = table_exists($conn, 'tbl_researchSDG');
$abstractTextAvailable = column_exists($conn, 'tbl_research', 'abstractText');

$from_sql = "
FROM tbl_research r
JOIN tbl_programs    p   ON p.programID    = r.programID
JOIN tbl_departments d   ON d.departmentID = r.departmentID
LEFT JOIN tbl_researchTag    rt ON rt.researchID   = r.researchID
LEFT JOIN tbl_researchTags    t ON t.researchTagID = rt.researchTagID
LEFT JOIN tbl_researchauthor  a ON a.researchID    = r.researchID
" . ($sdgTableAvailable ? " LEFT JOIN tbl_researchSDG rs ON rs.researchID = r.researchID " : "") . "
WHERE 1=1
";

$types = ''; $params = [];
$where_clauses = [];

if ($department_id > 0) { $where_clauses[] = "r.departmentID = ?"; $types .= 'i'; $params[] = $department_id; }
if ($program_id    > 0) { $where_clauses[] = "r.programID = ?";    $types .= 'i'; $params[] = $program_id; }
if ($db_status    !== '') { $where_clauses[] = "r.researchStatus = ?"; $types .= 's'; $params[] = $db_status; }

if ($show_active_only)   { $where_clauses[] = "(r.researchYear * 12 + COALESCE(r.researchMonth, 1)) > ?";  $types .= 'i'; $params[] = $cutoff_months; }
elseif ($show_archived_only) { $where_clauses[] = "(r.researchYear * 12 + COALESCE(r.researchMonth, 1)) <= ?"; $types .= 'i'; $params[] = $cutoff_months; }

if (!empty($tag_ids)) {
  $in = implode(',', array_fill(0, count($tag_ids), '?'));
  $where_clauses[] = "rt.researchTagID IN ($in)";
  $types .= str_repeat('i', count($tag_ids));
  $params = array_merge($params, $tag_ids);
}

$where_sql = '';
if (!empty($where_clauses)) {
  $where_sql = ' AND ' . implode(' AND ', $where_clauses);
}

$group_sql = "
GROUP BY r.researchID, r.researchTitle, r.researchYear, r.abstractPDF, r.manuscriptPDF, r.researchStatus, p.programName, r.adviserName
";
$order_sql = "
ORDER BY r.view_count DESC, r.researchYear DESC, COALESCE(NULLIF(r.researchTitle,''), CONCAT(p.programName, ' - ', r.researchYear)) ASC, (r.researchStatus = 'Publish') DESC
";

/* ── Count total matching rows ──────────────────────── */
$total = 0;
$count_sql = "SELECT COUNT(*) AS cnt FROM (SELECT r.researchID $from_sql $where_sql $group_sql) AS cnt_sub";
$cstmt = $conn->prepare($count_sql);
if ($cstmt) {
  if ($types !== '') bind_dynamic_params($cstmt, $types, $params);
  $cstmt->execute();
  $total = (int)$cstmt->get_result()->fetch_assoc()['cnt'];
  $cstmt->close();
}

$total_pages = max(1, (int)ceil($total / $per_page));
if ($page > $total_pages) { $page = $total_pages; $offset = ($page - 1) * $per_page; }

/* ── Fetch page of results ──────────────────────────── */
$abstracts = [];
$select_sql = "
SELECT
    r.researchID AS id,
    COALESCE(NULLIF(r.researchTitle,''), CONCAT(p.programName, ' - ', r.researchYear)) AS title,
    r.researchYear AS year,
    r.abstractPDF AS abstract_pdf,
    r.manuscriptPDF AS manuscript_pdf,
    r.researchStatus AS research_status,
    p.programName AS program_name,
    GROUP_CONCAT(DISTINCT t.researchTagName ORDER BY t.researchTagName SEPARATOR ' | ') AS tag_list,
    GROUP_CONCAT(DISTINCT a.researchAuthorName ORDER BY a.researchAuthorName SEPARATOR ', ') AS authors,
    COALESCE(r.view_count, 0) AS view_count,
    r.adviserName AS adviser" . ($sdgTableAvailable ? ",
    GROUP_CONCAT(DISTINCT rs.sdgNumber ORDER BY rs.sdgNumber SEPARATOR ',') AS sdg_numbers" : "") . ($abstractTextAvailable ? ",
    MAX(r.abstractText) AS abstract_text" : "") . "
";

$sql = "$select_sql $from_sql $where_sql $group_sql $order_sql LIMIT ? OFFSET ?";
$types .= 'ii';
$params[] = $per_page;
$params[] = $offset;

$stmt = $conn->prepare($sql);
if ($stmt) {
  bind_dynamic_params($stmt, $types, $params);
  $stmt->execute();
  $abstracts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();
}

function pdf_url(string $path, string $base_url): string {
  if ($path === '') return '';
  if (preg_match('#^https?://#i', $path)) return $path;
  return rtrim($base_url, '/') . '/' . ltrim($path, '/');
}

$has_any_filter    = ($ui_status !== '' || !empty($tag_ids) || $department_id > 0);

$current_user_id = (int)($_SESSION['user_id'] ?? $_SESSION['userID'] ?? 0);

/* ── Adviser profile links (Find an Adviser module) ─────────
   Maps each card's adviser name to its adviser profile, so students can
   open the adviser's specializations and advised studies. Guarded: if
   the adviser tables can't be prepared, cards simply show plain names. */
$adviserAliasMap = [];
$activeAdviserIDs = [];
try {
  if (adviser_ensure_tables($conn)) {
    adviser_sync_from_research($conn);
    $adviserAliasMap = adviser_load_alias_map($conn);
    if ($ares = $conn->query("SELECT adviserID FROM tbl_advisers WHERE adviserStatus = 'Active'")) {
      while ($arow = $ares->fetch_assoc()) $activeAdviserIDs[(int)$arow['adviserID']] = true;
      $ares->close();
    }
  }
} catch (Throwable $e) {
  error_log('student_dashboard adviser links: ' . $e->getMessage());
  $adviserAliasMap = [];
  $activeAdviserIDs = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Browse Abstracts | CCT Digital Thesis Repository</title>
  <meta name="description" content="Browse and search thesis abstracts from the City College of Tagaytay Digital Repository.">

  <!-- Offline CSS -->
  <link rel="stylesheet" href="<?= $base_url ?>bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?= $base_url ?>vendor/fontawesome-free/css/all.min.css">
  <link rel="stylesheet" href="<?= $base_url ?>assets/fonts/nunito/nunito.css">

  <!-- Page CSS (unified CCT maroon glass design) -->
  <link rel="stylesheet" href="<?= $base_url ?>css/brand.css?v=<?= @filemtime(__DIR__ . '/css/brand.css') ?: 1 ?>">
  <link rel="stylesheet" href="<?= $base_url ?>css/pages/student_dashboard.css">
</head>
<body>

<!-- ── Glass Navbar ─────────────────────────────────── -->
<nav class="navbar navbar-expand-lg student-navbar">
  <div class="container-fluid">
    <?php require_once __DIR__ . '/../backend/includes/brand.php'; echo cct_rde_brand($base_url, 'student_dashboard.php'); ?>
    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarCollapse" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarCollapse">
      <ul class="navbar-nav ms-auto mb-2 mb-lg-0 align-items-lg-center gap-1">
        <li class="nav-item">
          <a class="nav-link active-page" href="student_dashboard.php" aria-current="page"><i class="fas fa-book-open me-1"></i> Browse Abstracts</a>
        </li>
        <li class="nav-item">
          <a class="nav-link" href="student_advisers.php"><i class="fas fa-chalkboard-teacher me-1"></i> Find an Adviser</a>
        </li>
        <li class="nav-item">
          <span class="nav-link">
            <i class="fas fa-user-graduate me-1"></i>
            <?= htmlspecialchars($_SESSION['username'] ?? 'Student') ?>
          </span>
        </li>
        <li class="nav-item">
          <a class="nav-link logout-link" href="#" data-bs-toggle="modal" data-bs-target="#studentLogoutModal">
            <i class="fas fa-sign-out-alt me-1"></i> Sign Out
          </a>
        </li>
      </ul>
    </div>
  </div>
</nav>

<!-- ── Main Container ─────────────────────────────────── -->
<div class="dashboard-container">

  <!-- Results Header -->
  <div class="results-header">
    <div>
      <h2>
        <i class="fas fa-book-open me-2" style="color:var(--apple-maroon);font-size:1.15rem;"></i>
        Browse Abstracts
      </h2>
      <div class="text-muted" style="font-size:0.85rem;margin-top:2px;">
        City College of Tagaytay &mdash; Digital Thesis Repository
      </div>
    </div>
    <span class="stats-badge" id="resultsCount">
      <?php if ($total > 0): ?>
        <?php $start = $offset + 1; $end = min($offset + count($abstracts), $total); ?>
        <?= $start ?>&ndash;<?= $end ?> of <?= $total ?>
      <?php else: ?>
        0 of 0
      <?php endif; ?>
    </span>
  </div>

  <!-- ── Filter Card ───────────────────────────────────── -->
  <div class="filter-card">
    <div class="filter-card-title"><i class="fas fa-sliders-h me-2"></i>Search &amp; Filter</div>

    <!-- Live search pill with suggestions -->
    <div class="search-wrapper mb-3">
      <div class="searchbox">
        <i class="fas fa-search search-icon"></i>
        <input type="text" id="searchInput" class="form-control"
               placeholder="Search title, author, adviser, or year..."
               autocomplete="off">
      </div>
      <div class="search-suggestions" id="suggestionsDropdown"></div>
    </div>

    <form method="get" action="student_dashboard.php" id="filterForm">
      <div class="row g-3">

        <div class="col-sm-6 col-lg-3">
          <label class="form-label">Department</label>
          <select name="department_id" id="department_id" class="form-select"
                  onchange="document.getElementById('program_id').value=''; this.form.submit();">
            <option value="0">All Departments</option>
            <?php foreach ($departments as $d): ?>
              <option value="<?= $d['id'] ?>" <?= $department_id === (int)$d['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($d['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="col-sm-6 col-lg-3">
          <label class="form-label">Program</label>
          <select name="program_id" id="program_id" class="form-select"
                  <?= $department_id === 0 ? 'disabled' : '' ?>>
            <option value="0">All Programs</option>
            <?php foreach ($programs as $p): ?>
              <option value="<?= $p['id'] ?>" <?= $program_id === (int)$p['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($p['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="col-sm-6 col-lg-3">
          <label class="form-label">Research Period</label>
          <select name="view" class="form-select">
            <option value="">All Research</option>
            <option value="active"   <?= $view_mode === 'active'   ? 'selected' : '' ?>>Active (Last 5 Years)</option>
            <option value="archived" <?= $view_mode === 'archived' ? 'selected' : '' ?>>Archived (Older)</option>
          </select>
        </div>

        <div class="col-sm-6 col-lg-3 d-flex align-items-end gap-2">
          <button type="submit" class="btn btn-maroon w-100">
            <i class="fas fa-filter me-1"></i> Apply
          </button>
          <?php if ($has_any_filter): ?>
            <a href="student_dashboard.php" class="btn btn-outline-campus flex-shrink-0" title="Clear all filters">
              <i class="fas fa-times"></i>
            </a>
          <?php endif; ?>
        </div>

      </div>
    </form>
  </div>

  <!-- ── Abstract Grid ────────────────────────────────── -->
  <div class="abstract-grid" id="abstractResults">
    <?php if ($abstracts): foreach ($abstracts as $abs):
        $status   = $abs['research_status'] ?? 'Unpublish';
        $badgeCls = ($status === 'Publish') ? 'bg-success' : 'bg-warning text-dark';
        $label    = ($status === 'Publish') ? 'Published' : 'Unpublished';
        $absUrl   = pdf_url($abs['abstract_pdf'] ?? '', $base_url);
        $manUrl   = pdf_url($abs['manuscript_pdf'] ?? '', $base_url);
        $rid      = (int)$abs['id'];
    ?>
      <div class="abstract-card result-item">
        <div class="abstract-card-top">
          <span class="badge <?= $badgeCls ?> badge-status"><?= $label ?></span>
          <span class="abstract-year js-year"><?= (int)$abs['year'] ?></span>
        </div>

        <h3 class="abstract-title js-title"><?= htmlspecialchars($abs['title']) ?></h3>

        <?php
          // Keyword extraction (RAKE), run live. Prefers the cached
          // abstract PDF text; a record that hasn't been through the NLP
          // pipeline yet (never uploaded through the classifier, or not
          // yet reindexed) has no cached text, so this falls back to the
          // title — same "content first, title as last resort" pattern
          // already used for SDG/category classification — rather than
          // showing nothing until a reindex happens.
          // APA-style keywords (3-5, main concepts only, no beneficiaries):
          // the author's own "Keywords:" line when the abstract has one,
          // otherwise generated from the title's topic and the abstract.
          // See extract_apa_keywords() in includes/keyword_extractor.php.
          $abstractKeywordRows = extract_apa_keywords((string)($abs['abstract_text'] ?? ''), (string)$abs['title'], 5);
          $abstractKeywords    = array_column($abstractKeywordRows, 'keyword');
          $abstractKwSource    = array_column($abstractKeywordRows, 'source');
        ?>
        <?php if (!empty($abstractKeywords)): ?>
          <div class="abstract-keywords">
            <i class="fas fa-key me-1"></i>
            <?php foreach ($abstractKeywords as $kwi => $kw): ?>
              <span class="keyword-chip" title="<?= ($abstractKwSource[$kwi] ?? '') === 'author' ? 'Keyword given by the authors' : 'Keyword generated from the title and abstract' ?>"><?= htmlspecialchars($kw) ?></span><?= ($kwi < count($abstractKeywords) - 1) ? ' ' : '' ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div class="abstract-meta">
          <?php if (!empty($abs['authors'])): ?>
            <div><strong>Authors:</strong> <span class="js-authors"><?= htmlspecialchars($abs['authors']) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($abs['adviser'])): ?>
            <?php $advLinkID = adviser_id_for_name($adviserAliasMap, (string)$abs['adviser']); ?>
            <div><strong>Adviser:</strong> <span class="js-adviser"><?php if ($advLinkID !== null && isset($activeAdviserIDs[$advLinkID])): ?><a class="adviser-link" href="student_advisers.php?adviser=<?= $advLinkID ?>#adviser-<?= $advLinkID ?>" title="View this adviser's specializations and advised studies"><?= htmlspecialchars($abs['adviser']) ?></a><?php else: ?><?= htmlspecialchars($abs['adviser']) ?><?php endif; ?></span></div>
          <?php endif; ?>
          <div class="mt-1"><strong>Program:</strong> <?= htmlspecialchars($abs['program_name']) ?></div>
        </div>

        <div class="abstract-actions">
          <?php if (!empty($abs['sdg_numbers'])): ?>
            <div class="abstract-sdg mb-1">
              <?= sdg_icon_badges_html($abs['sdg_numbers']) ?>
            </div>
          <?php endif; ?>
          <?php if (!empty($abs['tag_list'])): ?>
            <div class="abstract-tags">
              <i class="fas fa-tags me-1"></i><?= htmlspecialchars($abs['tag_list']) ?>
            </div>
          <?php endif; ?>

          <div class="btn-group-flex">
            
            <?php if ($absUrl): ?>
              <button class="btn btn-view btn-view-abs"
                      data-bs-toggle="modal" data-bs-target="#pdfModal"
                      data-pdf="<?= htmlspecialchars($absUrl) ?>"
                      data-title="Abstract — <?= htmlspecialchars($abs['title']) ?>"
                      data-id="<?= $rid ?>">
                <i class="fas fa-file-alt me-1"></i> View Abstract
              </button>
            <?php else: ?>
              <button class="btn btn-view btn-view-abs" disabled>
                <i class="fas fa-exclamation-circle me-1"></i> No Abstract
              </button>
            <?php endif; ?>
            

			<?php /* View Abstract button disabled (commented out). To re-enable, delete this comment wrapper.
            <?php if ($manUrl): ?>
              <button class="btn btn-view btn-view-man"
                      data-bs-toggle="modal" data-bs-target="#pdfModal"
                      data-pdf="<?= htmlspecialchars($manUrl) ?>"
                      data-title="Full Manuscript — <?= htmlspecialchars($abs['title']) ?>"
                      data-id="<?= $rid ?>">
                <i class="fas fa-book me-1"></i> View Manuscript
              </button>
            <?php endif; ?>
			
			
			*/?>
          </div>
        </div>
      </div>

    <?php endforeach; else: ?>
      <div class="empty-state">
        <div class="empty-state-icon"><i class="fas fa-book-open"></i></div>
        <h4 class="fw-bold">No abstracts found</h4>
        <p class="text-muted">Try adjusting your filters or search terms.</p>
        <?php if ($has_any_filter): ?>
          <a href="student_dashboard.php" class="btn btn-maroon mt-2">
            <i class="fas fa-times me-1"></i> Clear Filters
          </a>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <!-- JS live-search empty state -->
    <div class="empty-state" id="noResultsMessage" style="display:none; grid-column: 1 / -1;">
      <div class="empty-state-icon"><i class="fas fa-search"></i></div>
      <h4 class="fw-bold">No results match</h4>
      <p class="text-muted">Try different search keywords.</p>
      <button class="btn btn-outline-campus mt-2" id="clearSearchBtn">
        <i class="fas fa-times-circle me-1"></i> Clear search
      </button>
    </div>
  </div>

  <?php if ($total_pages > 1):
    $qp = [];
    if ($department_id > 0) $qp['department_id'] = $department_id;
    if ($program_id    > 0) $qp['program_id']    = $program_id;
    if ($ui_status    !== '') $qp['status']      = $ui_status;
    if ($view_mode    !== '') $qp['view']        = $view_mode;
    if (!empty($tag_ids))     $qp['tag_ids']     = $tag_ids;
    $page_url_base = 'student_dashboard.php?' . http_build_query($qp);
    function pu($base, $p) { return htmlspecialchars($base . '&page=' . $p); }
    $start_p = max(1, $page - 2);
    $end_p   = min($total_pages, $page + 2);
  ?>
  <nav class="pagination-nav" aria-label="Abstracts pagination">
    <ul class="pagination-list">
      <li class="pagination-item <?= $page <= 1 ? 'disabled' : '' ?>">
        <a class="pagination-link" href="<?= pu($page_url_base, $page - 1) ?>" <?= $page <= 1 ? 'tabindex="-1"' : '' ?>><i class="fas fa-chevron-left"></i></a>
      </li>
      <?php if ($start_p > 1): ?>
        <li class="pagination-item"><a class="pagination-link" href="<?= pu($page_url_base, 1) ?>">1</a></li>
        <?php if ($start_p > 2): ?><li class="pagination-item disabled"><span class="pagination-link">&hellip;</span></li><?php endif; ?>
      <?php endif; ?>
      <?php for ($i = $start_p; $i <= $end_p; $i++): ?>
        <li class="pagination-item <?= $i === $page ? 'active' : '' ?>">
          <a class="pagination-link" href="<?= pu($page_url_base, $i) ?>"><?= $i ?></a>
        </li>
      <?php endfor; ?>
      <?php if ($end_p < $total_pages): ?>
        <?php if ($end_p < $total_pages - 1): ?><li class="pagination-item disabled"><span class="pagination-link">&hellip;</span></li><?php endif; ?>
        <li class="pagination-item"><a class="pagination-link" href="<?= pu($page_url_base, $total_pages) ?>"><?= $total_pages ?></a></li>
      <?php endif; ?>
      <li class="pagination-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
        <a class="pagination-link" href="<?= pu($page_url_base, $page + 1) ?>" <?= $page >= $total_pages ? 'tabindex="-1"' : '' ?>><i class="fas fa-chevron-right"></i></a>
      </li>
    </ul>
    <div class="pagination-info">Page <?= $page ?> of <?= $total_pages ?></div>
  </nav>
  <?php endif; ?>

</div><!-- /.dashboard-container -->

<!-- ── Logout Confirmation Modal ────────────────────── -->
<div class="modal fade" id="studentLogoutModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-sign-out-alt me-2"></i>Ready to Leave?</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">Select "Sign Out" below if you are ready to end your current session.</div>
      <div class="modal-footer">
        <button class="btn btn-outline-campus" type="button" data-bs-dismiss="modal">Cancel</button>
        <a class="btn btn-maroon" href="logout.php">Sign Out</a>
      </div>
    </div>
  </div>
</div>

<!-- ── PDF Modal ─────────────────────────────────────── -->
<div class="modal fade" id="pdfModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header pdf-modal-header">
        <h5 class="modal-title">
          <i class="fas fa-file-pdf me-2" style="color:#ffe5e5;"></i>
          <span class="js-pdf-title">Abstract Preview</span>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body bg-light d-flex flex-column align-items-center" id="pdfModalBody">
        <canvas id="pdfCanvas" class="shadow"></canvas>
        <div class="pdf-loading text-muted py-4" id="pdfLoading">
          <i class="fas fa-spinner fa-spin me-2"></i>Loading PDF...
        </div>
      </div>
      <div class="modal-footer pdf-modal-footer justify-content-between">
        <span class="pdf-page-info" id="pdfPageInfo">Page <span id="pdfCurrentPage">1</span> of <span id="pdfTotalPages">-</span></span>
        <div class="btn-group">
          <button class="btn btn-sm btn-pdf-nav" id="pdfPrev" disabled>
            <i class="fas fa-chevron-left"></i>
          </button>
          <button class="btn btn-sm btn-pdf-nav" id="pdfNext" disabled>
            <i class="fas fa-chevron-right"></i>
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Offline JS -->
<script src="<?= $base_url ?>bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= $base_url ?>vendor/pdf.js/pdf.min.js"></script>
<script>
  pdfjsLib.GlobalWorkerOptions.workerSrc = '<?= $base_url ?>vendor/pdf.js/pdf.worker.min.js';

  // Derive base path from current page URL (works in any subdirectory)
  window.baseUrl = '<?= $base_url ?>';
window.basePath = (function () {
    var p = window.location.pathname;
    var i = p.lastIndexOf('/');
    return i > 0 ? p.substring(0, i) : '';
  })();

  // ── Live search ─────────────────────────────────────
  const searchInput    = document.getElementById('searchInput');
  const resultsCount   = document.getElementById('resultsCount');
  const noResults      = document.getElementById('noResultsMessage');
  const clearSearchBtn = document.getElementById('clearSearchBtn');

  searchInput.addEventListener('input', function () {
    const term  = this.value.toLowerCase().trim();
    const items = document.querySelectorAll('.result-item');
    let visible = 0;

    items.forEach(item => {
      const text = [
        item.querySelector('.js-title')?.textContent   || '',
        item.querySelector('.js-authors')?.textContent || '',
        item.querySelector('.js-adviser')?.textContent || '',
        item.querySelector('.js-year')?.textContent    || ''
      ].join(' ').toLowerCase();

      const show = (term === '' || text.includes(term));
      item.style.display = show ? '' : 'none';
      if (show) visible++;
    });

    resultsCount.textContent = visible + (visible === 1 ? ' Abstract' : ' Abstracts');
    noResults.style.display  = (visible === 0 && term !== '') ? '' : 'none';
  });

  if (clearSearchBtn) {
    clearSearchBtn.addEventListener('click', () => {
      searchInput.value = '';
      searchInput.dispatchEvent(new Event('input'));
      searchInput.focus();
    });
  }

  // ── PDF Viewer (multi-page with pagination) ──────────
  const pdfModal     = document.getElementById('pdfModal');
  const canvas       = document.getElementById('pdfCanvas');
  const ctx          = canvas.getContext('2d');
  const pdfLoading   = document.getElementById('pdfLoading');
  const pdfPrev      = document.getElementById('pdfPrev');
  const pdfNext      = document.getElementById('pdfNext');
  const pdfCurPage   = document.getElementById('pdfCurrentPage');
  const pdfTotPages  = document.getElementById('pdfTotalPages');
  let   pdfDoc       = null;
  let   currentPage  = 1;
  let   currentRender = null;
  var   pdfScale     = 1.5;
  // ✅ FIX: the PDF often loads faster than Bootstrap's modal fade-in
  // transition finishes, so renderPage() could run while #pdfModalBody
  // still has clientWidth 0 (not yet laid out) — producing a negative/
  // invalid scale and a blank canvas that silently fell back to the
  // browser's 300x150 default size. Rendering now always waits for
  // 'shown.bs.modal' (modal fully visible, container measurable).
  var   modalFullyShown = false;
  var   pendingRenderOnShown = false;

  function renderPage(num) {
    if (currentRender) { currentRender.cancel(); currentRender = null; }
    pdfDoc.getPage(num).then(function (page) {
      var vp = page.getViewport({ scale: pdfScale });
      var container = document.getElementById('pdfModalBody');
      var maxW = container.clientWidth - 32;
      if (maxW > 0 && vp.width > maxW) {
        var ratio = maxW / vp.width;
        vp = page.getViewport({ scale: pdfScale * ratio });
      }
      canvas.width  = vp.width;
      canvas.height = vp.height;
      currentRender = page.render({ canvasContext: ctx, viewport: vp });
      currentRender.promise.catch(function (err) {
        if (err && err.name === 'RenderingCancelledException') return;
        console.warn('PDF render error:', err);
      });
      pdfCurPage.textContent = num;
      pdfPrev.disabled = (num <= 1);
      pdfNext.disabled = (num >= pdfDoc.numPages);
    });
  }

  function renderPageWhenReady(num) {
    if (modalFullyShown) {
      renderPage(num);
    } else {
      pendingRenderOnShown = true;
    }
  }

  pdfModal.addEventListener('show.bs.modal', function (event) {
    var btn   = event.relatedTarget;
    var url   = btn.getAttribute('data-pdf');
    var title = btn.getAttribute('data-title');
    var id    = btn.getAttribute('data-id');

    pdfModal.querySelector('.js-pdf-title').textContent = title;
    if (currentRender) { currentRender.cancel(); currentRender = null; }
    pdfDoc = null; currentPage = 1;
    pendingRenderOnShown = false;
    pdfLoading.style.display = 'block';
    canvas.style.display = 'none';
    pdfCurPage.textContent = '1';
    pdfTotPages.textContent = '-';
    pdfPrev.disabled = true;
    pdfNext.disabled = true;

    pdfjsLib.getDocument(url).promise.then(function (doc) {
      pdfDoc = doc;
      pdfTotPages.textContent = doc.numPages;
      pdfLoading.style.display = 'none';
      canvas.style.display = 'block';
      renderPageWhenReady(1);
    }).catch(function (err) {
      pdfLoading.innerHTML = '<span class="text-danger"><i class="fas fa-exclamation-circle me-2"></i>Failed to load PDF</span>';
      console.warn('PDF load error:', err);
    });

    fetch(window.location.origin + (window.basePath || '') + '/search-abstract_view.php?rid=' + id)
      .then(function (r) { return r.json().then(function (d) { return {status: r.status, body: d}; }); })
      .then(function (res) { console.log('View response:', res); if (!res.body.ok) console.warn('View log failed:', res.body.err); })
      .catch(function (e) { console.warn('View log error:', e); });
  });

  pdfModal.addEventListener('shown.bs.modal', function () {
    modalFullyShown = true;
    if (pdfDoc && pendingRenderOnShown) {
      pendingRenderOnShown = false;
      renderPage(currentPage);
    }
  });

  pdfModal.addEventListener('hide.bs.modal', function () {
    document.activeElement && document.activeElement.blur();
  });

  pdfModal.addEventListener('hidden.bs.modal', function () {
    modalFullyShown = false;
    pendingRenderOnShown = false;
    if (currentRender) { currentRender.cancel(); currentRender = null; }
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    pdfDoc = null; currentPage = 1;
  });

  pdfPrev.addEventListener('click', function () {
    if (pdfDoc && currentPage > 1) { currentPage--; renderPage(currentPage); }
  });

  pdfNext.addEventListener('click', function () {
    if (pdfDoc && currentPage < pdfDoc.numPages) { currentPage++; renderPage(currentPage); }
  });

  // ── Search Suggestions ────────────────────────────────
  const suggestionsDropdown = document.getElementById('suggestionsDropdown');
  let suggestTimeout = null;
  let selectedIndex = -1;

  function escapeHtml(str) {
    var d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  }

  searchInput.addEventListener('input', function () {
    clearTimeout(suggestTimeout);
    var term = this.value.trim();

    if (term.length < 1) {
      suggestionsDropdown.classList.remove('show');
      return;
    }

    suggestTimeout = setTimeout(function () {
      fetch(window.location.origin + (window.basePath || '') + '/search-abstract_suggest.php?q=' + encodeURIComponent(term) + '&department_id=<?= (int)$department_id ?>&program_id=<?= (int)$program_id ?>')
        .then(function (res) { return res.json(); })
        .then(function (data) {
          if (!data.ok || !data.suggestions || data.suggestions.length === 0) {
            suggestionsDropdown.classList.remove('show');
            return;
          }
          renderSuggestions(data.suggestions);
        })
        .catch(function () { suggestionsDropdown.classList.remove('show'); });
    }, 200);
  });

  function renderSuggestions(items) {
    suggestionsDropdown.innerHTML = '';
    items.forEach(function (item, i) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'search-suggestion-item';
      btn.dataset.index = i;
      btn.innerHTML =
        '<div class="suggestion-title">' + escapeHtml(item.title) + '</div>' +
        '<div class="suggestion-meta">' + (item.authors ? escapeHtml(item.authors) + ' &middot; ' : '') + item.year + '</div>';
      btn.addEventListener('click', function () {
        searchInput.value = item.title;
        suggestionsDropdown.classList.remove('show');
        selectedIndex = -1;
        searchInput.dispatchEvent(new Event('input'));
        searchInput.focus();
      });
      suggestionsDropdown.appendChild(btn);
    });
    suggestionsDropdown.classList.add('show');
    selectedIndex = -1;
  }

  document.addEventListener('click', function (e) {
    if (!e.target.closest('#searchInput') && !e.target.closest('#suggestionsDropdown')) {
      suggestionsDropdown.classList.remove('show');
      selectedIndex = -1;
    }
  });

  searchInput.addEventListener('keydown', function (e) {
    var items = suggestionsDropdown.querySelectorAll('.search-suggestion-item');
    if (items.length === 0) return;

    if (e.key === 'ArrowDown') {
      e.preventDefault();
      selectedIndex = Math.min(selectedIndex + 1, items.length - 1);
      updateActiveItem(items);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      selectedIndex = Math.max(selectedIndex - 1, -1);
      updateActiveItem(items);
    } else if (e.key === 'Enter' && selectedIndex >= 0) {
      e.preventDefault();
      items[selectedIndex].click();
    } else if (e.key === 'Escape') {
      suggestionsDropdown.classList.remove('show');
      selectedIndex = -1;
    }
  });

  function updateActiveItem(items) {
    items.forEach(function (item, i) {
      if (i === selectedIndex) {
        item.classList.add('active');
      } else {
        item.classList.remove('active');
      }
    });
  }
</script>

<footer class="student-footer bg-white py-3 mt-4">
  <div class="container text-center">
    <small class="text-muted">
      &copy; <?= date('Y') ?> DIGITAL THESIS REPOSITORY FOR THE CITY COLLEGE OF TAGAYTAY
    </small>
  </div>
</footer>

<!-- Auto-refresh (same script as Generate Reports): newly published research appears without F5.
     Students refresh every 60 s; it waits while a search/filter is in use or an abstract is open. -->
<script>window.AUTO_REFRESH_MS = 60000;</script>
<script src="<?= $base_url ?>js/pages/report-autorefresh.js?v=<?= @filemtime(__DIR__ . '/js/pages/report-autorefresh.js') ?: time() ?>"></script>
</body>
</html>
