<?php
// coor-manage_research.php - Research Coordinator view
// Dept-locked, AJAX search/pagination, Manage modal (2-step), Tags (Create/Rename)
// NEW: Can EDIT Program (restricted to programs in your department)
// IMPORTANT: No manual archive/restore. Archive is AUTOMATIC when researchYear <= (currentYear - 5).

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/settings.php';
require_once __DIR__ . '/../backend/includes/pdf_text_extractor.php';
require_once __DIR__ . '/../backend/includes/categorizer.php';
require_once __DIR__ . '/../backend/includes/sdg_classifier.php';
require_once __DIR__ . '/../backend/includes/ip_classifier.php';

$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';

/* ✅ ADDED: Authors formatter (always "First Author et al.") */
if (!function_exists('authors_et_al')) {
  function authors_et_al(string $authors): string {
    $authors = trim(preg_replace('/\s+/', ' ', $authors));
    if ($authors === '') return '';

    // remove any existing "et al" so we don't duplicate
    $authors = preg_replace('/\bet\.?\s*al\.?\b/i', '', $authors);
    $authors = trim(preg_replace('/\s+/', ' ', $authors));
    if ($authors === '') return '';

    // Prefer first name from comma-separated list
    $parts = array_values(array_filter(array_map('trim', explode(',', $authors)), fn($s) => $s !== ''));
    $first = $parts[0] ?? $authors;
    $first = trim($first);

    return ($first !== '') ? ($first . ' et al.') : '';
  }
}

/* ---------- (NEW) Central activity log helper (safe require) ---------- */
$__log_helper = __DIR__ . '/../backend/includes/activity_log.php';
if (is_file($__log_helper)) { require_once $__log_helper; }

/* Safe wrappers (no-op if helpers are missing) */
function log_user_activity_safe(mysqli $conn, int $subjectUserId, int $performedBy, string $action, string $details=''): void {
  if (function_exists('app_log_user')) {
    app_log_user($conn, $subjectUserId, $performedBy, $action, $details);
  }
}
function log_research_activity_safe(mysqli $conn, int $researchId, int $userId, string $action, string $details=''): void {
  if (function_exists('app_log_research')) {
    app_log_research($conn, $researchId, $userId, $action, $details);
  } else {
    // Optional fallback (best-effort, ignore if table not present)
    try {
      if ($st = $conn->prepare("INSERT INTO tbl_researchLogs (researchID, userID, action, details) VALUES (?, ?, ?, ?)")) {
        $act = strtoupper(trim($action));
        $st->bind_param('iiss', $researchId, $userId, $act, $details);
        @$st->execute();
        $st->close();
      }
    } catch (Throwable $e) { /* ignore */ }
  }
}

/* ---------- Safe archive pointer helpers (silently ignore errors) ---------- */
function arch_insert_pointer_safe(mysqli $conn, int $researchID, string $reason='Archived'): void {
  try {
    if ($st = $conn->prepare("INSERT IGNORE INTO tbl_archiveResearch (researchID, archived_at, reason) VALUES (?, NOW(), ?)")) {
      $st->bind_param('is', $researchID, $reason);
      @$st->execute(); $st->close();
    }
  } catch (Throwable $e) { /* ignore */ }
}
function arch_remove_pointer_safe(mysqli $conn, int $researchID): void {
  try {
    if ($st = $conn->prepare("DELETE FROM tbl_archiveResearch WHERE researchID=?")) {
      $st->bind_param('i', $researchID);
      @$st->execute(); $st->close();
    }
  } catch (Throwable $e) { /* ignore */ }
}

/* ---------- Access control: Research Coordinator ONLY ---------- */
$role     = $_SESSION['role']     ?? '';
$username = $_SESSION['username'] ?? '';
if (!$username || $role !== 'Research Coordinator') { header('Location: login.php'); exit(); }

/* ---------- Resolve Coordinator's IDs (user + department) ---------- */
$coordDeptId = 0;
$coordUserId = 0;
$u = $conn->prepare("SELECT userID, departmentID FROM tbl_users WHERE userName=? LIMIT 1");
$u->bind_param('s', $username);
$u->execute();
if ($resU = $u->get_result()) {
  if ($ud = $resU->fetch_assoc()) {
    $coordDeptId = (int)$ud['departmentID'];
    $coordUserId = (int)$ud['userID'];
  }
}
$u->close();

/* ---------- Resolve department name (for headers) ---------- */
$deptName = 'Your Department';
if ($coordDeptId) {
  $dn = $conn->prepare("SELECT departmentName FROM tbl_departments WHERE departmentID=? LIMIT 1");
  $dn->bind_param('i', $coordDeptId);
  $dn->execute();
  if ($r = $dn->get_result()) {
    if ($row = $r->fetch_assoc()) $deptName = (string)$row['departmentName'];
  }
  $dn->close();
}

/* ---------- Load this department's programs (for editing Program) ---------- */
$deptPrograms = [];
if ($coordDeptId) {
  $ps = $conn->prepare("SELECT programID, programName FROM tbl_programs WHERE departmentID=? ORDER BY programName ASC");
  $ps->bind_param('i', $coordDeptId);
  $ps->execute();
  if ($rp = $ps->get_result()) $deptPrograms = $rp->fetch_all(MYSQLI_ASSOC);
  $ps->close();
}

/* ---------- Archive rule (+ view toggle) ---------- */
$CURRENT_MONTH     = (int)date('n');
$CUTOFF_MONTHS     = (int)date('Y') * 12 + $CURRENT_MONTH - 60; // 5 years ago in months
/* Tab state persistence */
$mgPageName = basename(__FILE__);
// FIX: an explicit ?view=active must win over the remembered tab.
// (Before, view=active fell through to the session value, so after opening
//  Archived once, clicking Active kept returning the archived rows.)
if (isset($_GET['view']) && in_array($_GET['view'], ['active','archived'], true)) {
  $view = $_GET['view'];
  session_tab_set($mgPageName, $view);
} else {
  $view = session_tab_get($mgPageName, 'active');
}
if (!in_array($view, ['active','archived'], true)) $view = 'active';

/* ---------- Upload dirs & limits (for update file saves) ---------- */
$absDirRel = rtrim(get_setting($conn, 'abstracts_dir', 'uploads/abstracts/'), '/') . '/';
$manDirRel = rtrim(get_setting($conn, 'manuscripts_dir', 'uploads/manuscripts/'), '/') . '/';
$absDirAbs = __DIR__ . '/' . $absDirRel;
$manDirAbs = __DIR__ . '/' . $manDirRel;
if (!is_dir($absDirAbs)) @mkdir($absDirAbs, 0777, true);
if (!is_dir($manDirAbs)) @mkdir($manDirAbs, 0777, true);
$MAX_PDF_BYTES = (int)(get_setting($conn, 'max_pdf_bytes') ?: 50 * 1024 * 1024);

/* ---------- Flash helpers ---------- */
function set_flash($type, $msg){ $_SESSION['flash'][$type]=$msg; }
function show_flash(){
  if (empty($_SESSION['flash'])) return;
  foreach ($_SESSION['flash'] as $type=>$msg){
    $cls = $type==='success'?'success':($type==='warning'?'warning':'danger');
    echo '<div class="alert alert-'.$cls.' alert-dismissible fade show auto-dismiss" role="alert">'.
         htmlspecialchars($msg).
         '<button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>';
  }
  unset($_SESSION['flash']);
}

/* ---------- Helpers ---------- */
function file_url(?string $rel, string $base_url): string {
  if (!$rel) return '';
  if (preg_match('#^https?://#i',$rel)) return $rel;
  return rtrim($base_url,'/').'/'.ltrim($rel,'/');
}
function coord_can_touch(mysqli $conn, int $rid, int $deptId): bool {
  $q=$conn->prepare("SELECT departmentID FROM tbl_research WHERE researchID=? LIMIT 1");
  $q->bind_param('i',$rid); $q->execute();
  $ok=false; if ($r=$q->get_result()) { $row=$r->fetch_assoc(); $ok = $row && (int)$row['departmentID']===$deptId; }
  $q->close(); return $ok;
}

