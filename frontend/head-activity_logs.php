<?php
// head-activity_logs.php - Research Head Activity Logs (SB-Admin style)
// Tabs:
//   1) All Research Logs (LIVE search + AJAX pagination; optional Dept filter)
//   2) All User Activity Logs (server paging; ✅ NO search)
//
// ✅ Updates:
//   - Research tab: limit search input to 50 chars (front + back)
//   - Userlogs tab: removed search bar + removed Search button + removed backend searching

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';

/* ---------- Access control: Research Head ONLY ---------- */
$role     = $_SESSION['role']     ?? '';
$username = $_SESSION['username'] ?? '';
if (!$username || $role !== 'Research Head') { header('Location: login.php'); exit(); }

/* ---------- Helpers ---------- */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function badge_for_action($act){
  $a = strtoupper(trim((string)$act));
  if (in_array($a, ['CREATE','UPLOAD'])) return 'success';
  if (in_array($a, ['EDIT','UPDATE','RENAME'])) return 'info';
  if (in_array($a, ['DELETE','REMOVE'])) return 'danger';
  if (in_array($a, ['ARCHIVE','RESTORE','PUBLISH','UNPUBLISH'])) return 'warning';
  return 'secondary';
}
function badge_for_type($t){
  $a = strtoupper(trim((string)$t));
  if ($a === 'LOGIN' || $a === 'LOGOUT') return 'primary';
  if (in_array($a, ['PROFILE_UPDATE','PASSWORD_CHANGE'])) return 'info';
  if (in_array($a, ['CREATE','UPDATE'])) return 'success';
  if ($a === 'DELETE') return 'danger';
  return 'secondary';
}

/* ---------- Fetch Departments for filter dropdown ---------- */
$departments = [];
if ($rs = $conn->query("SELECT departmentID AS id, departmentName AS name FROM tbl_departments ORDER BY departmentName ASC")) {
  while ($row = $rs->fetch_assoc()) $departments[] = $row;
  $rs->close();
}

/* ---------- Tab state persistence ---------- */
$pageName = basename(__FILE__);
$tab = $_GET['tab'] ?? session_tab_get($pageName, 'research');
if (isset($_GET['tab'])) {
  session_tab_set($pageName, $tab);
}
if (!in_array($tab, ['research','userlogs'], true)) $tab = 'research';

/* Research logs inputs */
$qR       = trim($_GET['qR'] ?? '');
$qR       = mb_substr($qR, 0, 50, 'UTF-8'); // ✅ backend hard limit to 50
$deptR    = (int)($_GET['deptR'] ?? 0);
$pageR    = max(1, (int)($_GET['pageR'] ?? 1));
$perPageR = 10;
$offR     = ($pageR-1)*$perPageR;

/* User activity logs inputs (✅ no search anymore) */
$pageU    = max(1, (int)($_GET['pageU'] ?? 1));
$perPageU = 10;
$offU     = ($pageU-1)*$perPageU;

/* ---------- Query: All Research Logs (optional dept filter; multi-field search) ---------- */
$totalR = 0; $rowsR = [];
{
  $where  = " 1=1 ";
  $typesC = '';
  $valsC  = [];

  if ($deptR > 0) {
    $where  .= " AND r.departmentID=? ";
    $typesC .= 'i'; $valsC[] = $deptR;
  }

  if ($qR !== '') {
    $needle = '%'.strtolower($qR).'%';
    $where  .= " AND (
        LOWER(rl.action) LIKE ?
        OR LOWER(rl.details) LIKE ?
        OR LOWER(r.researchTitle) LIKE ?
        OR LOWER(d.departmentName) LIKE ?
        OR DATE_FORMAT(rl.loggedAt, '%Y-%m-%d %H:%i:%s') LIKE ?
        OR CAST(rl.researchID AS CHAR) LIKE ?
        OR CAST(r.researchYear AS CHAR) LIKE ?
    ) ";
    $typesC .= 'sssssss';
    array_push($valsC, $needle, $needle, $needle, $needle, $needle, $needle, $needle);
  }

  $sqlCountR = "SELECT COUNT(*) AS cnt
                FROM tbl_researchLogs rl
                LEFT JOIN tbl_research r ON r.researchID = rl.researchID
                LEFT JOIN tbl_departments d ON d.departmentID = r.departmentID
                WHERE {$where}";
  if ($stc = $conn->prepare($sqlCountR)) {
    if ($typesC) { $stc->bind_param($typesC, ...$valsC); }
    $stc->execute();
    if ($rc = $stc->get_result()) $totalR = (int)($rc->fetch_assoc()['cnt'] ?? 0);
    $stc->close();
  }

  $typesL = $typesC . 'ii';
  $valsL  = array_merge($valsC, [$offR, $perPageR]);

  $sqlListR = "SELECT rl.logID, rl.researchID, rl.userID, rl.action, rl.details, rl.loggedAt,
                      COALESCE(r.researchTitle,'') AS researchTitle, r.researchYear,
                      r.departmentID, COALESCE(d.departmentName,'') AS departmentName
               FROM tbl_researchLogs rl
               LEFT JOIN tbl_research r ON r.researchID = rl.researchID
               LEFT JOIN tbl_departments d ON d.departmentID = r.departmentID
               WHERE {$where}
               ORDER BY rl.loggedAt DESC, rl.logID DESC
               LIMIT ?, ?";
  if ($stl = $conn->prepare($sqlListR)) {
    if ($typesC) { $stl->bind_param($typesL, ...$valsL); }
    else { $stl->bind_param('ii', $offR, $perPageR); }
    $stl->execute();
    if ($rl = $stl->get_result()) $rowsR = $rl->fetch_all(MYSQLI_ASSOC);
    $stl->close();
  }
}
$totalPagesR = max(1, (int)ceil($totalR / $perPageR));

