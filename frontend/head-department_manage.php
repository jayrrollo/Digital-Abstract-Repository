<?php
// head-department_manage.php - Single table (Departments) with expandable Programs (master–detail)
// ✅ PRG applied to ALL POST actions (Add/Edit/Enable/Disable) to prevent re-run on refresh.
// ✅ JS moved to: /dtr/js/pages/head-department_manage.js
// NOTE: Requires columns:
//   tbl_departments.departmentStatus ENUM('Active','Inactive') DEFAULT 'Active'
//   tbl_programs.programStatus      ENUM('Active','Inactive') DEFAULT 'Active'

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/change_notifier.php';

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Research Head') {
  header("Location: login.php");
  exit();
}

/* ==============================
   UTIL
============================== */
function h($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }

function alert($type,$html){
  $cls = ['success'=>'success','warning'=>'warning','danger'=>'danger','info'=>'info'][$type] ?? 'secondary';
  return "<div class='alert alert-{$cls} alert-dismissible fade show' role='alert'>{$html}
            <button type='button' class='close' data-dismiss='alert'><span>&times;</span></button>
          </div>";
}

function columnExists(mysqli $c, string $t, string $col): bool {
  $t = $c->real_escape_string($t);
  $col = $c->real_escape_string($col);
  $r = $c->query("SHOW COLUMNS FROM `$t` LIKE '$col'");
  return ($r && $r->num_rows > 0);
}

