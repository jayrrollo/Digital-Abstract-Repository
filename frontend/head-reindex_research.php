<?php
// head-reindex_research.php - Backfill/refresh NLP data (abstract text cache,
// auto-category, SDG tags) for research records already in the system.
//
// Why this exists: abstract-text caching, auto-categorization, and SDG
// tagging only run automatically at UPLOAD time (coor-upload_research.php).
// Any research uploaded before those features existed, or before the SDG
// keyword lexicon was updated, never gets reprocessed on its own. This page
// re-runs the same classification pipeline against every research record's
// already-stored abstract PDF, so existing records catch up with whatever
// the categorizer/SDG classifier can currently recognize.
//
// Only accessible to Research Head role.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/settings.php';
require_once __DIR__ . '/../backend/includes/pdf_text_extractor.php';
require_once __DIR__ . '/../backend/includes/categorizer.php';
require_once __DIR__ . '/../backend/includes/sdg_classifier.php';
require_once __DIR__ . '/../backend/includes/keyword_extractor.php';
require_once __DIR__ . '/../backend/includes/ip_classifier.php';

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Research Head') {
    header('Location: login.php');
    exit;
}

$page_title = 'Research Head | Reindex Research';

/* ---------- Table/column availability (same guarded pattern used elsewhere) ---------- */
function reindex_table_exists(mysqli $conn, string $table): bool {
  $t = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$t}'");
  return $res && $res->num_rows > 0;
}
function reindex_column_exists(mysqli $conn, string $table, string $column): bool {
  $t = $conn->real_escape_string($table);
  $c = $conn->real_escape_string($column);
  $res = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
  return $res && $res->num_rows > 0;
}

$nlpColumnsReady = reindex_column_exists($conn, 'tbl_research', 'abstractText')
                 && reindex_column_exists($conn, 'tbl_research', 'autoCategory');
$sdgTableReady   = reindex_table_exists($conn, 'tbl_researchSDG');

/* ---------- Totals for the "before" summary ---------- */
$totalResearch = (int)($conn->query("SELECT COUNT(*) AS c FROM tbl_research")->fetch_assoc()['c'] ?? 0);

$totalCategorized = 0;
if ($nlpColumnsReady) {
  $r = $conn->query("SELECT COUNT(*) AS c FROM tbl_research WHERE autoCategory IS NOT NULL AND autoCategory <> '' AND autoCategory <> 'Uncategorized'");
  $totalCategorized = (int)($r->fetch_assoc()['c'] ?? 0);
}

$totalSdgTagged = 0;
if ($sdgTableReady) {
  $r = $conn->query("SELECT COUNT(DISTINCT researchID) AS c FROM tbl_researchSDG");
  $totalSdgTagged = (int)($r->fetch_assoc()['c'] ?? 0);
}