/* ---------- Query: All User Activity Logs (✅ NO SEARCH) ---------- */
$totalU = 0; $rowsU = [];
{
  $sqlCountU = "SELECT COUNT(*) AS cnt FROM tbl_userActivityLogs ual";
  if ($ru = $conn->query($sqlCountU)) {
    $totalU = (int)($ru->fetch_assoc()['cnt'] ?? 0);
    $ru->close();
  }

  $sqlListU = "SELECT ual.activityID, ual.userID, ual.performedBy, ual.activityType, ual.activityDetails, ual.activityAt,
                      COALESCE(u1.userName,'') AS targetUser,
                      COALESCE(u2.userName,'') AS actorUser
               FROM tbl_userActivityLogs ual
               LEFT JOIN tbl_users u1 ON u1.userID = ual.userID
               LEFT JOIN tbl_users u2 ON u2.userID = ual.performedBy
               ORDER BY ual.activityAt DESC, ual.activityID DESC
               LIMIT ?, ?";
  if ($slu = $conn->prepare($sqlListU)) {
    $slu->bind_param('ii', $offU, $perPageU);
    $slu->execute();
    if ($lu = $slu->get_result()) $rowsU = $lu->fetch_all(MYSQLI_ASSOC);
    $slu->close();
  }
}
$totalPagesU = max(1, (int)ceil($totalU / $perPageU));

/* ---------- Render Research rows & pager (for initial + AJAX) ---------- */
ob_start();
if($rowsR):
  foreach($rowsR as $L):
    $badge = badge_for_action($L['action'] ?? '');
    $title = trim((string)($L['researchTitle'] ?? ''));
    $info  = $title !== '' ? $title : 'Untitled';
    $year  = (int)($L['researchYear'] ?? 0);
    $deptN = trim((string)($L['departmentName'] ?? ''));
?>
<tr>
  <td data-label="When" class="align-middle">
    <span class="text-muted"><i class="far fa-clock mr-1"></i><?= h($L['loggedAt'] ?? '') ?></span>
  </td>
  <td data-label="Action" class="align-middle text-center text-nowrap">
    <span class="badge badge-<?= h($badge) ?>"><?= h(strtoupper($L['action'] ?? '')) ?></span>
  </td>
  <td data-label="Details" class="text-muted align-middle"><?= h($L['details'] ?? '') ?></td>
  <td data-label="Research" class="align-middle">
    <div class="font-weight-bold"><?= h($info) ?></div>
    <div class="text-muted small">
      <?php if ($deptN!==''): ?><span class="mr-2"><i class="fas fa-building mr-1"></i><?= h($deptN) ?></span><?php endif; ?>
      <?php if ($year): ?><span class="mr-2"><i class="fas fa-calendar-alt mr-1"></i><?= (int)$year ?></span><?php endif; ?>
    </div>
  </td>
</tr>
<?php
  endforeach;
else:
?>
<tr>
  <td colspan="4" class="text-center text-muted py-4">
    <i class="fas fa-inbox fa-2x mb-2"></i>
    <div class="mt-1">No research logs found.</div>
  </td>
</tr>
<?php
endif;
$rowsR_html = ob_get_clean();

ob_start();
if($totalPagesR>1):
  $qs = $_GET;
  unset($qs['ajax']);
  $prev=max(1,$pageR-1); $next=min($totalPagesR,$pageR+1);
  $qs['pageR']=$prev; $prevUrl='?'.http_build_query($qs);
  $qs['pageR']=$next; $nextUrl='?'.http_build_query($qs);
?>
<nav class="mt-3">
  <ul class="pagination justify-content-end mb-0">
    <li class="page-item <?= $pageR<=1?'disabled':'' ?>">
      <a class="page-link" href="<?= $pageR<=1?'#':$prevUrl ?>" data-page="<?= $prev ?>">Prev</a>
    </li>
    <li class="page-item disabled">
      <span class="page-link">Page <?= $pageR ?> of <?= $totalPagesR ?></span>
    </li>
    <li class="page-item <?= $pageR>=$totalPagesR?'disabled':'' ?>">
      <a class="page-link" href="<?= $pageR >= $totalPagesR ? '#' : $nextUrl ?>" data-page="<?= $next ?>">Next</a>
    </li>
  </ul>
