<?php
// ip_potential.php - Intellectual Property (IP) potential of research outputs.
//
// Lists every study with the IP protection the system RECOMMENDS for its
// output (see includes/ip_classifier.php): Copyright, Utility Model,
// Patent, Industrial Design, Trademark or Trade Secret, with the matched
// words that explain each recommendation.
//
//   Research Head        all schools; can confirm/change the IP types,
//                        set the review/filing status and remarks, and
//                        re-analyze every record.
//   Research Coordinator own school only; read-only.
//
// Students do not see this page: IP decisions are internal to the RDE
// office until a study is filed or registered.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/activity_log.php';
require_once __DIR__ . '/../backend/includes/ip_classifier.php';

$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['username']) || !in_array($role, ['Research Head', 'Research Coordinator'], true)) {
  header('Location: login.php');
  exit;
}
$isHead      = ($role === 'Research Head');
$myDeptID    = 0;
$currentUser = app_current_user_id();
if ($u = $conn->prepare("SELECT userID, departmentID FROM tbl_users WHERE userName = ? LIMIT 1")) {
  $u->bind_param('s', $_SESSION['username']);
  $u->execute();
  if ($ud = $u->get_result()->fetch_assoc()) {
    $myDeptID = (int)($ud['departmentID'] ?? 0);
    if ($currentUser <= 0) $currentUser = (int)$ud['userID'];
  }
  $u->close();
}

$page_title = ($isHead ? 'Research Head' : 'Research Coordinator') . ' | IP Potential';
$extra_css  = ['css/pages/ip_potential.css'];
$ipTypes    = ip_types();
$statusOpts = ip_status_options();

/** Activity logging is best-effort: a logging failure must not turn a saved decision into an error. */
function ipp_log(callable $fn): void {
  try { $fn(); } catch (Throwable $e) { error_log('ip_potential log skipped: ' . $e->getMessage()); }
}

/* ---------- Make sure the IP columns exist ---------- */
$schemaReady = false;
try { $schemaReady = ip_ensure_schema($conn); } catch (Throwable $e) { $schemaReady = false; }

/* ---------- POST actions (Research Head only, PRG) ---------- */
if ($schemaReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_verify();
  $msg = ['type' => 'danger', 'msg' => 'Nothing was changed.'];
  $action = (string)($_POST['action'] ?? '');

  if (!$isHead) {
    $msg = ['type' => 'danger', 'msg' => 'Only the Research Head can change IP decisions.'];
  } else {
    try {
      if ($action === 'reanalyze_all') {
        @set_time_limit(0);
        $n = ip_backfill($conn, true, 100000);
        $msg = ['type' => 'success', 'msg' => "Re-analyzed {$n} research record(s). Confirmed IP decisions were kept."];
        ipp_log(function () use ($conn, $currentUser, $n) {
          if ($currentUser > 0) app_log_user($conn, $currentUser, $currentUser, 'IP_REANALYZE', "Re-analyzed IP potential of {$n} research record(s)");
        });
      } elseif ($action === 'save_review') {
        $rid = (int)($_POST['research_id'] ?? 0);
        $chosen = array_values(array_intersect(array_keys($ipTypes), (array)($_POST['ip_types'] ?? [])));
        $status = (string)($_POST['ip_status'] ?? 'Confirmed');
        if (!in_array($status, $statusOpts, true)) $status = 'Confirmed';
        $remarks = trim((string)($_POST['ip_remarks'] ?? ''));
        $remarks = mb_substr($remarks, 0, 500, 'UTF-8');
        $final = implode(', ', $chosen);

        $title = '';
        if ($st = $conn->prepare("SELECT researchTitle FROM tbl_research WHERE researchID = ? LIMIT 1")) {
          $st->bind_param('i', $rid);
          $st->execute();
          $title = (string)($st->get_result()->fetch_assoc()['researchTitle'] ?? '');
          $st->close();
        }
        if ($rid <= 0 || $title === '') {
          $msg = ['type' => 'danger', 'msg' => 'Research record not found.'];
        } elseif (!$chosen && $status !== 'Not Pursued') {
          $msg = ['type' => 'warning', 'msg' => 'Select at least one IP type, or set the status to "Not Pursued".'];
        } else {
          $finalOrNull   = $final !== '' ? $final : null;
          $remarksOrNull = $remarks !== '' ? $remarks : null;
          $sql = "UPDATE tbl_research
                     SET ipFinal = ?, ipStatus = ?, ipRemarks = ?, ipReviewedBy = ?, ipReviewedAt = NOW(),
                         researchUpdatedAt = researchUpdatedAt
                   WHERE researchID = ?";
          if ($st = $conn->prepare($sql)) {
            $st->bind_param('sssii', $finalOrNull, $status, $remarksOrNull, $currentUser, $rid);
            $ok = $st->execute();
            $st->close();
            if ($ok) {
              $msg = ['type' => 'success', 'msg' => 'IP decision saved for "' . $title . '".'];
              $details = 'IP: ' . ($final !== '' ? $final : 'none') . ' | Status: ' . $status . ($remarks !== '' ? ' | ' . $remarks : '');
              ipp_log(function () use ($conn, $rid, $currentUser, $details) {
                if ($currentUser > 0) app_log_research($conn, $rid, $currentUser, 'IP_REVIEW', mb_substr($details, 0, 1000, 'UTF-8'));
              });
            } else {
              $msg = ['type' => 'danger', 'msg' => 'Saving failed. Please try again.'];
            }
          }
        }
      }
    } catch (Throwable $e) {
      error_log('ip_potential action failed: ' . $e->getMessage());
      $msg = ['type' => 'danger', 'msg' => 'Something went wrong while saving. Please try again.'];
    }
  }

  $_SESSION['nav_flash'] = $msg;
  $back = (string)($_POST['return_qs'] ?? '');
  $back = preg_replace('/[^A-Za-z0-9_\-=&%+.]/', '', $back);
  header('Location: ip_potential.php' . ($back !== '' ? '?' . $back : ''));
  exit;
}