/* ---------- Create Tag (dept-scoped) ---------- */
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['create_tag'])) {
  csrf_verify();
  $tag_name = trim($_POST['tag_name'] ?? '');
  if ($tag_name === '') {
    set_flash('danger','Tag name is required.');
    header('Location: '.basename(__FILE__).'#manage-tags-add'); exit();
  }
  $tag_name = preg_replace('/\s+/', ' ', $tag_name);

  $chk = $conn->prepare("SELECT 1 FROM tbl_researchTags WHERE departmentID = ? AND LOWER(researchTagName) = LOWER(?) LIMIT 1");
  $chk->bind_param('is', $coordDeptId, $tag_name);
  $chk->execute();
  $exists = false; if ($r=$chk->get_result()) $exists = $r->num_rows > 0;
  $chk->close();

  if ($exists) {
    set_flash('danger','This tag already exists in your department.');
    header('Location: '.basename(__FILE__).'#manage-tags-add'); exit();
  }

  $ins = $conn->prepare("INSERT INTO tbl_researchTags(researchTagName, departmentID) VALUES(?, ?)");
  $ins->bind_param('si', $tag_name, $coordDeptId);
  if ($ins->execute()) {
    $newTagId = (int)$ins->insert_id;
    set_flash('success','Tag added.');
    // Activity log
    if ($coordUserId) {
      $details = "Created tag '{$tag_name}' (ID {$newTagId}) for department {$coordDeptId}";
      log_user_activity_safe($conn, $coordUserId, $coordUserId, 'TAG_CREATE', $details);
    }
  } else {
    set_flash('danger','Failed to add tag.');
  }
  $ins->close();
  header('Location: '.basename(__FILE__).'#manage-tags-add'); exit();
}

/* ---------- Rename Tag (dept-scoped) ---------- */
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_tag'])) {
  csrf_verify();
  $tag_id   = (int)($_POST['tag_id'] ?? 0);
  $tag_name = trim($_POST['tag_name'] ?? '');
  if (!$tag_id || $tag_name === '') {
    set_flash('danger','Please select a tag and enter a new Keyword.');
    header('Location: '.basename(__FILE__).'#manage-tags-rename'); exit();
  }
  $tag_name = preg_replace('/\s+/', ' ', $tag_name);

  // Ownership & old name
  $oldName = '';
  $ow = $conn->prepare("SELECT researchTagName FROM tbl_researchTags WHERE researchTagID=? AND departmentID=? LIMIT 1");
  $ow->bind_param('ii', $tag_id, $coordDeptId);
  $ow->execute();
  $owns=false; if ($r=$ow->get_result()) { if ($row=$r->fetch_assoc()){ $owns=true; $oldName=$row['researchTagName']; } }
  $ow->close();
  if (!$owns) { set_flash('danger','You cannot rename this tag.'); header('Location: '.basename(__FILE__).'#manage-tags-rename'); exit(); }

  $du = $conn->prepare("SELECT 1 FROM tbl_researchTags WHERE departmentID=? AND LOWER(researchTagName)=LOWER(?) AND researchTagID<>? LIMIT 1");
  $du->bind_param('isi', $coordDeptId, $tag_name, $tag_id);
  $du->execute(); $dup=false; if ($r=$du->get_result()) $dup = $r->num_rows>0; $du->close();
  if ($dup) { set_flash('danger','Another tag with that name already exists in your department.'); header('Location: '.basename(__FILE__).'#manage-tags-rename'); exit(); }

  $up = $conn->prepare("UPDATE tbl_researchTags SET researchTagName=? WHERE researchTagID=? AND departmentID=?");
  $up->bind_param('sii', $tag_name, $tag_id, $coordDeptId);
  if ($up->execute()) {
    set_flash('success','Tag renamed.');
    if ($coordUserId) {
      $details = "Renamed tag ID {$tag_id}: '{$oldName}' → '{$tag_name}' (Dept {$coordDeptId})";
      log_user_activity_safe($conn, $coordUserId, $coordUserId, 'TAG_RENAME', $details);
    }
  } else {
    set_flash('danger','Failed to rename tag.');
  }
  $up->close();
  header('Location: '.basename(__FILE__).'#manage-tags-rename'); exit();
}

