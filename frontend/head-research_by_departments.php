<?php
// head-research_by_department.php - Research Head: browse/filter all research (cross-department) - RESPONSIVE (Bootstrap 4)

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

$role     = $_SESSION['role']     ?? '';
$username = $_SESSION['username'] ?? '';
if (!$username || $role !== 'Research Head') { header('Location: login.php'); exit(); }

/* ======================Config / Helpers====================== */
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ✅ Authors formatter (always "First Author et al.") */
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
  if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) return false;
  $res = $conn->query("SHOW TABLES LIKE '".$conn->real_escape_string($table)."'");
  return $res && $res->num_rows > 0;
}

/* prepared bind helper (supports dynamic counts) */
function bind_params_ref(mysqli_stmt $stmt, string $types, array &$params): void {
  $refs = [];
  foreach ($params as $k=>&$v) $refs[$k] = &$v;
  array_unshift($refs, $types);
  call_user_func_array([$stmt, 'bind_param'], $refs);
}

function pdf_url(string $path, string $base_url): string {
  if ($path === '') return '';
  if (preg_match('#^https?://#i', $path)) return $path;
  return rtrim($base_url, '/') . '/' . ltrim($path, '/');
}

/* ==========Lookups=========== */
function fetch_departments(mysqli $conn): array {
  $sql = "SELECT departmentID, departmentName FROM tbl_departments ORDER BY departmentName ASC";
  $rows = [];
  if ($res = $conn->query($sql)) { $rows = $res->fetch_all(MYSQLI_ASSOC); $res->close(); }
  return $rows ?: [];
}
function fetch_programs_by_dept(mysqli $conn, int $deptId): array {
  if (!$deptId) return [];
  $ps = $conn->prepare("SELECT programID, programName FROM tbl_programs WHERE departmentID=? ORDER BY programName ASC");
  $ps->bind_param('i', $deptId); $ps->execute();
  $rows = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
  $ps->close();
  return $rows ?: [];
}

/* ==========Filters=========== */
$departments = fetch_departments($conn);

$nowYear     = (int)date('Y');
$fltDept     = (int)($_GET['department_id'] ?? 0);
$fltProgram  = (int)($_GET['program_id']    ?? 0);
$fltYearFrom = (int)($_GET['year_from']     ?? ($nowYear - 4)); // default last 5 years
$fltYearTo   = (int)($_GET['year_to']       ?? $nowYear);
$fltStatusIn = trim($_GET['status']         ?? ''); // '', Published, Unpublished
$fltStatus   = '';
if (strcasecmp($fltStatusIn,'Published')===0 || strcasecmp($fltStatusIn,'Publish')===0)      $fltStatus = 'Publish';
if (strcasecmp($fltStatusIn,'Unpublished')===0 || strcasecmp($fltStatusIn,'Unpublish')===0) $fltStatus = 'Unpublish';

$q = trim($_GET['q'] ?? '');
/* ✅ Limit keyword length (prevents huge paste / heavy queries) */
$q = mb_substr($q, 0, 100, 'UTF-8');

$programs = fetch_programs_by_dept($conn, $fltDept);

/* ==========Paging=========== */
$allowedPageSizes = [25, 50, 100, 200];
$perPage = (int)($_GET['page_size'] ?? 50);
if (!in_array($perPage, $allowedPageSizes, true)) $perPage = 50;
$page   = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

/* ==========Actions=========== */
if (isset($_GET['action']) && $_GET['action'] === 'log_view') {
  header('Content-Type: application/json');
  $rid = (int)($_POST['rid'] ?? $_GET['rid'] ?? 0);
  if ($rid > 0 && table_exists($conn, 'tbl_abstractViews')) {
    $uid = !empty($_SESSION['userID']) ? (int)$_SESSION['userID'] : null;
    if ($uid) {
      $stmt = $conn->prepare("INSERT INTO tbl_abstractViews (researchID, userID, viewedAt) VALUES (?, ?, NOW())");
      $stmt->bind_param('ii', $rid, $uid);
    } else {
      $stmt = $conn->prepare("INSERT INTO tbl_abstractViews (researchID, viewedAt) VALUES (?, NOW())");
      $stmt->bind_param('i', $rid);
    }
    $stmt->execute(); $stmt->close();
  }
  echo json_encode(['ok'=>true]); exit;
}