/* ---------- Analyze records that have no recommendation yet ---------- */
$autoAnalyzed = 0;
if ($schemaReady) {
  $autoAnalyzed = ip_backfill($conn, false, 300);
}

/* ---------- Filters ---------- */
$fQ      = trim((string)($_GET['q'] ?? ''));
$fType   = (string)($_GET['type'] ?? '');
$fStatus = (string)($_GET['status'] ?? '');
$fScope  = (string)($_GET['scope'] ?? '');       // '' | creative | noncreative
$fDept   = $isHead ? (int)($_GET['dept'] ?? 0) : $myDeptID;
$fYear   = (int)($_GET['year'] ?? 0);
if ($fType !== '' && !isset($ipTypes[$fType])) $fType = '';
if ($fStatus !== '' && !in_array($fStatus, $statusOpts, true)) $fStatus = '';
if (!in_array($fScope, ['', 'creative', 'noncreative'], true)) $fScope = '';

/* ---------- Load records ---------- */
$departments = [];
if ($rs = $conn->query("SELECT departmentID, departmentName FROM tbl_departments ORDER BY departmentName ASC")) {
  $departments = $rs->fetch_all(MYSQLI_ASSOC);
}

$rows = [];
if ($schemaReady) {
  $sql = "SELECT r.researchID, r.researchTitle, r.researchYear, r.researchStatus, r.departmentID, r.abstractPDF,
                 r.autoCategory, r.ipRecommendation, r.ipResearchType, r.ipDetails, r.ipAnalyzedAt,
                 r.ipFinal, r.ipStatus, r.ipRemarks, r.ipReviewedAt,
                 d.departmentName, p.programName,
                 u.userFirstname AS revFirst, u.userLastname AS revLast
            FROM tbl_research r
            LEFT JOIN tbl_departments d ON d.departmentID = r.departmentID
            LEFT JOIN tbl_programs p    ON p.programID = r.programID
            LEFT JOIN tbl_users u       ON u.userID = r.ipReviewedBy
           WHERE 1=1";
  $types = ''; $params = [];
  if ($fDept > 0) { $sql .= " AND r.departmentID = ?"; $types .= 'i'; $params[] = $fDept; }
  if (!$isHead && $fDept <= 0) { $sql .= " AND 1=0"; }   // coordinator without a school sees nothing
  if ($fYear > 0) { $sql .= " AND r.researchYear = ?"; $types .= 'i'; $params[] = $fYear; }
  $sql .= " ORDER BY r.researchYear DESC, r.researchID DESC";

  if ($st = $conn->prepare($sql)) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
  }
}