function str_len_utf8(string $s): int {
  $s = trim($s);
  return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

const MAX_DEPT_NAME_LEN = 100;

/* ===== PRG flash helpers ===== */
function flash_set(string $type, string $message): void {
  $_SESSION['flash'] = ['type'=>$type, 'message'=>$message];
}
function flash_get(): ?array {
  if (!isset($_SESSION['flash'])) return null;
  $f = $_SESSION['flash'];
  unset($_SESSION['flash']);
  return is_array($f) ? $f : null;
}
function redirect_self(): void {
  header('Location: ' . basename(__FILE__));
  exit;
}

$hasDeptStatus = columnExists($conn, 'tbl_departments', 'departmentStatus');
$hasProgStatus = columnExists($conn, 'tbl_programs', 'programStatus');

/* =========================================================
   Confirm modal posts "action" → map to handlers
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
  csrf_verify();
  $a = trim((string)$_POST['action']);
  if ($a === 'disable_department') $_POST['disable_department'] = '1';
  if ($a === 'enable_department')  $_POST['enable_department']  = '1';
  if ($a === 'disable_program')    $_POST['disable_program']    = '1';
  if ($a === 'enable_program')     $_POST['enable_program']     = '1';
}

/* ==============================
   ALL POST HANDLERS (PRG)
============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  /* ADD DEPARTMENT */
  if (isset($_POST['add_department'])) {
    $deptName = trim($_POST['department_name'] ?? '');

    if ($deptName === '') { flash_set('danger','Department name cannot be empty.'); redirect_self(); }
    if (str_len_utf8($deptName) > MAX_DEPT_NAME_LEN) { flash_set('danger','Department name is too long. Max '.MAX_DEPT_NAME_LEN.' characters.'); redirect_self(); }

    $check = $conn->prepare("SELECT departmentID FROM tbl_departments WHERE LOWER(TRIM(departmentName))=LOWER(TRIM(?)) LIMIT 1");
    $check->bind_param("s", $deptName);
    $check->execute(); $check->store_result();

    if ($check->num_rows > 0) {
      $check->close();
      flash_set('danger','Department already exists.');
      redirect_self();
    }
    $check->close();

    $stmt = $hasDeptStatus
      ? $conn->prepare("INSERT INTO tbl_departments (departmentName, departmentStatus) VALUES (?, 'Active')")
      : $conn->prepare("INSERT INTO tbl_departments (departmentName) VALUES (?)");

    $stmt->bind_param("s", $deptName);
    if ($stmt->execute()) {
      $newDeptId = (int)$conn->insert_id;
      $stmt->close();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        record_change($conn, 'department', $newDeptId, 'CREATE', $userId, $newDeptId, "Added department: {$deptName}");
      }
      flash_set('success','Department added.'); redirect_self();
    }
    $err = $conn->error; $stmt->close();
    flash_set('danger','Error: '.$err); redirect_self();
  }

  /* ADD PROGRAM */
  if (isset($_POST['add_program'])) {
    $programName = trim($_POST['program_name'] ?? '');
    $dept_id     = (int)($_POST['program_department'] ?? ($_POST['program_department_hidden'] ?? 0));

    if ($programName === '' || $dept_id <= 0) { flash_set('danger','Program name and department are required.'); redirect_self(); }

    if ($hasDeptStatus) {
      $ds = '';
      $st = $conn->prepare("SELECT departmentStatus FROM tbl_departments WHERE departmentID=? LIMIT 1");
      $st->bind_param("i", $dept_id);
      $st->execute(); $st->bind_result($ds); $st->fetch(); $st->close();
      if ($ds === 'Inactive') { flash_set('warning','This department is disabled. Enable it first before adding programs.'); redirect_self(); }
    }

    $check = $conn->prepare("SELECT programID FROM tbl_programs WHERE departmentID=? AND LOWER(TRIM(programName))=LOWER(TRIM(?)) LIMIT 1");
    $check->bind_param("is", $dept_id, $programName);
    $check->execute(); $check->store_result();

    if ($check->num_rows > 0) { $check->close(); flash_set('danger','Program already exists in this department.'); redirect_self(); }
    $check->close();

    $stmt = $hasProgStatus
      ? $conn->prepare("INSERT INTO tbl_programs (departmentID, programName, programStatus) VALUES (?, ?, 'Active')")
      : $conn->prepare("INSERT INTO tbl_programs (departmentID, programName) VALUES (?, ?)");

    $stmt->bind_param("is", $dept_id, $programName);
    if ($stmt->execute()) {
      $newProgId = (int)$conn->insert_id;
      $stmt->close();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        record_change($conn, 'program', $newProgId, 'CREATE', $userId, $dept_id, "Added program: {$programName}");
      }
      flash_set('success','Program added.'); redirect_self();
    }
    $err = $conn->error; $stmt->close();
    flash_set('danger','Error: '.$err); redirect_self();
  }

  /* UPDATE DEPARTMENT */
  if (isset($_POST['update_department'])) {
    $dept_id   = (int)($_POST['edit_department_id'] ?? 0);
    $dept_name = trim($_POST['edit_department_name'] ?? '');

    if ($dept_id <= 0) { flash_set('danger','Invalid department data.'); redirect_self(); }
    if ($dept_name === '') { flash_set('danger','Department name cannot be empty.'); redirect_self(); }
    if (str_len_utf8($dept_name) > MAX_DEPT_NAME_LEN) { flash_set('danger','Department name is too long. Max '.MAX_DEPT_NAME_LEN.' characters.'); redirect_self(); }

    $chk = $conn->prepare("SELECT departmentID FROM tbl_departments WHERE LOWER(TRIM(departmentName))=LOWER(TRIM(?)) AND departmentID<>? LIMIT 1");
    $chk->bind_param("si", $dept_name, $dept_id);
    $chk->execute(); $chk->store_result();
    if ($chk->num_rows > 0) { $chk->close(); flash_set('danger','Another department with this name already exists.'); redirect_self(); }
    $chk->close();

    $upd = $conn->prepare("UPDATE tbl_departments SET departmentName=? WHERE departmentID=?");
    $upd->bind_param("si", $dept_name, $dept_id);
    if ($upd->execute()) {
      $upd->close();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        record_change($conn, 'department', $dept_id, 'UPDATE', $userId, $dept_id, "Renamed to: {$dept_name}");
      }
      flash_set('success','Department updated.'); redirect_self();
    }
    $err = $conn->error; $upd->close();
    flash_set('danger','Update failed: '.$err); redirect_self();
  }

  /* UPDATE PROGRAM (Rename only) */
  if (isset($_POST['update_program'])) {
    $prog_id   = (int)($_POST['edit_program_id'] ?? 0);
    $prog_name = trim($_POST['edit_program_name'] ?? '');

    if ($prog_id <= 0 || $prog_name === '') { flash_set('danger','Invalid program data.'); redirect_self(); }

    $prog_deptid = 0;
    if ($st = $conn->prepare("SELECT departmentID FROM tbl_programs WHERE programID=? LIMIT 1")) {
      $st->bind_param("i", $prog_id);
      $st->execute(); $st->bind_result($prog_deptid); $st->fetch(); $st->close();
    }
    if ($prog_deptid <= 0) { flash_set('danger','Program not found or missing department.'); redirect_self(); }

    $chk = $conn->prepare("SELECT programID FROM tbl_programs WHERE departmentID=? AND LOWER(TRIM(programName))=LOWER(TRIM(?)) AND programID<>? LIMIT 1");
    $chk->bind_param("isi", $prog_deptid, $prog_name, $prog_id);
    $chk->execute(); $chk->store_result();
    if ($chk->num_rows > 0) { $chk->close(); flash_set('danger','Another program with this name already exists in this department.'); redirect_self(); }
    $chk->close();

    $upd = $conn->prepare("UPDATE tbl_programs SET programName=? WHERE programID=?");
    $upd->bind_param("si", $prog_name, $prog_id);
    if ($upd->execute()) {
      $upd->close();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        record_change($conn, 'program', $prog_id, 'RENAME', $userId, $prog_deptid, "Renamed to: {$prog_name}");
      }
      flash_set('success','Program updated.'); redirect_self();
    }
    $err = $conn->error; $upd->close();
    flash_set('danger','Update failed: '.$err); redirect_self();
  }

  /* DISABLE DEPARTMENT */
  if (isset($_POST['disable_department'])) {
    if (!$hasDeptStatus || !$hasProgStatus) { flash_set('warning','Missing status columns. Please add departmentStatus/programStatus in the database first.'); redirect_self(); }
    $dept_id = (int)($_POST['dept_id'] ?? 0);
    if ($dept_id <= 0) { flash_set('danger','Invalid department.'); redirect_self(); }

    $conn->begin_transaction();
    try {
      $st = $conn->prepare("UPDATE tbl_departments SET departmentStatus='Inactive' WHERE departmentID=?");
      $st->bind_param("i", $dept_id); $st->execute(); $st->close();

      $st2 = $conn->prepare("UPDATE tbl_programs SET programStatus='Inactive' WHERE departmentID=?");
      $st2->bind_param("i", $dept_id); $st2->execute(); $st2->close();

      $conn->commit();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        record_change($conn, 'department', $dept_id, 'DISABLE', $userId, $dept_id, 'Department and all programs disabled');
      }
      flash_set('success','Department disabled (and its programs were also disabled).');
      redirect_self();
    } catch (Throwable $e) {
      $conn->rollback();
      flash_set('danger','Disable failed: '.$e->getMessage());
      redirect_self();
    }
  }

  /* ENABLE DEPARTMENT */
  if (isset($_POST['enable_department'])) {
    if (!$hasDeptStatus) { flash_set('warning','Missing departmentStatus column. Please add it in the database first.'); redirect_self(); }
    $dept_id = (int)($_POST['dept_id'] ?? 0);
    if ($dept_id <= 0) { flash_set('danger','Invalid department.'); redirect_self(); }

    $st = $conn->prepare("UPDATE tbl_departments SET departmentStatus='Active' WHERE departmentID=?");
    $st->bind_param("i", $dept_id);
    if ($st->execute()) {
      $st->close();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        record_change($conn, 'department', $dept_id, 'ENABLE', $userId, $dept_id, 'Department enabled');
      }
      flash_set('success','Department enabled.'); redirect_self();
    }
    $err = $conn->error; $st->close();
    flash_set('danger','Enable failed: '.$err); redirect_self();
  }

  /* DISABLE PROGRAM */
  if (isset($_POST['disable_program'])) {
    if (!$hasProgStatus) { flash_set('warning','Missing programStatus column. Please add it in the database first.'); redirect_self(); }
    $pid = (int)($_POST['program_id'] ?? 0);
    if ($pid <= 0) { flash_set('danger','Invalid program.'); redirect_self(); }

    $st = $conn->prepare("UPDATE tbl_programs SET programStatus='Inactive' WHERE programID=?");
    $st->bind_param("i", $pid);
    if ($st->execute()) {
      $st->close();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        $deptId = 0;
        if ($st2 = $conn->prepare("SELECT departmentID FROM tbl_programs WHERE programID=? LIMIT 1")) {
          $st2->bind_param("i", $pid); $st2->execute(); $st2->bind_result($deptId); $st2->fetch(); $st2->close();
        }
        record_change($conn, 'program', $pid, 'DISABLE', $userId, $deptId, 'Program disabled');
      }
      flash_set('success','Program disabled.'); redirect_self();
    }
    $err = $conn->error; $st->close();
    flash_set('danger','Disable failed: '.$err); redirect_self();
  }

  /* ENABLE PROGRAM */
  if (isset($_POST['enable_program'])) {
    if (!$hasProgStatus || !$hasDeptStatus) { flash_set('warning','Missing status columns. Please add departmentStatus/programStatus in the database first.'); redirect_self(); }

    $pid = (int)($_POST['program_id'] ?? 0);
    if ($pid <= 0) { flash_set('danger','Invalid program.'); redirect_self(); }

    $deptStatus = '';
    $st0 = $conn->prepare("
      SELECT d.departmentStatus
      FROM tbl_programs p
      JOIN tbl_departments d ON d.departmentID = p.departmentID
      WHERE p.programID=? LIMIT 1
    ");
    $st0->bind_param("i", $pid);
    $st0->execute(); $st0->bind_result($deptStatus); $st0->fetch(); $st0->close();

    if ($deptStatus === 'Inactive') { flash_set('warning','Cannot enable this program because its department is disabled. Enable the department first.'); redirect_self(); }

    $st = $conn->prepare("UPDATE tbl_programs SET programStatus='Active' WHERE programID=?");
    $st->bind_param("i", $pid);
    if ($st->execute()) {
      $st->close();
      $userId = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0);
      if (function_exists('record_change')) {
        $deptId = 0;
        if ($st2 = $conn->prepare("SELECT departmentID FROM tbl_programs WHERE programID=? LIMIT 1")) {
          $st2->bind_param("i", $pid); $st2->execute(); $st2->bind_result($deptId); $st2->fetch(); $st2->close();
        }
        record_change($conn, 'program', $pid, 'ENABLE', $userId, $deptId, 'Program enabled');
      }
      flash_set('success','Program enabled.'); redirect_self();
    }
    $err = $conn->error; $st->close();
    flash_set('danger','Enable failed: '.$err); redirect_self();
  }

  redirect_self();
}

