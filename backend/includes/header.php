<?php /* includes/header.php */ ?>
<?php
// Defaults if not provided by the page
if (!isset($page_title)) {
  $page_title = 'Dashboard';
}

// Base URL for assets - auto-detected (works at root or subdirectory)
if (!isset($base_url)) {
  $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
  $base_url = ($scriptDir ? $scriptDir : '') . '/';
}

// Per-page CSS arrays
//  - $extra_css  => main array used by pages
//  - $page_css   => optional alias (will be merged into $extra_css)
if (!isset($extra_css) || !is_array($extra_css)) {
  $extra_css = [];
}

// Backward-compat / alias: allow $page_css too
if (isset($page_css)) {
  if (is_array($page_css)) {
    $extra_css = array_merge($extra_css, $page_css);
  } elseif (is_string($page_css) && $page_css !== '') {
    $extra_css[] = $page_css;
  }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>

  <meta charset="utf-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
  <meta name="description" content="">
  <meta name="author" content="">

  <title><?= htmlspecialchars($page_title) ?></title>

  <!-- Fonts & Icons -->
  <link href="<?= $base_url ?>vendor/fontawesome-free/css/all.min.css" rel="stylesheet" type="text/css">
  <link href="<?= $base_url ?>assets/fonts/nunito/nunito.css" rel="stylesheet">

  <!-- Core CSS -->
  <link href="<?= $base_url ?>bootstrap-5.3.5-dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="<?= $base_url ?>css/sb-admin-2.min.css" rel="stylesheet">

    <!-- Navbar CSS (global) -->
  <link rel="stylesheet" href="<?= $base_url ?>css/pages/navbar.css">

  <!-- Realtime CSS -->
  <link rel="stylesheet" href="<?= $base_url ?>css/realtime.css">

  <!-- Per-page CSS (e.g., css/pages/coor-upload_research.css) -->
  <?php if (!empty($extra_css)): ?>
    <?php foreach ($extra_css as $cssFile): ?>
      <?php
        $cssFile = (string)$cssFile;
        // If it's not an absolute URL and not already root-relative, prefix with base_url
        if (!preg_match('#^https?://#i', $cssFile) && strpos($cssFile, '/') !== 0) {
          $href = $base_url . ltrim($cssFile, '/');
        } else {
          $href = $cssFile;
        }
      ?>
      <link rel="stylesheet" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>">
    <?php endforeach; ?>
  <?php endif; ?>

</head>

<body id="page-top">
  <!-- Auth marker for realtime.js auto-start (only on authenticated pages) -->
  <?php if (!empty($_SESSION['username'])): ?>
    <?php $_uid = (int)($_SESSION['userID'] ?? $_SESSION['user_id'] ?? 0); ?>
    <div id="realtimeAuthMarker"
         data-poll-interval="10000"
         data-user-id="<?= $_uid ?>"
         style="display:none;"></div>
  <?php endif; ?>

  <!-- Page Wrapper -->
  <div id="wrapper">