/* ==========================Build WHERE dynamically========================== */
$where  = ["1=1"];
$types  = "";
$params = [];

// scope
if ($fltDept)     { $where[] = "r.departmentID = ?";   $types.="i"; $params[] = $fltDept; }
if ($fltProgram)  { $where[] = "r.programID = ?";      $types.="i"; $params[] = $fltProgram; }
if ($fltYearFrom) { $where[] = "r.researchYear >= ?";  $types.="i"; $params[] = $fltYearFrom; }
if ($fltYearTo)   { $where[] = "r.researchYear <= ?";  $types.="i"; $params[] = $fltYearTo; }
if ($fltStatus)   { $where[] = "r.researchStatus = ?"; $types.="s"; $params[] = $fltStatus; }

// keyword across fields
if ($q !== '') {
  $where[] = "(r.researchTitle LIKE ?
            OR p.programName LIKE ?
            OR d.departmentName LIKE ?
            OR r.adviserName LIKE ?
            OR EXISTS(
                SELECT 1 FROM tbl_researchAuthor aa
                WHERE aa.researchID = r.researchID AND aa.researchAuthorName LIKE ?
            )
            OR EXISTS(
                SELECT 1 FROM tbl_researchTag m
                JOIN tbl_researchTags tt ON tt.researchTagID = m.researchTagID
                WHERE m.researchID = r.researchID AND tt.researchTagName LIKE ?
            )
            OR CAST(r.researchYear AS CHAR) LIKE ?)";
  $kw = '%'.$q.'%';
  $types .= 'sssssss';
  array_push($params, $kw, $kw, $kw, $kw, $kw, $kw, $kw);
}

$whereSql = implode(' AND ', $where);

/* ==========================Count for pagination========================== */
$countSql = "SELECT COUNT(DISTINCT r.researchID) AS total
             FROM tbl_research r
             JOIN tbl_programs p    ON p.programID    = r.programID
             JOIN tbl_departments d ON d.departmentID = r.departmentID
             LEFT JOIN tbl_researchTag mt ON mt.researchID = r.researchID
             LEFT JOIN tbl_researchTags t ON t.researchTagID = mt.researchTagID
             LEFT JOIN tbl_researchAuthor a ON a.researchID = r.researchID
             WHERE $whereSql";
$cstmt = $conn->prepare($countSql);
if ($types !== "") bind_params_ref($cstmt, $types, $params);
$cstmt->execute();
$invTotal = (int)($cstmt->get_result()->fetch_assoc()['total'] ?? 0);
$cstmt->close();
$invTotalPages = max(1, (int)ceil($invTotal / $perPage));

/* ==========================Page of results========================== */
$listSql = "
  SELECT
    r.researchID, r.researchTitle, r.researchYear, r.adviserName, r.researchStatus,
    r.abstractPDF, r.manuscriptPDF,
    p.programName, d.departmentName,
    GROUP_CONCAT(DISTINCT a.researchAuthorName ORDER BY a.researchAuthorID SEPARATOR ', ') AS authors,
    GROUP_CONCAT(DISTINCT t.researchTagName    ORDER BY t.researchTagName    SEPARATOR ' | ') AS tags
  FROM tbl_research r
  JOIN tbl_programs p            ON p.programID    = r.programID
  JOIN tbl_departments d         ON d.departmentID = r.departmentID
  LEFT JOIN tbl_researchAuthor a ON a.researchID   = r.researchID
  LEFT JOIN tbl_researchTag mt   ON mt.researchID  = r.researchID
  LEFT JOIN tbl_researchTags t   ON t.researchTagID= mt.researchTagID
  WHERE $whereSql
  GROUP BY r.researchID, r.researchTitle, r.researchYear, r.adviserName, r.researchStatus,
           r.abstractPDF, r.manuscriptPDF, p.programName, d.departmentName
  ORDER BY r.researchCreatedAt DESC, r.researchYear DESC, r.researchTitle ASC
  LIMIT ?, ?";