/* ==============================
   FETCH LISTS
============================== */
$departments_arr = [];
$programs_arr    = [];

$pageDept = max(1, (int)($_GET['dept_page'] ?? 1));
$perPageDept = max(1, (int)($_GET['show'] ?? 5));
$offsetDept = ($pageDept - 1) * $perPageDept;

$countDeptSql = $hasDeptStatus
  ? "SELECT COUNT(*) AS total FROM tbl_departments"
  : "SELECT COUNT(*) AS total FROM tbl_departments";
$countDeptRes = $conn->query($countDeptSql);
$totalDepts = ($countDeptRes && $r = $countDeptRes->fetch_assoc()) ? (int)$r['total'] : 0;
$totalPagesDept = max(1, (int)ceil($totalDepts / $perPageDept));

$sqlDepartments = $hasDeptStatus
  ? "SELECT departmentID AS id, departmentName AS department_name, departmentStatus AS status
     FROM tbl_departments
     ORDER BY departmentName ASC
     LIMIT $perPageDept OFFSET $offsetDept"
  : "SELECT departmentID AS id, departmentName AS department_name, 'Active' AS status
     FROM tbl_departments
     ORDER BY departmentName ASC
     LIMIT $perPageDept OFFSET $offsetDept";

if ($res = $conn->query($sqlDepartments)) {
  while ($row = $res->fetch_assoc()) $departments_arr[] = $row;
  $res->close();
}

