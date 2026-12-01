<?php
// head-system_settings.php - Configure storage directories and system paths
// Only accessible to Research Head role.

require_once __DIR__ . '/../backend/includes/app_bootstrap.php';
require_once __DIR__ . '/../backend/includes/settings.php';

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'Research Head') {
    header('Location: login.php');
    exit;
}

$page_title = 'Research Head | System Settings';
$extra_css  = ['css/pages/head-system_settings.css'];

ensure_settings_table($conn);

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_settings'])) {
    csrf_verify();

    $fields = [
        'abstracts_dir'    => 'uploads/abstracts/',
        'manuscripts_dir'  => 'uploads/manuscripts/',
        'profile_pics_dir' => 'uploads/profile_pics/',
        'backup_dir'       => 'db_backup_and_restore/',
        'templates_dir'    => 'templates/',
        'max_pdf_bytes'    => '52428800',
    ];

    $errors = [];
    foreach ($fields as $key => $default) {
        $value = trim($_POST[$key] ?? $default);
        if ($value === '') $value = $default;

        if ($key === 'max_pdf_bytes') {
            $intVal = (int)$value;
            if ($intVal < 1048576) {
                $errors[] = 'Max PDF size must be at least 1MB.';
                continue;
            }
            $value = (string)$intVal;
        } else {
            $value = rtrim(str_replace('\\', '/', $value), '/') . '/';
        }

        update_setting($conn, $key, $value);
    }

    // Report signatory fields — plain text, not directory paths. Not a
    // login account; purely cosmetic text printed on generated PDF reports.
    $directorName  = trim($_POST['director_name'] ?? '');
    $directorTitle = trim($_POST['director_title'] ?? '');
    if ($directorTitle === '') $directorTitle = 'Research Director';
    update_setting($conn, 'director_name', $directorName);
    update_setting($conn, 'director_title', $directorTitle);

    if (!empty($errors)) {
        $_SESSION['flash']['danger'] = implode(' ', $errors);
    } else {
        $_SESSION['flash']['success'] = 'System settings saved successfully.';
    }
    header('Location: head-system_settings.php');
    exit;
}

$settings = load_all_settings($conn);
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

