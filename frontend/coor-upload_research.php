<?php
// coor-upload_research.php - NEW SCHEMA + resilient auto-archive (5-year rule) + unified logging helpers
// Changes (this update):
//  • Refactor: moved inline JS to /dtr/js/pages/coor-upload_research.js (no behavior removed)
//  • Keeps all existing upload logic, validations, duplicate-title check, and wizard behavior
//  • ✅ FIX: blocks duplicate PDF filenames across BOTH abstracts/manuscripts folders
//  • ✅ FIX: blocks using the same PDF file for both Abstract and Manuscript

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/activity_log.php';
require_once __DIR__ . '/../backend/includes/formatters.php';
require_once __DIR__ . '/../backend/includes/settings.php';
require_once __DIR__ . '/../backend/includes/pdf_text_extractor.php';
require_once __DIR__ . '/../backend/includes/keyword_extractor.php';
require_once __DIR__ . '/../backend/includes/categorizer.php';
require_once __DIR__ . '/../backend/includes/similarity_engine.php';
require_once __DIR__ . '/../backend/includes/sdg_classifier.php';
require_once __DIR__ . '/../backend/includes/ip_classifier.php';
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

// Per-page metadata for header.php
$page_title = 'Coordinator | Upload Research';
$extra_css  = ['css/pages/coor-upload_research.css'];

date_default_timezone_set('Asia/Manila');           // server-side clock
mysqli_query($conn, "SET time_zone = '+08:00'");    // MySQL session TZ (optional)

/* ---------- POLYFILL: app_log_research() (safe if helper doesn't have it yet) ---------- */
if (!function_exists('app_log_research')) {
  /**
   * app_log_research($conn, $researchId, $actorUserId, $action, $details='')
   * Writes to tbl_researchLogs; best-effort only.
   */
  function app_log_research(mysqli $conn, int $researchId, int $actorUserId, string $action, string $details=''): void {
    $action = strtoupper(trim($action));
    if ($st = $conn->prepare("INSERT INTO tbl_researchLogs (researchID, userID, action, details) VALUES (?, ?, ?, ?)")) {
      $st->bind_param('iiss', $researchId, $actorUserId, $action, $details);
      @$st->execute();
      $st->close();
    }
  }
}

// ----- Access control: Research Coordinator only -----
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Research Coordinator') {
  header('Location: login.php'); exit();
}

$username         = $_SESSION['username'];
$CURRENT_YEAR     = (int)date('Y');
$CURRENT_MONTH    = (int)date('n');
$CUTOFF_MONTHS    = $CURRENT_YEAR * 12 + $CURRENT_MONTH - 60; // 5 years ago in months

/* ---------------- Utilities: schema & archiving helpers ---------------- */

function ensure_unique_index_archive(mysqli $conn): void {
  // Add UNIQUE index on (researchID) if absent
  $sql = "
    SELECT COUNT(1) AS n
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'tbl_archiveResearch'
      AND INDEX_NAME = 'uniq_archive_research'
    LIMIT 1
  ";
  if (($rs = $conn->query($sql)) && ($row = $rs->fetch_assoc())) {
    if ((int)$row['n'] === 0) {
      @$conn->query("ALTER TABLE tbl_archiveResearch ADD UNIQUE KEY uniq_archive_research (researchID)");
    }
  }
}

function arch_insert_pointer(mysqli $conn, int $researchID, string $reason='Archived'): void {
  // Never throw: INSERT IGNORE guarantees no fatal on duplicates
  if ($st = $conn->prepare("INSERT IGNORE INTO tbl_archiveResearch (researchID, archived_at, reason) VALUES (?, NOW(), ?)")) {
    $st->bind_param('is', $researchID, $reason);
    @$st->execute();
    $st->close();
  }
}

function arch_remove_pointer(mysqli $conn, int $researchID): void {
  if ($st = $conn->prepare("DELETE FROM tbl_archiveResearch WHERE researchID=?")) {
    $st->bind_param('i', $researchID);
    @$st->execute();
    $st->close();
  }
}

/**
 * Dept-wide self-heal:
 *  1) Add pointers for any 5+ year research missing one
 *  2) Remove pointers for research newer than cutoff
 */