$sqlPrograms = ($hasProgStatus && $hasDeptStatus) ? "
  SELECT p.programID AS id, p.programName AS program_name, p.programStatus AS status,
         d.departmentID AS dept_id, d.departmentName AS department_name, d.departmentStatus AS dept_status
  FROM tbl_programs p
  LEFT JOIN tbl_departments d ON d.departmentID = p.departmentID
  ORDER BY d.departmentName ASC, p.programName ASC
" : "
  SELECT p.programID AS id, p.programName AS program_name, 'Active' AS status,
         d.departmentID AS dept_id, d.departmentName AS department_name, 'Active' AS dept_status
  FROM tbl_programs p
  LEFT JOIN tbl_departments d ON d.departmentID = p.departmentID
  ORDER BY d.departmentName ASC, p.programName ASC
";

if ($res = $conn->query($sqlPrograms)) {
  while ($row = $res->fetch_assoc()) $programs_arr[] = $row;
  $res->close();
}

/* Group programs by department for quick render */
$progsByDept = [];
foreach ($programs_arr as $p) {
  $progsByDept[(int)$p['dept_id']][] = $p;
}
$totalPrograms = count($programs_arr);

/* Per-page CSS */
$extra_css[] = 'css/pages/head-department_manage.css';

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');

$flash = flash_get();
?>