/* ---------- Update (Manage Research) ---------- */
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_research'])){
  csrf_verify();
  $rid=(int)($_POST['research_id']??0);
  $title=trim($_POST['title']??'');
  $program_id=(int)($_POST['program_id']??0);
  $year=(int)($_POST['year']??0);
  $month=(int)($_POST['month']??0);
  $adviser=trim($_POST['adviser']??'');
  // DB uses 'Publish' / 'Unpublish'
  $status_raw = trim($_POST['publish_status'] ?? 'Unpublish');
  $status = (strcasecmp($status_raw,'Publish')===0) ? 'Publish' : 'Unpublish';
  $authors_csv=trim($_POST['authors']??'');
  $currentAbsRel=trim($_POST['current_abstract']??'');
  $currentManRel=trim($_POST['current_manuscript']??'');

  // New: tags from form
  $tag_ids_raw = $_POST['tag_ids'] ?? [];
  $tag_ids     = array_values(array_unique(array_map('intval', (array)$tag_ids_raw)));

  if(!$coordDeptId || !$rid || $title==='' || !$program_id || !$year || !$month || $adviser==='' || $authors_csv===''){
    set_flash('danger','All fields (including Month, Year, and Program) are required.');
    header('Location: '.basename(__FILE__).'?view='.$view); exit();
  }
  if ($month < 1 || $month > 12) {
    set_flash('danger','Invalid month selected.');
    header('Location: '.basename(__FILE__).'?view='.$view); exit();
  }
  if(!coord_can_touch($conn,$rid,$coordDeptId)){ set_flash('danger','Not allowed.'); header('Location: '.basename(__FILE__).'?view='.$view); exit(); }

  // Ensure the chosen program belongs to this coordinator's department
  $okProg = false;
  $pc = $conn->prepare("SELECT programName FROM tbl_programs WHERE programID=? AND departmentID=? LIMIT 1");
  $pc->bind_param('ii', $program_id, $coordDeptId);
  $pc->execute();
  $newProgName = '';
  if ($pr = $pc->get_result()) { $okProg = $pr->num_rows > 0; if ($row=$pr->fetch_assoc()) $newProgName=$row['programName']; }
  $pc->close();
  if (!$okProg) {
    set_flash('danger','Selected program does not belong to your department.');
    header('Location: '.basename(__FILE__).'?view='.$view); exit();
  }

  $author_names = array_filter(array_map('trim', explode(',',$authors_csv)), function($s){ return $s !== ''; });

  if(!count($author_names)){ set_flash('danger','Please provide at least one author.'); header('Location: '.basename(__FILE__).'?view='.$view); exit(); }

  // Load current record for change detection & logging
  $cur = [
    'researchTitle' => '',
    'programID' => 0,
    'researchYear' => 0,
    'adviserName' => '',
    'researchStatus' => '',
    'abstractPDF' => '',
    'manuscriptPDF' => ''
  ];
  $cs = $conn->prepare("SELECT researchTitle, programID, researchYear, adviserName, researchStatus, abstractPDF, manuscriptPDF FROM tbl_research WHERE researchID=? AND departmentID=? LIMIT 1");
  $cs->bind_param('ii', $rid, $coordDeptId);
  $cs->execute();
  if ($cr=$cs->get_result()) { if ($row=$cr->fetch_assoc()) $cur=$row; }
  $cs->close();

  // Load current tag IDs for diff logging
  $curTagIds = [];
  $ct = $conn->prepare("SELECT researchTagID FROM tbl_researchTag WHERE researchID=?");
  $ct->bind_param('i', $rid);
  $ct->execute();
  if ($rt = $ct->get_result()) {
    while ($row = $rt->fetch_assoc()) {
      $curTagIds[] = (int)$row['researchTagID'];
    }
  }
  $ct->close();

  // Validate that submitted tag IDs belong to this department
  $validTagIds = [];
  if (!empty($tag_ids)) {
    $t = $conn->prepare("SELECT researchTagID FROM tbl_researchTags WHERE researchTagID=? AND departmentID=? LIMIT 1");
    if ($t) {
      foreach ($tag_ids as $tid) {
        $t->bind_param('ii', $tid, $coordDeptId);
        $t->execute();
        if ($r = $t->get_result()) {
          if ($row = $r->fetch_assoc()) {
            $validTagIds[] = (int)$row['researchTagID'];
          }
        }
      }
      $t->close();
    }
  }

  // Resolve old program name (for nicer logs)
  $oldProgName = '';
  if ((int)$cur['programID']) {
    $ps = $conn->prepare("SELECT programName FROM tbl_programs WHERE programID=? LIMIT 1");
    $ps->bind_param('i', $cur['programID']);
    $ps->execute();
    if ($rs=$ps->get_result()) { if ($prow=$rs->fetch_assoc()) $oldProgName=$prow['programName']; }
    $ps->close();
  }

  /**
   * ✅ UPDATED FILE SAVE LOGIC (AUTO-OVERWRITE, NO abs_/man_ PREFIX)
   * Saves to:
   *   uploads/abstracts/<Year>/<RID>/<originalFileName>.pdf
   *   uploads/manuscripts/<Year>/<RID>/<originalFileName>.pdf
   * Grouped by researchYear (the submitted thesis year, not the server's
   * current date) so a replacement upload lands in that year's folder —
   * including moving to a new year's folder if the year was changed on
   * this same edit. Overwrites if same name exists in that folder.
   */
  $savePdf=function($file,$destAbsDir,$destRelDir,$currentRelPath) use($MAX_PDF_BYTES, $rid, $year){
    if(empty($file['name'])) return [null,null];

    if($file['error']!==UPLOAD_ERR_OK) throw new Exception('Upload error (code '.$file['error'].').');
    if($file['size']>$MAX_PDF_BYTES) throw new Exception('File too large (max 50MB).');

    $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
    if($ext!=='pdf') throw new Exception('PDF only.');
    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? @finfo_file($finfo, $file['tmp_name']) : '';
    if ($finfo) @finfo_close($finfo);
    if ($mime !== '' && $mime !== 'application/pdf') throw new Exception('Invalid file content. PDF required.');

    // Keep "original" filename (sanitized), NO abs_/man_ prefix
    $base = pathinfo($file['name'], PATHINFO_FILENAME);
    $base = preg_replace('/\s+/', ' ', (string)$base);
    $base = trim($base);
    $base = preg_replace('/[^A-Za-z0-9_\-\.]+/','_', $base);
    $base = trim($base, "._-");
    if ($base === '') $base = 'document';

    $final = $base . '.pdf';

    // Shared Year folder (no per-research-ID subfolder anymore). Two
    // different research records could otherwise land on the same
    // sanitized filename, so a collision only "overwrites" when it's
    // this record's OWN current file being re-saved; any other collision
    // gets this record's ID appended instead of clobbering someone
    // else's PDF.
    $subAbsDir = rtrim($destAbsDir,'/').'/'.(int)$year.'/';
    $subRelDir = rtrim($destRelDir,'/').'/'.(int)$year.'/';

    if(!is_dir($subAbsDir)) @mkdir($subAbsDir, 0777, true);

    $dest = $subAbsDir . $final;

    if (is_file($dest)) {
      $destReal    = @realpath($dest);
      $currentReal = $currentRelPath ? @realpath(__DIR__ . '/' . ltrim($currentRelPath, '/')) : false;
      if ($destReal && $currentReal && $destReal === $currentReal) {
        @unlink($dest); // replacing this exact record's own existing file
      } else {
        $suffix = 1;
        do {
          $candidate = $base . '_' . $rid . ($suffix > 1 ? '_' . $suffix : '') . '.pdf';
          $dest = $subAbsDir . $candidate;
          $suffix++;
        } while (is_file($dest));
        $final = $candidate;
      }
    }

    if(!move_uploaded_file($file['tmp_name'],$dest)) throw new Exception('Failed to save uploaded file.');

    return [$subRelDir.$final, $dest];
  };

  // Duplicate filename/content checks for pair
  $absFileName = trim((string)($_FILES['abstract_pdf']['name'] ?? ''));
  $manFileName = trim((string)($_FILES['manuscript_pdf']['name'] ?? ''));
  if ($absFileName !== '' && $manFileName !== '' && strcasecmp($absFileName, $manFileName) === 0) {
    set_flash('danger', 'Abstract PDF and Manuscript PDF cannot have the same filename.');
    header('Location: '.basename(__FILE__).'?view='.$view); exit();
  }
  if ($absFileName !== '' && $manFileName !== '') {
    $absTmp = $_FILES['abstract_pdf']['tmp_name'] ?? '';
    $manTmp = $_FILES['manuscript_pdf']['tmp_name'] ?? '';
    if ($absTmp !== '' && $manTmp !== '' && is_uploaded_file($absTmp) && is_uploaded_file($manTmp)) {
      $absHash = @sha1_file($absTmp);
      $manHash = @sha1_file($manTmp);
      if ($absHash && $manHash && hash_equals($absHash, $manHash)) {
        set_flash('danger', 'Abstract PDF and Manuscript PDF cannot be the same file.');
        header('Location: '.basename(__FILE__).'?view='.$view); exit();
      }
    }
  }

  $newAbsRel=$currentAbsRel; $newManRel=$currentManRel;
  $replacedAbs = false; $replacedMan = false;

  $conn->begin_transaction();
  try{
    if(!empty($_FILES['abstract_pdf']['name'])){
      [$rel, $absDest] = $savePdf($_FILES['abstract_pdf'],$absDirAbs,$absDirRel,$currentAbsRel);
      if($rel){
        // Only delete the "old" file if it's actually a DIFFERENT path than
        // the one we just saved to. When the replacement file has the same
        // sanitized filename as the current one, $savePdf() already
        // unlinked-then-rewrote that exact path (see its same-name-overwrite
        // branch) — $rel then equals $currentAbsRel, and deleting it here
        // would delete the brand-new file we just uploaded, leaving the
        // record pointing at a file that no longer exists. This was a real
        // bug: any "replace with a file of the same name" edit silently
        // destroyed the just-uploaded PDF.
        if($currentAbsRel && $currentAbsRel !== $rel){
          $old=__DIR__.'/'.ltrim($currentAbsRel,'/');
          $oldReal = @realpath($old);
          $baseReal = @realpath($absDirAbs);
          // Delete old only if it's inside abstracts folder
          if($oldReal && $baseReal && strpos($oldReal, $baseReal)===0) @unlink($old);
        }
        $newAbsRel=$rel;
        $replacedAbs = true;
      }
    }
    if(!empty($_FILES['manuscript_pdf']['name'])){
      [$rel, $manDest] = $savePdf($_FILES['manuscript_pdf'],$manDirAbs,$manDirRel,$currentManRel);
      if($rel){
        // Same same-name-overwrite guard as the abstract branch above.
        if($currentManRel && $currentManRel !== $rel){
          $old=__DIR__.'/'.ltrim($currentManRel,'/');
          $oldReal = @realpath($old);
          $baseReal = @realpath($manDirAbs);
          // Delete old only if it's inside manuscripts folder
          if($oldReal && $baseReal && strpos($oldReal, $baseReal)===0) @unlink($old);
        }
        $newManRel=$rel;
        $replacedMan = true;
      }
    }

    $up=$conn->prepare("UPDATE tbl_research
                        SET researchTitle=?, programID=?, researchYear=?, researchMonth=?, adviserName=?, researchStatus=?, abstractPDF=?, manuscriptPDF=?
                        WHERE researchID=? AND departmentID=?");
    $up->bind_param('siiiisssii',$title,$program_id,$year,$month,$adviser,$status,$newAbsRel,$newManRel,$rid,$coordDeptId);
    if(!$up->execute()) throw new Exception('Update failed.');
    $up->close();

    // Replace authors in tbl_researchAuthor
    $del=$conn->prepare("DELETE FROM tbl_researchAuthor WHERE researchID=?");
    $del->bind_param('i',$rid); if(!$del->execute()) throw new Exception('Failed to clear authors.'); $del->close();

    $ins=$conn->prepare("INSERT INTO tbl_researchAuthor(researchID,researchAuthorName) VALUES(?,?)");
    foreach($author_names as $n){
      $ins->bind_param('is',$rid,$n);
      if(!$ins->execute()) throw new Exception('Insert author failed.');
    }
    $ins->close();

    // NEW: Replace tags in tbl_researchTag
    $delTags = $conn->prepare("DELETE FROM tbl_researchTag WHERE researchID=?");
    $delTags->bind_param('i', $rid);
    if (!$delTags->execute()) throw new Exception('Failed to clear tags.');
    $delTags->close();

    if (!empty($validTagIds)) {
      $it = $conn->prepare("INSERT INTO tbl_researchTag (researchID, researchTagID) VALUES (?, ?)");
      foreach ($validTagIds as $tid) {
        $it->bind_param('ii', $rid, $tid);
        if (!$it->execute()) throw new Exception('Failed to save tags.');
      }
      $it->close();
    }

    $conn->commit();
    set_flash('success','Research updated.');

    /* --------- Re-run abstract text caching, auto-category, and SDG
       tagging (post-commit, best-effort) ---------
       Same pipeline coor-upload_research.php runs at upload time. Without
       this, editing a record here (replacing the abstract PDF, or just
       changing the title) left the OLD cached abstractText/autoCategory/
       SDG tags in place — so the SDG badges, category, and keyword chips
       shown everywhere else in the system kept reflecting whatever was
       classified at the original upload, never the edited/replaced
       content. Always re-run this after a successful update (not only
       when the file was replaced), since a title-only edit can also
       change the fallback text used when no abstract text can be
       extracted. Wrapped so a classification hiccup never undoes or
       blocks an otherwise-successful save. */
    try {
      $absPdfOnDisk = $newAbsRel !== '' ? __DIR__ . '/' . ltrim($newAbsRel, '/') : '';
      $pdfText = ($absPdfOnDisk !== '' && is_file($absPdfOnDisk)) ? extract_text_from_pdf($absPdfOnDisk) : '';
      $abstractOnly = $pdfText !== '' ? pdf_isolate_abstract_section($pdfText) : '';
      $classifySourceText = $abstractOnly !== '' ? $abstractOnly : $title;

      // Only the coordinator's school's categories are considered.
      $catResult = categorize_for_department($conn, $classifySourceText, (int)$coordDeptId);
      if ($updNlp = $conn->prepare("UPDATE tbl_research SET abstractText=?, autoCategory=?, indexedAt=NOW() WHERE researchID=?")) {
        $updNlp->bind_param('ssi', $abstractOnly, $catResult['category'], $rid);
        $updNlp->execute();
        $updNlp->close();
      }

      // keywords + title context ("for ... School/Clinic/City") + category fallback
      $sdgMatches = classify_sdgs_for_research($classifySourceText, (string)$title, (string)($catResult['category'] ?? ''));
      if ($delSdgNlp = $conn->prepare("DELETE FROM tbl_researchSDG WHERE researchID=?")) {
        $delSdgNlp->bind_param('i', $rid);
        $delSdgNlp->execute();
        $delSdgNlp->close();
      }
      if (!empty($sdgMatches) && ($insSdgNlp = $conn->prepare("INSERT INTO tbl_researchSDG (researchID, sdgNumber, sdgName, matchScore) VALUES (?, ?, ?, ?)"))) {
        foreach ($sdgMatches as $m) {
          $insSdgNlp->bind_param('iisd', $rid, $m['sdg'], $m['name'], $m['score']);
          $insSdgNlp->execute();
        }
        $insSdgNlp->close();
      }

      // Intellectual Property potential: re-evaluated on the edited
      // content (the Research Head's confirmed decision is kept).
      ip_classify_and_store($conn, (int)$rid, $abstractOnly, (string)$title, (string)($catResult['category'] ?? ''), (int)$coordDeptId);
    } catch (Throwable $nlpErr) {
      error_log('Abstract caching/categorization/SDG re-tagging skipped for research #' . $rid . ' after edit: ' . $nlpErr->getMessage());
    }

    /* --------- Activity logging (post-commit) --------- */
    if ($coordUserId) {
      // Field-by-field diffs
      if ($title !== (string)$cur['researchTitle']) {
        log_research_activity_safe($conn, $rid, $coordUserId, 'TITLE_CHANGE', "‘{$cur['researchTitle']}’ → ‘{$title}’");
      }
      if ((int)$program_id !== (int)$cur['programID']) {
        $det = "Program {$cur['programID']} (‘{$oldProgName}’) → {$program_id} (‘{$newProgName}’)";
        log_research_activity_safe($conn, $rid, $coordUserId, 'PROGRAM_CHANGE', $det);
      }
      $oldMonths = (int)$cur['researchYear'] * 12 + (int)($cur['researchMonth'] ?? 1);
      $newMonths = $year * 12 + $month;
      if ($oldMonths !== $newMonths) {
        log_research_activity_safe($conn, $rid, $coordUserId, 'YEAR_CHANGE', "{$cur['researchYear']}/{$cur['researchMonth']} → {$year}/{$month}");
        // Auto-archive/restore effect based on new year/month (+ keep pointer in sync)
        $wasArchived = ($oldMonths <= $CUTOFF_MONTHS);
        $nowArchived = ($newMonths <= $CUTOFF_MONTHS);
        if (!$wasArchived && $nowArchived) {
          arch_insert_pointer_safe($conn, $rid, 'Archived');
          log_research_activity_safe($conn, $rid, $coordUserId, 'ARCHIVE', "Auto-archived (year/month <= cutoff)");
        } elseif ($wasArchived && !$nowArchived) {
          arch_remove_pointer_safe($conn, $rid);
          log_research_activity_safe($conn, $rid, $coordUserId, 'RESTORE', "Auto-restored (year/month > cutoff)");
        }
      }
      if ($adviser !== (string)$cur['adviserName']) {
        log_research_activity_safe($conn, $rid, $coordUserId, 'ADVISER_CHANGE', "‘{$cur['adviserName']}’ → ‘{$adviser}’");
      }
      if (strcasecmp((string)$status,(string)$cur['researchStatus']) !== 0) {
        $act = (strcasecmp($status,'Publish')===0) ? 'PUBLISH' : 'UNPUBLISH';
        log_research_activity_safe($conn, $rid, $coordUserId, $act, "Status: {$cur['researchStatus']} → {$status}");
        // mirror as user-level (optional)
        log_user_activity_safe($conn, $coordUserId, $coordUserId, $act === 'PUBLISH' ? 'PUBLISH_RESEARCH' : 'UNPUBLISH_RESEARCH', "ID {$rid}");
      }
      if ($replacedAbs) {
        log_research_activity_safe($conn, $rid, $coordUserId, 'REPLACE_ABSTRACT', basename($newAbsRel));
      }
      if ($replacedMan) {
        log_research_activity_safe($conn, $rid, $coordUserId, 'REPLACE_MANUSCRIPT', basename($newManRel));
      }

      // NEW: Tags diff logging
      $oldSet = array_unique(array_map('intval', $curTagIds));
      sort($oldSet);
      $newSet = array_unique(array_map('intval', $validTagIds));
      sort($newSet);
      $added   = array_diff($newSet, $oldSet);
      $removed = array_diff($oldSet, $newSet);

      if (!empty($added)) {
        $det = 'Added tags: ' . implode(',', $added);
        log_research_activity_safe($conn, $rid, $coordUserId, 'TAG_ATTACH', $det);
        log_user_activity_safe($conn, $coordUserId, $coordUserId, 'TAG_ATTACH', "Added tags (IDs: ".implode(',',$added).") to ID {$rid}");
      }
      if (!empty($removed)) {
        $det = 'Removed tags: ' . implode(',', $removed);
        log_research_activity_safe($conn, $rid, $coordUserId, 'TAG_DETACH', $det);
        log_user_activity_safe($conn, $coordUserId, $coordUserId, 'TAG_DETACH', "Removed tags (IDs: ".implode(',',$removed).") from ID {$rid}");
      }

      // Overall update
      log_research_activity_safe($conn, $rid, $coordUserId, 'UPDATE', 'Research updated by coordinator');
    }

  }catch(Throwable $e){
    $conn->rollback(); set_flash('danger',$e->getMessage());
  }
  header('Location: '.basename(__FILE__).'?view='.$view); exit();
}