/* Decode + compute the effective IP list (confirmed if reviewed, else recommended) */
$years = [];
foreach ($rows as &$row) {
  $details = json_decode((string)($row['ipDetails'] ?? ''), true);
  $row['_details']     = is_array($details) ? $details : [];
  $row['_recommended'] = ip_parse_list($row['ipRecommendation'] ?? '');
  $row['_final']       = ip_parse_list($row['ipFinal'] ?? '');
  $row['_reviewed']    = !empty($row['ipReviewedAt']);
  $row['_effective']   = $row['_reviewed'] ? $row['_final'] : $row['_recommended'];
  $row['_status']      = (string)($row['ipStatus'] ?: 'For Review');
  $row['_creative']    = ($row['ipResearchType'] ?? '') !== '' && ($row['ipResearchType'] ?? '') !== IP_RT_NONDEV;
  $years[(int)$row['researchYear']] = true;
}
unset($row);
krsort($years);

/* ---------- Summary counts (before the type/status/search filters) ---------- */
$sumTotal = count($rows);
$sumCreative = 0; $sumBeyond = 0; $sumReview = 0; $sumFiled = 0;
$sumByType = array_fill_keys(array_keys($ipTypes), 0);
foreach ($rows as $row) {
  if ($row['_creative']) $sumCreative++;
  if (array_diff($row['_effective'], ['Copyright'])) $sumBeyond++;
  if ($row['_status'] === 'For Review') $sumReview++;
  if (in_array($row['_status'], ['Filed with IPOPHL', 'Registered'], true)) $sumFiled++;
  foreach ($row['_effective'] as $t) if (isset($sumByType[$t])) $sumByType[$t]++;
}

/* ---------- Apply table filters ---------- */
$shown = array_values(array_filter($rows, function ($row) use ($fQ, $fType, $fStatus, $fScope) {
  if ($fType !== '' && !in_array($fType, $row['_effective'], true)) return false;
  if ($fStatus !== '' && $row['_status'] !== $fStatus) return false;
  if ($fScope === 'creative' && !$row['_creative']) return false;
  if ($fScope === 'noncreative' && $row['_creative']) return false;
  if ($fQ !== '' && mb_stripos((string)$row['researchTitle'], $fQ, 0, 'UTF-8') === false) return false;
  return true;
}));

/* Query string to come back to the same filtered view after saving */
$returnQs = http_build_query(array_filter([
  'q' => $fQ, 'type' => $fType, 'status' => $fStatus, 'scope' => $fScope,
  'dept' => $isHead ? $fDept : 0, 'year' => $fYear,
]));

