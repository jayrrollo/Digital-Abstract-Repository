<?php
// includes/footer.php
?>

            <!-- Footer -->
            <footer class="sticky-footer bg-white">
                <div class="container my-auto">
                    <div class="copyright text-center my-auto">
                        <span>
                            &copy; <?= date('Y') ?> DIGITAL THESIS REPOSITORY FOR THE CITY COLLEGE OF TAGAYTAY
                        </span>
                    </div>
                </div>
            </footer>
            <!-- End of Footer -->

        </div>
        <!-- End of Content Wrapper -->
    </div>
    <!-- End of Page Wrapper -->

    <!-- Tab state persistence: restores last-active tab via sessionStorage -->
    <script>
    (function() {
      var page = (window.location.pathname || '').split('/').pop();
      if (!page) return;

      var STORAGE_KEY = 'tab_' + page;

      function getUrlParam(name) {
        var m = window.location.search.match(new RegExp('[?&]' + name + '=([^&]*)'));
        return m ? decodeURIComponent(m[1]) : null;
      }

      function setNavLinksActive(tabValue) {
        if (!tabValue) return;
        document.querySelectorAll('.nav-tabs a.nav-link, .nav-pills a.nav-link').forEach(function(link) {
          var href = link.getAttribute('href') || '';
          var dataView = link.getAttribute('data-view');
          var matches = false;

          if (href.indexOf('tab=' + tabValue) > -1) matches = true;
          if (href.indexOf('acc_tab=' + tabValue) > -1) matches = true;
          if (dataView === tabValue) matches = true;

          if (matches) {
            link.classList.add('active');
          }
        });
      }

      // If no tab param in URL, try restoring from sessionStorage
      var urlTab = getUrlParam('tab') || getUrlParam('acc_tab') || getUrlParam('view');
      if (!urlTab) {
        var saved = sessionStorage.getItem(STORAGE_KEY);
        if (saved) {
          setNavLinksActive(saved);
        }
      } else {
        sessionStorage.setItem(STORAGE_KEY, urlTab);
      }

      // Save active tab on click
      document.addEventListener('click', function(e) {
        var link = e.target.closest('.nav-tabs a.nav-link, .nav-pills a.nav-link');
        if (!link) return;
        var href = link.getAttribute('href') || '';
        var match = href.match(/[?&](tab|acc_tab|view)=([^&]+)/);
        if (match) {
          sessionStorage.setItem(STORAGE_KEY, match[2]);
        }
      });
    })();
    </script>

    <!-- Scroll to Top Button-->
    <a class="scroll-to-top rounded" href="#page-top">
        <i class="fas fa-angle-up"></i>
    </a>

</body>
</html>