/* ---------- Search + Pagination (dept-locked, title-only, Active/Archived via 5-year rule) ---------- */
$q = trim($_GET['q'] ?? '');
$page    = max(1, (int)($_GET['page'] ?? 1));

/* Rows dropdown: 50 / 100 / 150 / All(-1). Default 50. */
$rowsChoice = isset($_GET['rows']) ? (int)$_GET['rows'] : 50;
$allowedRows = [50,100,150,-1];
if (!in_array($rowsChoice, $allowedRows, true)) $rowsChoice = 50;
$perPage = ($rowsChoice === -1) ? 1000000 : $rowsChoice; // big enough for "All"

$offset  = ($page-1)*$perPage;

/* Base WHERE + params */
$wSql  = "r.departmentID = ?";
$types = 'i';
$vals  = [$coordDeptId];

/* Search by title (optional) */
if ($q !== '') {
  $wSql .= " AND LOWER(r.researchTitle) LIKE ?";
  $types .= 's';
  $vals[] = '%'.strtolower($q).'%';
}

/* View filter based on month-precise 5-year cutoff */
if ($view === 'active') {
  $wSql .= " AND (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) > ?";
  $types .= 'i';
  $vals[] = $CUTOFF_MONTHS;
} else {
  $wSql .= " AND (r.researchYear * 12 + COALESCE(r.researchMonth, 1)) <= ?";
  $types .= 'i';
  $vals[] = $CUTOFF_MONTHS;
}

