<?php
// adviser_management.php - Research Adviser Profiles & Specializations
//
// Lets the Research Head (all departments) and Research Coordinators
// (their own department) review every research adviser the system has
// identified from uploaded research, see the specializations derived
// from the studies each adviser supervised, declare/verify official
// specializations, fix display names, mark advisers inactive, merge
// duplicate name variants, and test the adviser recommender.
//
// Advisers are detected automatically from tbl_research.adviserName on
// every load (see includes/adviser_engine.php), so newly uploaded
// research needs no extra step.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/adviser_engine.php';

$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['username']) || !in_array($role, ['Research Head', 'Research Coordinator'], true)) {
    header('Location: login.php');
    exit;
}
$isHead       = ($role === 'Research Head');
$myDeptID     = 0;
$currentUser  = app_current_user_id();

/* Resolve the signed-in user's ID and department from tbl_users (same
   approach as coor-manage_research.php; the department is not kept in
   the session). */
if ($u = $conn->prepare("SELECT userID, departmentID FROM tbl_users WHERE userName = ? LIMIT 1")) {
  $u->bind_param('s', $_SESSION['username']);
  $u->execute();
  if ($ud = $u->get_result()->fetch_assoc()) {
    $myDeptID = (int)($ud['departmentID'] ?? 0);
    if ($currentUser <= 0) $currentUser = (int)$ud['userID'];
  }
  $u->close();
}
$page_title   = ($isHead ? 'Research Head' : 'Research Coordinator') . ' | Adviser Profiles';
$extra_css    = ['css/pages/adviser_management.css'];
$categories   = adviser_category_list();

/** Can the current user manage this adviser? */
function am_can_manage(array $adviser, bool $isHead, int $myDeptID): bool {
  if ($isHead) return true;
  return $myDeptID > 0 && (int)($adviser['departmentID'] ?? 0) === $myDeptID;
}

/* ---------- Ensure tables exist ---------- */
$tablesReady = false;
try { $tablesReady = adviser_ensure_tables($conn); } catch (Throwable $e) { $tablesReady = false; }

