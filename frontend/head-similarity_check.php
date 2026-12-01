<?php
// head-similarity_check.php - Intra-repository duplicate/similarity check.
//
// Why this exists: the system runs online now, which raises the question
// of checking research content against existing intellectual property.
// True plagiarism-vs-the-internet checking needs a paid third-party
// service (Turnitin/iThenticate/Copyscape) and real internet access — a
// separate decision from this feature. What this page does instead is
// fully offline and free: compare every research record's cached abstract
// text against every other record ALREADY IN THIS REPOSITORY using
// TF-IDF + cosine similarity (see includes/similarity_checker.php), to
// catch resubmissions or suspiciously close overlap within the school's
// own archive. It does not check against anything outside this database.
//
// Only accessible to Research Head role.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/similarity_checker.php';

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Research Head') {
    header('Location: login.php');
    exit;
}

$page_title = 'Research Head | Similarity Check';

function simcheck_column_exists(mysqli $conn, string $table, string $column): bool {
  $t = $conn->real_escape_string($table);
  $c = $conn->real_escape_string($column);
  $res = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
  return $res && $res->num_rows > 0;
}

$abstractTextAvailable = simcheck_column_exists($conn, 'tbl_research', 'abstractText');

/* ---------- Build the corpus: every research's classified text ----------
   Same content-first-title-fallback convention used by the SDG/category
   classifier and keyword extraction: prefer the cached extracted abstract
   text, fall back to the title only if that record has no cached text
   yet (never uploaded through the classifier, or not yet reindexed). */
$records = [];
$sql = $abstractTextAvailable
  ? "SELECT researchID, researchTitle, researchYear, abstractPDF, abstractText FROM tbl_research ORDER BY researchID ASC"
  : "SELECT researchID, researchTitle, researchYear, abstractPDF, NULL AS abstractText FROM tbl_research ORDER BY researchID ASC";
if ($rs = $conn->query($sql)) {
  $records = $rs->fetch_all(MYSQLI_ASSOC);
}

$corpus = [];       // researchID => text used for comparison
$usedFallback = []; // researchID => true if title-only (no cached abstract text)
$byId = [];         // researchID => record row, for quick lookup when rendering
foreach ($records as $row) {
  $id = (int) $row['researchID'];
  $byId[$id] = $row;
  $text = trim((string) ($row['abstractText'] ?? ''));
  if ($text === '') {
    $text = (string) $row['researchTitle'];
    $usedFallback[$id] = true;
  } else {
    $usedFallback[$id] = false;
  }
  $corpus[$id] = $text;
}

$totalResearch = count($corpus);
$totalFallback = count(array_filter($usedFallback));

/* ---------- Base URL for "view PDF" links (same pattern used by
   search_abstracts.php / student_dashboard.php) ---------- */
function pdf_url(string $path, string $base_url): string {
  if ($path === '') return '';
  if (preg_match('#^https?://#i', $path)) return $path;
  return rtrim($base_url, '/') . '/' . ltrim($path, '/');
}

/* ---------- System-wide duplicate scan ---------- */
$scanThreshold = isset($_POST['threshold']) ? (float) $_POST['threshold'] : 0.35;
if ($scanThreshold < 0.0 || $scanThreshold > 1.0) $scanThreshold = 0.35;

$scanPairs = null; // set after a run
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_scan'])) {
  csrf_verify();
  @set_time_limit(0);
  @ini_set('memory_limit', '512M');
  $scanPairs = find_all_similar_pairs($corpus, $scanThreshold);
}