/* Count */
$countSql = "SELECT COUNT(*) AS total FROM tbl_research r WHERE $wSql";
$stc=$conn->prepare($countSql); $stc->bind_param($types, ...$vals); $stc->execute();
$total=0; if ($rc=$stc->get_result()) { $row=$rc->fetch_assoc(); $total=(int)$row['total']; } $stc->close();

/* Main rows */
$sql = "
  SELECT r.researchID,r.researchTitle,r.programID,r.researchYear,r.researchMonth,r.adviserName,
         r.abstractPDF,r.manuscriptPDF,r.researchStatus,r.researchCreatedAt,
         a.authors,
         t.tag_ids
  FROM tbl_research r
  LEFT JOIN (
    SELECT researchID, GROUP_CONCAT(researchAuthorName ORDER BY researchAuthorID SEPARATOR ', ') AS authors
    FROM tbl_researchAuthor GROUP BY researchID
  ) a ON a.researchID = r.researchID
  LEFT JOIN (
    SELECT researchID, GROUP_CONCAT(researchTagID) AS tag_ids
    FROM tbl_researchTag
    GROUP BY researchID
  ) t ON t.researchID = r.researchID
  WHERE $wSql
  ORDER BY r.researchCreatedAt DESC, r.researchTitle ASC
  LIMIT ?, ?
";
$types2 = $types.'ii'; $vals2 = array_merge($vals, [$offset,$perPage]);
$stm=$conn->prepare($sql); $stm->bind_param($types2, ...$vals2); $stm->execute();
$uploads=[]; if ($ru=$stm->get_result()) $uploads=$ru->fetch_all(MYSQLI_ASSOC); $stm->close();

$totalPages = max(1,(int)ceil($total/$perPage));

/* ---------- Load this department's tags for Manage modal ---------- */
$all_tags = [];
$tt = $conn->prepare("SELECT researchTagID, researchTagName FROM tbl_researchTags WHERE departmentID = ? ORDER BY researchTagName ASC");
$tt->bind_param('i', $coordDeptId);
$tt->execute(); if ($rt=$tt->get_result()) $all_tags=$rt->fetch_all(MYSQLI_ASSOC); $tt->close();

/* ---------- Render rows & pager into strings ---------- */
ob_start();
if($uploads):
  foreach($uploads as $r):
    $absUrl = file_url($r['abstractPDF'],$base_url);
    $manUrl = file_url($r['manuscriptPDF'],$base_url);

    $isPublished = strcasecmp($r['researchStatus'], 'Publish') === 0;

    // Status badge ONLY shows Publish / Unpublish (archive is handled by the Active/Archived tabs)
    $badgeClass = $isPublished ? 'success' : 'warning';
    $badgeText  = $isPublished ? 'Publish' : 'Unpublish';

    $absRel = $r['abstractPDF'] ?? '';
    $manRel = $r['manuscriptPDF'] ?? '';
    $absFS  = __DIR__.'/'.ltrim($absRel,'/');
    $manFS  = __DIR__.'/'.ltrim($manRel,'/');
    $hasAbs = $absRel!=='' && is_file($absFS);
    $hasMan = $manRel!=='' && is_file($manFS);

    $tagIdsRaw = $r['tag_ids'] ?? '';

    /* ✅ UPDATED display: always first author + et al. */
    $authorsDisplay = authors_et_al((string)($r['authors'] ?? ''));