/* ---------- Run the reindex ---------- */
$results = null; // set after a run

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_reindex'])) {
  csrf_verify();

  @set_time_limit(0);
  @ini_set('memory_limit', '512M');

  $processed = 0;
  $categorized = 0;
  $sdgTagged = 0;
  $ipAnalyzed = 0;
  $skippedNoFile = 0;
  $errors = [];

  $rows = [];
  if ($rs = $conn->query("SELECT researchID, researchTitle, abstractPDF, departmentID FROM tbl_research ORDER BY researchID ASC")) {
    $rows = $rs->fetch_all(MYSQLI_ASSOC);
  }

  foreach ($rows as $row) {
    $researchID = (int)$row['researchID'];
    $title      = (string)$row['researchTitle'];
    $relPath    = trim((string)($row['abstractPDF'] ?? ''));

    if ($relPath === '') {
      $skippedNoFile++;
      continue;
    }

    $absPath = rtrim(__DIR__, '/\\') . '/' . ltrim($relPath, '/\\');
    if (!is_file($absPath)) {
      $skippedNoFile++;
      $errors[] = "Research #{$researchID} ({$title}): abstract PDF not found on disk ({$relPath}).";
      continue;
    }

    try {
      $pdfText      = extract_text_from_pdf($absPath);
      $abstractOnly = $pdfText !== '' ? pdf_isolate_abstract_section($pdfText) : '';
      $sourceText   = $abstractOnly !== '' ? $abstractOnly : $title;

      // ---- Category ----
      $catResult = ['category' => ''];   // reset per record (also used for the SDG fallback)
      if ($nlpColumnsReady) {
        // Only this research's own school's categories (same as upload/edit).
        $catResult = categorize_for_department($conn, $sourceText, (int)($row['departmentID'] ?? 0));
        if ($upd = $conn->prepare("UPDATE tbl_research SET abstractText=?, autoCategory=?, indexedAt=NOW() WHERE researchID=?")) {
          $upd->bind_param('ssi', $abstractOnly, $catResult['category'], $researchID);
          $upd->execute();
          $upd->close();
          if ($catResult['category'] !== 'Uncategorized') $categorized++;
        }
      }

      // ---- SDG ----
      if ($sdgTableReady) {
        // keywords + title context ("for ... School/Clinic/City") + category fallback
        $sdgMatches = classify_sdgs_for_research($sourceText, $title, (string)($catResult['category'] ?? ''));

        if ($delSdg = $conn->prepare("DELETE FROM tbl_researchSDG WHERE researchID=?")) {
          $delSdg->bind_param('i', $researchID);
          $delSdg->execute();
          $delSdg->close();
        }

        if (!empty($sdgMatches) && ($insSdg = $conn->prepare("INSERT INTO tbl_researchSDG (researchID, sdgNumber, sdgName, matchScore) VALUES (?, ?, ?, ?)"))) {
          foreach ($sdgMatches as $m) {
            $insSdg->bind_param('iisd', $researchID, $m['sdg'], $m['name'], $m['score']);
            $insSdg->execute();
          }
          $insSdg->close();
          $sdgTagged++;
        }
      }

      // ---- Intellectual Property potential ----
      if (ip_classify_and_store($conn, $researchID, $abstractOnly, $title, (string)($catResult['category'] ?? ''), (int)($row['departmentID'] ?? 0)) !== null) {
        $ipAnalyzed++;
      }

      $processed++;
    } catch (Throwable $e) {
      $errors[] = "Research #{$researchID} ({$title}): " . $e->getMessage();
    }
  }

  $results = [
    'total'          => count($rows),
    'processed'      => $processed,
    'categorized'    => $categorized,
    'sdg_tagged'     => $sdgTagged,
    'ip_analyzed'    => $ipAnalyzed,
    'skipped_nofile' => $skippedNoFile,
    'errors'         => $errors,
  ];

  // Refresh "before" totals so the page reflects the new state too
  $totalCategorized = $nlpColumnsReady
    ? (int)($conn->query("SELECT COUNT(*) AS c FROM tbl_research WHERE autoCategory IS NOT NULL AND autoCategory <> '' AND autoCategory <> 'Uncategorized'")->fetch_assoc()['c'] ?? 0)
    : 0;
  $totalSdgTagged = $sdgTableReady
    ? (int)($conn->query("SELECT COUNT(DISTINCT researchID) AS c FROM tbl_researchSDG")->fetch_assoc()['c'] ?? 0)
    : 0;
}

/* ---------- Inspect one record (transparency view) ----------
   Shows exactly what the pipeline saw and scored for a single research
   record: the raw extracted PDF text, the isolated abstract text that
   was actually classified, every category's raw score (not just the
   winner), every SDG's raw score (not just the ones that cleared the
   threshold), and what RAKE keyword extraction would currently produce
   from that same text (even though keyword tagging is disabled on
   upload). This exists so a result like "why did this record get SDG 9
   and not something else" or "did it actually read the abstract, not
   just the title" can always be checked directly instead of taken on
   faith. */
$inspectList = [];
if ($rs = $conn->query("SELECT researchID, researchTitle, researchYear FROM tbl_research ORDER BY researchYear DESC, researchID DESC")) {
  $inspectList = $rs->fetch_all(MYSQLI_ASSOC);
}

