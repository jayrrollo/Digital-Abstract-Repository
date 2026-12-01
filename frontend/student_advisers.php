<?php
// student_advisers.php - "Find an Adviser" for students.
//
// 1. Recommender: a student types a proposed research title/topic and gets
//    the best-matched active advisers, with the reasons for each match
//    (shared specialization areas and the most similar studies the adviser
//    has supervised). See includes/adviser_engine.php for the scoring.
// 2. Directory: every active adviser with their specializations
//    (verified by staff, or derived from advised studies) and the list of
//    studies they advised. Filterable by name, specialization, department.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/adviser_engine.php';

$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url  = ($scriptDir ? $scriptDir : '') . '/';

if (empty($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Student') {
  header('Location: login.php');
  exit;
}

$data       = adviser_load_everything($conn);
$profiles   = $data['profiles'];
$categories = adviser_category_list();

$departments = [];
if ($res = $conn->query("SELECT departmentID AS id, departmentName AS name FROM tbl_departments ORDER BY departmentName ASC")) {
  $departments = $res->fetch_all(MYSQLI_ASSOC);
  $res->close();
}
$deptNames = [];
foreach ($departments as $d) $deptNames[(int)$d['id']] = $d['name'];
$deptCategoryMap = adviser_department_category_map($departments);

/* The student's own school (from tbl_users; not kept in the session). */
$studentDeptID = 0;
if ($st = $conn->prepare("SELECT departmentID FROM tbl_users WHERE userName = ? LIMIT 1")) {
  $st->bind_param('s', $_SESSION['username']);
  $st->execute();
  $studentDeptID = (int)($st->get_result()->fetch_assoc()['departmentID'] ?? 0);
  $st->close();
}
if (!isset($deptNames[$studentDeptID])) $studentDeptID = 0;

/* Students only ever see active advisers who have a record to show. */
$active = array_filter($profiles, fn($p) => $p['status'] === 'Active' && ($p['totalStudies'] > 0 || !empty($p['declared'])));

/* ---------- Recommender ----------
   Scoped to one school (default: the student's own). The topic is
   categorized with that school's categories and only that school's
   advisers are ranked. "All schools" (0) uses every category. */
$topic   = trim((string)($_GET['topic'] ?? ''));
$topic   = mb_substr($topic, 0, 1000, 'UTF-8');
$recDept = isset($_GET['rec_department_id']) ? (int)$_GET['rec_department_id'] : $studentDeptID;
if ($recDept > 0 && !isset($deptNames[$recDept])) $recDept = 0;
$rec     = null;
if ($topic !== '' && $data['ready']) {
  $rec = adviser_recommend($topic, $active, 5, false, $recDept, (string)($deptNames[$recDept] ?? ''));
}

/* ---------- Directory filters ---------- */
$q         = trim((string)($_GET['q'] ?? ''));
$fDept     = (int)($_GET['department_id'] ?? 0);
if ($fDept > 0 && !isset($deptNames[$fDept])) $fDept = 0;
$fCategory = (string)($_GET['category'] ?? '');
// The specialization must belong to the selected school (or to any school when none is selected).
if (!in_array($fCategory, adviser_category_list($fDept > 0 ? $deptNames[$fDept] : null), true)) $fCategory = '';
$focusID   = (int)($_GET['adviser'] ?? 0);

$directory = array_filter($active, function ($p) use ($q, $fCategory, $fDept) {
  if ($fDept > 0 && (int)($p['departmentID'] ?? 0) !== $fDept) return false;
  if ($fCategory !== '') {
    $has = false;
    foreach ($p['expertise'] as $e) if ($e['category'] === $fCategory) { $has = true; break; }
    if (!$has) return false;
  }
  if ($q !== '' && mb_stripos($p['name'], $q, 0, 'UTF-8') === false) return false;
  return true;
});
// A linked adviser (?adviser=ID) is always shown, even if filters hide it.
if ($focusID > 0 && isset($active[$focusID]) && !isset($directory[$focusID])) {
  $directory[$focusID] = $active[$focusID];
}
// Sort: by strength in the selected specialization, otherwise by experience then name.
uasort($directory, function ($x, $y) use ($fCategory) {
  if ($fCategory !== '') {
    $sx = 0; $sy = 0;
    foreach ($x['expertise'] as $e) if ($e['category'] === $fCategory) $sx = $e['score'];
    foreach ($y['expertise'] as $e) if ($e['category'] === $fCategory) $sy = $e['score'];
    if ($sx !== $sy) return $sy <=> $sx;
  }
  return [$y['totalStudies'], $x['name']] <=> [$x['totalStudies'], $y['name']];
});
$hasFilter = ($q !== '' || $fCategory !== '' || $fDept > 0);

function sa_dept(array $deptNames, $id): string {
  $id = (int)$id;
  return $deptNames[$id] ?? '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Find an Adviser | CCT Digital Thesis Repository</title>
  <meta name="description" content="Find a research adviser whose specialization matches your proposed topic.">
  <link rel="stylesheet" href="<?= $base_url ?>bootstrap-5.3.5-dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?= $base_url ?>vendor/fontawesome-free/css/all.min.css">
  <link rel="stylesheet" href="<?= $base_url ?>assets/fonts/nunito/nunito.css">
  <link rel="stylesheet" href="<?= $base_url ?>css/pages/student_dashboard.css">
  <link rel="stylesheet" href="<?= $base_url ?>css/pages/student_advisers.css?v=<?= @filemtime(__DIR__ . '/css/pages/student_advisers.css') ?: 1 ?>">
  <link rel="stylesheet" href="<?= $base_url ?>css/brand.css?v=<?= @filemtime(__DIR__ . '/css/brand.css') ?: 1 ?>">
</head>
<body>

<nav class="navbar navbar-expand-lg student-navbar">
  <div class="container-fluid">
    <?php require_once __DIR__ . '/../backend/includes/brand.php'; echo cct_rde_brand($base_url, 'student_dashboard.php'); ?>
    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarCollapse" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarCollapse">
      <ul class="navbar-nav ms-auto mb-2 mb-lg-0 align-items-lg-center gap-1">
        <li class="nav-item">
          <a class="nav-link" href="student_dashboard.php"><i class="fas fa-book-open me-1"></i> Browse Abstracts</a>
        </li>
        <li class="nav-item">
          <a class="nav-link active-page" href="student_advisers.php" aria-current="page"><i class="fas fa-chalkboard-teacher me-1"></i> Find an Adviser</a>
        </li>
        <li class="nav-item">
          <span class="nav-link"><i class="fas fa-user-graduate me-1"></i><?= htmlspecialchars($_SESSION['username'] ?? 'Student') ?></span>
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

<div class="dashboard-container">

  <div class="results-header">
    <div>
      <h2><i class="fas fa-chalkboard-teacher me-2" style="color:var(--apple-maroon);font-size:1.15rem;"></i>Find an Adviser</h2>
      <div class="text-muted" style="font-size:0.85rem;margin-top:2px;">
        Matched using the research each adviser has supervised and their verified specializations
      </div>
    </div>
    <span class="stats-badge"><?= count($active) ?> adviser<?= count($active) === 1 ? '' : 's' ?></span>
  </div>

  <?php if (!$data['ready']): ?>
    <div class="alert alert-warning">Adviser profiles are not available right now. Please try again later or contact your research coordinator.</div>
  <?php else: ?>

  <!-- ── Recommender ─────────────────────────────── -->
  <div class="filter-card">
    <div class="filter-card-title"><i class="fas fa-lightbulb me-2"></i>Get adviser suggestions for your topic</div>
    <form method="get" action="student_advisers.php" class="adv-topic-form">
      <div class="row g-2">
        <div class="col-md-4">
          <label for="rec_department_id" class="form-label">School</label>
          <select id="rec_department_id" name="rec_department_id" class="form-select">
            <option value="0" <?= $recDept === 0 ? 'selected' : '' ?>>All schools</option>
            <?php foreach ($departments as $d): ?>
              <option value="<?= (int)$d['id'] ?>" <?= $recDept === (int)$d['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($d['name']) ?><?= (int)$d['id'] === $studentDeptID ? ' (your school)' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-8">
          <label for="topic" class="form-label">Your proposed research title or topic</label>
          <div class="d-flex flex-column flex-md-row gap-2">
            <input type="text" id="topic" name="topic" class="form-control" maxlength="1000" required
                   value="<?= htmlspecialchars($topic) ?>"
                   placeholder="e.g. Arduino-based water level monitoring with SMS alert for flood-prone barangays">
            <button type="submit" class="btn btn-maroon flex-shrink-0"><i class="fas fa-search me-1"></i> Suggest Advisers</button>
          </div>
        </div>
      </div>
      <div class="form-text">Tip: a working title or one or two sentences about your study gives the best matches. Only advisers of the selected school are suggested, matched using that school's research areas.</div>
    </form>

    <?php if ($rec !== null): ?>
      <div class="adv-results mt-3">
        <?php if (!$rec['ok']): ?>
          <div class="alert alert-warning mb-0"><?= htmlspecialchars($rec['error']) ?></div>
        <?php elseif (!$rec['results']): ?>
          <div class="alert alert-light border mb-0">
            <i class="fas fa-info-circle me-1"></i>
            No adviser<?= $recDept > 0 ? ' in ' . htmlspecialchars($deptNames[$recDept]) : '' ?> closely matches this topic yet. Try describing it with other words, choose another school, or browse the directory below.
          </div>
        <?php else: ?>
          <?php if ($rec['topicCategories']): ?>
            <p class="adv-topic-cats mb-2">
              Your topic looks like:
              <?php foreach (array_slice($rec['topicCategories'], 0, 3, true) as $c => $share): ?>
                <span class="keyword-chip"><?= htmlspecialchars($c) ?></span>
              <?php endforeach; ?>
            </p>
          <?php endif; ?>
          <div class="adv-rec-list">
            <?php foreach ($rec['results'] as $i => $r): ?>
              <div class="adv-rec-card">
                <div class="adv-rec-rank"><?= $i + 1 ?></div>
                <div class="adv-rec-body">
                  <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                    <div>
                      <h3 class="adv-name mb-0"><?= htmlspecialchars($r['name']) ?></h3>
                      <div class="adv-sub"><?= htmlspecialchars(sa_dept($deptNames, $r['departmentID'])) ?><?= sa_dept($deptNames, $r['departmentID']) !== '' ? ' · ' : '' ?><?= (int)$r['totalStudies'] ?> advised stud<?= $r['totalStudies'] === 1 ? 'y' : 'ies' ?></div>
                    </div>
                    <div class="adv-match" title="How closely this adviser's work matches your topic">
                      <span class="adv-match-num"><?= (int)$r['percent'] ?>%</span>
                      <span class="adv-match-label">match</span>
                    </div>
                  </div>
                  <div class="adv-bar"><span style="width:<?= max(4, min(100, (int)$r['percent'])) ?>%"></span></div>

                  <?php if ($r['reasons']): ?>
                    <div class="adv-why">
                      <i class="fas fa-check text-success me-1"></i>
                      <?php foreach ($r['reasons'] as $j => $why): ?>
                        <?= $j > 0 ? '; ' : '' ?>
                        <?php if ($why['studies'] > 0): ?>
                          advised <?= (int)$why['studies'] ?> stud<?= $why['studies'] === 1 ? 'y' : 'ies' ?> in <strong><?= htmlspecialchars($why['category']) ?></strong>
                        <?php else: ?>
                          specializes in <strong><?= htmlspecialchars($why['category']) ?></strong>
                        <?php endif; ?>
                        <?php if ($why['declared']): ?><span class="verified-mark" title="Verified by the research office"><i class="fas fa-check-circle"></i> verified</span><?php endif; ?>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>

                  <?php if ($r['similar']): ?>
                    <div class="adv-similar">
                      <div class="adv-similar-title">Similar studies they advised</div>
                      <ul>
                        <?php foreach ($r['similar'] as $s): ?>
                          <li>
                            <?= htmlspecialchars($s['title']) ?><?= $s['year'] ? ' (' . (int)$s['year'] . ')' : '' ?>
                            <?php if (!empty($s['matched'])): ?>
                              <span class="adv-matched">matches your topic on:
                                <?php foreach ($s['matched'] as $w): ?><span class="adv-matched-word"><?= htmlspecialchars($w) ?></span><?php endforeach; ?>
                              </span>
                            <?php endif; ?>
                          </li>
                        <?php endforeach; ?>
                      </ul>
                    </div>
                  <?php endif; ?>

                  <a class="btn btn-outline-campus btn-sm mt-2" href="student_advisers.php?adviser=<?= (int)$r['adviserID'] ?>&amp;topic=<?= urlencode($topic) ?>&amp;rec_department_id=<?= (int)$recDept ?>#adviser-<?= (int)$r['adviserID'] ?>">
                    <i class="fas fa-id-badge me-1"></i> View profile
                  </a>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
          <p class="adv-note mt-2 mb-0">
            Suggestions are a guide only. Final adviser assignment follows your department's process.
          </p>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- ── Directory ───────────────────────────────── -->
  <!-- The directory filter is independent of the topic suggestions: it does
       not resend the last topic (which re-ran the suggestion search), and it
       returns to this section (#adviser-directory) instead of the page top. -->
  <div class="filter-card" id="adviser-directory">
    <div class="filter-card-title"><i class="fas fa-address-book me-2"></i>Adviser directory</div>
    <form method="get" action="student_advisers.php#adviser-directory" id="dirForm">
      <div class="row g-3">
        <div class="col-sm-6 col-lg-4">
          <label class="form-label">Adviser name</label>
          <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($q) ?>" placeholder="Search by name">
        </div>
        <div class="col-sm-6 col-lg-3">
          <label class="form-label">Specialization</label>
          <select name="category" id="dirCategory" class="form-select">
            <option value="">All Specializations</option>
            <?php foreach ($departments as $d): $did = (int)$d['id']; if (empty($deptCategoryMap[$did])) continue; ?>
              <optgroup label="<?= htmlspecialchars($d['name']) ?>" data-dept="<?= $did ?>" <?= ($fDept > 0 && $fDept !== $did) ? 'hidden disabled' : '' ?>>
                <?php foreach ($deptCategoryMap[$did] as $c): ?>
                  <option value="<?= htmlspecialchars($c) ?>" <?= ($fCategory === $c && ($fDept === 0 || $fDept === $did)) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                <?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-sm-6 col-lg-3">
          <label class="form-label">Department</label>
          <select name="department_id" id="dirDepartment" class="form-select">
            <option value="0">All Departments</option>
            <?php foreach ($departments as $d): ?>
              <option value="<?= (int)$d['id'] ?>" <?= $fDept === (int)$d['id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-sm-6 col-lg-2 d-flex align-items-end gap-2">
          <button type="submit" class="btn btn-maroon w-100"><i class="fas fa-filter me-1"></i> Apply</button>
          <?php if ($hasFilter): ?>
            <a href="student_advisers.php#adviser-directory" class="btn btn-outline-campus flex-shrink-0" title="Clear filters"><i class="fas fa-times"></i></a>
          <?php endif; ?>
        </div>
      </div>
    </form>
  </div>

  <div class="adv-grid">
    <?php if (!$directory): ?>
      <div class="empty-state" style="grid-column:1 / -1;">
        <div class="empty-state-icon"><i class="fas fa-chalkboard-teacher"></i></div>
        <h4 class="fw-bold">No advisers found</h4>
        <p class="text-muted">Try a different name, specialization, or department.</p>
      </div>
    <?php else: foreach ($directory as $p): $pid = (int)$p['id']; $isFocus = ($pid === $focusID); ?>
      <div class="adv-card<?= $isFocus ? ' adv-card-focus' : '' ?>" id="adviser-<?= $pid ?>">
        <h3 class="adv-name"><?= htmlspecialchars($p['name']) ?></h3>
        <div class="adv-sub">
          <?= htmlspecialchars($p['departmentName'] ?: '') ?><?= $p['departmentName'] ? ' · ' : '' ?><?= (int)$p['totalStudies'] ?> advised stud<?= $p['totalStudies'] === 1 ? 'y' : 'ies' ?>
        </div>

        <div class="adv-specs">
          <?php if (!$p['expertise']): ?>
            <span class="text-muted small">Specializations not identified yet</span>
          <?php else: foreach (array_slice($p['expertise'], 0, 4) as $e): ?>
            <span class="spec-pill <?= $e['declared'] ? 'is-verified' : '' ?>"
                  title="<?= $e['declared'] ? 'Verified by the research office' : 'Based on studies this adviser supervised' ?>">
              <?php if ($e['declared']): ?><i class="fas fa-check-circle me-1"></i><?php endif; ?>
              <?= htmlspecialchars($e['category']) ?><?php if ($e['studies'] > 0): ?> <span class="spec-count"><?= (int)$e['studies'] ?></span><?php endif; ?>
            </span>
          <?php endforeach; endif; ?>
        </div>

        <?php if ($p['studies']): ?>
          <button class="btn btn-outline-campus btn-sm mt-auto" type="button" data-bs-toggle="collapse"
                  data-bs-target="#studies-<?= $pid ?>" aria-expanded="<?= $isFocus ? 'true' : 'false' ?>" aria-controls="studies-<?= $pid ?>">
            <i class="fas fa-list me-1"></i> Advised studies (<?= count($p['studies']) ?>)
          </button>
          <div class="collapse<?= $isFocus ? ' show' : '' ?>" id="studies-<?= $pid ?>">
            <ul class="adv-study-list">
              <?php foreach ($p['studies'] as $s): ?>
                <li>
                  <span class="adv-study-year"><?= (int)$s['year'] ?></span>
                  <span><?= htmlspecialchars($s['title']) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; endif; ?>
  </div>

  <div class="adv-legend">
    <span class="spec-pill is-verified"><i class="fas fa-check-circle me-1"></i>Verified</span> confirmed by the research office ·
    <span class="spec-pill">Area <span class="spec-count">3</span></span> number of studies advised in that area
  </div>

  <?php endif; ?>
</div>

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

<script src="<?= $base_url ?>bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>
<script>
  // Directory: only list the selected school's specializations.
  (function () {
    var dept = document.getElementById('dirDepartment');
    var cat  = document.getElementById('dirCategory');
    if (!dept || !cat) return;
    dept.addEventListener('change', function () {
      var d = this.value;
      cat.querySelectorAll('optgroup').forEach(function (g) {
        var show = (d === '0' || g.getAttribute('data-dept') === d);
        g.hidden = !show; g.disabled = !show;
      });
      var sel = cat.options[cat.selectedIndex];
      if (sel && sel.parentElement && sel.parentElement.disabled) cat.value = '';
    });
  })();

  // Bring a linked adviser profile into view.
  (function () {
    var focus = document.querySelector('.adv-card-focus');
    if (focus) focus.scrollIntoView({ behavior: 'smooth', block: 'center' });
  })();
</script>
</body>
</html>
