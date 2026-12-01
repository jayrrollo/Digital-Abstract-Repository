<?php
// coor-activity_logs.php - Research Coordinator Activity Logs (SB-Admin style)
// Tabs: Department Research Logs (AJAX live search), My Account Logs (no search)
// ✅ UPDATED: JS moved to /js/pages/coor-activity_logs.js
// ✅ UPDATED: Scroll-only-main-content CSS moved to external CSS

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/services/activity_logs_service.php';

/* ---------- Access control: Research Coordinator ONLY ---------- */
$role     = $_SESSION['role']     ?? '';
$username = $_SESSION['username'] ?? '';
if (!$username || $role !== 'Research Coordinator') { header('Location: login.php'); exit(); }

/* ---------- Helpers (keep old names but delegate to service) ---------- */
function h($s){ return al_h($s); }
function badge_for_action($act){ return al_badge_for_action($act); }
function badge_for_type($t){ return al_badge_for_type($t); }

/* ---------- Logging helper for profile/password (to be called by handlers) ---------- */
if (!function_exists('log_user_activity')) {
  function log_user_activity(mysqli $conn, int $userID, int $performedBy, string $type, string $details=''): void {
    $type = strtoupper(trim($type));
    $details = trim($details);
    if ($stmt = $conn->prepare("
      INSERT INTO tbl_userActivityLogs (userID, performedBy, activityType, activityDetails, activityAt)
      VALUES (?, ?, ?, ?, NOW())
    ")) {
      $stmt->bind_param('iiss', $userID, $performedBy, $type, $details);
      $stmt->execute();
      $stmt->close();
    }
  }
}

/* ---------- Resolve Coordinator's userID + department ---------- */
$userID = 0;
$coordDeptId = 0;
$u = $conn->prepare("SELECT userID, departmentID FROM tbl_users WHERE userName=? LIMIT 1");
$u->bind_param('s', $username);
$u->execute();
if ($resU = $u->get_result()) {
  if ($ud = $resU->fetch_assoc()) {
    $userID      = (int)($ud['userID'] ?? 0);
    $coordDeptId = (int)($ud['departmentID'] ?? 0);
  }
}
$u->close();

/* ---------- Tab state persistence ---------- */
$pageName = basename(__FILE__);
$tab = $_GET['tab'] ?? session_tab_get($pageName, 'research');
if (isset($_GET['tab'])) {
  session_tab_set($pageName, $tab);
}
if (!in_array($tab, ['research','account'], true)) $tab = 'research';

$qR = trim($_GET['qR'] ?? '');
$pageR    = max(1, (int)($_GET['pageR'] ?? 1));
$perPageR = 10;

$pageU     = max(1, (int)($_GET['pageU'] ?? 1));
$perPageU  = 10;
$maxPagesU = 5;
$maxKeepU  = $perPageU * $maxPagesU;

/* ---------- Research logs (dept-locked) ---------- */
$research = al_fetch_research_logs($conn, [
  'deptId'          => (int)$coordDeptId,
  'forceDept'       => true,
  'q'               => $qR,
  'page'            => $pageR,
  'perPage'         => $perPageR,
  'includeDeptName' => false,
]);

$totalR       = (int)$research['total'];
$totalPagesR  = (int)$research['totalPages'];
$rowsR        = $research['rows'];

$rowsR_html  = al_render_research_rows($rowsR, 'coor');
$pagerR_html = al_render_prev_next_pager($_GET, (int)$pageR, (int)$totalPagesR, 'pageR');

/* ---------- My Account Logs: prune then page ---------- */
$totalU = 0;
$rowsU  = [];
$totalPagesU = 1;

if ($userID) {
  al_prune_user_activity_scope($conn, (int)$userID, (int)$maxKeepU);

  $userlogs = al_fetch_user_activity_logs($conn, [
    'scopeUserId' => (int)$userID,
    'q'           => '',        // coordinator tab has no search
    'page'        => (int)$pageU,
    'perPage'     => (int)$perPageU,
    'joinUsers'   => false,
  ]);

  $totalU      = (int)$userlogs['total'];
  $rowsU       = $userlogs['rows'];
  $totalPagesU = max(1, min($maxPagesU, (int)$userlogs['totalPages']));

  if ($pageU > $totalPagesU) $pageU = $totalPagesU;
}

/* ---------- AJAX response (rows + pager as JSON) for Research tab ---------- */
if (isset($_GET['ajax']) && ($_GET['tab'] ?? 'research') === 'research') {
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode([
    'rows'  => $rowsR_html,
    'pager' => $pagerR_html,
  ]);
  exit();
}

/* ---------- Full page render ---------- */

// Page settings for header.php
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';
$page_title = 'Coordinator | Activity Logs';
$extra_css  = [
  'css/pages/activity_logs.shared.css',
  'css/pages/coor-activity_logs.css',
  'css/pages/activity_logs.scroll.css', // ✅ new external CSS for scroll-only-main-content
];

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>

<div id="mainContentScroll" data-endpoint="<?= h(basename(__FILE__)) ?>">
  <div class="container-fluid">

    <!-- Page Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
      <div class="mb-0">
        <h1 class="h3 font-weight-bold text-dark">
          <i class="fas fa-clipboard-list mr-2 text-primary"></i>Activity Logs
        </h1>
        <p class="text-muted mb-0">Real-time record of research updates and events</p>
      </div>
    </div>

    <?php if(!$coordDeptId): ?>
      <div class="alert alert-warning auto-dismiss">Your account is not assigned to a department. Please contact the Research Head.</div>
    <?php endif; ?>

    <!-- Tabs -->
    <div class="card mb-3">
      <div class="card-header d-flex align-items-center justify-content-between">
        <div class="nav nav-tabs card-header-tabs">
          <a class="nav-item nav-link <?= $tab==='research'?'active':'' ?>" href="?tab=research">
            <i class="fas fa-building mr-2"></i>Department Research Logs
          </a>
          <a class="nav-item nav-link <?= $tab==='account'?'active':'' ?>" href="?tab=account">
            <i class="fas fa-user-circle mr-2"></i>My Account Logs
          </a>
        </div>
      </div>

      <?php if ($tab==='research'): ?>
      <div class="card-body">
        <form class="form-inline flex-wrap" method="GET" action="<?= h(basename(__FILE__)) ?>" id="filterFormR" style="gap:12px;">
          <input type="hidden" name="tab" value="research">

          <div class="input-group mb-2" style="min-width:320px; flex:1 1 380px;">
            <div class="input-group-prepend">
              <span class="input-group-text bg-light"><i class="fas fa-search text-primary"></i></span>
            </div>
            <input type="search" name="qR" id="searchInputR" value="<?= h($qR) ?>" class="form-control"
                   placeholder="Search: when, action, details, research (title/ID/year)">
          </div>

          <input type="hidden" name="pageR" id="pageFieldR" value="<?= (int)$pageR ?>">
          <button type="button" id="btnClearR" class="btn btn-outline-secondary ml-auto mb-2" <?= ($qR===''?'disabled':'') ?>>Clear</button>
        </form>
      </div>
      <?php endif; ?>
    </div>

    <?php if ($tab==='research'): ?>
      <div class="card shadow mb-4">
        <div class="card-header py-3">
          <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-database mr-2"></i>Department Research Activity</h6>
          <div class="small text-muted">Search across: when (date/time), action, details, title/ID/year.</div>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table table-bordered table-hover mb-0">
              <thead class="thead-light">
                <tr>
                  <th style="width: 180px;">When</th>
                  <th class="text-center" style="width: 130px;">Action</th>
                  <th>Details</th>
                  <th style="width: 35%;">Research</th>
                </tr>
              </thead>
              <tbody id="researchLogsBody">
                <?= $rowsR_html ?>
              </tbody>
            </table>
          </div>

          <div id="pagerR">
            <?= $pagerR_html ?>
          </div>
        </div>
      </div>

    <?php else: ?>
      <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
          <div>
            <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-user-shield mr-2"></i>My Account Activity</h6>
            <div class="small text-muted">Shows your latest activity (older entries auto-pruned to the last <?= (int)$maxKeepU ?> logs).</div>
          </div>
          <div class="text-muted small">
            Page size: <?= (int)$perPageU ?> • Max pages: <?= (int)$maxPagesU ?>
          </div>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table table-bordered table-hover mb-0">
              <thead class="thead-light">
                <tr>
                  <th style="width: 180px;">When</th>
                  <th class="text-center" style="width: 140px;">Type</th>
                  <th>Details</th>
                </tr>
              </thead>
              <tbody>
                <?php if ($rowsU): foreach ($rowsU as $U):
                  $badge = badge_for_type($U['activityType'] ?? '');
                ?>
                <tr>
                  <td data-label="When" class="align-middle"><span class="text-muted"><i class="far fa-clock mr-1"></i><?= h($U['activityAt'] ?? '') ?></span></td>
                  <td data-label="Type" class="align-middle text-center text-nowrap">
                    <span class="badge badge-<?= h($badge) ?>"><?= h(strtoupper($U['activityType'] ?? '')) ?></span>
                  </td>
                  <td data-label="Details" class="text-muted align-middle"><?= h($U['activityDetails'] ?? '') ?></td>
                </tr>
                <?php endforeach; else: ?>
                <tr>
                  <td colspan="3" class="text-center text-muted py-4">
                    <i class="fas fa-inbox fa-2x mb-2"></i>
                    <div class="mt-1">No account logs found.</div>
                  </td>
                </tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <?php if ($totalU > 0): ?>
          <nav class="mt-3">
            <ul class="pagination justify-content-end mb-0">
              <?php
                $prevU = max(1, $pageU-1);
                $nextU = min($totalPagesU, $pageU+1);
                $qsBaseU = ['tab'=>'account'];
                $qsPrevU = http_build_query(array_merge($qsBaseU,['pageU'=>$prevU]));
                $qsNextU = http_build_query(array_merge($qsBaseU,['pageU'=>$nextU]));
              ?>
              <li class="page-item <?= $pageU<=1?'disabled':'' ?>">
                <a class="page-link" href="<?= $pageU<=1 ? '#' : ('?'.$qsPrevU) ?>">Prev</a>
              </li>
              <li class="page-item disabled">
                <span class="page-link">Page <?= (int)$pageU ?> of <?= (int)$totalPagesU ?></span>
              </li>
              <li class="page-item <?= $pageU>=$totalPagesU?'disabled':'' ?>">
                <a class="page-link" href="<?= $pageU >= $totalPagesU ? '#' : ('?'.$qsNextU) ?>">Next</a>
              </li>
            </ul>
          </nav>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

  </div><!-- /.container-fluid -->
</div><!-- /#mainContentScroll -->

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Page-only JS -->
<script src="<?= $base_url ?>js/pages/coor-activity_logs.js"></script>