$typesList  = $types . 'ii';
$paramsList = array_merge($params, [$offset, $perPage]);

$lstmt = $conn->prepare($listSql);
bind_params_ref($lstmt, $typesList, $paramsList);
$lstmt->execute();
$rows = $lstmt->get_result()->fetch_all(MYSQLI_ASSOC);
$lstmt->close();

/* =========================================================
   AJAX: Render table rows + pager + meta + program options
   ========================================================= */

/* Program options HTML */
ob_start(); ?>
<option value="0">
  <?= $fltDept ? 'All Programs in Department' : 'Select Department first' ?>
</option>
<?php if ($fltDept): foreach ($programs as $p): ?>
  <option value="<?= (int)$p['programID'] ?>" <?= $fltProgram===(int)$p['programID'] ? 'selected' : '' ?>>
    <?= h($p['programName']) ?>
  </option>
<?php endforeach; endif; ?>
<?php
$programOptions_html = ob_get_clean();

/* Rows HTML */
ob_start();
if ($rows): foreach ($rows as $r):
  $statusDisplay = (strcasecmp($r['researchStatus'],'Publish')===0) ? 'Published' : 'Unpublished';
  $absUrl = pdf_url($r['abstractPDF']   ?? '', $base_url);
  $manUrl = pdf_url($r['manuscriptPDF'] ?? '', $base_url);

  $fullAuthors  = (string)($r['authors'] ?? '');
  $authorsShort = authors_et_al($fullAuthors);
?>
<tr class="row-card">
  <td data-label="Title"><?= h($r['researchTitle']) ?></td>

  <td class="d-none d-md-table-cell" data-label="Authors">
    <span title="<?= h($fullAuthors) ?>"><?= h($authorsShort) ?></span>
  </td>

  <td data-label="Department"><?= h($r['departmentName']) ?></td>

  <td class="d-none d-sm-table-cell" data-label="Program">
    <?= h($r['programName']) ?>
  </td>

  <td class="text-center" data-label="Year"><?= (int)$r['researchYear'] ?></td>

  <td class="d-none d-lg-table-cell" data-label="Adviser"><?= h($r['adviserName']) ?></td>

  <td class="text-center" data-label="Status">
    <span class="fw-bold <?= ($statusDisplay==='Published'?'text-success':'text-warning') ?>">
      <?= $statusDisplay ?>
    </span>
  </td>

  <td class="d-none d-lg-table-cell" data-label="Tags">
    <?php if (!empty($r['tags'])): ?>
      <?php foreach (explode(' | ', $r['tags']) as $tag): ?>
        <span class="text-info fw-bold mr-2">#<?= h(trim($tag)) ?></span>
      <?php endforeach; ?>
    <?php else: ?>
      <span class="text-muted">None</span>
    <?php endif; ?>
  </td>

  <td class="text-center" data-label="Actions">
    <div class="d-flex flex-wrap justify-content-center">
      <?php if ($absUrl): ?>
        <a href="<?= h($absUrl) ?>" target="_blank" rel="noopener"
           class="btn btn-sm btn-primary btn-doc mr-1 mb-1 js-log-abstract"
           data-log-id="<?= (int)$r['researchID'] ?>">
          <i class="fas fa-file-pdf mr-1"></i> Abstract
        </a>
      <?php else: ?>
        <span class="badge badge-light border mb-1 d-inline-block btn-doc mr-1">No Abstract</span>
      <?php endif; ?>

      <?php if ($manUrl): ?>
        <a href="<?= h($manUrl) ?>" target="_blank" rel="noopener"
           class="btn btn-sm btn-secondary btn-doc mb-1">
          <i class="fas fa-file-alt mr-1"></i> Manuscript
        </a>
      <?php else: ?>
        <span class="badge badge-light border d-inline-block btn-doc mb-1">No Manuscript</span>
      <?php endif; ?>
    </div>
  </td>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="9" class="text-center text-muted">No records found.</td></tr>