/* ---------- POST actions (PRG) ---------- */
/* ---------- Repair (Research Head only) ----------
   Runs before anything reads the adviser tables, because a table with
   the wrong structure would make those reads fail. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'repair_tables') {
  csrf_verify();
  if (!$isHead) {
    $_SESSION['nav_flash'] = ['type' => 'danger', 'msg' => 'Only the Research Head can repair the adviser tables.'];
  } else {
    $rep = adviser_repair_tables($conn);
    if ($rep['ok']) {
      $renamedTxt = $rep['renamed']
        ? ' Old tables were kept as: ' . implode(', ', array_values($rep['renamed'])) . '.'
        : '';
      $_SESSION['nav_flash'] = ['type' => 'success',
        'msg' => "Adviser tables repaired. {$rep['created']} adviser(s) detected from uploaded research.{$renamedTxt}"];
      if ($currentUser > 0) {
        app_log_user($conn, $currentUser, $currentUser, 'ADVISER_REPAIR',
          'Repaired adviser tables' . ($rep['renamed'] ? ' (renamed ' . implode(', ', array_keys($rep['renamed'])) . ')' : ''));
      }
    } else {
      $_SESSION['nav_flash'] = ['type' => 'danger', 'msg' => 'Repair failed: ' . $rep['error']];
    }
  }
  header('Location: adviser_management.php');
  exit;
}

if ($tablesReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_verify();
  $action = $_POST['action'] ?? '';
  $advisersNow = adviser_load_advisers($conn);
  $msg = ['type' => 'danger', 'msg' => 'Nothing was changed.'];

  try {
    if ($action === 'update') {
      $aid = (int)($_POST['adviserID'] ?? 0);
      $adv = $advisersNow[$aid] ?? null;
      if (!$adv || !am_can_manage($adv, $isHead, $myDeptID)) {
        $msg = ['type' => 'danger', 'msg' => 'You can only edit advisers in your own department.'];
      } else {
        $name   = trim((string)($_POST['adviserName'] ?? ''));
        $name   = mb_substr(preg_replace('/\s+/u', ' ', $name), 0, 150, 'UTF-8');
        $status = (($_POST['adviserStatus'] ?? 'Active') === 'Inactive') ? 'Inactive' : 'Active';
        $dept   = $isHead ? (int)($_POST['departmentID'] ?? 0) : (int)$adv['departmentID'];
        $deptOrNull = $dept > 0 ? $dept : null;
        $declared = isset($_POST['specializations']) && is_array($_POST['specializations']) ? $_POST['specializations'] : [];

        if ($name === '') {
          $msg = ['type' => 'danger', 'msg' => 'Adviser name cannot be empty.'];
        } else {
          $u = $conn->prepare("UPDATE tbl_advisers SET adviserName = ?, departmentID = ?, adviserStatus = ? WHERE adviserID = ?");
          $u->bind_param('sisi', $name, $deptOrNull, $status, $aid);
          $u->execute();
          $u->close();

          // The edited display name also becomes a recognized variant.
          $newKey = adviser_name_key($name);
          if ($newKey !== '') {
            $k = $conn->prepare("INSERT IGNORE INTO tbl_adviseralias (aliasKey, adviserID) VALUES (?, ?)");
            $k->bind_param('si', $newKey, $aid);
            $k->execute();
            $k->close();
          }

          // Verified specializations must belong to the adviser's school.
          $deptNameForSpecs = $deptOrNull ? categorizer_department_name($conn, (int)$deptOrNull) : null;
          $allowedSpecs     = adviser_category_list($deptNameForSpecs);
          adviser_save_declared($conn, $aid, $declared, $currentUser, $deptNameForSpecs);
          if ($currentUser > 0) {
            app_log_user($conn, $currentUser, $currentUser, 'ADVISER_UPDATE',
              "Updated adviser profile: {$name} (status {$status}; specializations: " . (implode(', ', array_intersect($declared, $allowedSpecs)) ?: 'none') . ')');
          }
          $msg = ['type' => 'success', 'msg' => "Saved {$name}."];
        }
      }
    } elseif ($action === 'merge') {
      $src = (int)($_POST['sourceID'] ?? 0);
      $dst = (int)($_POST['targetID'] ?? 0);
      $a = $advisersNow[$src] ?? null;
      $b = $advisersNow[$dst] ?? null;
      if (!$a || !$b || $src === $dst) {
        $msg = ['type' => 'danger', 'msg' => 'Choose two different advisers to merge.'];
      } elseif (!am_can_manage($a, $isHead, $myDeptID) || !am_can_manage($b, $isHead, $myDeptID)) {
        $msg = ['type' => 'danger', 'msg' => 'You can only merge advisers in your own department.'];
      } elseif (adviser_merge($conn, $src, $dst)) {
        if ($currentUser > 0) {
          app_log_user($conn, $currentUser, $currentUser, 'ADVISER_MERGE', "Merged adviser \"{$a['name']}\" into \"{$b['name']}\"");
        }
        $msg = ['type' => 'success', 'msg' => "Merged \"{$a['name']}\" into \"{$b['name']}\". Their research is now listed under one adviser."];
      } else {
        $msg = ['type' => 'danger', 'msg' => 'Merge failed. Please try again.'];
      }
    }
  } catch (Throwable $e) {
    error_log('adviser_management action failed: ' . $e->getMessage());
    $msg = ['type' => 'danger', 'msg' => 'Something went wrong while saving. Please try again.'];
  }

  $_SESSION['nav_flash'] = $msg;
  $qs = [];
  if (!empty($_POST['return_q'])) $qs['q'] = (string)$_POST['return_q'];
  header('Location: adviser_management.php' . ($qs ? '?' . http_build_query($qs) : ''));
  exit;
}

/* ---------- Load data ---------- */
$data     = $tablesReady ? adviser_load_everything($conn) : ['ready' => false, 'created' => 0, 'profiles' => [], 'studies' => [], 'error' => ''];
$profiles = $data['profiles'];