<div id="mainContentScroll">
  <div class="container-fluid px-4">
    <div class="d-flex flex-column flex-md-row align-items-center justify-content-between mb-3">
      <div class="mb-2 mb-md-0">
        <h1 class="h3 font-weight-bold text-dark">
          <i class="fas fa-sitemap mr-2 text-primary"></i>School Research Management
        </h1>
        <small class="text-muted mb-0">Manage departments and programs (click a department to show its programs)</small>
      </div>
      <div>
        <button class="btn btn-primary" data-toggle="modal" data-target="#addDepartmentModal">
          <i class="fas fa-plus mr-1"></i> Add Department
        </button>
      </div>
    </div>

    <?php if ($flash && !empty($flash['message'])): ?>
      <?= alert($flash['type'] ?? 'info', h($flash['message'])) ?>
    <?php endif; ?>

    <div class="card shadow">
      <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
        <div>
          <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-building mr-2"></i>Departments</h6>
          <small class="text-muted">Total: <?= count($departments_arr) ?> dept(s), <?= $totalPrograms ?> program(s)</small>
        </div>
        <div class="tools d-flex align-items-center">
          <span class="mr-2 text-muted small">Show</span>
          <select class="custom-select custom-select-sm" id="deptPageSize">
            <option value="5" <?= $perPageDept == 5 ? 'selected' : '' ?>>5</option>
            <option value="10" <?= $perPageDept == 10 ? 'selected' : '' ?>>10</option>
            <option value="25" <?= $perPageDept == 25 ? 'selected' : '' ?>>25</option>
            <option value="999999" <?= $perPageDept == 999999 ? 'selected' : '' ?>>All</option>
          </select>
        </div>
      </div>

      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-sm table-bordered table-hover table-compact mb-0" id="deptTable">
            <thead class="thead-light">
              <tr>
                <th style="width:48px;"></th>
                <th>#</th>
                <th>Department Name</th>
                <th style="width:120px;" class="text-center">Programs</th>
                <th class="actions-col text-center">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($departments_arr): $i=1; foreach ($departments_arr as $dept):
                $deptId   = (int)$dept['id'];
                $progList = $progsByDept[$deptId] ?? [];
                $pcount   = count($progList);
                $collapseId = 'deptDetails'.$deptId;
                $deptStatus = ($dept['status'] ?? 'Active');
                $deptInactive = ($deptStatus === 'Inactive');
              ?>
                <!-- Master row -->
                <tr class="dept-row" data-dept-id="<?= $deptId ?>">
                  <td class="text-center">
                    <button class="btn btn-outline-primary btn-sm btn-toggle" type="button"
                            data-toggle="collapse" data-target="#<?= $collapseId ?>"
                            aria-expanded="false" aria-controls="<?= $collapseId ?>"
                            title="Show programs">
                      <i class="fas fa-chevron-down"></i>
                    </button>
                  </td>
                  <td><?= $i++ ?></td>
                  <td class="font-weight-bold">
                    <?= h($dept['department_name']) ?>
                    <?php if ($deptInactive): ?>
                      <span class="badge badge-secondary ml-2">Inactive</span>
                    <?php endif; ?>
                  </td>
                  <td class="text-center">
                    <span class="badge badge-soft"><?= $pcount ?></span>
                  </td>
                  <td class="text-center">
                    <div class="dropdown">
                      <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-toggle="dropdown">
                        Manage
                      </button>
                      <div class="dropdown-menu dropdown-menu-right">
                        <a class="dropdown-item"
                           href="#"
                           data-toggle="modal"
                           data-target="#editDepartmentModal"
                           data-dept-id="<?= $deptId ?>"
                           data-dept-name="<?= h($dept['department_name']) ?>">
                          <i class="fas fa-edit mr-2"></i>Edit Department…
                        </a>

                        <?php if (!$deptInactive): ?>
                          <a class="dropdown-item"
                             href="#"
                             data-toggle="modal"
                             data-target="#addProgramModal"
                             data-dept-id="<?= $deptId ?>"
                             data-dept-name="<?= h($dept['department_name']) ?>">
                            <i class="fas fa-plus mr-2"></i>Add Program…
                          </a>
                        <?php else: ?>
                          <a class="dropdown-item disabled text-muted" href="#" onclick="return false;" title="Enable the department first">
                            <i class="fas fa-plus mr-2"></i>Add Program…
                          </a>
                        <?php endif; ?>

                        <div class="dropdown-divider"></div>

                        <?php if ($deptStatus === 'Active'): ?>
                          <button type="button"
                                  class="dropdown-item text-warning js-confirm-action"
                                  data-action="disable_department"
                                  data-kind="dept"
                                  data-id="<?= $deptId ?>"
                                  data-name="<?= h($dept['department_name']) ?>">
                            <i class="fas fa-ban mr-2"></i>Disable Department
                          </button>
                        <?php else: ?>
                          <button type="button"
                                  class="dropdown-item text-success js-confirm-action"
                                  data-action="enable_department"
                                  data-kind="dept"
                                  data-id="<?= $deptId ?>"
                                  data-name="<?= h($dept['department_name']) ?>">
                            <i class="fas fa-check mr-2"></i>Enable Department
                          </button>
                        <?php endif; ?>

                      </div>
                    </div>
                  </td>
                </tr>

                <!-- Detail row -->
                <tr class="details-row">
                  <td colspan="5" class="p-0">
                    <div id="<?= $collapseId ?>" class="collapse" data-parent="#deptTable">
                      <div class="p-3 collapse-inner">
                        <div class="mb-2 d-flex align-items-center justify-content-between">
                          <h6 class="m-0">
                            <i class="fas fa-certificate mr-2 text-success"></i>
                            Programs in <span class="font-weight-bold"><?= h($dept['department_name']) ?></span>
                          </h6>
                          <?php if ($deptInactive): ?>
                            <span class="badge badge-secondary">Department is Inactive</span>
                          <?php endif; ?>
                        </div>

                        <?php if ($pcount): ?>
                          <div class="table-responsive">
                            <table class="table table-sm inner-table table-bordered mb-0">
                              <thead class="thead-light">
                                <tr>
                                  <th style="width:60px;">#</th>
                                  <th>Program Name</th>
                                  <th style="width:160px;" class="text-center">Actions</th>
                                </tr>
                              </thead>
                              <tbody>
                                <?php $j=1; foreach ($progList as $p):
                                  $progStatus = ($p['status'] ?? 'Active');
                                  $progInactive = ($progStatus === 'Inactive');
                                  $deptStatusForProg = ($p['dept_status'] ?? $deptStatus);
                                  $deptInactiveForProg = ($deptStatusForProg === 'Inactive');
                                  $progId = (int)$p['id'];
                                ?>
                                  <tr>
                                    <td><?= $j++ ?></td>
                                    <td>
                                      <?= h($p['program_name']) ?>
                                      <?php if ($progInactive): ?>
                                        <span class="badge badge-secondary ml-2">Inactive</span>
                                      <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                      <div class="d-inline-flex align-items-center">
                                        <button type="button"
                                                class="btn btn-sm btn-outline-secondary mr-1"
                                                data-toggle="modal"
                                                data-target="#editProgramModal"
                                                data-prog-id="<?= $progId ?>"
                                                data-prog-name="<?= h($p['program_name']) ?>"
                                                data-prog-dept-id="<?= $deptId ?>"
                                                data-prog-dept-name="<?= h($dept['department_name']) ?>">
                                          <i class="fas fa-edit"></i>
                                        </button>

                                        <?php if (!$progInactive): ?>
                                          <button type="button"
                                                  class="btn btn-sm btn-outline-warning js-confirm-action"
                                                  data-action="disable_program"
                                                  data-kind="program"
                                                  data-id="<?= $progId ?>"
                                                  data-name="<?= h($p['program_name']) ?>"
                                                  data-dept-name="<?= h($dept['department_name']) ?>">
                                            <i class="fas fa-ban"></i>
                                          </button>
                                        <?php else: ?>
                                          <?php if ($deptInactiveForProg): ?>
                                            <button type="button" class="btn btn-sm btn-outline-success" title="Enable the department first" disabled>
                                              <i class="fas fa-check"></i>
                                            </button>
                                          <?php else: ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-success js-confirm-action"
                                                    data-action="enable_program"
                                                    data-kind="program"
                                                    data-id="<?= $progId ?>"
                                                    data-name="<?= h($p['program_name']) ?>"
                                                    data-dept-name="<?= h($dept['department_name']) ?>">
                                              <i class="fas fa-check"></i>
                                            </button>
                                          <?php endif; ?>
                                        <?php endif; ?>
                                      </div>
                                    </td>

                                  </tr>
                                <?php endforeach; ?>
                              </tbody>
                            </table>
                          </div>
                        <?php else: ?>
                          <div class="text-muted">No programs yet for this department.</div>
                        <?php endif; ?>
                      </div>
                    </div>
                  </td>
                </tr>
              <?php endforeach; else: ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No departments found</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