function ipp_pdf_url(string $path, string $base): string {
  if ($path === '') return '';
  if (preg_match('#^https?://#i', $path)) return $path;
  return rtrim($base, '/') . '/' . ltrim($path, '/');
}
function ipp_status_class(string $s): string {
  switch ($s) {
    case 'Confirmed':         return 'badge-primary';
    case 'For Filing':        return 'badge-warning';
    case 'Filed with IPOPHL': return 'badge-info';
    case 'Registered':        return 'badge-success';
    case 'Not Pursued':       return 'badge-secondary';
    default:                  return 'badge-light border';
  }
}

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
if (!isset($base_url)) $base_url = '/';
?>
<div id="mainContentScroll">
<div class="container-fluid ip-page">

  <div class="d-flex flex-wrap justify-content-between align-items-start mb-3">
    <div class="mb-2">
      <h1 class="h3 font-weight-bold text-dark m-0">
        <i class="fas fa-lightbulb mr-2 text-primary"></i>IP Potential
      </h1>
      <p class="text-muted mb-0">
        Recommended intellectual property protection for each study's output, based on its abstract
        (R.A. 8293 — Intellectual Property Code of the Philippines).
        <?= $isHead ? '' : 'Showing your school only.' ?>
      </p>
    </div>
    <div class="no-print mb-2">
      <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
        <i class="fas fa-print mr-1"></i> Print / Save as PDF
      </button>
      <?php if ($isHead && $schemaReady): ?>
        <form method="POST" class="d-inline" onsubmit="return confirm('Re-analyze the IP potential of every research record? Confirmed decisions are kept.');">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="reanalyze_all">
          <input type="hidden" name="return_qs" value="<?= h($returnQs) ?>">
          <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-sync-alt mr-1"></i> Re-analyze All</button>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!$schemaReady): ?>
    <div class="alert alert-danger">
      <i class="fas fa-exclamation-triangle mr-2"></i>
      The IP columns could not be added to <code>tbl_research</code> automatically (the database user may not have
      ALTER permission). Run <code>ip_schema_migration.sql</code> in MySQL Workbench, then reload this page.
    </div>
  <?php else: ?>

  <div class="alert alert-info small no-print">
    <i class="fas fa-info-circle mr-1"></i>
    These are <strong>recommendations for RDE review</strong>, not legal determinations. Copyright applies to every
    study automatically. A patent or utility model can only be granted after a prior-art search and IPOPHL examination
    confirm the output is new.
    <?php if ($autoAnalyzed > 0): ?>
      <br><i class="fas fa-magic mr-1"></i><?= number_format($autoAnalyzed) ?> record(s) without a recommendation were analyzed just now.
    <?php endif; ?>
  </div>

  <!-- Summary -->
  <div class="row">
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-primary shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Research Analyzed</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($sumTotal) ?></div>
        <div class="small text-muted"><?= number_format($sumCreative) ?> developmental / product studies</div>
      </div></div>
    </div>
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-success shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Potential Beyond Copyright</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($sumBeyond) ?></div>
        <div class="small text-muted">utility model, patent, design, mark or trade secret</div>
      </div></div>
    </div>
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-warning shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">For Review</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($sumReview) ?></div>
        <div class="small text-muted">not yet confirmed by the Research Head</div>
      </div></div>
    </div>
    <div class="col-xl-3 col-md-6 mb-3">
      <div class="card border-left-info shadow h-100 py-2"><div class="card-body">
        <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Filed / Registered</div>
        <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($sumFiled) ?></div>
        <div class="small text-muted">with IPOPHL</div>
      </div></div>
    </div>
  </div>

  <!-- Per-type counts (click to filter) -->
  <div class="card shadow mb-3">
    <div class="card-body py-3 ip-type-strip">
      <?php foreach ($ipTypes as $tName => $tInfo):
        $qsType = $_GET; $qsType['type'] = ($fType === $tName) ? '' : $tName; ?>
        <a class="ip-type-chip <?= $fType === $tName ? 'is-active' : '' ?>" href="ip_potential.php?<?= h(http_build_query(array_filter($qsType))) ?>"
           title="<?= h($tInfo['desc']) ?>" style="--ip-color: <?= h($tInfo['color']) ?>;">
          <i class="fas <?= h($tInfo['icon']) ?>"></i>
          <span class="ip-type-name"><?= h($tName) ?></span>
          <span class="ip-type-count"><?= number_format($sumByType[$tName]) ?></span>
        </a>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Filters -->
  <div class="card shadow mb-3 no-print">
    <div class="card-body py-3">
      <form method="GET" class="ip-filters">
        <div class="form-row">
          <div class="col-lg-2 col-md-6 mb-2">
            <input type="text" name="q" value="<?= h($fQ) ?>" class="form-control form-control-sm" placeholder="Search title...">
          </div>
          <?php if ($isHead): ?>
          <div class="col-lg-2 col-md-6 mb-2">
            <select name="dept" class="form-control form-control-sm" onchange="this.form.submit()">
              <option value="0">All schools</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['departmentID'] ?>" <?= $fDept === (int)$d['departmentID'] ? 'selected' : '' ?>><?= h($d['departmentName']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>
          <div class="col-lg-2 col-md-4 mb-2">
            <select name="type" class="form-control form-control-sm" onchange="this.form.submit()">
              <option value="">All IP types</option>
              <?php foreach (array_keys($ipTypes) as $tName): ?>
                <option value="<?= h($tName) ?>" <?= $fType === $tName ? 'selected' : '' ?>><?= h($tName) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-lg-2 col-md-4 mb-2">
            <select name="scope" class="form-control form-control-sm" onchange="this.form.submit()">
              <option value="">All research types</option>
              <option value="creative" <?= $fScope === 'creative' ? 'selected' : '' ?>>Developmental / product</option>
              <option value="noncreative" <?= $fScope === 'noncreative' ? 'selected' : '' ?>>Non-developmental</option>
            </select>
          </div>
          <div class="col-lg-2 col-md-4 mb-2">
            <select name="status" class="form-control form-control-sm" onchange="this.form.submit()">
              <option value="">Any status</option>
              <?php foreach ($statusOpts as $s): ?>
                <option value="<?= h($s) ?>" <?= $fStatus === $s ? 'selected' : '' ?>><?= h($s) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-lg-1 col-md-6 mb-2">
            <select name="year" class="form-control form-control-sm" onchange="this.form.submit()">
              <option value="0">Any year</option>
              <?php foreach (array_keys($years) as $y): ?>
                <option value="<?= (int)$y ?>" <?= $fYear === (int)$y ? 'selected' : '' ?>><?= (int)$y ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-lg-1 col-md-6 mb-2 d-flex">
            <button type="submit" class="btn btn-sm btn-primary flex-fill mr-1" title="Apply"><i class="fas fa-filter"></i></button>
            <a href="ip_potential.php" class="btn btn-sm btn-light border flex-fill" title="Clear filters"><i class="fas fa-times"></i></a>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- Table -->
  <div class="card shadow mb-4">
    <div class="card-header py-3 d-flex justify-content-between align-items-center">
      <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-list mr-2"></i>Research and Recommended IP</h6>
      <span class="small text-muted"><?= number_format(count($shown)) ?> of <?= number_format($sumTotal) ?> shown</span>
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-hover mb-0 ip-table">
          <thead class="thead-light">
            <tr>
              <th style="min-width:280px;">Research</th>
              <th style="min-width:150px;">Research Type</th>
              <th style="min-width:200px;">Recommended</th>
              <th style="min-width:200px;">Decision</th>
              <th class="no-print text-right" style="min-width:120px;"></th>
            </tr>
          </thead>
          <tbody>
          <?php if (!$shown): ?>
            <tr><td colspan="5" class="text-center text-muted py-4">No research matches these filters.</td></tr>
          <?php endif; ?>
          <?php foreach ($shown as $row):
            $rid = (int)$row['researchID'];
            $det = $row['_details'];
            $recs = is_array($det['recommendations'] ?? null) ? $det['recommendations'] : [];
            $pdf = ipp_pdf_url((string)($row['abstractPDF'] ?? ''), $base_url);
            $reviewer = trim((string)($row['revFirst'] ?? '') . ' ' . (string)($row['revLast'] ?? ''));
            $modalData = [
              'id' => $rid,
              'title' => (string)$row['researchTitle'],
              'recommended' => $row['_recommended'],
              'final' => $row['_reviewed'] ? $row['_final'] : $row['_recommended'],
              'status' => $row['_reviewed'] ? $row['_status'] : 'Confirmed',
              'remarks' => (string)($row['ipRemarks'] ?? ''),
            ];
          ?>
            <tr>
              <td>
                <div class="font-weight-bold text-dark ip-title"><?= h($row['researchTitle']) ?></div>
                <div class="small text-muted">
                  <?= h($row['departmentName'] ?? '') ?><?= !empty($row['programName']) ? ' · ' . h($row['programName']) : '' ?>
                  · <?= (int)$row['researchYear'] ?>
                  <?php if (!empty($row['autoCategory'])): ?> · <?= h($row['autoCategory']) ?><?php endif; ?>
                </div>
              </td>
              <td class="small">
                <?php if ($row['_creative']): ?>
                  <span class="text-success font-weight-bold"><i class="fas fa-tools mr-1"></i><?= h($row['ipResearchType']) ?></span>
                <?php else: ?>
                  <span class="text-muted"><?= h($row['ipResearchType'] ?: 'Not analyzed') ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php foreach ($recs as $rec):
                  $tName = (string)($rec['type'] ?? ''); if (!isset($ipTypes[$tName])) continue; ?>
                  <div class="mb-1">
                    <?= ip_badge($tName) ?>
                    <span class="ip-level ip-level-<?= h(strtolower((string)($rec['level'] ?? ''))) ?>"><?= h($rec['level'] ?? '') ?></span>
                  </div>
                <?php endforeach; ?>
                <?php if (!$recs && $row['_recommended']): foreach ($row['_recommended'] as $tName): ?>
                  <div class="mb-1"><?= ip_badge($tName) ?></div>
                <?php endforeach; endif; ?>
              </td>
              <td>
                <span class="badge <?= ipp_status_class($row['_status']) ?> mb-1"><?= h($row['_status']) ?></span>
                <?php if ($row['_reviewed']): ?>
                  <div>
                    <?php foreach ($row['_final'] as $tName): ?><?= ip_badge($tName, 'mr-1 mb-1') ?><?php endforeach; ?>
                    <?php if (!$row['_final']): ?><span class="small text-muted">No IP to pursue</span><?php endif; ?>
                  </div>
                  <div class="small text-muted">
                    <?= $reviewer !== '' ? 'by ' . h($reviewer) . ', ' : '' ?><?= h(date('M j, Y', strtotime((string)$row['ipReviewedAt']))) ?>
                  </div>
                <?php endif; ?>
                <?php if (!empty($row['ipRemarks'])): ?>
                  <div class="small ip-remarks"><i class="fas fa-sticky-note mr-1"></i><?= h($row['ipRemarks']) ?></div>
                <?php endif; ?>
              </td>
              <td class="no-print text-right text-nowrap">
                <button type="button" class="btn btn-sm btn-light border" data-toggle="collapse" data-target="#ipWhy<?= $rid ?>"
                        aria-expanded="false" aria-controls="ipWhy<?= $rid ?>" title="Why this recommendation?">
                  <i class="fas fa-question-circle"></i> Why
                </button>
                <?php if ($isHead): ?>
                  <button type="button" class="btn btn-sm btn-primary js-ip-review" title="Confirm or change"
                          data-ip="<?= h(json_encode($modalData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>">
                    <i class="fas fa-check"></i> Review
                  </button>
                <?php endif; ?>
              </td>
            </tr>
            <tr class="ip-why-row no-print">
              <td colspan="5" class="p-0 border-0">
                <div class="collapse" id="ipWhy<?= $rid ?>">
                  <div class="ip-why">
                    <div class="mb-2">
                      <strong>Research type:</strong> <?= h($row['ipResearchType'] ?: 'Not analyzed') ?>
                      <?php if (!empty($det['typeEvidence'])): ?>
                        <span class="text-muted">— evidence:</span>
                        <?php foreach ((array)$det['typeEvidence'] as $ev): ?><span class="ip-word"><?= h($ev) ?></span><?php endforeach; ?>
                      <?php endif; ?>
                    </div>
                    <?php foreach ($recs as $rec):
                      $tName = (string)($rec['type'] ?? ''); if (!isset($ipTypes[$tName])) continue; ?>
                      <div class="ip-why-item">
                        <div>
                          <?= ip_badge($tName) ?>
                          <span class="ip-level ip-level-<?= h(strtolower((string)($rec['level'] ?? ''))) ?>"><?= h($rec['level'] ?? '') ?></span>
                          <?php if (($rec['level'] ?? '') !== 'Baseline'): ?>
                            <span class="small text-muted ml-1">score <?= h(number_format((float)($rec['score'] ?? 0), 1)) ?> (threshold <?= h(number_format((float)$ipTypes[$tName]['threshold'], 1)) ?>)</span>
                          <?php endif; ?>
                        </div>
                        <div class="small mt-1"><?= h($rec['reason'] ?? '') ?></div>
                        <?php if (!empty($rec['matched'])): ?>
                          <div class="small mt-1"><span class="text-muted">Matched:</span>
                            <?php foreach ((array)$rec['matched'] as $w): ?><span class="ip-word"><?= h($w) ?></span><?php endforeach; ?>
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                    <div class="small text-muted mt-2">
                      <?php if (!empty($row['ipAnalyzedAt'])): ?>Analyzed <?= h(date('M j, Y g:i A', strtotime((string)$row['ipAnalyzedAt']))) ?>. <?php endif; ?>
                      <?= h($det['note'] ?? '') ?>
                      <?php if ($pdf !== ''): ?> <a href="<?= h($pdf) ?>" target="_blank" rel="noopener">View abstract PDF</a><?php endif; ?>
                    </div>
                  </div>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Legend -->
  <div class="card shadow mb-4">
    <div class="card-header py-3"><h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-book mr-2"></i>IP Types (R.A. 8293)</h6></div>
    <div class="card-body">
      <div class="row">
        <?php foreach ($ipTypes as $tName => $tInfo): ?>
          <div class="col-md-6 col-xl-4 mb-2 small"><?= ip_badge($tName) ?> <span class="ml-1"><?= h($tInfo['desc']) ?></span></div>
        <?php endforeach; ?>
      </div>
      <div class="small text-muted mt-2">
        <strong>Strong</strong> = score at least twice the threshold; <strong>Possible</strong> = threshold reached;
        <strong>Baseline</strong> = copyright of the manuscript itself. Patent is never shown above "Possible" because
        novelty and inventive step can't be judged from an abstract.
      </div>
    </div>
  </div>

  <?php endif; ?>