function arch_self_heal_department(mysqli $conn, int $deptID, int $cutoffMonths, string $reason='Archived'): void {
  // Add missing pointers
  if ($st = $conn->prepare("
      INSERT IGNORE INTO tbl_archiveResearch (researchID, archived_at, reason)
      SELECT r.researchID, NOW(), ?
      FROM tbl_research r
      LEFT JOIN tbl_archiveResearch a ON a.researchID = r.researchID
      WHERE r.departmentID=? AND (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) <= ? AND a.researchID IS NULL
  ")) {
    $st->bind_param('sii', $reason, $deptID, $cutoffMonths);
    @$st->execute(); $st->close();
  }
  // Remove stale pointers (now newer than cutoff)
  if ($st = $conn->prepare("
      DELETE a FROM tbl_archiveResearch a
      JOIN tbl_research r ON r.researchID = a.researchID
      WHERE r.departmentID=? AND (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) > ?
  ")) {
    $st->bind_param('ii', $deptID, $cutoffMonths);
    @$st->execute(); $st->close();
  }
}

// ---------- Rehydrate coordinator info (userID, departmentID) ----------
$userID = 0; $deptID = 0;
$usr = $conn->prepare("SELECT userID, departmentID FROM tbl_users WHERE userName=? LIMIT 1");
$usr->bind_param('s', $username);
$usr->execute();
if ($row = $usr->get_result()->fetch_assoc()) {
  $userID = (int)$row['userID'];
  $deptID = (int)$row['departmentID'];
}
$usr->close();

if (!$userID || !$deptID) {
  $_SESSION['flash_error'] = 'Your account is missing department assignment.';
  header('Location: login.php'); exit();
}

$AJAX_ENDPOINT = strtok($_SERVER['REQUEST_URI'], '?'); // works with .php or extensionless routes

/* =========================================================
   AJAX: Tags (Create + List) - dept-scoped, NO reload
   ========================================================= */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'list_tags') {
  header('Content-Type: application/json; charset=utf-8');
  $tags = [];
  if ($st = $conn->prepare("SELECT researchTagID AS id, researchTagName AS tag_name FROM tbl_researchTags WHERE departmentID=? ORDER BY researchTagName ASC")) {
    $st->bind_param('i', $deptID);
    $st->execute();
    $tags = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
  }
  echo json_encode(['success'=>true, 'tags'=>$tags]);
  exit;
}

if (
  (isset($_GET['ajax']) && $_GET['ajax'] === 'create_tag')
  && $_SERVER['REQUEST_METHOD'] === 'POST'
) {
  header('Content-Type: application/json; charset=utf-8');

  $tag_name = trim($_POST['tag_name'] ?? '');
  $tag_name = preg_replace('/\s+/', ' ', $tag_name);

  if ($tag_name === '') {
    echo json_encode(['success'=>false, 'message'=>'Tag name is required.']); exit;
  }
  if ((function_exists('mb_strlen') ? mb_strlen($tag_name, 'UTF-8') : strlen($tag_name)) > 100) {
    echo json_encode(['success'=>false, 'message'=>'Tag name is too long (max 100).']); exit;
  }

  // Duplicate within dept (case-insensitive)
  $exists = false;
  if ($chk = $conn->prepare("SELECT 1 FROM tbl_researchTags WHERE departmentID=? AND LOWER(researchTagName)=LOWER(?) LIMIT 1")) {
    $chk->bind_param('is', $deptID, $tag_name);
    $chk->execute();
    $exists = (bool)$chk->get_result()->fetch_row();
    $chk->close();
  }
  if ($exists) {
    echo json_encode(['success'=>false, 'message'=>'This tag already exists in your department.']); exit;
  }

  // Insert
  $newId = 0;
  if ($ins = $conn->prepare("INSERT INTO tbl_researchTags (researchTagName, departmentID) VALUES (?, ?)")) {
    $ins->bind_param('si', $tag_name, $deptID);
    if ($ins->execute()) $newId = (int)$ins->insert_id;
    $ins->close();
  }
  if ($newId <= 0) {
    echo json_encode(['success'=>false, 'message'=>'Failed to add tag.']); exit;
  }

  // Activity log (optional)
  if (function_exists('app_log_user')) {
    app_log_user($conn, $userID, $userID, 'TAG_CREATE', "Created tag '{$tag_name}' (ID {$newId}) for department {$deptID}");
  }

  echo json_encode(['success'=>true, 'tag'=>['id'=>$newId, 'tag_name'=>$tag_name]]);
  exit;
}

/* ---------- AJAX: live duplicate-title check (per department) ---------- */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_title') {
  $title  = trim($_GET['title'] ?? '');
  $exists = false;

  if ($title !== '') {
    if ($chk = $conn->prepare("
        SELECT 1
        FROM tbl_research
        WHERE departmentID = ?
          AND REPLACE(LOWER(TRIM(researchTitle)), ' ', '') = REPLACE(LOWER(TRIM(?)), ' ', '')
        LIMIT 1
    ")) {
      $chk->bind_param('is', $deptID, $title);
      $chk->execute();
      $exists = (bool)$chk->get_result()->fetch_row();
      $chk->close();
    }
  }

  header('Content-Type: application/json');
  echo json_encode(['exists' => $exists]);
  exit();
}

// Ensure UNIQUE index for safe pointers, then self-heal department on page load
ensure_unique_index_archive($conn);
arch_self_heal_department($conn, $deptID, $CUTOFF_MONTHS);

// ---------- Resolve department name (for header text) ----------
$dept_name = 'Your Department';
$ds = $conn->prepare("SELECT departmentName FROM tbl_departments WHERE departmentID=? LIMIT 1");
$ds->bind_param('i', $deptID);
$ds->execute();
if ($r = $ds->get_result()->fetch_row()) $dept_name = (string)$r[0];
$ds->close();

// ---------- Flash helpers (PRG) ----------
$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error']   ?? '';
if ($flash_success !== '') unset($_SESSION['flash_success']);
if ($flash_error   !== '') unset($_SESSION['flash_error']);

/* ---------- Upload helper utilities ---------- */

// ✅ FIX: check duplicate filename across BOTH upload folders
function pdf_filename_exists_anywhere(string $filename, array $subdirs = ['abstracts', 'manuscripts']): bool {
  $filename = strtolower(trim(basename($filename)));
  if ($filename === '') return false;

  foreach ($subdirs as $subdir) {
    $dir = __DIR__ . "/uploads/{$subdir}/";
    if (!is_dir($dir)) continue;

    $files = glob($dir . '*');
    if ($files === false) $files = [];

    $existing = array_map('strtolower', array_map('basename', $files));
    if (in_array($filename, $existing, true)) {
      return true;
    }
  }
  return false;
}

// ✅ FIX: compare uploaded PDF content to stop same file used twice in one submission
function uploaded_files_are_same_pdf(array $fileA, array $fileB): bool {
  $tmpA = $fileA['tmp_name'] ?? '';
  $tmpB = $fileB['tmp_name'] ?? '';

  if ($tmpA === '' || $tmpB === '') return false;
  if (!is_uploaded_file($tmpA) || !is_uploaded_file($tmpB)) return false;

  $hashA = @sha1_file($tmpA);
  $hashB = @sha1_file($tmpB);

  return ($hashA && $hashB && hash_equals($hashA, $hashB));
}

/* ---------- Filename collision guard for the shared Year folder ----------
   Files now save directly into uploads/abstracts/{year}/ (and manuscripts/
   {year}/) with no per-research-ID subfolder, so two different research
   records uploaded in the same year could otherwise produce the exact
   same sanitized filename (e.g. two theses both named "Chapter_1.pdf").
   If the plain filename is already taken in that folder, append this
   record's researchID to disambiguate rather than overwriting someone
   else's file. */
function unique_filename_in_dir(string $dirAbsPath, string $filename, int $researchID): string {
  if (!file_exists(rtrim($dirAbsPath, '/\\') . '/' . $filename)) return $filename;
  $ext  = pathinfo($filename, PATHINFO_EXTENSION);
  $base = pathinfo($filename, PATHINFO_FILENAME);
  $candidate = $base . '_' . $researchID . ($ext !== '' ? '.' . $ext : '');
  // Extremely unlikely, but guard against that also colliding.
  $suffix = 1;
  while (file_exists(rtrim($dirAbsPath, '/\\') . '/' . $candidate)) {
    $candidate = $base . '_' . $researchID . '_' . (++$suffix) . ($ext !== '' ? '.' . $ext : '');
  }
  return $candidate;
}

/* ---------- Upload helper (PDF only, ≤50MB, avoid duplicate filename in BOTH folders) ---------- */
$maxPdfBytes = (int)(get_setting($conn, 'max_pdf_bytes') ?: 50 * 1024 * 1024);
function save_pdf_upload(array $file, string $subdir, string $absUploadDir): array {
  global $conn, $maxPdfBytes;
  if (!isset($file) || $file['error'] !== UPLOAD_ERR_OK) return [false, null, "File is required or failed to upload."];
  if ($file['size'] > $maxPdfBytes) return [false, null, "PDF exceeds " . round($maxPdfBytes / 1048576, 1) . "MB limit."];
  $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
  if ($ext !== 'pdf') return [false, null, "Only PDF files are allowed."];
  $finfo = @finfo_open(FILEINFO_MIME_TYPE);
  $mime = $finfo ? @finfo_file($finfo, $file['tmp_name']) : '';
  if ($finfo) @finfo_close($finfo);
  if ($mime !== '' && $mime !== 'application/pdf') return [false, null, "Invalid file content. PDF required."];

  $upload_dir = rtrim($absUploadDir, '/\\') . '/';
  if (!is_dir($upload_dir)) @mkdir($upload_dir, 0777, true);

  $base = preg_replace('/[^A-Za-z0-9_\-\.]/', '_', pathinfo($file['name'], PATHINFO_FILENAME));
  if ($base === '') $base = 'file';
  $new_name = $base . '.' . $ext;
  $dest = $upload_dir . $new_name;

  // Avoid overwriting existing files across BOTH abstracts and manuscripts folders
  $settings = load_all_settings($conn);
  $checkDirs = [
    rtrim(__DIR__ . '/' . ltrim($settings['abstracts_dir'] ?? 'uploads/abstracts/', '/\\'), '/\\') . '/',
    rtrim(__DIR__ . '/' . ltrim($settings['manuscripts_dir'] ?? 'uploads/manuscripts/', '/\\'), '/\\') . '/',
  ];
  foreach ($checkDirs as $checkDir) {
    if (!is_dir($checkDir)) continue;
    $files = glob($checkDir . '*');
    if ($files === false) continue;
    $existing = array_map('strtolower', array_map('basename', $files));
    if (in_array(strtolower($new_name), $existing, true)) {
      return [false, null, "A PDF named \"$new_name\" already exists. Please rename your file and try again."];
    }
  }

  if (!move_uploaded_file($file['tmp_name'], $dest)) return [false, null, "Failed to move uploaded file."];
  $subdirRel = get_setting($conn, $subdir === 'abstracts' ? 'abstracts_dir' : 'manuscripts_dir');
  return [true, $subdirRel . $new_name, null];
}

// ---------- Handle upload ----------
$error        = '';
$reopen_modal = false;
$error_step   = 1; // 1=title/authors, 2=details, 3=files

// Repopulate fields on error
$old_title          = '';
$old_authors        = '';
$old_program_id     = 0;
$old_adviser        = '';
$old_year           = 0;
$old_month          = 0;
$old_publish_status = 'Unpublished';
$old_tag_ids        = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_research'])) {
  csrf_verify();
  $title          = trim($_POST['title'] ?? '');
  $authors_raw    = trim($_POST['authors'] ?? '');
  $program_id     = (int)($_POST['program_id'] ?? 0);
  $year           = (int)($_POST['year'] ?? 0);
  $month          = (int)($_POST['month'] ?? 0);
  $adviser        = trim($_POST['adviser'] ?? '');
  $publish_ui     = ($_POST['publish_status'] ?? 'Unpublished') === 'Published' ? 'Published' : 'Unpublished';
  $publish_db     = ($publish_ui === 'Published') ? 'Publish' : 'Unpublish';

  $tag_ids_raw    = $_POST['tag_ids'] ?? [];
  $tag_ids        = array_values(array_unique(array_map('intval', (array)$tag_ids_raw)));

  // mirror to repopulate on error
  $old_title          = $title;
  $old_authors        = $authors_raw;
  $old_program_id     = $program_id;
  $old_year           = $year;
  $old_month          = $month;
  $old_adviser        = $adviser;
  $old_publish_status = $publish_ui;
  $old_tag_ids        = $tag_ids;

  // Step validations
  if ($title === '' || $authors_raw === '') {
    $error = "Title and Authors are required.";
    $reopen_modal = true; $error_step = 1;
  } elseif (!$program_id || !$year || !$month || $adviser === '') {
    $error = "Program, Month, Year, and Adviser are required.";
    $reopen_modal = true; $error_step = 2;
  } else {
    if ($month < 1 || $month > 12) {
      $error = "Please select a valid month.";
      $reopen_modal = true; $error_step = 2;
    }
    if ($year < 2000 || $year > $CURRENT_YEAR) {
      $error = "Year must be between 2000 and {$CURRENT_YEAR}.";
      $reopen_modal = true; $error_step = 2;
    }
    if (!$error) {
      $chk = $conn->prepare("SELECT 1 FROM tbl_programs WHERE programID=? AND departmentID=? LIMIT 1");
      $chk->bind_param('ii', $program_id, $deptID);
      $chk->execute();
      $okProgram = (bool)($chk->get_result()->fetch_row()[0] ?? 0);
      $chk->close();
      if (!$okProgram) {
        $error = "Selected program does not belong to your department.";
        $reopen_modal = true; $error_step = 2;
      }
    }
  }

  // Duplicate title within department (ignore spaces & case)
  if (!$error) {
    $dup = $conn->prepare("
        SELECT 1
        FROM tbl_research
        WHERE departmentID = ?
          AND REPLACE(LOWER(TRIM(researchTitle)), ' ', '') = REPLACE(LOWER(TRIM(?)), ' ', '')
        LIMIT 1
    ");
    $dup->bind_param('is', $deptID, $title);
    $dup->execute();
    if ($dup->get_result()->fetch_row()) {
      $error = "A research with the same title already exists in your department.";
      $reopen_modal = true; $error_step = 1;
    }
    $dup->close();
  }

  // Validate tag IDs (optional) - must belong to dept
  $validTagIds = [];
  if (!$error && !empty($tag_ids)) {
    $t = $conn->prepare("SELECT researchTagID FROM tbl_researchTags WHERE researchTagID=? AND departmentID=? LIMIT 1");
    if ($t) {
      foreach ($tag_ids as $tid) {
        $t->bind_param('ii', $tid, $deptID);
        $t->execute();
        if ($t->get_result()->fetch_row()) $validTagIds[] = (int)$tid;
      }
      $t->close();
    }
  }

  // PDFs - Abstract required, Manuscript optional
  $abstract_path   = null;
  $manuscript_path = null;
  $manuscriptProvided = isset($_FILES['manuscript_pdf']) && $_FILES['manuscript_pdf']['error'] !== UPLOAD_ERR_NO_FILE;

  if (!$error) {
    if (!isset($_FILES['abstract_pdf']) || $_FILES['abstract_pdf']['error'] !== UPLOAD_ERR_OK) {
      $error = "Abstract PDF is required."; $reopen_modal = true; $error_step = 3;
    }
    // Manuscript is optional — only flag an error if one was actually
    // attempted (selected) but failed to upload cleanly (e.g. interrupted
    // transfer). A field left empty (UPLOAD_ERR_NO_FILE) is not an error.
    if (!$error && $manuscriptProvided && $_FILES['manuscript_pdf']['error'] !== UPLOAD_ERR_OK) {
      $error = "Manuscript PDF failed to upload. Please try again or leave it blank."; $reopen_modal = true; $error_step = 3;
    }
  }

  // ✅ FIX: stop same filename for Abstract and Manuscript in the same submission
  // (only meaningful when a manuscript was actually provided)
  if (!$error && $manuscriptProvided) {
    $absName = trim((string)($_FILES['abstract_pdf']['name'] ?? ''));
    $manName = trim((string)($_FILES['manuscript_pdf']['name'] ?? ''));

    if ($absName !== '' && $manName !== '' && strcasecmp($absName, $manName) === 0) {
      $error = "Abstract PDF and Manuscript PDF cannot have the same filename. Please upload different PDF files.";
      $reopen_modal = true; $error_step = 3;
    }
  }

  // ✅ FIX: stop same exact PDF content even if renamed
  // (uploaded_files_are_same_pdf already safely returns false when either
  // side has no file, so this is a no-op when manuscript is omitted)
  if (!$error && $manuscriptProvided) {
    if (uploaded_files_are_same_pdf($_FILES['abstract_pdf'], $_FILES['manuscript_pdf'])) {
      $error = "Abstract PDF and Manuscript PDF cannot be the same file. Please upload two different PDF files.";
      $reopen_modal = true; $error_step = 3;
    }
  }

  $absDir = get_abs_path($conn, 'abstracts_dir', 'uploads/abstracts/');
  $manDir = get_abs_path($conn, 'manuscripts_dir', 'uploads/manuscripts/');

  if (!$error) {
    [$okAbs, $abstract_path, $absErr] = save_pdf_upload($_FILES['abstract_pdf'], 'abstracts', $absDir);
    if (!$okAbs) { $error = $absErr ?: "Failed to upload abstract PDF."; $reopen_modal = true; $error_step = 3; }
  }
  if (!$error && $manuscriptProvided) {
    [$okMan, $manuscript_path, $manErr] = save_pdf_upload($_FILES['manuscript_pdf'], 'manuscripts', $manDir);
    if (!$okMan) { $error = $manErr ?: "Failed to upload manuscript PDF."; $reopen_modal = true; $error_step = 3; }
  }

  if (!$error && $abstract_path) {
    $authors = array_filter(array_map('trim', explode(',', $authors_raw)));
    if (empty($authors)) { $error = "Please provide at least one author."; $reopen_modal = true; $error_step = 1; }
  }

  if (!$error && $abstract_path) {
    $conn->begin_transaction();
    $researchID = 0;
    try {
      // Insert research with placeholder paths first
      $ins = $conn->prepare("
          INSERT INTO tbl_research
              (programID, departmentID, researchTitle, adviserName, researchYear, researchMonth, abstractPDF, manuscriptPDF, researchStatus, researchUploadedBy)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
      ");
      $ins->bind_param('iissiisssi',
          $program_id, $deptID, $title, $adviser, $year, $month, $abstract_path, $manuscript_path, $publish_db, $userID
      );
      if (!$ins->execute()) throw new Exception("Failed to save research: " . $ins->error);
      $researchID = (int)$ins->insert_id;
      $ins->close();

      // Move files straight into the Year folder (no per-research-ID
      // subfolder). Grouping by researchYear (the thesis's own academic
      // year, not the server's current date) keeps each year's abstracts
      // and manuscripts together on disk, e.g. uploads/abstracts/2025/.
      $uploadYearFolder = (int)$year;
      $absDirRel = rtrim(get_setting($conn, 'abstracts_dir', 'uploads/abstracts/'), '/');
      $manDirRel = rtrim(get_setting($conn, 'manuscripts_dir', 'uploads/manuscripts/'), '/');
      $yearAbsDir = __DIR__ . '/' . $absDirRel . '/' . $uploadYearFolder . '/';
      $yearManDir = __DIR__ . '/' . $manDirRel . '/' . $uploadYearFolder . '/';
      if (!is_dir($yearAbsDir)) @mkdir($yearAbsDir, 0777, true);

      $oldAbsPath = __DIR__ . '/' . ltrim($abstract_path, '/');
      $absFilename = unique_filename_in_dir($yearAbsDir, basename($abstract_path), $researchID);
      $newAbsPath = $absDirRel . '/' . $uploadYearFolder . '/' . $absFilename;

      if (!rename($oldAbsPath, $yearAbsDir . $absFilename)) {
        throw new Exception("Failed to move abstract PDF to year folder.");
      }

      // Manuscript is optional — only move it if one was actually uploaded.
      $newManPath = null;
      if ($manuscript_path) {
        if (!is_dir($yearManDir)) @mkdir($yearManDir, 0777, true);
        $oldManPath = __DIR__ . '/' . ltrim($manuscript_path, '/');
        $manFilename = unique_filename_in_dir($yearManDir, basename($manuscript_path), $researchID);
        $newManPath = $manDirRel . '/' . $uploadYearFolder . '/' . $manFilename;
        if (!rename($oldManPath, $yearManDir . $manFilename)) {
          throw new Exception("Failed to move manuscript PDF to year folder.");
        }
      }

      // Update paths in DB
      $up = $conn->prepare("UPDATE tbl_research SET abstractPDF=?, manuscriptPDF=? WHERE researchID=?");
      $up->bind_param('ssi', $newAbsPath, $newManPath, $researchID);
      if (!$up->execute()) throw new Exception("Failed to update PDF paths: " . $up->error);
      $up->close();

      // Authors
      $ia = $conn->prepare("INSERT INTO tbl_researchAuthor (researchID, researchAuthorName) VALUES (?, ?)");
      foreach ($authors as $a) {
        $ia->bind_param('is', $researchID, $a);
        if (!$ia->execute()) throw new Exception("Failed to save authors: " . $ia->error);
      }
      $ia->close();

      // Tags (optional)
      if (!empty($validTagIds)) {
        $it = $conn->prepare("INSERT INTO tbl_researchTag (researchID, researchTagID) VALUES (?, ?)");
        foreach ($validTagIds as $tid) {
          $it->bind_param('ii', $researchID, $tid);
          if (!$it->execute()) throw new Exception("Failed to save tags: " . $it->error);
        }
        $it->close();
      }

      $conn->commit();



      // ---- Auto-keyword extraction & tagging — DISABLED ----
      // Commented out per request. To re-enable, remove the /* and */
      // lines wrapping this block.
      /*
      // Reads the abstract PDF we just saved, pulls out its text, runs it
      // through RAKE keyword extraction, and saves any new keyword
      // phrases as tags for this research entry — using the exact same
      // tbl_researchTags / tbl_researchTag pattern as manually-picked
      // tags above. Wrapped so any failure here (unreadable PDF, no
      // extractable text layer, etc.) is silently skipped rather than
      // rolling back or erroring out an otherwise-successful upload.
      try {
        $absPdfOnDisk = $yearAbsDir . $absFilename;
        $pdfText = extract_text_from_pdf($absPdfOnDisk);
        if ($pdfText !== '') {
          $pdfText = pdf_isolate_abstract_section($pdfText);
          $autoTags = extract_keyword_tags($pdfText, 8);

          foreach ($autoTags as $tagName) {
            $tagName = trim($tagName);
            if ($tagName === '') continue;

            // Find-or-create the tag within this department (same lookup
            // pattern used for the manual "create tag" flow above).
            $tagID = null;
            if ($chk = $conn->prepare("SELECT researchTagID FROM tbl_researchTags WHERE departmentID=? AND LOWER(researchTagName)=LOWER(?) LIMIT 1")) {
              $chk->bind_param('is', $deptID, $tagName);
              $chk->execute();
              $chk->bind_result($foundID);
              if ($chk->fetch()) { $tagID = (int)$foundID; }
              $chk->close();
            }
            if ($tagID === null) {
              if ($insTag = $conn->prepare("INSERT INTO tbl_researchTags (researchTagName, departmentID) VALUES (?, ?)")) {
                $insTag->bind_param('si', $tagName, $deptID);
                if ($insTag->execute()) { $tagID = (int)$insTag->insert_id; }
                $insTag->close();
              }
            }
            if ($tagID === null) continue;

            // Skip if this tag is already linked (e.g. coordinator also
            // picked it manually, or it was already auto-added).
            $already = false;
            if ($chk2 = $conn->prepare("SELECT 1 FROM tbl_researchTag WHERE researchID=? AND researchTagID=? LIMIT 1")) {
              $chk2->bind_param('ii', $researchID, $tagID);
              $chk2->execute();
              $chk2->store_result();
              $already = $chk2->num_rows > 0;
              $chk2->close();
            }
            if ($already) continue;

            if ($linkTag = $conn->prepare("INSERT INTO tbl_researchTag (researchID, researchTagID) VALUES (?, ?)")) {
              $linkTag->bind_param('ii', $researchID, $tagID);
              $linkTag->execute();
              $linkTag->close();
            }
          }
        }
      } catch (Throwable $autoTagErr) {
        error_log('Auto-keyword extraction skipped for research #' . $researchID . ': ' . $autoTagErr->getMessage());
      }
      */

      // ---- Abstract text caching & auto-categorization (best-effort) ----
      // Independent of the tagging feature above. Extracts the abstract
      // PDF's text once at upload time, caches it on tbl_research so
      // later NLP features (related-studies, similarity check, trend
      // visualization, upgraded search) never have to re-parse the PDF,
      // and assigns an auto-category via keyword/lexicon matching.
      // Never blocks or rolls back an otherwise-successful upload.
      try {
        $absPdfOnDisk = $yearAbsDir . $absFilename;
        $pdfText = extract_text_from_pdf($absPdfOnDisk);
        $abstractOnly = $pdfText !== '' ? pdf_isolate_abstract_section($pdfText) : '';
        // Only this school's categories are considered (see categorizer_school_profiles()).
        $catResult = categorize_for_department($conn, $abstractOnly !== '' ? $abstractOnly : $title, (int)$deptID);

        if ($upd = $conn->prepare("UPDATE tbl_research SET abstractText=?, autoCategory=?, indexedAt=NOW() WHERE researchID=?")) {
          $upd->bind_param('ssi', $abstractOnly, $catResult['category'], $researchID);
          $upd->execute();
          $upd->close();
        }
      } catch (Throwable $nlpErr) {
        error_log('Abstract caching/categorization skipped for research #' . $researchID . ': ' . $nlpErr->getMessage());
      }

      // ---- SDG (UN Sustainable Development Goals) tagging (best-effort) ----
      // Keyword-based, same approach as the categorizer above. A single
      // abstract can match more than one SDG, so results go into the
      // tbl_researchSDG join table rather than a single column.
      try {
        $sdgSourceText = !empty($abstractOnly) ? $abstractOnly : $title;
        // keywords + title context ("for ... School/Clinic/City") + category fallback
        $sdgMatches = classify_sdgs_for_research($sdgSourceText, (string)$title, (string)($catResult['category'] ?? ''));

        if (!empty($sdgMatches) && ($delSdg = $conn->prepare("DELETE FROM tbl_researchSDG WHERE researchID=?"))) {
          $delSdg->bind_param('i', $researchID);
          $delSdg->execute();
          $delSdg->close();

          if ($insSdg = $conn->prepare("INSERT INTO tbl_researchSDG (researchID, sdgNumber, sdgName, matchScore) VALUES (?, ?, ?, ?)")) {
            foreach ($sdgMatches as $m) {
              $insSdg->bind_param('iisd', $researchID, $m['sdg'], $m['name'], $m['score']);
              $insSdg->execute();
            }
            $insSdg->close();
          }
        }
      } catch (Throwable $sdgErr) {
        error_log('SDG tagging skipped for research #' . $researchID . ': ' . $sdgErr->getMessage());
      }

      // ---- Intellectual Property (IP) potential (best-effort) ----
      // Recommends which IP protection the study's output may qualify for
      // (Copyright, Utility Model, Patent, Industrial Design, Trademark,
      // Trade Secret). Reviewed later by the Research Head on the
      // IP Potential page. Never blocks the upload.
      ip_classify_and_store(
        $conn,
        (int)$researchID,
        (string)($abstractOnly ?? ''),
        (string)$title,
        (string)($catResult['category'] ?? ''),
        (int)$deptID
      );

      // ---- Research logs (best-effort) ----
      app_log_research($conn, $researchID, $userID, 'CREATE', 'Research uploaded by coordinator');

      if ($publish_db === 'Publish') {
        app_log_research($conn, $researchID, $userID, 'PUBLISH', 'Initially published');
      } else {
        app_log_research($conn, $researchID, $userID, 'UNPUBLISH', 'Initially unpublished');
      }

      if (!empty($validTagIds)) {
        app_log_research($conn, $researchID, $userID, 'TAG_ATTACH', 'Assigned ' . count($validTagIds) . ' tag(s)');
      }

      if (function_exists('app_log_user')) {
        app_log_user($conn, $userID, $userID, 'UPLOAD_RESEARCH', "Created research '{$title}' (ID {$researchID})");
        if ($publish_db === 'Publish') {
          app_log_user($conn, $userID, $userID, 'PUBLISH_RESEARCH', "Initially published (ID {$researchID})");
        } else {
          app_log_user($conn, $userID, $userID, 'UNPUBLISH_RESEARCH', "Initially unpublished (ID {$researchID})");
        }
        if (!empty($validTagIds)) {
          app_log_user($conn, $userID, $userID, 'TAG_ATTACH', "Assigned ".count($validTagIds)." tag(s) to ID {$researchID}");
        }
      }

      // ---- Post-commit archive sync for this record ----
      $researchMonths = $year * 12 + $month;
      if ($researchMonths <= $CUTOFF_MONTHS) {
        arch_insert_pointer($conn, $researchID, 'Archived');
        app_log_research($conn, $researchID, $userID, 'ARCHIVE', 'Auto-archived (year/month <= cutoff)');
        if (function_exists('app_log_user')) {
          app_log_user($conn, $userID, $userID, 'ARCHIVE_RESEARCH_AUTO', "Auto-archived ID {$researchID} ({$year}/{$month})");
        }
      } else {
        arch_remove_pointer($conn, $researchID);
      }

      $_SESSION['flash_success'] = ($researchMonths <= $CUTOFF_MONTHS)
        ? "Research uploaded successfully. (Archived)"
        : "Research uploaded successfully.";

      header("Location: " . $_SERVER['PHP_SELF'] . "?uploaded=1", true, 303);
      exit();
    } catch (Throwable $e) {
      $conn->rollback();
      // Cleanup on failure. Files now save directly into the shared Year
      // folder (no per-research-ID subfolder to simply delete wholesale —
      // that folder holds other research's files too), so this removes
      // only the exact file(s) this failed upload itself created: the
      // pre-move temp path (abstracts/ or manuscripts/ root) and, if the
      // move already happened, the final Year-folder path.
      if ($abstract_path && file_exists(__DIR__ . '/' . ltrim($abstract_path, '/'))) @unlink(__DIR__ . '/' . ltrim($abstract_path, '/'));
      if ($manuscript_path && file_exists(__DIR__ . '/' . ltrim($manuscript_path, '/'))) @unlink(__DIR__ . '/' . ltrim($manuscript_path, '/'));
      if (!empty($newAbsPath) && file_exists(__DIR__ . '/' . ltrim($newAbsPath, '/'))) @unlink(__DIR__ . '/' . ltrim($newAbsPath, '/'));
      if (!empty($newManPath) && file_exists(__DIR__ . '/' . ltrim($newManPath, '/'))) @unlink(__DIR__ . '/' . ltrim($newManPath, '/'));

      $error = $e->getMessage();
      $reopen_modal = true; $error_step = 1;
    }
  }
}

// ---------- Load programs (this dept) ----------
$programs = [];
$ps = $conn->prepare("SELECT programID AS id, programName FROM tbl_programs WHERE departmentID=? ORDER BY programName ASC");
$ps->bind_param('i', $deptID);
$ps->execute();
$programs = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
$ps->close();
$prog_warning = $programs ? "" : "No programs found for your department. Ask the Research Head to add programs.";

// ---------- Load department tags ----------
$dept_tags = [];
$tg = $conn->prepare("SELECT researchTagID AS id, researchTagName AS tag_name FROM tbl_researchTags WHERE departmentID=? ORDER BY researchTagName ASC");
$tg->bind_param('i', $deptID);
$tg->execute();
$dept_tags = $tg->get_result()->fetch_all(MYSQLI_ASSOC);
$tg->close();

// ---------- Recent uploads (paginated) ----------
$pageCoor = max(1, (int)($_GET['coor_page'] ?? 1));
$perPageCoor = (int)($_GET['rows'] ?? 50);
$limitCoor = ($perPageCoor < 1) ? 999999 : $perPageCoor;
$offsetCoor = ($pageCoor - 1) * $limitCoor;

$countQ = $conn->prepare("SELECT COUNT(*) AS total FROM tbl_research WHERE departmentID=?");
$countQ->bind_param('i', $deptID);
$countQ->execute();
$totalCoor = (int)$countQ->get_result()->fetch_assoc()['total'];
$countQ->close();
$totalPagesCoor = max(1, (int)ceil($totalCoor / $limitCoor));

$recent = [];
$q = $conn->prepare("
    SELECT r.researchID AS id,
           r.researchTitle AS title,
           r.researchYear  AS year,
           r.adviserName   AS adviser,
           r.abstractPDF   AS abstract_pdf,
           r.manuscriptPDF AS manuscript_pdf,
           r.researchStatus AS status,
           r.researchCreatedAt AS created_at,
           p.programName   AS program_name,
           GROUP_CONCAT(a.researchAuthorName ORDER BY a.researchAuthorID SEPARATOR ', ') AS authors
    FROM tbl_research r
    JOIN tbl_programs p ON p.programID = r.programID
    LEFT JOIN tbl_researchAuthor a ON a.researchID = r.researchID
    WHERE r.departmentID = ?
    GROUP BY r.researchID, r.researchTitle, r.researchYear, r.adviserName, r.abstractPDF, r.manuscriptPDF, r.researchStatus, r.researchCreatedAt, p.programName
    ORDER BY r.researchCreatedAt DESC
    LIMIT ? OFFSET ?
");
$q->bind_param('iii', $deptID, $limitCoor, $offsetCoor);
$q->execute();
$recent = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$q->close();

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>

<!-- SCROLL WRAPPER so only main content scrolls -->
<div id="mainContentScroll">

<div class="container-fluid">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <div>
      <h1 class="h3 font-weight-bold text-dark m-0">
        <i class="fas fa-cloud-upload-alt mr-2 text-primary"></i>Upload Research
      </h1>
      <p class="text-muted mb-0">
        Add a new research record and attach its Abstract (required) and Manuscript (optional) as PDF.
      </p>
    </div>
    <button class="btn btn-primary" data-toggle="modal" data-target="#addResearchModal">
      <i class="fas fa-plus"></i> Add Research
    </button>
  </div>

  <?php if ($flash_success): ?>
    <div class="alert alert-success fade show auto-dismiss"><?= htmlspecialchars($flash_success) ?></div>
  <?php endif; ?>
  <?php if ($flash_error || $error): ?>
    <div class="alert alert-danger fade show auto-dismiss"><?= htmlspecialchars($flash_error ?: $error) ?></div>
  <?php endif; ?>
  <?php if (!empty($prog_warning)): ?>
    <div class="alert alert-warning fade show auto-dismiss"><?= htmlspecialchars($prog_warning) ?></div>
  <?php endif; ?>

  <div class="card shadow mb-4">
    <div class="card-header py-3">
      <div class="d-flex justify-content-between align-items-center flex-wrap">
        <div class="mb-2 mb-sm-0">
          <h6 class="m-0 font-weight-bold text-dark">
            <i class="fas fa-upload mr-2"></i>Recent Uploads (<?= htmlspecialchars($dept_name) ?>)
          </h6>
          <div class="small text-muted">
            Status shows Publish / Unpublish. Research 5+ years old is auto-archived based on year.
          </div>
        </div>
        <!-- Rows control on the RIGHT side of header -->
        <div id="rowsControls" class="form-inline">
          <label for="rowsSelect" class="mb-0 mr-2 font-weight-bold">Rows</label>
          <select class="form-control form-control-sm" id="rowsSelect">
            <option value="50" <?= $perPageCoor == 50 ? 'selected' : '' ?>>50</option>
            <option value="100" <?= $perPageCoor == 100 ? 'selected' : '' ?>>100</option>
            <option value="150" <?= $perPageCoor == 150 ? 'selected' : '' ?>>150</option>
            <option value="-1" <?= $perPageCoor == -1 ? 'selected' : '' ?>>All</option>
          </select>
        </div>
      </div>
    </div>
    <div class="card-body">
      <div class="table-responsive">
        <table class="table table-bordered table-hover mb-0">
          <thead class="thead-light">
            <tr>
              <th>Title</th>
              <th>Authors</th>
              <th>Program</th>
              <th class="text-center">Year</th>
              <th>Adviser</th>
              <th class="text-center">Abstract</th>
              <th class="text-center">Manuscript</th>
              <th class="text-center">Status</th>
              <th class="text-center">Uploaded</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($recent): foreach ($recent as $r): ?>
              <tr>
                <td class="align-middle"><?= htmlspecialchars($r['title'] ?? '') ?></td>

                <!-- ✅ Authors: 1 full name + et al. -->
                <td class="align-middle">
                  <?php
                    $authorsDisplay = '';
                    if (function_exists('authors_et_al')) {
                      $authorsDisplay = authors_et_al((string)($r['authors'] ?? ''));
                    } else {
                      // fallback
                      $raw = trim((string)($r['authors'] ?? ''));
                      if ($raw !== '') {
                        $parts = array_values(array_filter(array_map('trim', explode(',', $raw))));
                        $authorsDisplay = $parts ? ($parts[0] . (count($parts) > 1 ? ' et al.' : '')) : $raw;
                      }
                    }
                    echo htmlspecialchars($authorsDisplay !== '' ? $authorsDisplay : '-');
                  ?>
                </td>

                <td class="align-middle"><?= htmlspecialchars($r['program_name']) ?></td>
                <td class="text-center align-middle"><?= (int)$r['year'] ?></td>
                <td class="align-middle"><?= htmlspecialchars($r['adviser']) ?></td>
                <td class="text-center align-middle">
                  <?php if (!empty($r['abstract_pdf'])): ?>
                    <a href="<?= htmlspecialchars($r['abstract_pdf']) ?>" target="_blank" class="btn btn-sm btn-success" title="View Abstract">
                      <i class="fas fa-file-pdf"></i>
                    </a>
                  <?php else: ?><span class="text-muted small">None</span><?php endif; ?>
                </td>
                <td class="text-center align-middle">
                  <?php if (!empty($r['manuscript_pdf'])): ?>
                    <a href="<?= htmlspecialchars($r['manuscript_pdf']) ?>" target="_blank" class="btn btn-sm btn-secondary" title="View Manuscript">
                      <i class="fas fa-file-pdf"></i>
                    </a>
                  <?php else: ?><span class="text-muted small">None</span><?php endif; ?>
                </td>
                <td class="text-center align-middle">
                  <?php
                    // Status badge shows only Publish / Unpublish.
                    $isPublished = (strcasecmp($r['status'] ?? '', 'Publish') === 0);
                    $badgeClass  = $isPublished ? 'success' : 'warning';
                    $badgeText   = $isPublished ? 'Publish' : 'Unpublish';
                  ?>
                  <span class="badge badge-<?= $badgeClass ?> badge-status"><?= htmlspecialchars($badgeText) ?></span>
                </td>
                <td class="text-center align-middle"><?= htmlspecialchars(date('Y-m-d H:i', strtotime($r['created_at']))) ?></td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="9" class="text-center text-muted">No uploads yet.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
<?php if ($totalPagesCoor > 1): ?>
<div class="d-flex justify-content-between align-items-center mt-3 px-2">
  <small class="text-muted"><?= $totalCoor ?> research record(s)</small>
  <nav>
    <ul class="pagination pagination-sm mb-0">
      <li class="page-item <?= $pageCoor <= 1 ? 'disabled' : '' ?>">
        <a class="page-link" href="?coor_page=<?= $pageCoor - 1 ?>&rows=<?= $perPageCoor ?>">Prev</a>
      </li>
      <?php for ($p = 1; $p <= $totalPagesCoor; $p++): ?>
        <li class="page-item <?= $p === $pageCoor ? 'active' : '' ?>">
          <a class="page-link" href="?coor_page=<?= $p ?>&rows=<?= $perPageCoor ?>"><?= $p ?></a>
        </li>
      <?php endfor; ?>
      <li class="page-item <?= $pageCoor >= $totalPagesCoor ? 'disabled' : '' ?>">
        <a class="page-link" href="?coor_page=<?= $pageCoor + 1 ?>&rows=<?= $perPageCoor ?>">Next</a>
      </li>
    </ul>
  </nav>
</div>
<?php endif; ?>
      </div>
    </div>
  </div>
</div> <!-- /.container-fluid -->

</div> <!-- /#mainContentScroll (scrolls only the main content) -->

<!-- Add Research Modal -->
<div class="modal fade" id="addResearchModal" tabindex="-1" aria-labelledby="addResearchLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title font-weight-bold">
          <i class="fas fa-cloud-upload-alt mr-2"></i>Upload New Research
        </h5>
        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <form method="POST" enctype="multipart/form-data" id="uploadForm">
        <?= csrf_field() ?>
        <input type="hidden" name="submit_research" value="1">
        <div class="modal-body">
          <!-- Progress Steps -->
          <div class="form-progress mb-4">
            <div class="d-flex justify-content-between position-relative">
              <div class="progress-bar bg-primary position-absolute" style="height:3px; top:14px; left:40px; right:40px; z-index:1;"></div>
              <div class="progress-step active" data-step="1">
                <div class="step-circle bg-primary text-white">1</div>
                <div class="step-label small mt-1">Basic Info</div>
              </div>
              <div class="progress-step" data-step="2">
                <div class="step-circle">2</div>
                <div class="step-label small mt-1">Details</div>
              </div>
              <div class="progress-step" data-step="3">
                <div class="step-circle">3</div>
                <div class="step-label small mt-1">Files</div>
              </div>
            </div>
          </div>

          <!-- Step 1: Basic Information -->
          <div class="form-step active" id="step1">
            <h6 class="text-primary mb-3"><i class="fas fa-info-circle mr-2"></i>Basic Information</h6>
            <div class="form-group">
              <label class="font-weight-bold text-dark">Research Title</label>
              <!-- id + duplicate warning small text -->
              <input name="title" id="titleInput" type="text" class="form-control form-control-lg" placeholder="Enter research title" required maxlength="255"
                     value="<?= htmlspecialchars($old_title) ?>">
              <small id="titleDuplicateMsg" class="form-text text-danger d-none">
                A research with this title already exists in your department.
              </small>
            </div>
            <div class="form-group">
              <label class="font-weight-bold text-dark">Author(s)</label>
              <textarea name="authors" class="form-control" rows="2" required maxlength="500"
                        placeholder="Enter author names separated by commas (e.g., Juan Dela Cruz, Maria Clara)"><?= htmlspecialchars($old_authors) ?></textarea>
          <!--    <small class="form-text text-muted">Saved to database as individual author records.</small>-->
            </div>
            <div class="text-right mt-4">
              <button type="button" class="btn btn-primary next-step" data-next="2">Next <i class="fas fa-arrow-right ml-1"></i></button>
            </div>
          </div>

          <!-- Step 2: Research Details -->
          <div class="form-step d-none" id="step2">
            <h6 class="text-primary mb-3"><i class="fas fa-clipboard-list mr-2"></i>Research Details</h6>
            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label class="font-weight-bold text-dark">Program</label>
                  <select name="program_id" class="form-control select2-style" required>
                    <option value="">Select program</option>
                    <?php foreach ($programs as $p): ?>
                      <option value="<?= (int)$p['id'] ?>" <?= $old_program_id===(int)$p['id']?'selected':'' ?>>
                        <?= htmlspecialchars($p['programName']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label class="font-weight-bold text-dark">Adviser</label>
                  <input name="adviser" type="text" class="form-control" placeholder="Enter adviser name" required maxlength="255"
                         value="<?= htmlspecialchars($old_adviser) ?>">
                </div>
              </div>
            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label class="font-weight-bold text-dark">Month & Year</label>
                  <div class="d-flex">
                    <select name="month" class="form-control mr-2" style="max-width:150px;" required>
                      <option value="">Month</option>
                      <option value="01" <?= $old_month===1?'selected':'' ?>>January</option>
                      <option value="02" <?= $old_month===2?'selected':'' ?>>February</option>
                      <option value="03" <?= $old_month===3?'selected':'' ?>>March</option>
                      <option value="04" <?= $old_month===4?'selected':'' ?>>April</option>
                      <option value="05" <?= $old_month===5?'selected':'' ?>>May</option>
                      <option value="06" <?= $old_month===6?'selected':'' ?>>June</option>
                      <option value="07" <?= $old_month===7?'selected':'' ?>>July</option>
                      <option value="08" <?= $old_month===8?'selected':'' ?>>August</option>
                      <option value="09" <?= $old_month===9?'selected':'' ?>>September</option>
                      <option value="10" <?= $old_month===10?'selected':'' ?>>October</option>
                      <option value="11" <?= $old_month===11?'selected':'' ?>>November</option>
                      <option value="12" <?= $old_month===12?'selected':'' ?>>December</option>
                    </select>
                    <input
                      name="year"
                      type="text"
                      class="form-control"
                      inputmode="numeric"
                      pattern="[0-9]{4}"
                      min="2000"
                      max="<?= $CURRENT_YEAR ?>"
                      placeholder="<?= $CURRENT_YEAR ?>"
                      required
                      value="<?= $old_year ? (int)$old_year : '' ?>"
                    >
                  </div>
                  <small class="form-text text-muted">Allowed range: 2000–<?= $CURRENT_YEAR ?>.</small>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label class="font-weight-bold text-dark">Publish Status</label>
                  <select name="publish_status" class="form-control" required>
                    <option value="Unpublished" <?= $old_publish_status==='Unpublished'?'selected':'' ?>>Unpublished</option>
                    <option value="Published"   <?= $old_publish_status==='Published'  ?'selected':'' ?>>Published</option>
                  </select>
                </div>
              </div>
            </div>

            <!-- Tags — selection UI hidden per request. To restore, remove
                 the <?php if (false): ?> / <?php endif; ?> wrapper below. -->
            <?php if (false): ?>
            <div class="form-group">
              <div class="d-flex align-items-center mb-1">
                <label class="font-weight-bold text-dark mb-0">
                  Tags <span class="badge badge-light text-muted ml-2">Optional</span>
                </label>

                <div class="ml-auto d-flex" style="gap:.5rem;">
                  <!-- ✅ Add Tag (opens second modal; NO reload) -->
                  <button type="button" class="btn btn-sm btn-outline-primary" id="openManageTagsBtn" data-toggle="modal" data-target="#manageTagsModal">
                    <i class="fas fa-plus mr-1"></i>Add Tag
                  </button>

                  <?php if (!empty($dept_tags)): ?>
                  <button type="button" class="btn btn-sm btn-outline-danger" id="clearTagsBtn">
                    <i class="fas fa-eraser mr-1"></i>Clear Tags
                  </button>
                  <?php endif; ?>
                </div>
              </div>

              <?php if (!empty($dept_tags)): ?>
                <div class="tag-selector mb-3">
                  <div class="selected-tags-container mb-2" id="selectedTagsContainer">
                    <small class="text-muted">No tags selected</small>
                  </div>
                  <div class="tag-cloud" id="uploadTagsCloud">
                    <?php foreach ($dept_tags as $tg): ?>
                      <?php
                        $tid   = (int)$tg['id'];
                        $tname = htmlspecialchars($tg['tag_name']);
                        $chk   = in_array($tid, $old_tag_ids, true) ? 'checked' : '';
                      ?>
                      <div class="tag-item" data-tag-id="<?= $tid ?>">
                        <input type="checkbox" class="tag-check" id="tag-<?= $tid ?>" name="tag_ids[]" value="<?= $tid ?>" <?= $chk ?>>
                        <label class="tag-pill" for="tag-<?= $tid ?>"><i class="fas fa-tag mr-1"></i><?= $tname ?></label>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php else: ?>
                <div class="alert alert-light border text-center py-3">
                  <i class="fas fa-tags fa-2x text-muted mb-2"></i>
                  <p class="mb-1 text-muted">No tags available in your department</p>
                  <small class="text-muted">Click “Add Tag” to create your first tag.</small>
                </div>
              <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="d-flex justify-content-between mt-4">
              <button type="button" class="btn btn-outline-secondary prev-step" data-prev="1">
                <i class="fas fa-arrow-left mr-1"></i> Back
              </button>
              <button type="button" class="btn btn-primary next-step" data-next="3">
                Next <i class="fas fa-arrow-right ml-1"></i>
              </button>
            </div>
          </div>

          <!-- Step 3: Files -->
          <div class="form-step d-none" id="step3">
            <h6 class="text-primary mb-3"><i class="fas fa-file-upload mr-2"></i>Upload Files</h6>
            <div class="alert alert-info">
              <i class="fas fa-info-circle mr-2"></i>
              <span class="small"><strong>Abstract PDF is required.</strong> Manuscript PDF is optional and can be added later. Files must be PDF format and under 50MB.</span>
            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="card file-upload-card">
                  <div class="card-body text-center">
                    <div class="file-upload-icon text-primary"><i class="fas fa-file-pdf fa-3x"></i></div>
                    <h6 class="card-title mt-3">Abstract PDF <span class="text-danger">*</span></h6>
                    <p class="card-text small text-muted">Required research abstract</p>
                    <div class="custom-file mt-3">
                      <input type="file" class="custom-file-input" id="abstractUpload" name="abstract_pdf" accept="application/pdf" required>
                      <label class="custom-file-label" for="abstractUpload">Choose abstract PDF</label>
                    </div>
                    <div class="file-preview mt-3 d-none" id="abstractUploadPreview">
                      <div class="preview-container">
                        <i class="fas fa-file-pdf text-danger mr-2"></i>
                        <span class="file-name small"></span>
                        <button type="button" class="btn btn-sm btn-link text-danger remove-file"><i class="fas fa-times"></i></button>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <div class="col-md-6">
                <div class="card file-upload-card">
                  <div class="card-body text-center">
                    <div class="file-upload-icon text-secondary"><i class="fas fa-file-pdf fa-3x"></i></div>
                    <h6 class="card-title mt-3">Manuscript PDF <span class="text-muted small">(optional)</span></h6>
                    <p class="card-text small text-muted">Full manuscript — can be added later if not ready yet</p>
                    <div class="custom-file mt-3">
                      <input type="file" class="custom-file-input" id="manuscriptUpload" name="manuscript_pdf" accept="application/pdf">
                      <label class="custom-file-label" for="manuscriptUpload">Choose manuscript PDF</label>
                    </div>
                    <div class="file-preview mt-3 d-none" id="manuscriptUploadPreview">
                      <div class="preview-container">
                        <i class="fas fa-file-pdf text-danger mr-2"></i>
                        <span class="file-name small"></span>
                        <button type="button" class="btn btn-sm btn-link text-danger remove-file"><i class="fas fa-times"></i></button>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div class="d-flex justify-content-between mt-4">
              <button type="button" class="btn btn-outline-secondary prev-step" data-prev="2">
                <i class="fas fa-arrow-left mr-1"></i> Back
              </button>
              <button type="submit" class="btn btn-success">
                <i class="fas fa-cloud-upload-alt mr-1"></i> Upload Research
              </button>
            </div>
          </div>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ✅ Manage Tags Modal (Create only, dept-scoped, AJAX) -->
<div class="modal fade" id="manageTagsModal" tabindex="-1" aria-labelledby="manageTagsLabel" aria-hidden="true">
  <div class="modal-dialog modal-md modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title font-weight-bold" id="manageTagsLabel">
          <i class="fas fa-tags mr-2"></i>Add Department Tag
        </h5>
        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <div class="modal-body">
        <div id="tagModalAlertArea"></div>

        <form id="createTagAjaxForm" autocomplete="off">
          <div class="form-group">
            <label class="font-weight-bold text-dark">Tag Name</label>
            <div class="input-group">
              <div class="input-group-prepend">
                <span class="input-group-text bg-light"><i class="fas fa-tag text-primary"></i></span>
              </div>
              <input type="text" name="tag_name" id="newTagName" class="form-control" maxlength="100"
                     placeholder="e.g., Web-based, Arduino, Mobile App" required>
            </div>
            <small class="form-text text-muted mt-2">
              Tags must be unique within your department.
            </small>
          </div>

          <div class="d-flex justify-content-end" style="gap:.5rem;">
            <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Close</button>
            <button type="submit" class="btn btn-primary">
              <i class="fas fa-plus mr-1"></i>Add Tag
            </button>
          </div>
        </form>

        <hr class="my-3">

        <div class="small font-weight-bold text-dark mb-2">
          <i class="fas fa-list-ul mr-1 text-muted"></i>Current Tags
        </div>
        <div id="tagListMini" class="d-flex flex-wrap" style="gap:.35rem;">
          <?php if (!empty($dept_tags)): foreach ($dept_tags as $tg): ?>
            <span class="badge badge-info badge-pill px-3 py-2">
              <i class="fas fa-tag mr-1 small"></i><?= htmlspecialchars($tg['tag_name']) ?>
            </span>
          <?php endforeach; else: ?>
            <span class="text-muted small">No tags yet.</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Payload + External JS -->
<script>
  window.CoorUploadResearch = {
    ajaxEndpoint: <?= json_encode($AJAX_ENDPOINT) ?>,
    currentYear: <?= (int)$CURRENT_YEAR ?>,
    reopenModal: <?= $reopen_modal ? 'true' : 'false' ?>,
    errorStep: <?= (int)$error_step ?>,
    hasError: <?= (!empty($error) || !empty($flash_error)) ? 'true' : 'false' ?>
  };
</script>
<script src="<?= $base_url ?>js/pages/coor-upload_research.js"></script>
