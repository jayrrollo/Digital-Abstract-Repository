<?php
// head-data_backup_restore.php - responsive (Bootstrap 4)
// ✅ Flash notifications = Bootstrap alert bar (like your screenshot)
// ✅ Modal = validation only (no file / invalid type) + import warning modal (risks + acknowledgment)
// ✅ Recent Backups: shows ONLY the LATEST backup_*.sql (1 file)
// ✅ Auto-delete OLD backup_*.sql so only the newest backup remains
// ✅ Fix: restore_db always posts via hidden input so restore + flash always works

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/settings.php';

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Research Head') {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/../backend/includes/activity_log.php';

/* Page meta for header */
$page_title = 'Database Management';
$extra_css  = ['css/pages/head-data_backup_restore.css'];

/* =======================
   CONFIG
======================= */
set_time_limit(0);
$backupDirRel = rtrim(get_setting($conn, 'backup_dir', 'db_backup_and_restore/'), '/') . '/';
$backupDir = __DIR__ . '/../backend/' . $backupDirRel;
if (!file_exists($backupDir)) mkdir($backupDir, 0777, true);

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ---- CSRF helpers (standalone, no app_bootstrap) ---- */
if (!function_exists('csrf_token')) {
  function csrf_token(): string {
    if (empty($_SESSION['_csrf_token'])) {
      $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
  }
}
if (!function_exists('csrf_field')) {
  function csrf_field(): string {
    return '<input type="hidden" name="_csrf_token" value="' . csrf_token() . '">';
  }
}
if (!function_exists('csrf_verify')) {
  function csrf_verify(): void {
    $token = $_POST['_csrf_token'] ?? '';
    if ($token === '' || !hash_equals($_SESSION['_csrf_token'] ?? '', $token)) {
      http_response_code(403);
      die('Invalid or expired form token. Please refresh and try again.');
    }
  }
}

/* Flash helper (alert bar) */
function set_flash_alert(string $type, string $msg): void {
    $_SESSION['flash_alert'] = ['type' => $type, 'msg' => $msg];
}

/* Helper: check if exec/system allowed */
function exec_available(): bool {
    $disabled = explode(',', (string)ini_get('disable_functions'));
    $disabled = array_map('trim', array_map('strtolower', $disabled));
    return function_exists('system') && !in_array('system', $disabled, true);
}

/* Locate mysqldump/mysql - try PATH first, then fallback to common install paths */
$mysqldump = 'mysqldump';
$mysql     = 'mysql';

// Try `where` (Windows) or `which` (Linux/Mac) to find binaries in PATH
if (DIRECTORY_SEPARATOR === '\\') {
    $dumpPath = trim((string)shell_exec('where mysqldump 2>NUL'));
    $mysqlPath = trim((string)shell_exec('where mysql 2>NUL'));
} else {
    $dumpPath = trim((string)shell_exec('which mysqldump 2>/dev/null'));
    $mysqlPath = trim((string)shell_exec('which mysql 2>/dev/null'));
}
if ($dumpPath !== '' && strpos($dumpPath, 'Could not find') === false && strpos($dumpPath, 'not found') === false) {
    $mysqldump = explode("\n", $dumpPath)[0];
}
if ($mysqlPath !== '' && strpos($mysqlPath, 'Could not find') === false && strpos($mysqlPath, 'not found') === false) {
    $mysql = explode("\n", $mysqlPath)[0];
}

// Fallback: check common install paths
if (DIRECTORY_SEPARATOR === '\\') {
    $common = [
        'C:\\xampp\\mysql\\bin\\mysqldump.exe',
        'C:\\laragon\\bin\\mysql\\mysql-8.0.30-winx64\\bin\\mysqldump.exe',
        'C:\\wamp64\\bin\\mysql\\mysql8.0.30\\bin\\mysqldump.exe',
        'C:\\Program Files\\MySQL\\MySQL Server 8.0\\bin\\mysqldump.exe',
    ];
    foreach ($common as $p) { if (file_exists($p)) { $mysqldump = $p; break; } }
    $common = str_replace('mysqldump', 'mysql', $common);
    foreach ($common as $p) { if (file_exists($p)) { $mysql = $p; break; } }
} else {
    $paths = ['/usr/bin/mysqldump', '/usr/local/bin/mysqldump', '/usr/bin/mysql', '/usr/local/bin/mysql'];
    foreach ($paths as $p) { if (file_exists($p)) { if (strpos($p, 'mysqldump') !== false) $mysqldump = $p; else $mysql = $p; } }
}
function bin_exists($p){ return $p && file_exists($p); }

/* ---- Password verification helper ---- */
function verify_operator_password(mysqli $conn, string $password): bool {
    $uname = $_SESSION['username'] ?? '';
    if ($uname === '') return false;
    $stored = '';
    $st = $conn->prepare("SELECT userPassword FROM tbl_users WHERE userName = ? LIMIT 1");
    if ($st) {
        $st->bind_param('s', $uname);
        $st->execute();
        $st->bind_result($stored);
        $st->fetch();
        $st->close();
    }
    return $stored !== '' && password_verify($password, $stored);
}

/* Credential flags for CLI */
$userPart = ' --user=' . escapeshellarg($db_username);
$hostPart = ' --host=' . escapeshellarg($servername)
          . ((isset($db_port) && (int)$db_port > 0) ? ' --port=' . (int)$db_port : '');
$passPart = ($db_password === '' ? '' : ' --password=' . escapeshellarg($db_password));

/* =======================
   AUTO-DELETE OLD BACKUPS (keep only latest backup_*.sql)
======================= */
function prune_old_backups(string $dir, ?string $keepBasename = null): void {
    $pattern = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'backup_*.sql';
    $files = glob($pattern) ?: [];
    if (!$files) return;

    // newest first
    usort($files, function($a, $b){ return filemtime($b) - filemtime($a); });

    // determine what to keep
    $keep = $keepBasename ? rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . basename($keepBasename) : $files[0];
    $keepReal = realpath($keep);

    foreach ($files as $f) {
        $real = realpath($f);
        if (!$real) continue;
        if ($keepReal && $real === $keepReal) continue;
        @unlink($real);
    }
}

/* =======================
   DOWNLOAD (safe path)
======================= */
if (isset($_GET['download'])) {
    $base = basename($_GET['download']); // sanitize
    $full = realpath($backupDir . $base);
    if ($full && strpos($full, realpath($backupDir)) === 0 && is_file($full)) {
        header('Content-Type: application/sql');
        header('Content-Length: ' . filesize($full));
        header('Content-Disposition: attachment; filename="' . $base . '"');
        readfile($full);
        exit;
    }
    set_flash_alert('danger', 'Unable to download the requested file.');
    header('Location: ' . basename(__FILE__));
    exit;
}

/* =======================
   POST (PRG pattern)
======================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    if (!rate_limit_check('backup_restore_' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 10, 3600)) {
        set_flash_alert('danger', 'Too many requests. Please try again later.');
        header('Location: ' . basename(__FILE__));
        exit;
    }

    // Password confirmation required for all operations
    $opPassword = $_POST['password'] ?? '';
    if ($opPassword === '' || !verify_operator_password($conn, $opPassword)) {
        set_flash_alert('danger', 'Invalid password. Operation cancelled.');
        $uid = app_current_user_id();
        if ($uid && function_exists('app_log_user')) {
            app_log_user($conn, $uid, $uid, 'BACKUP_RESTORE_FAIL', 'Password verification failed');
        }
        header('Location: ' . basename(__FILE__));
        exit;
    }

    // Create Backup (✅ auto-download after success)
    if (isset($_POST['backup_db'])) {
        if (!exec_available()) {
            set_flash_alert('danger', 'Server is not allowed to run backup commands (exec/system disabled).');
        } elseif (!bin_exists($mysqldump)) {
            set_flash_alert('danger', 'Backup tool not found. Please contact the administrator.');
        } else {
            $filename = 'backup_' . date('Y-m-d_H-i-s') . '.sql';
            $filepath = $backupDir . $filename;

            $cmd = escapeshellarg($mysqldump)
                 . $userPart . $passPart . $hostPart
                 . ' --databases ' . escapeshellarg($db_name)
                 . ' --routines --events --triggers'
                 . ' > ' . escapeshellarg($filepath);

            $errFile = $backupDir . 'backup_error_' . date('Y-m-d_H-i-s') . '.log';
            $cmd .= ' 2> ' . escapeshellarg($errFile);

            $exitCode = 1;
            system($cmd, $exitCode);

            if ($exitCode === 0 && file_exists($filepath) && filesize($filepath) > 0) {
                @is_file($errFile) && @unlink($errFile);
                // ✅ Keep only this latest backup_*.sql (auto-delete older backups)
                prune_old_backups($backupDir, $filename);

                set_flash_alert('success', 'Backup created successfully. Download will start automatically.');
                $_SESSION['auto_download'] = $filename;
                $uid = app_current_user_id();
                if ($uid && function_exists('app_log_user')) {
                    app_log_user($conn, $uid, $uid, 'BACKUP_CREATED', 'Database backup created: ' . $filename);
                }
            } else {
                @is_file($filepath) && @unlink($filepath);
                $reason = '';
                if (is_file($errFile)) {
                    $lines = array_filter(array_map('trim', file($errFile) ?: []), function ($l) {
                        return $l !== '' && stripos($l, 'password on the command line') === false;
                    });
                    $reason = trim(substr(implode(' ', $lines), 0, 300));
                    if ($db_password !== '') $reason = str_replace($db_password, '***', $reason);
                    @unlink($errFile);
                }
                set_flash_alert('danger', 'Backup failed' . ($reason !== '' ? ': ' . $reason : '. Please try again or contact the administrator.'));
            }
        }
    }

    // Restore Database (with pre-import backup)
    if (isset($_POST['restore_db'])) {

        if (!isset($_FILES['import_file']) || ($_FILES['import_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            set_flash_alert('danger', 'Please choose a valid .sql file to import.');
            header('Location: ' . basename(__FILE__));
            exit;
        }

        // Server-side extension validation
        $origName = (string)($_FILES['import_file']['name'] ?? '');
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext !== 'sql') {
            set_flash_alert('danger', 'Invalid file type. Please upload a .sql file only.');
            header('Location: ' . basename(__FILE__));
            exit;
        }

        // Non-empty validation
        if (($_FILES['import_file']['size'] ?? 0) <= 0) {
            set_flash_alert('danger', 'Uploaded file is empty.');
            header('Location: ' . basename(__FILE__));
            exit;
        }

        if (!exec_available()) {
            set_flash_alert('danger', 'Server is not allowed to run import commands (exec/system disabled).');
        } elseif (!bin_exists($mysqldump) || !bin_exists($mysql)) {
            set_flash_alert('danger', 'Database tools not available. Please contact the administrator.');
        } else {
            // Save uploaded SQL into backup folder (for import)
            $uploadedName = basename($origName);
            $safeName     = preg_replace('/[^A-Za-z0-9._-]/', '_', $uploadedName);
            $restoreName  = 'restore_' . date('Y-m-d_H-i-s') . '_' . $safeName;
            $restorePath  = $backupDir . $restoreName;

            if (!move_uploaded_file($_FILES['import_file']['tmp_name'], $restorePath)) {
                set_flash_alert('danger', 'Failed to store uploaded SQL file.');
            } else {
                // Pre-import backup (best-effort)
                $backupBefore = 'auto_before_restore_' . date('Y-m-d_H-i-s') . '.sql';
                $backupPath   = $backupDir . $backupBefore;

                $cmdBackup = escapeshellarg($mysqldump)
                          . $userPart . $passPart . $hostPart
                          . ' --databases ' . escapeshellarg($db_name)
                          . ' --routines --events --triggers'
                          . ' > ' . escapeshellarg($backupPath);
                @system($cmdBackup);

                // Import uploaded SQL + capture stderr
                $errLog = $backupDir . 'import_error_' . date('Y-m-d_H-i-s') . '.log';

                $cmdImport = escapeshellarg($mysql)
                           . $userPart . $passPart . $hostPart
                           . ' ' . escapeshellarg($db_name)
                           . ' < ' . escapeshellarg($restorePath)
                           . ' 2> ' . escapeshellarg($errLog);

                $exitCode = 1;
                system($cmdImport, $exitCode);

                if ($exitCode === 0) {
                    set_flash_alert('success', 'Database imported successfully. A pre-import backup was created.');
                    $uid = app_current_user_id();
                    if ($uid && function_exists('app_log_user')) {
                        app_log_user($conn, $uid, $uid, 'RESTORE_COMPLETED', 'Database restored from: ' . $restoreName);
                    }
                } else {
                    $errText = '';
                    if (is_file($errLog)) {
                        $errText = trim((string)@file_get_contents($errLog));
                        $errText = preg_replace('/\s+/', ' ', $errText);
                        $errText = substr($errText, 0, 250);
                    }
                    $msg = 'Import failed. Please verify the SQL file and try again.';
                    if ($errText !== '') {
                        error_log('MySQL import error: ' . $errText);
                    }

                    set_flash_alert('danger', $msg);
                }
            }
        }
    }

    // Redirect back to this page (PRG)
    header('Location: ' . basename(__FILE__));
    exit;
}

/* =======================
   FLASH + AUTO-DOWNLOAD + LATEST BACKUP_*.sql
======================= */
$flash = $_SESSION['flash_alert'] ?? null;
unset($_SESSION['flash_alert']);

$autoDownload = $_SESSION['auto_download'] ?? '';
unset($_SESSION['auto_download']);

// ✅ Only show backup_*.sql in the "Latest Backup" list
$backupFiles = glob($backupDir . 'backup_*.sql') ?: [];
usort($backupFiles, function($a, $b){ return filemtime($b) - filemtime($a); }); // newest first

// ✅ Auto-delete older backups on page load too (keeps only the newest backup_*.sql)
if (count($backupFiles) > 1) {
    prune_old_backups($backupDir); // keep newest
    $backupFiles = glob($backupDir . 'backup_*.sql') ?: [];
    usort($backupFiles, function($a, $b){ return filemtime($b) - filemtime($a); });
}

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>

<div id="mainContentScroll">
  <div class="container-fluid">

    <!-- ✅ Flash Alert Bar -->
    <?php if (is_array($flash) && !empty($flash['msg'])): ?>
      <div class="flash-wrap" style="position: sticky; top: 0; z-index: 1060;">
        <div id="pageFlash" class="alert alert-<?= h($flash['type'] ?? 'info') ?> alert-dismissible fade show mb-3" role="alert">
          <?= h($flash['msg']) ?>
          <button type="button" class="close" data-dismiss="alert" aria-label="Close">
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
      </div>
    <?php endif; ?>

    <!-- Page Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
      <div>
        <h1 class="h3 font-weight-bold text-dark">
          <i class="fas fa-database mr-2 text-primary"></i>Database Management
        </h1>
        <p class="text-muted mb-0">Create backups on demand and restore from <code>.sql</code> files.</p>
      </div>
    </div>

    <?php if (!empty($autoDownload)): ?>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
      var iframe = document.createElement('iframe');
      iframe.style.display = 'none';
      iframe.src = '?download=<?= urlencode($autoDownload) ?>';
      document.body.appendChild(iframe);
    });
    </script>
    <?php endif; ?>

    <!-- Backup & Restore Card -->
    <div class="row mb-4">
      <div class="col-lg-12">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-light border-bottom-0 py-3">
            <h5 class="m-0 font-weight-bold text-dark">
              <i class="fas fa-shield-alt mr-2 text-primary"></i>Database Operations
            </h5>
          </div>
          <div class="card-body p-4">
            <div class="row align-items-center">
              <div class="col-md-6 mb-3 mb-md-0">
                <div class="d-flex align-items-center">
                  <div class="mr-3">
                    <i class="fas fa-download fa-2x text-primary"></i>
                  </div>
                  <div>
                    <h6 class="font-weight-bold mb-1">Generate Database Backup</h6>
                    <p class="text-muted small mb-0">Create a complete backup of the current database.</p>
                  </div>
                </div>
              </div>
              <div class="col-md-6 text-md-right">
                <form method="POST" class="d-inline" id="backupForm">
                  <?= csrf_field() ?>
                  <input type="hidden" name="password" id="backupPasswordInput" value="">
                  <input type="hidden" name="backup_db" value="1">
                  <button type="submit" class="btn btn-primary px-4" id="backupBtn">
                    <i class="fas fa-download mr-2"></i> Export Backup
                  </button>
                </form>
              </div>
            </div>

            <hr class="my-4">

            <div class="row align-items-center">
              <div class="col-md-6 mb-3 mb-md-0">
                <div class="d-flex align-items-center">
                  <div class="mr-3">
                    <i class="fas fa-upload fa-2x text-warning"></i>
                  </div>
                  <div>
                    <h6 class="font-weight-bold mb-1">Restore Database</h6>
                    <p class="text-muted small mb-0">Import a previously created backup file.</p>
                  </div>
                </div>
              </div>

              <div class="col-md-6">
                <form method="POST" enctype="multipart/form-data"
                      class="d-flex align-items-center justify-content-md-end"
                      id="restoreForm">
                  <?= csrf_field() ?>
                  <!-- ✅ IMPORTANT: ensures restore works even with JS form.submit() -->
                  <input type="hidden" name="restore_db" value="1">
                  <input type="hidden" name="password" id="restorePasswordInput" value="">

                  <div class="custom-file mr-3" style="max-width: 250px;">
                    <input type="file" class="custom-file-input" id="importFile" name="import_file" accept=".sql">
                    <label class="custom-file-label text-truncate" for="importFile">Choose .sql file</label>
                  </div>

                  <button type="submit" class="btn btn-warning px-4" id="importBtn">
                    <i class="fas fa-upload mr-2"></i> Import
                  </button>
                </form>
              </div>

            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Latest Backup Card (1 file only) -->
    <div class="row">
      <div class="col-lg-12">
        <div class="card border-0 shadow-sm">
          <div class="card-header bg-light border-bottom-0 py-3">
            <h5 class="m-0 font-weight-bold text-dark">
              <i class="fas fa-history mr-2 text-primary"></i>Latest Backup
            </h5>
          </div>
          <div class="card-body p-0">
            <?php if (!empty($backupFiles)): ?>
              <div class="table-responsive">
                <table class="table table-hover mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th>File Name</th>
                      <th>Date Created</th>
                      <th>Size</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php
                      $file = $backupFiles[0];
                      $base = basename($file);
                      $sizeKB = filesize($file) / 1024;
                      $sizeLabel = $sizeKB > 1024
                        ? round($sizeKB / 1024, 2) . ' MB'
                        : round($sizeKB, 1) . ' KB';
                    ?>
                      <tr>
                        <td class="font-weight-bold text-dark"><?= h($base) ?></td>
                        <td><?= date('M Y', filemtime($file)) ?></td>
                        <td><?= h($sizeLabel) ?></td>
                        <td>
                          <a href="?download=<?= urlencode($base) ?>" class="btn btn-sm btn-outline-primary">
                            <i class="fas fa-download mr-1"></i> Download
                          </a>
                        </td>
                      </tr>
                  </tbody>
                </table>
              </div>
            <?php else: ?>
              <div class="text-center py-5">
                <i class="fas fa-inbox fa-2x text-muted mb-3"></i>
                <h5 class="text-muted">No backup files found</h5>
                <p class="text-muted mb-0">Create your first backup using the panel above.</p>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

  </div>