$departments = [];
if ($res = $conn->query("SELECT departmentID AS id, departmentName AS name FROM tbl_departments ORDER BY departmentName ASC")) {
  $departments = $res->fetch_all(MYSQLI_ASSOC);
  $res->close();
}

/* Scope: coordinators see their own department's advisers. */
$visible = array_filter($profiles, fn($p) => $isHead || (int)($p['departmentID'] ?? 0) === $myDeptID);

$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
  $qLower = mb_strtolower($q, 'UTF-8');
  $visible = array_filter($visible, function ($p) use ($qLower) {
    if (mb_strpos(mb_strtolower($p['name'], 'UTF-8'), $qLower) !== false) return true;
    foreach ($p['expertise'] as $e) {
      if (mb_strpos(mb_strtolower($e['category'], 'UTF-8'), $qLower) !== false) return true;
    }
    return false;
  });
}
uasort($visible, fn($x, $y) => [$y['totalStudies'], $x['name']] <=> [$x['totalStudies'], $y['name']]);

$totalAdvisers  = count(array_filter($profiles, fn($p) => $isHead || (int)($p['departmentID'] ?? 0) === $myDeptID));
$activeAdvisers = count(array_filter($profiles, fn($p) => ($isHead || (int)($p['departmentID'] ?? 0) === $myDeptID) && $p['status'] === 'Active'));
$withDeclared   = count(array_filter($profiles, fn($p) => ($isHead || (int)($p['departmentID'] ?? 0) === $myDeptID) && !empty($p['declared'])));
$unlinked       = count(array_filter($data['studies'], fn($s) => $s['adviserID'] === null));

$deptNames       = array_column($departments, 'name', 'id');
$deptCategoryMap = adviser_department_category_map($departments);

/* ---------- Recommender test (transparency) ----------
   Scoped to one school: the topic is categorized with that school's
   categories and only that school's advisers are ranked. Coordinators
   always test within their own school; the Research Head may pick a
   school or "All schools". */