</nav>
<?php
endif;
$pagerR_html = ob_get_clean();

/* ---------- AJAX response for Research tab ONLY ---------- */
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
$page_title = 'Head | Activity Logs';
$extra_css  = ['css/pages/head-activity_logs.css'];

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>

<div id="mainContentScroll">
  <!-- ✅ this gives JS the endpoint without inline PHP inside JS file -->
  <div id="headActivityLogsApp" data-endpoint="<?= h(basename(__FILE__)) ?>"></div>

  <div class="container-fluid">

    <!-- Page Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
      <div class="mb-0">
        <h1 class="h3 font-weight-bold text-dark">
          <i class="fas fa-clipboard-list mr-2 text-primary"></i>Head Activity Logs
        </h1>
        <p class="text-muted mb-0">Organization-wide view of research updates and user activities</p>
      </div>
    </div>

    <!-- Tabs -->
    <div class="card mb-3">
      <div class="card-header d-flex align-items-center justify-content-between">
        <div class="nav nav-tabs card-header-tabs">
          <a class="nav-item nav-link <?= $tab==='research'?'active':'' ?>" href="?tab=research">
            <i class="fas fa-database mr-2"></i>All Research Logs
          </a>
          <a class="nav-item nav-link <?= $tab==='userlogs'?'active':'' ?>" href="?tab=userlogs">
            <i class="fas fa-user-shield mr-2"></i>All User Activity Logs
          </a>
        </div>
      </div>

      <?php if ($tab==='research'): ?>
      <div class="card-body">
        <form class="form-inline flex-wrap" method="GET" action="<?= h(basename(__FILE__)) ?>" id="filterFormR" style="gap:12px;">
          <input type="hidden" name="tab" value="research">

          <div class="input-group mb-2" style="min-width:320px; flex:1 1 420px;">
            <input type="search"
                   name="qR"
                   id="searchInputR"
                   maxlength="50"
                   value="<?= h($qR) ?>"
                   class="form-control"
                   placeholder="Live search: when, action, details, research (title/ID/year), department">
          </div>

          <div class="form-group mb-2 ml-sm-2">
            <select name="deptR" id="deptFilterR" class="form-control">
              <option value="0">All Departments</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['id'] ?>" <?= $deptR===(int)$d['id']?'selected':'' ?>><?= h($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <input type="hidden" name="pageR" id="pageFieldR" value="<?= (int)$pageR ?>">

          <button type="button" id="btnClearR" class="btn btn-outline-secondary ml-auto mb-2"
                  <?= ($qR==='' && $deptR===0 ? 'disabled' : '') ?>>Clear</button>
        </form>
        <small class="text-muted">Max 50 characters</small>
      </div>
      <?php endif; ?>
    </div>

    <!-- Tables -->
    <?php if ($tab==='research'): ?>
      <div class="card shadow mb-4">
        <div class="card-header py-3">
          <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-database mr-2"></i>All Research Activity</h6>
          <div class="small text-muted">Search across: when, action, details, title/ID/year, department.</div>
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
            <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-user-shield mr-2"></i>All User Activity</h6>
            <div class="small text-muted">Organization-wide account activity (no search filter).</div>
          </div>
          <div class="text-muted small">Page size: <?= (int)$perPageU ?></div>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table table-bordered table-hover mb-0">
              <thead class="thead-light">
                <tr>
                  <th style="width: 180px;">When</th>
                  <th class="text-center" style="width: 140px;">Type</th>
                  <th style="width: 18%;">User</th>
                  <th style="width: 18%;">Performed By</th>
                  <th>Details</th>
                </tr>
              </thead>
              <tbody>
                <?php if ($rowsU): foreach ($rowsU as $U):
                  $badge = badge_for_type($U['activityType'] ?? '');
                ?>
                <tr>
                  <td data-label="When" class="align-middle">
                    <span class="text-muted"><i class="far fa-clock mr-1"></i><?= h($U['activityAt'] ?? '') ?></span>
                  </td>
                  <td data-label="Type" class="align-middle text-center text-nowrap">
                    <span class="badge badge-<?= h($badge) ?>"><?= h(strtoupper($U['activityType'] ?? '')) ?></span>
                  </td>
                  <td data-label="User" class="align-middle"><?= h($U['targetUser'] ?: '-') ?></td>
                  <td data-label="Actor" class="align-middle"><?= h($U['actorUser'] ?: '-') ?></td>
                  <td data-label="Details" class="text-muted align-middle"><?= h($U['activityDetails'] ?? '') ?></td>
                </tr>
                <?php endforeach; else: ?>
                <tr>
                  <td colspan="5" class="text-center text-muted py-4">
                    <i class="fas fa-inbox fa-2x mb-2"></i>
                    <div class="mt-1">No user activity logs found.</div>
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
                $qsBaseU = ['tab'=>'userlogs'];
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

  </div>
</div>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Page JS (separated) -->
<script src="<?= h($base_url) ?>js/pages/head-activity_logs.js"></script>