</div>
</div>

<?php if ($isHead && $schemaReady): ?>
<!-- Review modal (Research Head) -->
<div class="modal fade" id="ipReviewModal" tabindex="-1" role="dialog" aria-labelledby="ipReviewTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document">
    <form method="POST" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_review">
      <input type="hidden" name="research_id" id="ipReviewId" value="">
      <input type="hidden" name="return_qs" value="<?= h($returnQs) ?>">
      <div class="modal-header">
        <h5 class="modal-title" id="ipReviewTitle"><i class="fas fa-lightbulb mr-2"></i>IP Decision</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="font-weight-bold mb-1" id="ipReviewResearch"></div>
        <div class="small text-muted mb-3">Recommended: <span id="ipReviewRecommended"></span></div>

        <label class="font-weight-bold small mb-1">IP types to pursue</label>
        <div class="mb-3">
          <?php foreach ($ipTypes as $tName => $tInfo): $cid = 'ipChk' . preg_replace('/\W/', '', $tName); ?>
            <div class="custom-control custom-checkbox">
              <input type="checkbox" class="custom-control-input js-ip-type" id="<?= h($cid) ?>" name="ip_types[]" value="<?= h($tName) ?>">
              <label class="custom-control-label" for="<?= h($cid) ?>"><?= h($tName) ?> <span class="small text-muted">— <?= h($tInfo['desc']) ?></span></label>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="form-group">
          <label for="ipReviewStatus" class="font-weight-bold small mb-1">Status</label>
          <select name="ip_status" id="ipReviewStatus" class="form-control form-control-sm">
            <?php foreach ($statusOpts as $s): if ($s === 'For Review') continue; ?>
              <option value="<?= h($s) ?>"><?= h($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group mb-0">
          <label for="ipReviewRemarks" class="font-weight-bold small mb-1">Remarks <span class="text-muted font-weight-normal">(optional — e.g. IPOPHL application no.)</span></label>
          <textarea name="ip_remarks" id="ipReviewRemarks" rows="2" maxlength="500" class="form-control form-control-sm"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light border" data-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save Decision</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>
<?php if ($isHead && $schemaReady): ?>
<script>
(function () {
  if (!window.jQuery) return;
  var $ = window.jQuery;
  $(document).on('click', '.js-ip-review', function () {
    var data = {};
    try { data = JSON.parse(this.getAttribute('data-ip') || '{}'); } catch (e) { data = {}; }
    $('#ipReviewId').val(data.id || '');
    $('#ipReviewResearch').text(data.title || '');
    $('#ipReviewRecommended').text((data.recommended || []).join(', ') || '—');
    var chosen = data.final || [];
    $('.js-ip-type').each(function () { this.checked = chosen.indexOf(this.value) !== -1; });
    $('#ipReviewStatus').val(data.status || 'Confirmed');
    if (!$('#ipReviewStatus').val()) $('#ipReviewStatus').val('Confirmed');
    $('#ipReviewRemarks').val(data.remarks || '');
    $('#ipReviewModal').modal('show');
  });
})();
</script>
<?php endif; ?>