$inspectID = isset($_GET['inspect_id']) ? (int)$_GET['inspect_id'] : 0;
$inspect   = null;

if ($inspectID > 0) {
  $irStmt = $conn->prepare("SELECT researchID, researchTitle, researchYear, abstractPDF, departmentID FROM tbl_research WHERE researchID = ?");
  $irStmt->bind_param('i', $inspectID);
  $irStmt->execute();
  $irRow = $irStmt->get_result()->fetch_assoc();
  $irStmt->close();

  if ($irRow) {
    $irTitle   = (string)$irRow['researchTitle'];
    $irRelPath = trim((string)($irRow['abstractPDF'] ?? ''));
    $irAbsPath = $irRelPath !== '' ? rtrim(__DIR__, '/\\') . '/' . ltrim($irRelPath, '/\\') : '';

    $inspect = [
      'id'              => (int)$irRow['researchID'],
      'title'           => $irTitle,
      'year'            => $irRow['researchYear'],
      'rel_path'        => $irRelPath,
      'file_found'      => ($irAbsPath !== '' && is_file($irAbsPath)),
      'raw_text'        => '',
      'source_text'     => '',
      'used_fallback'   => false,
      'category'        => null,
      'sdg_scores'      => [],
      'keywords'        => [],
    ];

    if ($inspect['file_found']) {
      $inspect['raw_text'] = extract_text_from_pdf($irAbsPath);
    }
    $abstractOnly = $inspect['raw_text'] !== '' ? pdf_isolate_abstract_section($inspect['raw_text']) : '';
    $inspect['used_fallback'] = ($abstractOnly === '');
    $inspect['source_text']   = $abstractOnly !== '' ? $abstractOnly : $irTitle;

    $inspect['category']   = categorize_for_department($conn, $inspect['source_text'], (int)($irRow['departmentID'] ?? 0));
    $inspect['sdg_scores'] = classify_sdgs($inspect['source_text'], 0.0, 17); // every goal, unfiltered
    $inspect['keywords']   = extract_apa_keywords($inspect['source_text'], $irTitle, 5);
  }
}

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>
<div id="mainContentScroll">
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h3 font-weight-bold text-dark m-0">
                <i class="fas fa-sync-alt mr-2 text-primary"></i>Reindex Research (NLP)
            </h1>
            <p class="text-muted mb-0">
              Re-run auto-categorization and SDG tagging against every research record's already-uploaded abstract PDF.
            </p>
        </div>
    </div>

    <?php if (!$nlpColumnsReady): ?>
      <div class="alert alert-warning">
        <i class="fas fa-exclamation-triangle mr-2"></i>
        Auto-categorization isn't set up on this install yet — run <code>nlp_schema_migration.sql</code> first.
      </div>
    <?php endif; ?>
    <?php if (!$sdgTableReady): ?>
      <div class="alert alert-warning">
        <i class="fas fa-exclamation-triangle mr-2"></i>
        SDG tagging isn't set up on this install yet — run <code>sdg_schema_migration.sql</code> first.
      </div>
    <?php endif; ?>

    <div class="row mb-4">
        <div class="col-xl-4 col-md-6 mb-4">
          <div class="card border-left-primary shadow h-100 py-2">
            <div class="card-body">
              <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Total Research</div>
              <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($totalResearch) ?></div>
            </div>
          </div>
        </div>
        <div class="col-xl-4 col-md-6 mb-4">
          <div class="card border-left-info shadow h-100 py-2">
            <div class="card-body">
              <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Categorized</div>
              <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($totalCategorized) ?> / <?= number_format($totalResearch) ?></div>
            </div>
          </div>
        </div>
        <div class="col-xl-4 col-md-6 mb-4">
          <div class="card border-left-success shadow h-100 py-2">
            <div class="card-body">
              <div class="text-xs font-weight-bold text-success text-uppercase mb-1">SDG-Tagged</div>
              <div class="h5 mb-0 font-weight-bold text-gray-800"><?= number_format($totalSdgTagged) ?> / <?= number_format($totalResearch) ?></div>
            </div>
          </div>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-play mr-2"></i>Run Reindex</h6>
        </div>
        <div class="card-body">
            <p class="mb-3">
              This re-reads every research record's already-uploaded abstract PDF, re-extracts its text, and
              re-runs both the category and SDG keyword matchers — overwriting the current <code>autoCategory</code>
              and SDG tags with fresh results. Useful after updating either lexicon, or for records uploaded
              before these features existed. Research with no abstract file on disk is skipped and listed below.
              This does not change anything else about the record (title, authors, status, etc.) and does not
              touch the manuscript file.
            </p>
            <form method="POST" onsubmit="return confirm('Re-run category and SDG classification for all ' + <?= (int)$totalResearch ?> + ' research record(s)? This will overwrite existing category/SDG tags.');">
                <?= csrf_field() ?>
                <input type="hidden" name="run_reindex" value="1">
                <button type="submit" class="btn btn-primary" <?= (!$nlpColumnsReady && !$sdgTableReady) ? 'disabled' : '' ?>>
                    <i class="fas fa-sync-alt mr-1"></i> Reindex All Research
                </button>
            </form>
        </div>
    </div>

    <?php if ($results !== null): ?>
      <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-clipboard-check mr-2"></i>Reindex Results</h6>
        </div>
        <div class="card-body">
            <ul class="mb-3">
              <li><strong><?= number_format($results['total']) ?></strong> research record(s) found</li>
              <li><strong><?= number_format($results['processed']) ?></strong> successfully processed</li>
              <li><strong><?= number_format($results['categorized']) ?></strong> matched a category</li>
              <li><strong><?= number_format($results['sdg_tagged']) ?></strong> matched at least one SDG</li>
              <li><strong><?= number_format($results['ip_analyzed'] ?? 0) ?></strong> given an IP potential recommendation</li>
              <li><strong><?= number_format($results['skipped_nofile']) ?></strong> skipped (no abstract file on disk)</li>
            </ul>

            <?php if (!empty($results['errors'])): ?>
              <div class="alert alert-light border mb-0">
                <strong class="d-block mb-2"><i class="fas fa-info-circle text-warning mr-1"></i>Notes:</strong>
                <ul class="mb-0 small">
                  <?php foreach ($results['errors'] as $msg): ?>
                    <li><?= htmlspecialchars($msg) ?></li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php else: ?>
              <div class="alert alert-success mb-0">
                <i class="fas fa-check-circle mr-1"></i>No issues — every research record with an abstract file on disk was reprocessed cleanly.
              </div>
            <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-dark"><i class="fas fa-search mr-2"></i>Inspect a Record</h6>
        </div>
        <div class="card-body">
            <p class="mb-3">
              See exactly what the pipeline reads and scores for one research record — the raw text pulled from its
              abstract PDF, which category and SDG(s) it matched (and every score it computed, not just the winners),
              and what keyword extraction would currently produce from that same text. Useful for checking a
              surprising result instead of guessing at it.
            </p>
            <form method="GET" class="form-inline">
                <select name="inspect_id" class="form-control mr-2 mb-2" style="min-width:380px;">
                  <option value="">-- Select a research record --</option>
                  <?php foreach ($inspectList as $row): ?>
                    <option value="<?= (int)$row['researchID'] ?>" <?= ($inspectID === (int)$row['researchID']) ? 'selected' : '' ?>>
                      #<?= (int)$row['researchID'] ?> — <?= htmlspecialchars($row['researchTitle']) ?> (<?= htmlspecialchars((string)$row['researchYear']) ?>)
                    </option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-outline-primary mb-2"><i class="fas fa-search mr-1"></i> Inspect</button>
            </form>

            <?php if ($inspectID > 0 && $inspect === null): ?>
              <div class="alert alert-warning mb-0">Research #<?= $inspectID ?> wasn't found.</div>
            <?php elseif ($inspect !== null): ?>
              <hr>
              <h6 class="font-weight-bold">#<?= $inspect['id'] ?> — <?= htmlspecialchars($inspect['title']) ?></h6>

              <?php if (!$inspect['file_found']): ?>
                <div class="alert alert-danger">
                  <i class="fas fa-exclamation-triangle mr-1"></i>
                  No abstract PDF found on disk (<code><?= htmlspecialchars($inspect['rel_path']) ?></code>) —
                  classification fell back to the <strong>title only</strong>.
                </div>
              <?php elseif ($inspect['used_fallback']): ?>
                <div class="alert alert-warning">
                  <i class="fas fa-exclamation-triangle mr-1"></i>
                  No text could be extracted from this PDF (likely a scanned/image-only page, or a non-standard
                  font encoding this extractor can't read) — classification fell back to the <strong>title only</strong>.
                </div>
              <?php else: ?>
                <div class="alert alert-success">
                  <i class="fas fa-check-circle mr-1"></i>
                  Classification used the <strong>extracted abstract content</strong> below, not the title.
                </div>
              <?php endif; ?>

              <div class="row">
                <div class="col-md-6 mb-3">
                  <strong class="d-block mb-1">Text that was classified (<?= mb_strlen($inspect['source_text']) ?> chars):</strong>
                  <div class="border rounded p-2 bg-light small" style="max-height:220px; overflow-y:auto; white-space:pre-wrap;"><?= htmlspecialchars(mb_substr($inspect['source_text'], 0, 4000)) ?><?= (mb_strlen($inspect['source_text']) > 4000) ? "\n…(truncated)" : '' ?></div>
                </div>
                <div class="col-md-6 mb-3">
                  <strong class="d-block mb-1">APA keywords shown to students (author's "Keywords:" line first, otherwise generated; beneficiaries excluded):</strong>
                  <?php if (empty($inspect['keywords'])): ?>
                    <p class="text-muted small mb-0">No keywords extracted.</p>
                  <?php else: ?>
                    <?php foreach ($inspect['keywords'] as $kw): ?>
                      <span class="badge badge-light border mr-1 mb-1"><?= htmlspecialchars($kw['keyword']) ?> <span class="text-muted">(<?= $kw['source'] === 'author' ? 'author' : 'generated' ?>)</span></span>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>
              </div>

              <div class="row">
                <div class="col-md-6 mb-3">
                  <strong class="d-block mb-1">Category — winner: <?= htmlspecialchars($inspect['category']['category']) ?> (score <?= $inspect['category']['score'] ?>)</strong>
                  <table class="table table-sm mb-0">
                    <?php foreach ($inspect['category']['all_scores'] as $catName => $catScore): if ($catScore <= 0) continue; ?>
                      <tr class="<?= ($catName === $inspect['category']['category']) ? 'table-success' : '' ?>">
                        <td><?= htmlspecialchars($catName) ?></td>
                        <td class="text-right"><?= $catScore ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </table>
                  <?php if (!array_filter($inspect['category']['all_scores'])): ?>
                    <p class="text-muted small mb-0">No category keywords matched at all.</p>
                  <?php endif; ?>
                </div>
                <div class="col-md-6 mb-3">
                  <strong class="d-block mb-1">SDG — every goal's score (threshold to tag is 1.0, top 3 shown as badges):</strong>
                  <table class="table table-sm mb-0">
                    <?php foreach ($inspect['sdg_scores'] as $i => $sdg): if ($sdg['score'] <= 0) continue; ?>
                      <tr class="<?= ($i < 3 && $sdg['score'] >= 1.0) ? 'table-success' : '' ?>">
                        <td>SDG <?= $sdg['sdg'] ?> — <?= htmlspecialchars($sdg['name']) ?></td>
                        <td class="text-right"><?= $sdg['score'] ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </table>
                  <?php if (!array_filter($inspect['sdg_scores'], fn($s) => $s['score'] > 0)): ?>
                    <p class="text-muted small mb-0">No SDG keywords matched at all — none of the 17 goals' vocabulary appears in this text.</p>
                  <?php endif; ?>
                </div>
              </div>
            <?php endif; ?>
        </div>
    </div>

</div>
</div>
<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>