<?php endif;
$tbody_html = ob_get_clean();

/* Meta text */
$meta_html = 'Page ' . (int)$page . ' of ' . (int)$invTotalPages .
             ' • Showing ' . (int)$perPage . '/page' .
             ' • Total ' . number_format($invTotal);

/* Pager HTML (clean URLs without ajax param) */
ob_start();

$qsPrev = $_GET; unset($qsPrev['ajax']);
$qsPrev['page_size'] = $perPage;
$qsPrev['page'] = max(1, $page - 1);
$prevUrl = basename(__FILE__) . '?' . http_build_query($qsPrev);

$qsNext = $_GET; unset($qsNext['ajax']);
$qsNext['page_size'] = $perPage;
$qsNext['page'] = min($invTotalPages, $page + 1);
$nextUrl = basename(__FILE__) . '?' . http_build_query($qsNext);
?>
<nav class="mt-3">
  <ul class="pagination justify-content-end mb-0 flex-wrap">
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
<?php
$pager_html = ob_get_clean();

/* AJAX response */
if (isset($_GET['ajax']) && (string)($_GET['ajax'] ?? '') === '1') {
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode([
    'tbody'          => $tbody_html,
    'pager'          => $pager_html,
    'meta'           => $meta_html,
    'programOptions' => $programOptions_html,
  ]);
  exit;
}

/* ==========================UI includes========================== */
$extra_css[] = 'css/pages/head-research_by_department.css';

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>

