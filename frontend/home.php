<?php
// home.php - Public landing page
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$base_url = ($scriptDir ? $scriptDir : '') . '/';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>City College of Tagaytay Digital Thesis Repository</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- Nunito (self-hosted) -->
    <link rel="stylesheet" href="<?= $base_url ?>assets/fonts/nunito/nunito.css">

    <!-- Bootstrap CSS -->
    <link rel="stylesheet" href="<?= $base_url ?>bootstrap-5.3.5-dist/css/bootstrap.min.css">

    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="<?= $base_url ?>vendor/fontawesome-free/css/all.min.css">

    <!-- Page-specific CSS -->
    <link rel="stylesheet" href="<?= $base_url ?>css/pages/home.css">

    <style>
      /* ===== Help modal text styling ===== */
      .help-panel {
        border-radius: 12px;
        background: #f8f9fa;
        border: 1px solid rgba(0,0,0,.06);
        padding: 14px 16px;
      }
      .help-step {
        display: flex;
        gap: 12px;
        align-items: flex-start;
        padding: 12px 0;
      }
      .help-step + .help-step {
        border-top: 1px solid rgba(0,0,0,.06);
      }
      .help-step .step-badge {
        width: 34px;
        height: 34px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: #fff;
        border: 1px solid rgba(0,0,0,.08);
        font-weight: 700;
        flex: 0 0 auto;
      }
      .help-step h6 {
        margin: 0 0 4px 0;
        font-weight: 700;
      }
      .help-step p {
        margin: 0;
        color: #6c757d;
      }
      .help-tips li { color:#6c757d; }

      /* ✅ Help modal video sizing */
      #helpVideo {
        width: 100%;
        max-height: 70vh;
        background: #000;
        border-radius: 12px;
      }
    </style>
</head>
<body>

    <div class="apple-container">
      <div class="hero-card">

        <!-- Logos (School + Research Development Environment + School of Computer Studies) -->
        <div class="logo-strip">
          <!-- City College of Tagaytay logo -->
          <div class="logo-box">
            <img
              src="<?= $base_url ?>img/Logos/CCT_LOGO.png"
              alt="City College of Tagaytay Logo"
              class="logo-img"
              loading="eager"
              decoding="async"
            >
            <div class="logo-caption">City College of Tagaytay</div>
          </div>

          <!-- Research Development Environment logo -->
          <div class="logo-box">
            <img
              src="<?= $base_url ?>img/Logos/RDE_LOGO.png"
              alt="Research Development Environment Logo"
              class="logo-img"
              loading="eager"
              decoding="async"
            >
            <div class="logo-caption">Research Development Environment</div>
          </div>

          <!-- School of Computer Studies logo -->
          <div class="logo-box">
            <img
              src="<?= $base_url ?>img/Logos/SCS_LOGO.png"
              alt="School of Computer Studies Logo"
              class="logo-img"
              loading="eager"
              decoding="async"
            >
            <div class="logo-caption">School of Computer Studies</div>
          </div>
        </div>

        <h1>City College of Tagaytay Digital Thesis Repository</h1>
        <p class="system-title">
          DIGITAL THESIS REPOSITORY FOR THE CITY COLLEGE OF TAGAYTAY
        </p>

        <p class="hero-text mt-2 mb-4">
                      A <strong>web-based digital thesis repository</strong> for research and thesis abstracts
          in every department of the City College of Tagaytay. Browse program-specific works with fast search,
          clear filters, and a dedicated admin area for managing content.
        </p>

        <div class="mt-2">
            <a href="student_dashboard.php" class="btn btn-dark btn-cta btn-custom">
              <i class="bi bi-journal-text me-1"></i> Browse Research
            </a>

            <!-- ✅ Help button opens VIDEO modal -->
            <button type="button"
                    class="btn btn-dark btn-cta btn-custom"
                    data-bs-toggle="modal"
                    data-bs-target="#helpModal">
              <i class="bi bi-question-circle me-1"></i> How to Use the Repository
            </button>
        </div>

      </div>
    </div>

    <!-- ✅ HELP Modal (VIDEO + OPTIONAL TEXT GUIDE) -->
    <div class="modal fade" id="helpModal" tabindex="-1" aria-labelledby="helpModalLabel" aria-hidden="true">
      <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
          <div class="modal-header maroon-header">
            <h5 class="modal-title" id="helpModalLabel">
              <i class="bi bi-question-circle me-2"></i>
              How to Use the Repository
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body">

            <!-- ✅ VIDEO PLAYER (no download / no playback speed / no PiP) -->
            <div class="mb-3">
              <video
                id="helpVideo"
                controls
                playsinline
                preload="metadata"
                disablepictureinpicture
                controlsList="nodownload noplaybackrate noremoteplayback"
              >
                <source src="<?= $base_url ?>videos/Capstone Digital Repository Tutorial 2.mp4" type="video/mp4">
                Your browser does not support the video tag.
              </video>
            </div>

            <!-- (Optional) Keep your text guide below the video -->
            <div class="help-panel mb-3">
              <div class="d-flex align-items-start gap-2">
                <i class="bi bi-info-circle-fill text-secondary mt-1"></i>
                <div>
                  <div class="fw-bold">Quick Guide</div>
                  <div class="text-muted small">            Follow these steps to browse thesis abstracts.</div>
                </div>
              </div>
            </div>

            <div class="help-panel">
              <div class="help-step">
                <div class="step-badge">1</div>
                <div>
                  <h6>Browse Research</h6>
                  <p>Tap <b>Browse Research</b> on the home screen.</p>
                </div>
              </div>

              <div class="help-step">
                <div class="step-badge">2</div>
                <div>
                  <h6>Select a Department</h6>
                  <p>Choose the department you want to explore (e.g., SCS, Education, etc.).</p>
                </div>
              </div>

              <div class="help-step">
                <div class="step-badge">3</div>
                <div>
                  <h6>Select a Program</h6>
                  <p>Pick the program under that department to view available abstracts.</p>
                </div>
              </div>

              <div class="help-step">
                <div class="step-badge">4</div>
                <div>
                  <h6>Search and Filter</h6>
                  <p>Use the search box and filters (status/tags/year) to narrow results.</p>
                </div>
              </div>

              <div class="help-step">
                <div class="step-badge">5</div>
                <div>
                  <h6>View Abstract</h6>
                  <p>Tap <b>View Abstract</b> to open the PDF preview.</p>
                </div>
              </div>
            </div>

            <div class="help-panel mt-3">
              <div class="fw-bold mb-2"><i class="bi bi-lightbulb-fill me-2 text-secondary"></i>Tips</div>
              <ul class="help-tips mb-0 ps-3">
                <li>Use the filter <b>Reset</b> if you want to return to default results.</li>
              </ul>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Bootstrap JS bundle (includes Popper) -->
    <script src="<?= $base_url ?>bootstrap-5.3.5-dist/js/bootstrap.bundle.min.js"></script>

    <!-- ✅ Page JS (help modal video autoplay logic) -->
    <script src="<?= $base_url ?>js/pages/home.js"></script>
</body>
</html>