<?php if ($totalPagesDept > 1): ?>
<div class="d-flex justify-content-between align-items-center mt-3 px-2 pb-2">
  <small class="text-muted"><?= $totalDepts ?> department(s)</small>
  <nav>
    <ul class="pagination pagination-sm mb-0">
      <li class="page-item <?= $pageDept <= 1 ? 'disabled' : '' ?>">
        <a class="page-link" href="?dept_page=<?= $pageDept - 1 ?>&show=<?= $perPageDept ?>">Prev</a>
      </li>
      <?php for ($p = 1; $p <= $totalPagesDept; $p++): ?>
        <li class="page-item <?= $p === $pageDept ? 'active' : '' ?>">
          <a class="page-link" href="?dept_page=<?= $p ?>&show=<?= $perPageDept ?>"><?= $p ?></a>
        </li>
      <?php endfor; ?>
      <li class="page-item <?= $pageDept >= $totalPagesDept ? 'disabled' : '' ?>">
        <a class="page-link" href="?dept_page=<?= $pageDept + 1 ?>&show=<?= $perPageDept ?>">Next</a>
      </li>
    </ul>
  </nav>
</div>
<?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Add Department Modal -->
    <div class="modal fade" id="addDepartmentModal" tabindex="-1" role="dialog" aria-labelledby="addDepartmentLabel" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
          <div class="modal-header bg-primary text-white">
            <h5 class="modal-title" id="addDepartmentLabel"><i class="fas fa-building mr-2"></i>Add New Department</h5>
            <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <form method="POST">
            <?= csrf_field() ?>
            <div class="modal-body">
              <div class="form-group mb-0">
                <label for="department_name" class="font-weight-bold">Department Name</label>
                <textarea class="form-control"
                          id="department_name"
                          name="department_name"
                          maxlength="<?= (int)MAX_DEPT_NAME_LEN ?>"
                          rows="3"
                          style="min-height: 44px; max-height: 180px; overflow-y: auto; resize: vertical; word-break: break-word; white-space: pre-wrap;"
                          placeholder="e.g., School of Computer Studies"
                          required></textarea>
                <small class="form-text text-muted">Max <?= (int)MAX_DEPT_NAME_LEN ?> characters.</small>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
              <button type="submit" name="add_department" class="btn btn-primary"><i class="fas fa-save mr-2"></i>Save Department</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Add Program Modal -->
    <div class="modal fade" id="addProgramModal" tabindex="-1" role="dialog" aria-labelledby="addProgramLabel" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
          <div class="modal-header bg-success text-white">
            <h5 class="modal-title" id="addProgramLabel"><i class="fas fa-certificate mr-2"></i>Add New Program</h5>
            <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <form method="POST" id="addProgramForm">
            <?= csrf_field() ?>
            <div class="modal-body">
              <div class="form-group">
                <label for="program_name" class="font-weight-bold">Program Name</label>
                <input type="text" class="form-control" id="program_name" name="program_name" placeholder="e.g., BS Computer Science" required>
              </div>
              <div class="form-group mb-0">
                <label for="program_department" class="font-weight-bold">Department</label>
                <select class="form-control" id="program_department" name="program_department" required>
                  <option value="">Select Department</option>
                  <?php foreach ($departments_arr as $d): ?>
                    <option value="<?= (int)$d['id'] ?>"><?= h($d['department_name']) ?></option>
                  <?php endforeach; ?>
                </select>
                <input type="hidden" id="program_department_hidden" name="program_department_hidden">
                <small class="form-text text-muted" id="program_dept_hint"></small>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
              <button type="submit" name="add_program" class="btn btn-success"><i class="fas fa-save mr-2"></i>Save Program</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Edit Department Modal -->
    <div class="modal fade" id="editDepartmentModal" tabindex="-1" role="dialog" aria-labelledby="editDepartmentLabel" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="POST" class="modal-content">
          <?= csrf_field() ?>
          <div class="modal-header bg-info text-white">
            <h5 class="modal-title" id="editDepartmentLabel"><i class="fas fa-edit mr-2"></i>Edit Department</h5>
            <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <div class="modal-body">
            <input type="hidden" name="edit_department_id" id="edit_department_id">
            <div class="form-group mb-0">
              <label for="edit_department_name" class="font-weight-bold">Department Name</label>
              <textarea class="form-control"
                        id="edit_department_name"
                        name="edit_department_name"
                        maxlength="<?= (int)MAX_DEPT_NAME_LEN ?>"
                        rows="3"
                        style="min-height: 44px; max-height: 180px; overflow-y: auto; resize: vertical; word-break: break-word; white-space: pre-wrap;"
                        required></textarea>
              <small class="form-text text-muted">Max <?= (int)MAX_DEPT_NAME_LEN ?> characters.</small>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
            <button type="submit" name="update_department" class="btn btn-info"><i class="fas fa-save mr-2"></i>Save Changes</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Edit Program Modal -->
    <div class="modal fade" id="editProgramModal" tabindex="-1" role="dialog" aria-labelledby="editProgramLabel" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="POST" class="modal-content" id="editProgramForm">
          <?= csrf_field() ?>
          <div class="modal-header bg-info text-white">
            <h5 class="modal-title" id="editProgramLabel"><i class="fas fa-edit mr-2"></i>Edit Program</h5>
            <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <div class="modal-body">
            <input type="hidden" name="edit_program_id" id="edit_program_id">
            <div class="form-group">
              <label for="edit_program_name" class="font-weight-bold">Program Name</label>
              <input type="text" class="form-control" id="edit_program_name" name="edit_program_name" required>
            </div>
            <div class="form-group mb-0">
              <label class="font-weight-bold">Department</label>
              <input type="text" class="form-control" id="edit_program_department_name" readonly>
              <input type="hidden" id="edit_program_department" name="edit_program_department">
              <small class="form-text text-muted">Department cannot be changed here.</small>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
            <button type="submit" name="update_program" class="btn btn-info"><i class="fas fa-save mr-2"></i>Save Changes</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Confirm Action Modal -->
    <div class="modal fade" id="confirmActionModal" tabindex="-1" role="dialog" aria-labelledby="confirmActionLabel" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="POST" class="modal-content" id="confirmActionForm">
          <?= csrf_field() ?>
          <div class="modal-header" id="confirmActionHeader">
            <h5 class="modal-title" id="confirmActionLabel">
              <i class="fas fa-exclamation-triangle mr-2"></i><span id="confirmActionTitle">Confirm</span>
            </h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
              <span aria-hidden="true">&times;</span>
            </button>
          </div>

          <div class="modal-body">
            <div id="confirmActionBody" class="mb-0"></div>
            <input type="hidden" name="action" id="confirmActionInput" value="">
            <input type="hidden" name="dept_id" id="confirmDeptId" value="">
            <input type="hidden" name="program_id" id="confirmProgramId" value="">
          </div>

          <div class="modal-footer bg-light">
            <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
            <button type="submit" class="btn" id="confirmActionSubmit">Confirm</button>
          </div>
        </form>
      </div>
    </div>

  </div><!-- /.container-fluid -->
</div><!-- /#mainContentScroll -->

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Page JS (external) -->
<script src="<?= $base_url ?>js/pages/head-department_manage.js"></script>