<div id="mainContentScroll"
     data-endpoint="<?= h(basename(__FILE__)) ?>"
     data-log-endpoint="<?= h(basename(__FILE__)) ?>?action=log_view"
     data-max-q="100">
  <div class="container-fluid">

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
      <div class="mb-2">
        <h1 class="h3 font-weight-bold text-dark">
          <i class="fas fa-book-open mr-2 text-primary"></i>Research by Department
        </h1>
        <p class="text-muted mb-0">Browse, filter, and open PDFs across all departments</p>
      </div>
    </div>

    <!-- Filters -->
    <div class="card shadow mb-4">
      <div class="card-header py-3 d-flex justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary">
          <i class="fas fa-filter mr-2"></i>Filter
        </h6>
        <button class="btn btn-sm btn-link text-primary d-inline-flex align-items-center"
                type="button" data-toggle="collapse" data-target="#filterCollapse" aria-expanded="true">
          <i class="fas fa-chevron-down"></i><span class="sr-only">Toggle filters</span>
        </button>
      </div>

      <div class="collapse show" id="filterCollapse">
        <div class="card-body">
          <form id="filterForm" method="GET" class="row align-items-end">
            <input type="hidden" name="page" value="<?= (int)$page ?>">
            <input type="hidden" name="page_size" id="pageSizeHidden" value="<?= (int)$perPage ?>">

            <div class="col-12 col-md-6 col-lg-3 mb-3">
              <label class="form-label fw-bold">Department</label>
              <select name="department_id" class="form-control js-auto-submit">
                <option value="0">All Departments</option>
                <?php foreach ($departments as $d): ?>
                  <option value="<?= (int)$d['departmentID'] ?>" <?= $fltDept===(int)$d['departmentID']?'selected':'' ?>>
                    <?= h($d['departmentName']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12 col-md-6 col-lg-3 mb-3">
              <label class="form-label fw-bold">Program</label>
              <select name="program_id" id="programSelect" class="form-control js-auto-submit">
                <?= $programOptions_html ?>
              </select>
            </div>

            <div class="col-6 col-md-3 col-lg-2 mb-3">
              <label class="form-label fw-bold">Year From</label>
              <select name="year_from" id="yearFromSelect" class="form-control js-auto-submit">
                <?php for ($y = $nowYear; $y >= 2000; $y--): ?>
                  <option value="<?= (int)$y ?>" <?= $fltYearFrom===$y ? 'selected' : '' ?>><?= (int)$y ?></option>
                <?php endfor; ?>
              </select>
            </div>

            <div class="col-6 col-md-3 col-lg-2 mb-3">
              <label class="form-label fw-bold">Year To</label>
              <select name="year_to" id="yearToSelect" class="form-control js-auto-submit">
                <?php for ($y = $nowYear; $y >= 2000; $y--): ?>
                  <option value="<?= (int)$y ?>" <?= $fltYearTo===$y ? 'selected' : '' ?>><?= (int)$y ?></option>
                <?php endfor; ?>
              </select>
            </div>

            <div class="col-12 col-md-3 col-lg-2 mb-3">
              <label class="form-label fw-bold">Status</label>
              <select name="status" class="form-control js-auto-submit">
                <option value="">All</option>
                <option value="Published" <?= (strcasecmp($fltStatusIn,'Published')===0 || strcasecmp($fltStatusIn,'Publish')===0) ? 'selected' : '' ?>>
                  Published
                </option>
                <option value="Unpublished" <?= (strcasecmp($fltStatusIn,'Unpublished')===0 || strcasecmp($fltStatusIn,'Unpublish')===0) ? 'selected' : '' ?>>
                  Unpublished
                </option>
              </select>
            </div>

            <div class="col-12 col-md-9 mb-3">
              <label class="form-label fw-bold">Keyword</label>
              <input type="text" name="q" id="kwInput" class="form-control"
                     maxlength="100"
                     placeholder="Title, author, tag, adviser, program, department, or year…"
                     value="<?= h($q) ?>">
            </div>

            <div class="col-12 col-md-3 d-flex justify-content-end mb-3">
              <div class="w-100 d-flex">
                <a class="btn btn-outline-secondary btn-responsive flex-fill"
                   href="<?= h(basename(__FILE__)) ?>">Reset</a>
              </div>
            </div>
          </form>

          <div class="small text-muted mt-2">
            Tip: The form auto-applies as you type or change filters.
          </div>
        </div>
      </div>
    </div>

    <!-- Results -->
    <div class="card shadow mb-4" id="resultsCard">
      <div class="card-header py-3 d-flex flex-wrap justify-content-between align-items-center">
        <h6 class="m-0 font-weight-bold text-primary mb-2 mb-sm-0">
          <i class="fas fa-list-ul mr-2"></i>Results
        </h6>

        <div class="d-flex align-items-center flex-wrap">
          <span id="resultsMeta" class="mr-3 text-primary fw-bold mb-2 mb-sm-0">
            <?= h($meta_html) ?>
          </span>

          <form method="GET" class="form-inline" id="pageSizeForm">
            <input type="hidden" name="department_id" value="<?= (int)$fltDept ?>">
            <input type="hidden" name="program_id"    value="<?= (int)$fltProgram ?>">
            <input type="hidden" name="year_from"     value="<?= (int)$fltYearFrom ?>">
            <input type="hidden" name="year_to"       value="<?= (int)$fltYearTo ?>">
            <input type="hidden" name="status"        value="<?= h($fltStatusIn) ?>">
            <input type="hidden" name="q"             value="<?= h($q) ?>">
            <input type="hidden" name="page"          value="1">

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
        <div class="table-responsive">
          <table class="table table-bordered table-hover responsive-table">
            <thead class="thead-light">
              <tr>
                <th>Title</th>
                <th class="d-none d-md-table-cell">Authors</th>
                <th>Department</th>
                <th class="d-none d-sm-table-cell">Program</th>
                <th class="text-center">Year</th>
                <th class="d-none d-lg-table-cell">Adviser</th>
                <th class="text-center">Status</th>
                <th class="d-none d-lg-table-cell">Tags</th>
                <th class="text-center" style="width: 220px;">Actions</th>
              </tr>
            </thead>

            <tbody id="resultsTbody">
              <?= $tbody_html ?>
            </tbody>
          </table>
        </div>

        <div id="resultsPager">
          <?= $pager_html ?>
        </div>
      </div>
    </div>

  </div><!-- /.container-fluid -->
</div><!-- /#mainContentScroll -->

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Page JS -->
<script src="<?= $base_url ?>js/pages/head-research_by_department.js"></script>