include(__DIR__ . '/../backend/includes/header.php');
include(__DIR__ . '/../backend/includes/navbar.php');
?>
<div id="mainContentScroll">
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h3 font-weight-bold text-dark m-0">
                <i class="fas fa-cog mr-2 text-primary"></i>System Settings
            </h1>
            <p class="text-muted mb-0">Configure storage directories and system limits. All paths are relative to the project root.</p>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['type'] ?? 'info') ?> alert-dismissible fade show auto-dismiss" role="alert">
            <?= htmlspecialchars($flash['msg'] ?? '') ?>
            <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span>&times;</span></button>
        </div>
    <?php endif; ?>

    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-dark">
                <i class="fas fa-folder mr-2"></i>Storage Directories
            </h6>
        </div>
        <div class="card-body">
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="save_settings" value="1">

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Abstracts Directory</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-file-pdf text-primary"></i></span></div>
                        <input type="text" name="abstracts_dir" class="form-control" value="<?= htmlspecialchars($settings['abstracts_dir'] ?? 'uploads/abstracts/') ?>" required>
                    </div>
                    <small class="form-text text-muted">Where abstract PDF files are stored (e.g., <code>uploads/abstracts/</code>).</small>
                </div>

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Manuscripts Directory</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-file-alt text-primary"></i></span></div>
                        <input type="text" name="manuscripts_dir" class="form-control" value="<?= htmlspecialchars($settings['manuscripts_dir'] ?? 'uploads/manuscripts/') ?>" required>
                    </div>
                    <small class="form-text text-muted">Where manuscript PDF files are stored (e.g., <code>uploads/manuscripts/</code>).</small>
                </div>

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Profile Pictures Directory</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-user-circle text-primary"></i></span></div>
                        <input type="text" name="profile_pics_dir" class="form-control" value="<?= htmlspecialchars($settings['profile_pics_dir'] ?? 'uploads/profile_pics/') ?>" required>
                    </div>
                    <small class="form-text text-muted">Where user profile images are stored (e.g., <code>uploads/profile_pics/</code>).</small>
                </div>

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Backup Directory</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-database text-primary"></i></span></div>
                        <input type="text" name="backup_dir" class="form-control" value="<?= htmlspecialchars($settings['backup_dir'] ?? 'db_backup_and_restore/') ?>" required>
                    </div>
                    <small class="form-text text-muted">Where database backup SQL files are stored (e.g., <code>db_backup_and_restore/</code>).</small>
                </div>

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Templates Directory</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-file-contract text-primary"></i></span></div>
                        <input type="text" name="templates_dir" class="form-control" value="<?= htmlspecialchars($settings['templates_dir'] ?? 'templates/') ?>" required>
                    </div>
                    <small class="form-text text-muted">Where report PDF templates are stored (e.g., <code>templates/</code>).</small>
                </div>

                <hr>
                <h6 class="font-weight-bold text-dark mb-3"><i class="fas fa-sliders-h mr-2"></i>Limits</h6>

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Maximum PDF Upload Size (bytes)</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-weight text-primary"></i></span></div>
                        <input type="number" name="max_pdf_bytes" class="form-control" value="<?= (int)($settings['max_pdf_bytes'] ?? 52428800) ?>" min="1048576" max="536870912" required>
                    </div>
                    <small class="form-text text-muted">Maximum file size in bytes for uploaded PDFs (default: 52428800 = 50MB, min: 1048576 = 1MB).</small>
                </div>

                <hr>
                <h6 class="font-weight-bold text-dark mb-3"><i class="fas fa-signature mr-2"></i>Report Signatory</h6>

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Research Director Name</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-user-tie text-primary"></i></span></div>
                        <input type="text" name="director_name" class="form-control" value="<?= htmlspecialchars($settings['director_name'] ?? '') ?>" placeholder="e.g., Dr. Juan Dela Cruz">
                    </div>
                    <small class="form-text text-muted">Printed as the signatory on generated PDF reports. Leave blank to omit this signature line from reports.</small>
                </div>

                <div class="form-group">
                    <label class="font-weight-bold text-dark">Signatory Title</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text bg-light"><i class="fas fa-id-badge text-primary"></i></span></div>
                        <input type="text" name="director_title" class="form-control" value="<?= htmlspecialchars($settings['director_title'] ?? 'Research Director') ?>" placeholder="Research Director">
                    </div>
                    <small class="form-text text-muted">Title printed below the name (e.g., "Research Director"). This is a printed label only — not a system login or account.</small>
                </div>

                <div class="text-right mt-4">
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save mr-1"></i> Save Settings
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-dark">
                <i class="fas fa-info-circle mr-2"></i>Current Paths
            </h6>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-bordered table-hover mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th>Setting</th>
                            <th>Relative Path</th>
                            <th>Resolved Absolute Path</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (['abstracts_dir', 'manuscripts_dir', 'profile_pics_dir', 'backup_dir', 'templates_dir'] as $key): ?>
                            <tr>
                                <td><code><?= htmlspecialchars($key) ?></code></td>
                                <td><code><?= htmlspecialchars($settings[$key] ?? '') ?></code></td>
                                <td><code><?= htmlspecialchars(rtrim(__DIR__, '/\\') . '/' . ltrim($settings[$key] ?? '', '/\\')) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr>
                            <td><code>max_pdf_bytes</code></td>
                            <td colspan="2"><?= number_format((int)($settings['max_pdf_bytes'] ?? 52428800)) ?> bytes (<?= round((int)($settings['max_pdf_bytes'] ?? 52428800) / 1048576, 1) ?> MB)</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</div>
<?php include(__DIR__ . '/../backend/includes/footer.php'); ?>
<?php include(__DIR__ . '/../backend/includes/scripts.php'); ?>
<script>
setTimeout(function () {
    document.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
        try { $(el).alert('close'); } catch (e) { el.remove(); }
    });
}, 2500);
</script>