$testTopic  = trim((string)($_GET['test_topic'] ?? ''));
$testDept   = $isHead ? (int)($_GET['test_department_id'] ?? 0) : $myDeptID;
if ($testDept > 0 && !isset($deptNames[$testDept])) $testDept = 0;
$testResult = null;
if ($testTopic !== '' && $data['ready']) {
  $testResult = adviser_recommend(mb_substr($testTopic, 0, 1000, 'UTF-8'), $profiles, 10, true,
                                  $testDept, (string)($deptNames[$testDept] ?? ''));
}

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>
<div id="mainContentScroll">
<div class="container-fluid adviser-mgmt">
  <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap">
    <div>
      <h1 class="h3 font-weight-bold text-dark m-0">
        <i class="fas fa-chalkboard-teacher mr-2 text-primary"></i>Adviser Profiles
      </h1>
      <p class="text-muted mb-0">
        Advisers are identified automatically from uploaded research. Their specializations come from the studies they
        supervised and from the specializations you verify here, using the categories of the adviser's school.
      </p>
    </div>
  </div>

  <?php if (!$tablesReady || !$data['ready']): ?>
    <div class="alert alert-danger">
      <i class="fas fa-exclamation-triangle mr-2"></i>
      <?php if (!$tablesReady): ?>
        The adviser tables could not be created automatically. Run <code>adviser_schema_migration.sql</code> once in phpMyAdmin, then reload this page.
      <?php else: ?>
        Adviser profiles could not be loaded, so students currently see "Adviser profiles are not available".
      <?php endif; ?>
      <?php if (!empty($data['error'])): ?>
        <div class="mt-2 small"><strong>Technical detail:</strong> <code><?= h($data['error']) ?></code></div>
      <?php endif; ?>
      <?php if (!empty($data['schemaBroken'])): ?>
        <?php if ($isHead): ?>
          <form method="POST" class="mt-3 mb-0" onsubmit="return confirm('Rename the incorrect adviser tables to backup names and create new ones? No data is deleted.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="repair_tables">
            <button type="submit" class="btn btn-sm btn-danger"><i class="fas fa-tools mr-1"></i> Repair adviser tables</button>
            <span class="small ml-2">Keeps the current tables under a backup name, creates correct ones, and detects advisers from uploaded research again.
              Verified specializations and name/status edits made before will need to be redone.</span>
          </form>
        <?php else: ?>
          <div class="mt-2 small">Ask the Research Head to open this page and click <strong>Repair adviser tables</strong>.</div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  <?php else: ?>

  <?php if ($data['created'] > 0): ?>
    <div class="alert alert-info">
      <i class="fas fa-user-plus mr-2"></i>
      <?= (int)$data['created'] ?> new adviser name(s) were found in uploaded research and added below.
    </div>
  <?php endif; ?>

  <div class="row mb-3">
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-primary shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Advisers</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($totalAdvisers) ?></div>
      </div></div>
    </div>
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-success shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Active</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($activeAdvisers) ?></div>
      </div></div>
    </div>
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-info shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-info text-uppercase mb-1">With Verified Specializations</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($withDeclared) ?></div>
      </div></div>
    </div>
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-warning shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Research Without a Matched Adviser</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($unlinked) ?></div>
      </div></div>
    </div>
  </div>

  <!-- Adviser list -->
  <div class="card shadow mb-4">
    <div class="card-header py-3 d-flex flex-wrap justify-content-between align-items-center">
      <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-list mr-2"></i>Advisers<?= $isHead ? '' : ' in Your Department' ?></h6>
      <div class="d-flex flex-wrap align-items-center mt-2 mt-md-0">
        <form method="GET" class="d-flex mr-2">
          <input type="text" name="q" value="<?= h($q) ?>" class="form-control form-control-sm mr-2" placeholder="Search name or specialization" style="min-width:230px;">
          <button class="btn btn-sm btn-outline-primary" type="submit"><i class="fas fa-search"></i></button>
          <?php if ($q !== ''): ?><a href="adviser_management.php" class="btn btn-sm btn-link">Clear</a><?php endif; ?>
        </form>
        <button class="btn btn-sm btn-outline-secondary" data-toggle="modal" data-target="#mergeModal" <?= count($visible) < 2 && $q === '' ? 'disabled' : '' ?>>
          <i class="fas fa-object-group mr-1"></i> Merge Duplicates
        </button>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if (!$visible): ?>
        <p class="text-muted p-4 mb-0">No advisers found<?= $q !== '' ? ' for “' . h($q) . '”' : '' ?>. Advisers appear here once research with an adviser name is uploaded.</p>
      <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover mb-0 adviser-table">
          <thead class="thead-light">
            <tr>
              <th>Adviser</th>
              <th>Department</th>
              <th class="text-center">Advised Studies</th>
              <th>Specializations</th>
              <th class="text-center">Status</th>
              <th class="text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($visible as $p): $canEdit = am_can_manage($p, $isHead, $myDeptID); ?>
            <tr class="<?= $p['status'] === 'Inactive' ? 'text-muted' : '' ?>">
              <td>
                <strong><?= h($p['name']) ?></strong>
                <?php if (count($p['aliases']) > 1): ?>
                  <div class="small text-muted"><?= count($p['aliases']) ?> name variants grouped</div>
                <?php endif; ?>
              </td>
              <td><?= h($p['departmentName'] ?: '—') ?></td>
              <td class="text-center"><?= (int)$p['totalStudies'] ?></td>
              <td>
                <?php if (!$p['expertise']): ?>
                  <span class="text-muted small">None detected yet</span>
                <?php else: foreach (array_slice($p['expertise'], 0, 4) as $e): ?>
                  <span class="spec-chip <?= $e['declared'] ? 'spec-verified' : 'spec-derived' ?>" title="<?= $e['declared'] ? 'Verified by staff' : 'Based on advised studies' ?>">
                    <?php if ($e['declared']): ?><i class="fas fa-check-circle mr-1"></i><?php endif; ?>
                    <?= h($e['category']) ?><?php if ($e['studies'] > 0): ?> · <?= (int)$e['studies'] ?><?php endif; ?>
                  </span>
                <?php endforeach; endif; ?>
              </td>
              <td class="text-center">
                <span class="badge badge-pill <?= $p['status'] === 'Active' ? 'badge-success' : 'badge-secondary' ?>"><?= h($p['status']) ?></span>
              </td>
              <td class="text-right text-nowrap">
                <button class="btn btn-sm btn-outline-info" data-toggle="modal" data-target="#studiesModal<?= (int)$p['id'] ?>" title="View advised studies">
                  <i class="fas fa-book"></i>
                </button>
                <?php if ($canEdit):
                  $derivedCounts = [];
                  foreach ($p['expertise'] as $e) if ($e['studies'] > 0) $derivedCounts[$e['category']] = (int)$e['studies'];
                  $payload = [
                    'id'       => (int)$p['id'],
                    'name'     => $p['name'],
                    'dept'     => (int)($p['departmentID'] ?? 0),
                    'status'   => $p['status'],
                    'declared' => array_values($p['declared']),
                    'derived'  => $derivedCounts,
                  ];
                ?>
                <button class="btn btn-sm btn-primary js-edit-adviser" data-toggle="modal" data-target="#editModal"
                        data-adviser="<?= h(json_encode($payload, JSON_UNESCAPED_UNICODE)) ?>" title="Edit profile">
                  <i class="fas fa-edit"></i>
                </button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
    <div class="card-footer small text-muted">
      <span class="spec-chip spec-verified"><i class="fas fa-check-circle mr-1"></i>Verified</span> declared by staff ·
      <span class="spec-chip spec-derived">Derived</span> detected from advised studies (number = studies in that area)
    </div>
  </div>

  <!-- Recommender test -->
  <div class="card shadow mb-4">
    <div class="card-header py-3">
      <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-flask mr-2"></i>Test the Adviser Recommender</h6>
    </div>
    <div class="card-body">
      <p class="mb-3">
        Enter a sample research title to see how every active adviser of a school is scored. This shows the same ranking students get,
        with each part of the score, so you can check that recommendations make sense. The topic is categorized using only
        the selected school's categories.
      </p>
      <form method="GET" class="mb-3">
        <div class="form-row">
          <div class="col-md-4 mb-2">
            <select name="test_department_id" class="form-control" <?= $isHead ? '' : 'disabled' ?> aria-label="School">
              <?php if ($isHead): ?><option value="0">All schools</option><?php endif; ?>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['id'] ?>" <?= $testDept === (int)$d['id'] ? 'selected' : '' ?>><?= h($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-8 mb-2">
            <div class="input-group">
              <input type="text" name="test_topic" class="form-control" maxlength="1000" value="<?= h($testTopic) ?>"
                     placeholder="e.g. Arduino-based water level monitoring with SMS alert">
              <div class="input-group-append">
                <button class="btn btn-primary" type="submit"><i class="fas fa-play mr-1"></i> Test</button>
              </div>
            </div>
          </div>
        </div>
      </form>

      <?php if ($testResult !== null): ?>
        <?php if (!$testResult['ok']): ?>
          <div class="alert alert-warning mb-0"><?= h($testResult['error']) ?></div>
        <?php else: ?>
          <p class="small mb-2">
            <strong>Topic categories:</strong>
            <?php if (!$testResult['topicCategories']): ?>
              <span class="text-muted">none detected (ranking uses content similarity only)</span>
            <?php else: foreach ($testResult['topicCategories'] as $c => $share): ?>
              <span class="spec-chip spec-derived"><?= h($c) ?> <?= (int)round($share * 100) ?>%</span>
            <?php endforeach; endif; ?>
          </p>
          <div class="table-responsive">
            <table class="table table-sm table-bordered mb-1">
              <thead class="thead-light">
                <tr><th>#</th><th>Adviser</th><th class="text-right">Content (60%)</th><th class="text-right">Specialization (40%)</th><th class="text-right">Final</th><th>Most similar advised study</th></tr>
              </thead>
              <tbody>
              <?php $rank = 0; foreach ($testResult['results'] as $r): $rank++; if ($rank > 10) break; ?>
                <tr class="<?= $r['final'] >= ADVISER_MIN_SCORE ? '' : 'text-muted' ?>">
                  <td><?= $rank ?></td>
                  <td><?= h($r['name']) ?></td>
                  <td class="text-right"><?= number_format($r['content'], 2) ?> <span class="text-muted small">(cos <?= number_format($r['rawContent'], 2) ?>)</span></td>
                  <td class="text-right"><?= number_format($r['affinity'], 2) ?></td>
                  <td class="text-right font-weight-bold"><?= (int)$r['percent'] ?>%</td>
                  <td class="small"><?= $r['similar'] ? h($r['similar'][0]['title']) . ' (' . (int)round($r['similar'][0]['score'] * 100) . '%)' : '—' ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <p class="small text-muted mb-0">
            Final = 0.60 × content similarity + 0.40 × specialization match. Students see advisers scoring at least
            <?= (int)round(ADVISER_MIN_SCORE * 100) ?>% (top 5). Greyed rows fall below that.
          </p>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <?php endif; ?>