?>
<tr>
  <td class="col-title"><?= htmlspecialchars($r['researchTitle']) ?></td>

  <!-- ✅ Authors column now short, auto-resize friendly -->
  <td class="col-authors"><?= htmlspecialchars($authorsDisplay) ?></td>

  <td class="text-center align-middle text-nowrap col-year"><?= (int)$r['researchYear'] ?></td>
  <td class="col-adviser"><?= htmlspecialchars($r['adviserName']) ?></td>
  <td class="text-center align-middle text-nowrap col-abs">
    <?php if($hasAbs): ?>
      <a href="<?= htmlspecialchars($absUrl) ?>" class="btn btn-sm btn-success btn-icon" target="_blank" title="Open Abstract"><i class="fas fa-file-pdf"></i></a>
    <?php else: ?><span class="text-muted small">None</span><?php endif; ?>
  </td>
  <td class="text-center align-middle text-nowrap col-man">
    <?php if($hasMan): ?>
      <a href="<?= htmlspecialchars($manUrl) ?>" class="btn btn-sm btn-secondary btn-icon" target="_blank" title="Open Manuscript"><i class="fas fa-file-pdf"></i></a>
    <?php else: ?><span class="text-muted small">None</span><?php endif; ?>
  </td>
  <td class="text-center align-middle text-nowrap col-status">
    <span class="badge badge-<?= $badgeClass ?> badge-status"><?= htmlspecialchars($badgeText) ?></span>
  </td>
  <td class="text-center align-middle text-nowrap col-actions">
    <!-- Manage only (no archive/restore) -->
    <button type="button"
            class="btn btn-sm btn-primary btn-manage btn-wide"
            data-toggle="modal"
            data-target="#manageModal"
            data-id="<?= (int)$r['researchID'] ?>"
            data-title="<?= htmlspecialchars($r['researchTitle'],ENT_QUOTES) ?>"
            data-authors="<?= htmlspecialchars($r['authors'] ?? '',ENT_QUOTES) ?>"
            data-program="<?= (int)$r['programID'] ?>"
            data-year="<?= (int)$r['researchYear'] ?>"
            data-month="<?= (int)($r['researchMonth'] ?? 1) ?>"
            data-adviser="<?= htmlspecialchars($r['adviserName'],ENT_QUOTES) ?>"
            data-status="<?= htmlspecialchars($r['researchStatus']) ?>"
            data-absurl="<?= htmlspecialchars($absUrl,ENT_QUOTES) ?>"
            data-manurl="<?= htmlspecialchars($manUrl,ENT_QUOTES) ?>"
            data-absrel="<?= htmlspecialchars($absRel,ENT_QUOTES) ?>"
            data-manrel="<?= htmlspecialchars($manRel,ENT_QUOTES) ?>"
            data-tags="<?= htmlspecialchars($tagIdsRaw,ENT_QUOTES) ?>">
      <i class="fas fa-sliders-h"></i><span class="btn-text"> Manage</span>
    </button>
  </td>
</tr>
<?php
  endforeach;
else:
?>
<tr><td colspan="8" class="text-center text-muted">No uploads found.</td></tr>
<?php
endif;
$rows_html = ob_get_clean();

ob_start();
if($totalPages>1):
  $qs = $_GET;
  $qs['rows'] = $rowsChoice; // keep rows in pager links
  $prev=max(1,$page-1); $next=min($totalPages,$page+1);
  $qs['page']=$prev; $prevUrl='?'.http_build_query($qs);
  $qs['page']=$next; $nextUrl='?'.http_build_query($qs);
?>
<nav class="mt-3">
  <ul class="pagination justify-content-end mb-0">
    <li class="page-item <?= $page<=1?'disabled':'' ?>">
      <a class="page-link" href="<?= $page<=1?'#':$prevUrl ?>" data-page="<?= $prev ?>">Prev</a>
    </li>
    <li class="page-item disabled">
      <span class="page-link">Page <?= $page ?> of <?= $totalPages ?></span>
    </li>
    <li class="page-item <?= $page>=$totalPages?'disabled':'' ?>">
      <a class="page-link" href="<?= $page >= $totalPages ? '#' : $nextUrl ?>" data-page="<?= $next ?>">Next</a>
    </li>
  </ul>
</nav>
<?php
endif;
$pager_html = ob_get_clean();

/* ---------- AJAX response (rows + pager as JSON) ---------- */
if (isset($_GET['ajax'])) {
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode([
    'rows'  => $rows_html,
    'pager' => $pager_html,
  ]);
  exit();
}

/* ---------- Build tab URLs (fallback if JS disabled) ---------- */
$activeUrl   = basename(__FILE__) . '?view=active&rows='   . urlencode((string)$rowsChoice) . '&q='   . urlencode($q);
$archivedUrl = basename(__FILE__) . '?view=archived&rows=' . urlencode((string)$rowsChoice) . '&q=' . urlencode($q);

/* ---------- Full page render ---------- */

// Tell header which page + css to load
$page_title = 'Coordinator | Manage Research';
$extra_css  = ['css/pages/coor-manage_research.css'];

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');

/* ✅ Payload for external JS */
$coorManagePayload = [
  'pageName' => basename(__FILE__),
  'view' => $view,
  'rowsChoice' => (int)$rowsChoice,
  'q' => (string)$q,
];
?>

<!-- ✅ ADDED: force table auto-resize like Upload Research page (no removals, just override) -->
<style>
  .table-stable { table-layout: auto !important; }
  .table-stable th, .table-stable td { width: auto !important; }
  .table-stable .col-title { white-space: normal; }
  .table-stable .col-authors { white-space: nowrap; }
</style>

<!-- SCROLL WRAPPER so only the main content scrolls -->
<div id="mainContentScroll">

<div class="container-fluid">
  <div class="mb-3 d-flex align-items-center justify-content-between">
    <div>
      <h1 class="h3 font-weight-bold text-dark m-0">
        <i class="fas fa-sliders-h mr-2 text-primary"></i>Manage Research
      </h1>
      <p class="text-muted mb-0">Edit records and view abstracts &amp; manuscripts.</p>
    </div>

    <!-- Active / Archived tabs (AJAX-enhanced) -->
    <ul class="nav nav-pills table-tabs" id="viewTabs">
      <li class="nav-item">
        <a class="nav-link <?= $view==='active'?'active':'' ?>" href="<?= htmlspecialchars($activeUrl) ?>" data-view="active">
          <i class="fas fa-list mr-1"></i> Active
        </a>
      </li>
      <li class="nav-item">
        <a class="nav-link <?= $view==='archived'?'active':'' ?>" href="<?= htmlspecialchars($archivedUrl) ?>" data-view="archived">
          <i class="fas fa-archive mr-1"></i> Archived
        </a>
      </li>
    </ul>
  </div>

  <?php
    if(!$coordDeptId){
      echo '<div class="alert alert-warning auto-dismiss">Your account is not assigned to a department. Please contact the Research Head.</div>';
    }
    show_flash();
  ?>

  <!-- Search (AJAX) -->
  <div class="card mb-3">
    <div class="card-body">
      <!-- ✅ UPDATED: removed the Search submit button (live search only) -->
      <form class="form-inline flex-wrap" method="GET" action="<?= htmlspecialchars(basename(__FILE__)) ?>" id="filterForm" style="gap:12px;">
        <div class="input-group mb-2" style="min-width:320px; flex:1 1 380px;">
          <input type="search" name="q" id="searchInput" value="<?= htmlspecialchars($q) ?>" class="form-control" placeholder="Search by title (e.g., web)">
          <!-- (Search button removed) -->
        </div>

        <input type="hidden" name="view" id="viewField" value="<?= htmlspecialchars($view) ?>">
        <input type="hidden" name="page" id="pageField" value="<?= (int)$page ?>">

        <button type="button" id="btnClear" class="btn btn-outline-secondary ml-auto mb-2" <?= ($q===''?'disabled':'') ?>>Clear</button>

        <!-- Manage Tags button -->
        <button type="button" id="btnManageTags" class="btn btn-outline-info mb-2 ml-2" data-toggle="modal" data-target="#manageTagsModal">
          <i class="fas fa-tags mr-1"></i> Manage Keywords
        </button>
      </form>
    </div>
  </div>

  <!-- Table -->
  <div class="card shadow mb-4">
    <div class="card-header py-3">
      <div class="d-flex justify-content-between align-items-center flex-wrap">
        <div class="mb-2 mb-sm-0">
          <h6 class="m-0 font-weight-bold text-dark">
            <i class="fas fa-database mr-2"></i><?= htmlspecialchars($deptName) ?> Research - <span id="listTitleKind"><?= $view==='active' ? 'Active' : 'Archived' ?></span>
          </h6>
          <div class="small text-muted">View, open, manage, or update abstracts and manuscripts.</div>
        </div>
        <!-- Rows control in header (50-100-150-All) -->
        <div class="form-inline">
          <label for="rowsSelectTop" class="mb-0 mr-2 font-weight-bold">Rows</label>
          <select class="form-control form-control-sm" id="rowsSelectTop">
            <option value="50"  <?= $rowsChoice===50 ? 'selected' : '' ?>>50</option>
            <option value="100" <?= $rowsChoice===100 ? 'selected' : '' ?>>100</option>
            <option value="150" <?= $rowsChoice===150 ? 'selected' : '' ?>>150</option>
            <option value="-1"  <?= $rowsChoice===-1 ? 'selected' : '' ?>>All</option>
          </select>
        </div>
      </div>
    </div>
    <div class="card-body">
      <div class="table-responsive">
        <table class="table table-bordered table-hover mb-0 table-stable">
          <thead class="thead-light">
            <tr>
              <th class="col-title">Title</th>
              <th class="col-authors">Authors</th>
              <th class="text-center col-year">Year</th>
              <th class="col-adviser">Adviser</th>
              <th class="text-center col-abs">Abstract</th>
              <th class="text-center col-man">Manuscript</th>
              <th class="text-center col-status">Status</th>
              <th class="text-center col-actions">Actions</th>
            </tr>
          </thead>
          <tbody id="researchTableBody">
            <?= $rows_html ?>
          </tbody>
        </table>
      </div>

      <div id="pager">
        <?= $pager_html ?>
      </div>
    </div>
  </div>