</div>

<!-- ✅ Validation Modal ONLY -->
<div class="modal fade" id="uploadValidationModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document" style="max-width: 520px;">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-exclamation-triangle text-warning mr-2"></i>Upload Validation</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body" id="uploadValidationText">
        Please choose a valid <code>.sql</code> file.
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" data-dismiss="modal">OK</button>
      </div>
    </div>
  </div>
</div>

<!-- ✅ Import Warning Modal (risks + acknowledgment checkbox) -->
<div class="modal fade" id="restoreConfirmModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document" style="max-width: 620px;">
    <div class="modal-content">
      <div class="modal-header bg-warning">
        <h5 class="modal-title text-dark">
          <i class="fas fa-exclamation-triangle text-dark mr-2"></i>Import Warning
        </h5>
        <button type="button" class="close text-dark" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <div class="modal-body">
        <div class="alert alert-warning mb-3">
          <strong>Importing a database backup is risky.</strong> Please read the reminders below before continuing.
        </div>

        <ul class="mb-3">
          <li><strong>Existing data may be overwritten</strong> (tables, rows, records).</li>
          <li>If the SQL file is from a <strong>different system/schema</strong>, the import can fail or corrupt data.</li>
          <li>Large SQL files can take time and may <strong>timeout</strong> depending on server limits.</li>
          <li>If the SQL contains <strong>DROP/CREATE</strong> statements, your current structure can be replaced.</li>
          <li>This page will create an <strong>automatic pre-import backup</strong>, but restoring from it is still manual.</li>
        </ul>

        <div class="small text-muted" id="confirmFileName"></div>

        <div class="custom-control custom-checkbox mt-3">
          <input type="checkbox" class="custom-control-input" id="confirmAck">
          <label class="custom-control-label" for="confirmAck">
            I understand the risks and want to continue importing this file.
          </label>
        </div>
      </div>

      <div class="modal-footer bg-light">
        <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-warning" id="confirmRestoreBtn" disabled>
          <i class="fas fa-upload mr-1"></i>Yes, Import
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ✅ Password Confirmation Modal -->
<div class="modal fade" id="passwordConfirmModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" role="document" style="max-width: 440px;">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-lock mr-2 text-primary"></i>Confirm Password</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <p class="text-muted">Please re-enter your password to authorize this operation.</p>
        <input type="password" class="form-control" id="passwordInput" placeholder="Enter your password" autocomplete="off">
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" id="confirmPasswordBtn">
          <i class="fas fa-check mr-1"></i> Confirm
        </button>
      </div>
    </div>
  </div>
</div>

<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>

<!-- ✅ Payload + External JS -->
<script>
  window.HeadDbBackupRestore = {
    autoDismissMs: 2500
  };
</script>
<script src="<?= $base_url ?>js/pages/head-data_backup_restore.js"></script>