</div>
</div>

<?php if ($tablesReady && $data['ready']): ?>
  <?php foreach ($visible as $p): ?>
    <!-- Studies modal -->
    <div class="modal fade" id="studiesModal<?= (int)$p['id'] ?>" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title"><i class="fas fa-book mr-2"></i>Studies advised by <?= h($p['name']) ?></h5>
            <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <div class="modal-body">
            <?php if (!$p['studies']): ?>
              <p class="text-muted mb-0">No research is linked to this adviser yet.</p>
            <?php else: ?>
              <table class="table table-sm mb-0">
                <thead><tr><th>Year</th><th>Title</th><th>Area</th></tr></thead>
                <tbody>
                <?php foreach ($p['studies'] as $s): ?>
                  <tr>
                    <td><?= (int)$s['year'] ?></td>
                    <td><?= h($s['title']) ?><?php if (trim($s['adviserName']) !== $p['name']): ?><div class="small text-muted">Listed as “<?= h($s['adviserName']) ?>”</div><?php endif; ?></td>
                    <td class="small"><?= h($s['category']) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

  <?php endforeach; ?>

  <!-- Edit modal (shared; filled from the clicked row's data-adviser) -->
  <div class="modal fade" id="editModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
      <form method="POST" class="modal-content">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="adviserID" id="editAdviserID" value="">
        <input type="hidden" name="return_q" value="<?= h($q) ?>">
        <div class="modal-header">
          <h5 class="modal-title"><i class="fas fa-user-edit mr-2"></i>Edit Adviser Profile</h5>
          <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="form-row">
            <div class="form-group col-md-6">
              <label class="font-weight-bold" for="editAdviserName">Display name</label>
              <input type="text" name="adviserName" id="editAdviserName" class="form-control" maxlength="150" required>
            </div>
            <div class="form-group col-md-4">
              <label class="font-weight-bold" for="editDepartment">Department</label>
              <select name="departmentID" id="editDepartment" class="form-control" <?= $isHead ? '' : 'disabled' ?>>
                <option value="0">— None —</option>
                <?php foreach ($departments as $d): ?>
                  <option value="<?= (int)$d['id'] ?>"><?= h($d['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group col-md-2">
              <label class="font-weight-bold" for="editStatus">Status</label>
              <select name="adviserStatus" id="editStatus" class="form-control">
                <option value="Active">Active</option>
                <option value="Inactive">Inactive</option>
              </select>
            </div>
          </div>
          <p class="small text-muted mt-n2">Inactive advisers stay in the records but are not recommended to students.</p>

          <label class="font-weight-bold d-block">Verified specializations</label>
          <p class="small text-muted mb-2">
            Tick the areas this adviser officially handles. Only the categories of the adviser's school
            (<span id="editSpecSchool">the selected department</span>) are listed. Areas detected from their advised studies are shown for reference.
          </p>
          <div class="row">
            <?php foreach ($categories as $i => $c): ?>
              <div class="col-md-6 js-spec-wrap" data-category="<?= h($c) ?>">
                <div class="custom-control custom-checkbox mb-1">
                  <input type="checkbox" class="custom-control-input js-spec" id="spec_<?= $i ?>" name="specializations[]" value="<?= h($c) ?>">
                  <label class="custom-control-label" for="spec_<?= $i ?>">
                    <?= h($c) ?> <span class="badge badge-light border ml-1 js-derived" data-category="<?= h($c) ?>" style="display:none;"></span>
                  </label>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i> Save</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Merge modal -->
  <?php $mergeable = array_filter($profiles, fn($p) => am_can_manage($p, $isHead, $myDeptID)); uasort($mergeable, fn($x, $y) => strcasecmp($x['name'], $y['name'])); ?>
  <div class="modal fade" id="mergeModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <form method="POST" class="modal-content" onsubmit="return document.getElementById('mergeSource').value !== document.getElementById('mergeTarget').value || (alert('Choose two different advisers.'), false);">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="merge">
        <div class="modal-header">
          <h5 class="modal-title"><i class="fas fa-object-group mr-2"></i>Merge Duplicate Advisers</h5>
          <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
        </div>
        <div class="modal-body">
          <p class="small">Use this when the same person was entered under different names (for example, with and without a middle initial). All research and specializations move to the adviser you keep.</p>
          <div class="form-group">
            <label class="font-weight-bold">Duplicate to remove</label>
            <select name="sourceID" id="mergeSource" class="form-control" required>
              <option value="">— Select —</option>
              <?php foreach ($mergeable as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?> (<?= (int)$p['totalStudies'] ?> studies)</option><?php endforeach; ?>
            </select>
          </div>
          <div class="form-group mb-0">
            <label class="font-weight-bold">Adviser to keep</label>
            <select name="targetID" id="mergeTarget" class="form-control" required>
              <option value="">— Select —</option>
              <?php foreach ($mergeable as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?> (<?= (int)$p['totalStudies'] ?> studies)</option><?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-warning"><i class="fas fa-object-group mr-1"></i> Merge</button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>
<script>
  // Categories each school may use (departmentID => [category, ...]).
  var DEPT_CATEGORIES = <?= json_encode($deptCategoryMap ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

  // Show only the selected school's categories in the edit modal.
  // Hidden ones are unticked so they are never submitted.
  function showSpecsForDept(deptId) {
    var list = DEPT_CATEGORIES[String(deptId)] || null; // no school = show all
    document.querySelectorAll('#editModal .js-spec-wrap').forEach(function (w) {
      var ok = !list || list.indexOf(w.getAttribute('data-category')) !== -1;
      w.style.display = ok ? '' : 'none';
      if (!ok) { var cb = w.querySelector('.js-spec'); if (cb) cb.checked = false; }
    });
    var sel = document.getElementById('editDepartment');
    var label = document.getElementById('editSpecSchool');
    if (sel && label) {
      var opt = sel.options[sel.selectedIndex];
      label.textContent = (opt && sel.value !== '0') ? opt.text : 'no school selected: all categories';
    }
  }
  var deptSelect = document.getElementById('editDepartment');
  if (deptSelect) deptSelect.addEventListener('change', function () { showSpecsForDept(this.value); });

  // Fill the shared edit modal from the clicked row.
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.js-edit-adviser');
    if (!btn) return;
    var a;
    try { a = JSON.parse(btn.getAttribute('data-adviser')); } catch (err) { return; }
    document.getElementById('editAdviserID').value = a.id;
    document.getElementById('editAdviserName').value = a.name;
    document.getElementById('editDepartment').value = String(a.dept || 0);
    document.getElementById('editStatus').value = a.status === 'Inactive' ? 'Inactive' : 'Active';
    document.querySelectorAll('#editModal .js-spec').forEach(function (cb) {
      cb.checked = (a.declared || []).indexOf(cb.value) !== -1;
    });
    document.querySelectorAll('#editModal .js-derived').forEach(function (b) {
      var n = (a.derived || {})[b.getAttribute('data-category')];
      b.textContent = n ? n + ' advised' : '';
      b.style.display = n ? '' : 'none';
    });
    showSpecsForDept(a.dept || 0);
  });
</script>