</div> <!-- /.container-fluid -->

</div> <!-- /#mainContentScroll (scrolls only the main content) -->

<!-- Manage Research Modal - Two-step wizard -->
<div class="modal fade" id="manageModal" tabindex="-1" aria-labelledby="manageLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <!-- Modal Header -->
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title font-weight-bold">
          <i class="fas fa-edit mr-2"></i>Manage Research Entry
        </h5>
        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <form method="POST" id="updateForm" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="update_research" value="1">
        <input type="hidden" name="research_id" id="m_research_id">
        <input type="hidden" name="current_abstract" id="m_current_abstract">
        <input type="hidden" name="current_manuscript" id="m_current_manuscript">

        <div class="modal-body">
          <!-- Progress Steps -->
          <div class="form-progress mb-4">
            <div class="d-flex justify-content-between position-relative">
              <div class="progress-bar bg-primary position-absolute" style="height: 3px; top: 14px; left: 40px; right: 40px; z-index: 1;"></div>
              <div class="progress-step active" data-step="1">
                <div class="step-circle bg-primary text-white">1</div>
                <div class="step-label small mt-1">Basic Info</div>
              </div>
              <div class="progress-step" data-step="2">
                <div class="step-circle">2</div>
                <div class="step-label small mt-1">Files</div>
              </div>
            </div>
          </div>

          <!-- Step 1: Basic Information -->
          <div class="form-step" id="step1">
            <h6 class="text-primary mb-3"><i class="fas fa-info-circle mr-2"></i>Research Information</h6>

            <div class="form-group">
              <label class="font-weight-bold text-dark">Research Title</label>
              <input type="text" class="form-control" name="title" id="m_title" required maxlength="255">
            </div>

            <div class="form-group">
              <label class="font-weight-bold text-dark">Author(s)</label>
              <textarea class="form-control" name="authors" id="m_authors" rows="2" required placeholder="e.g. Ana Santos, Isabel Cruz"></textarea>
              <small class="text-muted">Separate authors with commas.</small>
            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label class="font-weight-bold text-dark">Program</label>
                  <select class="custom-select" name="program_id" id="m_program_id" required <?= empty($deptPrograms) ? 'disabled' : '' ?>>
                    <?php if (empty($deptPrograms)): ?>
                      <option value="">No programs found for your department</option>
                    <?php else: ?>
                      <option value="">Select program…</option>
                      <?php foreach ($deptPrograms as $p): ?>
                        <option value="<?= (int)$p['programID'] ?>"><?= htmlspecialchars($p['programName']) ?></option>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </select>
                  <small class="text-muted">Choose between your department’s programs (e.g., BS in Computer Science, BS in Information Technology).</small>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label class="font-weight-bold text-dark">Month & Year</label>
                  <div class="d-flex">
                    <select class="form-control mr-2" style="max-width:150px;" name="month" id="m_month" required>
                      <option value="">Month</option>
                      <option value="01">January</option>
                      <option value="02">February</option>
                      <option value="03">March</option>
                      <option value="04">April</option>
                      <option value="05">May</option>
                      <option value="06">June</option>
                      <option value="07">July</option>
                      <option value="08">August</option>
                      <option value="09">September</option>
                      <option value="10">October</option>
                      <option value="11">November</option>
                      <option value="12">December</option>
                    </select>
                    <input type="text" class="form-control" name="year" id="m_year" inputmode="numeric" pattern="[0-9]{4}" min="2000" max="<?= date('Y') ?>" placeholder="<?= date('Y') ?>" required>
                  </div>
                </div>
              </div>
            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="form-group" style="position:relative; z-index:3;">
                  <label class="font-weight-bold text-dark">Publish Status</label>
                  <select class="custom-select" name="publish_status" id="m_status" required>
                    <option value="Unpublish">Unpublish</option>
                    <option value="Publish">Publish</option>
                  </select>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label class="font-weight-bold text-dark">Adviser</label>
                  <input type="text" class="form-control" name="adviser" id="m_adviser" required maxlength="255">
                </div>
              </div>
            </div>

            <!-- NEW: Keywords selection (per research) -->
            <div class="form-group">
              <label class="font-weight-bold text-dark">
                Keywords <span class="badge badge-light text-muted ml-1">Optional</span>
              </label>
              <?php if (!empty($all_tags)): ?>
                <div class="tag-selector mb-2" id="manageTagsSelector">
                  <?php foreach ($all_tags as $tg): ?>
                    <?php $tid = (int)$tg['researchTagID']; $tname = htmlspecialchars($tg['researchTagName']); ?>
                    <div class="form-check form-check-inline tag-item">
                      <input class="form-check-input tag-check-assign" type="checkbox"
                             name="tag_ids[]" id="mtag-<?= $tid ?>" value="<?= $tid ?>">
                      <label class="form-check-label" for="mtag-<?= $tid ?>">
                        <i class="fas fa-tag mr-1 small"></i><?= $tname ?>
                      </label>
                    </div>
                  <?php endforeach; ?>
                </div>
                <small class="text-muted d-block">These Keywords are shared across your department. You can manage the list under “Manage Tags”.</small>
              <?php else: ?>
                <div class="alert alert-light border py-2 mb-0">
                  <small class="text-muted">No Keywords defined yet for your department. Use the “Manage Keywords” button to add some.</small>
                </div>
              <?php endif; ?>
            </div> 

            <div class="text-right mt-4">
              <button type="button" class="btn btn-primary next-step" data-next="2">
                Next <i class="fas fa-arrow-right ml-1"></i>
              </button>
            </div>
          </div>

          <!-- Step 2: File Management -->
          <div class="form-step d-none" id="step2">
            <h6 class="text-primary mb-3"><i class="fas fa-file-upload mr-2"></i>File Management</h6>

            <div class="alert alert-info">
              <i class="fas fa-info-circle mr-2"></i>
              <span class="small">Abstract PDF is required (overall), Manuscript PDF is optional. When updating, you may leave these blank to keep current files.</span>
            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="card file-upload-card mb-4">
                  <div class="card-body text-center">
                    <div class="file-upload-icon text-primary">
                      <i class="fas fa-file-pdf fa-3x"></i>
                    </div>
                    <h6 class="card-title mt-3">Abstract PDF</h6>
                    <p class="card-text small text-muted">Required research abstract</p>

                    <div class="custom-file mt-3">
                      <input type="file" class="custom-file-input" id="m_abstractUpload" name="abstract_pdf" accept="application/pdf">
                      <label class="custom-file-label" for="m_abstractUpload">Choose abstract PDF</label>
                    </div>

                    <div class="file-preview mt-3 d-none" id="m_curAbsWrap">
                      <div class="preview-container">
                        <i class="fas fa-file-pdf text-danger mr-2"></i>
                        <span class="file-name small" id="currentAbstractName"></span>
                        <a href="#" target="_blank" id="m_curAbsLink" class="btn btn-sm btn-link text-primary ml-2">
                          <i class="fas fa-eye"></i> View
                        </a>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <div class="col-md-6">
                <div class="card file-upload-card mb-4">
                  <div class="card-body text-center">
                    <div class="file-upload-icon text-secondary">
                      <i class="fas fa-file-pdf fa-3x"></i>
                    </div>
                    <h6 class="card-title mt-3">Manuscript PDF</h6>
                    <p class="card-text small text-muted">Optional full manuscript</p>

                    <div class="custom-file mt-3">
                      <input type="file" class="custom-file-input" id="m_manuscriptUpload" name="manuscript_pdf" accept="application/pdf">
                      <label class="custom-file-label" for="m_manuscriptUpload">Choose manuscript PDF</label>
                    </div>

                    <div class="file-preview mt-3 d-none" id="m_curManWrap">
                      <div class="preview-container">
                        <i class="fas fa-file-pdf text-danger mr-2"></i>
                        <span class="file-name small" id="currentManuscriptName"></span>
                        <a href="#" target="_blank" id="m_curManLink" class="btn btn-sm btn-link text-primary ml-2">
                          <i class="fas fa-eye"></i> View
                        </a>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div class="d-flex justify-content-between mt-4">
              <button type="button" class="btn btn-outline-secondary prev-step" data-prev="1">
                <i class="fas fa-arrow-left mr-1"></i> Back
              </button>
              <button type="submit" class="btn btn-success">
                <i class="fas fa-save mr-1"></i> Save Changes
              </button>
            </div>
          </div>
        </div>
      </form>

      <!-- Modal footer: Close only -->
      <div class="modal-footer justify-content-end bg-light">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
      </div>

    </div>
  </div>
