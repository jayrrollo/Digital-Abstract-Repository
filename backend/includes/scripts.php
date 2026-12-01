<?php /* includes/scripts.php */ ?>

<!-- jQuery -->
<script src="<?= $base_url ?>vendor/jquery/jquery.min.js"></script>

<!-- Bootstrap 4 bundle (with Popper) -->
<script src="<?= $base_url ?>vendor/bootstrap/js/bootstrap.bundle.min.js"></script>

<!-- jQuery Easing (needed by SB Admin animations) -->
<script src="<?= $base_url ?>vendor/jquery-easing/jquery.easing.min.js"></script>

<!-- SB Admin 2 core -->
<script src="<?= $base_url ?>js/sb-admin-2.min.js"></script>

<?php if (!empty($extra_js_chart)): ?>
<script src="<?= $base_url ?>vendor/chart.js/Chart.min.js"></script>
<?php endif; ?>

<?php if (!empty($extra_js_pdf)): ?>
<script src="<?= $base_url ?>vendor/pdf.js/pdf.min.js"></script>
<script>
  if (window.pdfjsLib) {
    pdfjsLib.GlobalWorkerOptions.workerSrc = '<?= $base_url ?>vendor/pdf.js/pdf.worker.min.js';
  }
</script>
<?php endif; ?>

<!-- Realtime reactivity engine (auto-starts if auth marker is present) -->
<?php
  // Cache-bust on the file's real last-modified time, so browsers (and any
  // server-side cache) always fetch a fresh copy after this file changes,
  // instead of silently continuing to run a stale cached version.
  $realtimeJsPath = dirname(__DIR__, 2) . '/frontend/js/realtime.js';
  $realtimeJsVer  = file_exists($realtimeJsPath) ? filemtime($realtimeJsPath) : time();
?>
<script src="<?= $base_url ?>js/realtime.js?v=<?= $realtimeJsVer ?>"></script>