/* ---------- Single-record check ---------- */
$checkID = isset($_GET['check_id']) ? (int) $_GET['check_id'] : 0;
$checkMatches = null;
if ($checkID > 0 && isset($corpus[$checkID])) {
  $checkMatches = array_slice(find_similar_research($corpus, $checkID), 0, 10);
}

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>
<div id="mainContentScroll">
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h3 font-weight-bold text-dark m-0">
                <i class="fas fa-clone mr-2 text-primary"></i>Similarity Check
            </h1>
            <p class="text-muted mb-0">
              Compare research content against everything else already in this repository to catch resubmissions
              or suspiciously close overlap — offline, free, and checked only against this school's own archive.
            </p>
        </div>
    </div>

    <div class="alert alert-info">
      <i class="fas fa-info-circle mr-2"></i>
      This checks research <strong>against each other inside this repository only</strong> — it is not a
      plagiarism check against the wider internet or published journals. That would require a paid third-party
      service (e.g. Turnitin, iThenticate, Copyscape) with real internet access, which is a separate feature from
      this one.
    </div>

    <?php if (!$abstractTextAvailable): ?>
      <div class="alert alert-warning">
        <i class="fas fa-exclamation-triangle mr-2"></i>
        Cached abstract text isn't set up on this install yet — run <code>nlp_schema_migration.sql</code> first.
        Until then, this falls back to comparing research titles only, which is much less reliable.
      </div>
    <?php elseif ($totalFallback > 0): ?>
      <div class="alert alert-warning">
        <i class="fas fa-exclamation-triangle mr-2"></i>
        <strong><?= number_format($totalFallback) ?></strong> of <?= number_format($totalResearch) ?> research
        record(s) have no cached abstract text yet, so comparisons for those fall back to the title only (much
        weaker). Run <a href="head-reindex_research.php">Reindex Research</a> first for the most reliable results.
      </div>
    <?php endif; ?>

    <div class="row mb-4">
        <div class="col-xl-6 col-md-6 mb-4">
          <div class="card border-left-primary shadow h-100 py-2">
            <div class="card-body">
              <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Total Research</div>
              <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($totalResearch) ?></div>
            </div>
          </div>
        </div>
        <div class="col-xl-6 col-md-6 mb-4">
          <div class="card border-left-warning shadow h-100 py-2">
            <div class="card-body">
              <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Using Title-Only Fallback</div>
              <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($totalFallback) ?> / <?= number_format($totalResearch) ?></div>
            </div>
          </div>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-search mr-2"></i>System-Wide Duplicate Scan</h6>
        </div>
        <div class="card-body">
            <p class="mb-3">
              Compares every research record against every other one and lists any pair scoring at or above the
              chosen threshold. Higher thresholds mean fewer, more confident matches; lower thresholds catch more
              borderline overlap but also more false positives from unrelated research that just shares domain
              vocabulary (e.g. two unrelated IT systems both using words like "database" and "interface").
            </p>
            <form method="POST" class="form-inline mb-0">
                <?= csrf_field() ?>
                <input type="hidden" name="run_scan" value="1">
                <label class="mr-2 mb-2" for="threshold">Similarity threshold:</label>
                <select name="threshold" id="threshold" class="form-control mr-2 mb-2">
                  <?php foreach ([0.25 => 'Low (0.25) — catches more, more false positives', 0.35 => 'Medium (0.35) — recommended default', 0.5 => 'High (0.50) — only strong overlap', 0.7 => 'Very High (0.70) — near-duplicates only'] as $val => $label): ?>
                    <option value="<?= $val ?>" <?= (abs($scanThreshold - $val) < 0.001) ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary mb-2"><i class="fas fa-play mr-1"></i> Scan All Research</button>
            </form>

            <?php if ($scanPairs !== null): ?>
              <hr>
              <?php if (empty($scanPairs)): ?>
                <div class="alert alert-success mb-0">
                  <i class="fas fa-check-circle mr-1"></i>
                  No pairs found at or above a similarity score of <?= number_format($scanThreshold, 2) ?> — nothing
                  flagged as a possible duplicate.
                </div>
              <?php else: ?>
                <p class="mb-2"><strong><?= count($scanPairs) ?></strong> pair(s) found at or above <?= number_format($scanThreshold, 2) ?>:</p>
                <div class="table-responsive">
                  <table class="table table-sm table-hover mb-0">
                    <thead>
                      <tr>
                        <th>Similarity</th>
                        <th>Research A</th>
                        <th>Research B</th>
                        <th></th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($scanPairs as $pair):
                        $a = $byId[$pair['id_a']] ?? null;
                        $b = $byId[$pair['id_b']] ?? null;
                        if (!$a || !$b) continue;
                        $pctScore = $pair['score'] * 100;
                        $rowClass = $pctScore >= 70 ? 'table-danger' : ($pctScore >= 50 ? 'table-warning' : '');
                      ?>
                        <tr class="<?= $rowClass ?>">
                          <td class="font-weight-bold"><?= number_format($pctScore, 1) ?>%</td>
                          <td>
                            #<?= (int) $a['researchID'] ?> — <?= htmlspecialchars($a['researchTitle']) ?>
                            <span class="text-muted">(<?= htmlspecialchars((string) $a['researchYear']) ?>)</span>
                            <?php if ($usedFallback[(int) $a['researchID']]): ?><span class="badge badge-light border ml-1">title-only</span><?php endif; ?>
                          </td>
                          <td>
                            #<?= (int) $b['researchID'] ?> — <?= htmlspecialchars($b['researchTitle']) ?>
                            <span class="text-muted">(<?= htmlspecialchars((string) $b['researchYear']) ?>)</span>
                            <?php if ($usedFallback[(int) $b['researchID']]): ?><span class="badge badge-light border ml-1">title-only</span><?php endif; ?>
                          </td>
                          <td class="text-nowrap">
                            <?php $pdfA = pdf_url($a['abstractPDF'] ?? '', $base_url); ?>
                            <?php if ($pdfA): ?><a href="<?= htmlspecialchars($pdfA) ?>" target="_blank" class="btn btn-sm btn-outline-primary">View A</a><?php endif; ?>
                            <?php $pdfB = pdf_url($b['abstractPDF'] ?? '', $base_url); ?>
                            <?php if ($pdfB): ?><a href="<?= htmlspecialchars($pdfB) ?>" target="_blank" class="btn btn-sm btn-outline-primary">View B</a><?php endif; ?>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-file-search mr-2"></i>Check One Record</h6>
        </div>
        <div class="card-body">
            <p class="mb-3">
              See the top matches for one specific research record against everything else in the repository —
              useful right after a new submission, to check it before approving it.
            </p>
            <form method="GET" class="form-inline">
                <select name="check_id" class="form-control mr-2 mb-2" style="min-width:380px;">
                  <option value="">-- Select a research record --</option>
                  <?php foreach ($records as $row): $rid = (int) $row['researchID']; ?>
                    <option value="<?= $rid ?>" <?= ($checkID === $rid) ? 'selected' : '' ?>>
                      #<?= $rid ?> — <?= htmlspecialchars($row['researchTitle']) ?> (<?= htmlspecialchars((string) $row['researchYear']) ?>)
                    </option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-outline-primary mb-2"><i class="fas fa-search mr-1"></i> Check</button>
            </form>

            <?php if ($checkID > 0 && $checkMatches === null): ?>
              <div class="alert alert-warning mb-0">Research #<?= $checkID ?> wasn't found.</div>
            <?php elseif ($checkMatches !== null): ?>
              <hr>
              <h6 class="font-weight-bold">
                #<?= $checkID ?> — <?= htmlspecialchars($byId[$checkID]['researchTitle']) ?>
                <?php if ($usedFallback[$checkID]): ?><span class="badge badge-light border ml-1">compared using title only — no cached abstract text</span><?php endif; ?>
              </h6>

              <?php if (empty($checkMatches) || $checkMatches[0]['score'] <= 0): ?>
                <div class="alert alert-success mb-0">
                  <i class="fas fa-check-circle mr-1"></i>No meaningful overlap found with any other research in the repository.
                </div>
              <?php else: ?>
                <div class="table-responsive">
                  <table class="table table-sm table-hover mb-0">
                    <thead>
                      <tr>
                        <th>Similarity</th>
                        <th>Research</th>
                        <th></th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($checkMatches as $m):
                        if ($m['score'] <= 0) continue;
                        $other = $byId[$m['id']] ?? null;
                        if (!$other) continue;
                        $pctScore = $m['score'] * 100;
                        $rowClass = $pctScore >= 70 ? 'table-danger' : ($pctScore >= 50 ? 'table-warning' : '');
                      ?>
                        <tr class="<?= $rowClass ?>">
                          <td class="font-weight-bold"><?= number_format($pctScore, 1) ?>%</td>
                          <td>
                            #<?= (int) $other['researchID'] ?> — <?= htmlspecialchars($other['researchTitle']) ?>
                            <span class="text-muted">(<?= htmlspecialchars((string) $other['researchYear']) ?>)</span>
                            <?php if ($usedFallback[(int) $other['researchID']]): ?><span class="badge badge-light border ml-1">title-only</span><?php endif; ?>
                          </td>
                          <td class="text-nowrap">
                            <?php $pdfOther = pdf_url($other['abstractPDF'] ?? '', $base_url); ?>
                            <?php if ($pdfOther): ?><a href="<?= htmlspecialchars($pdfOther) ?>" target="_blank" class="btn btn-sm btn-outline-primary">View PDF</a><?php endif; ?>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

</div>
</div>
<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>