</div>

<!-- Manage Keywords Modal (Create + Rename only) -->
<div class="modal fade" id="manageTagsModal" tabindex="-1" aria-labelledby="manageTagsLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <!-- Modal Header -->
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title font-weight-bold">
          <i class="fas fa-tags mr-2"></i>Manage Research Keywords
        </h5>
        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <!-- Tab Navigation -->
      <div class="modal-tabs-container border-bottom">
        <ul class="nav nav-tabs nav-justified" id="tagsTab" role="tablist">
          <li class="nav-item">
            <a class="nav-link active" id="add-tab" data-toggle="tab" href="#tabAdd" role="tab" aria-controls="tabAdd" aria-selected="true">
              <i class="fas fa-plus-circle mr-2"></i>Create New Keyword
            </a>
          </li>
          <li class="nav-item">
            <a class="nav-link" id="rename-tab" data-toggle="tab" href="#tabRename" role="tab" aria-controls="tabRename" aria-selected="false">
              <i class="fas fa-i-cursor mr-2"></i>Rename Keyword
            </a>
          </li>
        </ul>
      </div>

      <div class="tab-content">
        <!-- Add Tab -->
        <div class="tab-pane fade show active p-4" id="tabAdd" role="tabpanel" aria-labelledby="add-tab">
          <div class="mb-4">
            <h6 class="font-weight-bold text-dark mb-3">
              <i class="fas fa-list-ul mr-2 text-primary"></i>Current Department Keywords
            </h6>

            <?php if (!empty($all_tags)): ?>
              <div class="tag-cloud">
                <?php foreach ($all_tags as $tg): ?>
                  <span class="tag-badge badge badge-info badge-pill px-3 py-2 m-1">
                    <i class="fas fa-tag mr-1 small"></i><?= htmlspecialchars($tg['researchTagName']) ?>
                  </span>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <div class="alert alert-light border text-center py-4">
                <i class="fas fa-inbox fa-2x text-muted mb-2"></i>
                <p class="text-muted mb-0">No Keywords created yet. Start by adding your first Keyword below.</p>
              </div>
            <?php endif; ?>
          </div>

          <hr class="my-4">

          <h6 class="font-weight-bold text-dark mb-3">
            <i class="fas fa-plus-circle mr-2 text-success"></i>Create New Keyword
          </h6>

            <form method="POST" action="" id="createTagForm">
              <?= csrf_field() ?>
              <input type="hidden" name="create_tag" value="1">

              <div class="form-group">
                <label class="font-weight-bold text-dark">Keyword</label>
                <div class="input-group">
                  <div class="input-group-prepend">
                    <span class="input-group-text bg-light"><i class="fas fa-tag text-primary"></i></span>
                  </div>
                  <input type="text" name="tag_name" class="form-control"
                        placeholder="Enter a descriptive tag name (e.g., Web-based, Arduino, Mobile App)"
                        required maxlength="100">
                </div>
                <small class="form-text text-muted mt-2">
                  <i class="fas fa-info-circle mr-1"></i>Keywords must be unique within your department.
                </small>
              </div>

              <div class="text-right mt-4">
                <button type="reset" class="btn btn-outline-secondary mr-2">
                  <i class="fas fa-undo mr-1"></i>Reset
                </button>
                <button type="submit" class="btn btn-success">
                  <i class="fas fa-plus-circle mr-1"></i>Add New Keyword
                </button>
              </div>
            </form>
        </div>

        <!-- Rename Tab -->
        <div class="tab-pane fade p-4" id="tabRename" role="tabpanel" aria-labelledby="rename-tab">
          <?php if (!empty($all_tags)): ?>
            <h6 class="font-weight-bold text-dark mb-3">
              <i class="fas fa-edit mr-2 text-primary"></i>Rename an Existing Keyword
            </h6>

            <form method="POST" action="" id="renameTagForm">
              <?= csrf_field() ?>
              <input type="hidden" name="update_tag" value="1">

              <div class="form-row">
                <div class="form-group col-md-6">
                  <label class="font-weight-bold">Choose Keywords</label>
                  <select name="tag_id" id="rename_tag_select" class="custom-select" required>
                    <option value="">Select a Keywords…</option>
                    <?php foreach ($all_tags as $tg): ?>
                      <option value="<?= (int)$tg['researchTagID'] ?>" data-name="<?= htmlspecialchars($tg['researchTagName'], ENT_QUOTES) ?>">
                        <?= htmlspecialchars($tg['researchTagName']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                  <small class="text-muted">Pick the Keywords you want to rename.</small>
                </div>

                <div class="form-group col-md-6">
                  <label class="font-weight-bold">New Keyword</label>
                  <div class="input-group">
                    <div class="input-group-prepend">
                      <span class="input-group-text bg-light"><i class="fas fa-i-cursor text-primary"></i></span>
                    </div>
                    <input type="text" name="tag_name" id="rename_tag_input" class="form-control" placeholder="Enter new Keywords name" required maxlength="100">
                  </div>
                  <small class="form-text text-muted">Must be unique within your department.</small>
                </div>
              </div>

              <div class="text-right">
                <button type="submit" class="btn btn-primary">
                  <i class="fas fa-save mr-1"></i>Save
                </button>
              </div>
            </form>
          <?php else: ?>
            <div class="text-center py-5">
              <i class="fas fa-tags fa-3x text-muted mb-3"></i>
              <h6 class="text-dark font-weight-bold">No Keywords Available</h6>
              <p class="text-muted">You haven't created any Keywords yet. Switch to the "Create New Keywords" tab to add your first Keywords, then you can rename it here.</p>
              <button type="button" class="btn btn-primary" onclick="switchToAddTab()">
                <i class="fas fa-plus-circle mr-1"></i>Create First Keywords
              </button>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Payload + external JS -->
<script>
  window.CoorManageResearch = <?= json_encode($coorManagePayload, JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= $base_url ?>js/pages/coor-manage_research.js"></script>
