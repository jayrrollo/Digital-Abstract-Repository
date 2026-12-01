// js/pages/coor-activity_logs.js
// Coordinator Activity Logs page scripts (live search + AJAX pagination + auto-dismiss alerts)

(function () {
  function autoDismissAlerts() {
    setTimeout(function () {
      document.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
        try {
          // If Bootstrap/jQuery alert plugin exists
          if (typeof window.$ === 'function' && typeof window.$(el).alert === 'function') {
            window.$(el).alert('close');
            return;
          }
        } catch (e) {}

        // Fallback: remove element
        try {
          el.classList.remove('show');
          setTimeout(function () {
            if (el && el.parentNode) el.parentNode.removeChild(el);
          }, 150);
        } catch (e) {}
      });
    }, 2500);
  }

  function buildUrl(endpoint, q, page) {
    var url = endpoint + '?ajax=1&tab=research';
    url += '&qR=' + encodeURIComponent(q || '');
    url += '&pageR=' + encodeURIComponent(page || 1);
    return url;
  }

  function ensureAjaxUrl(endpoint, href) {
    if (!href) return buildUrl(endpoint, '', 1);

    // normalize if href starts with "?"
    if (href.charAt(0) === '?') href = endpoint + href;

    if (href.indexOf('ajax=1') === -1) {
      href += (href.indexOf('?') >= 0 ? '&' : '?') + 'ajax=1';
    }
    if (href.indexOf('tab=research') === -1) {
      href += (href.indexOf('?') >= 0 ? '&' : '?') + 'tab=research';
    }
    return href;
  }

  function loadResearchList(endpoint, paramsOrUrl) {
    var url =
      typeof paramsOrUrl === 'string'
        ? ensureAjaxUrl(endpoint, paramsOrUrl)
        : buildUrl(endpoint, paramsOrUrl.qR, paramsOrUrl.pageR);

    fetch(url)
      .then(function (r) { return r.json(); })
      .then(function (resp) {
        if (!resp) return;

        var body = document.querySelector('#researchLogsBody');
        var pager = document.querySelector('#pagerR');

        if (body) body.innerHTML = resp.rows || '';
        if (pager) pager.innerHTML = resp.pager || '';
      })
      .catch(function () {});
  }

  function initResearchTab() {
    var scrollWrap = document.getElementById('mainContentScroll');
    var endpoint = (scrollWrap && scrollWrap.dataset && scrollWrap.dataset.endpoint)
      ? scrollWrap.dataset.endpoint
      : 'coor-activity_logs.php';

    var form = document.getElementById('filterFormR');
    if (!form) return; // not on research tab

    var q = document.getElementById('searchInputR');
    var page = document.getElementById('pageFieldR');
    var clearBtn = document.getElementById('btnClearR');
    var pager = document.getElementById('pagerR');

    var debounceTimer;

    function setClearState() {
      if (!clearBtn || !q) return;
      clearBtn.disabled = (q.value.trim() === '');
    }

    // Live search (debounced)
    q.addEventListener('input', function () {
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(function () {
        page.value = 1;
        loadResearchList(endpoint, { qR: q.value, pageR: 1 });
        setClearState();
      }, 600);
    });

    // Enter key submit
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      page.value = 1;
      loadResearchList(endpoint, { qR: q.value, pageR: 1 });
      setClearState();
    });

    // Clear
    clearBtn.addEventListener('click', function () {
      q.value = '';
      page.value = 1;
      clearBtn.disabled = true;
      loadResearchList(endpoint, { qR: '', pageR: 1 });
    });

    // Pager click -> AJAX load
    if (pager) {
      pager.addEventListener('click', function (e) {
        var a = e.target.closest('a.page-link');
        if (!a) return;

        var href = a.getAttribute('href');
        if (!href || href === '#') return;

        e.preventDefault();

        // If pager provides data-page, prefer it
        var pgAttr = a.getAttribute('data-page');
        if (pgAttr) page.value = pgAttr;

        // Keep current search in URL if needed
        if (href.indexOf('qR=') === -1) {
          href += (href.indexOf('?') >= 0 ? '&' : '?') + 'qR=' + encodeURIComponent(q.value);
        }

        loadResearchList(endpoint, href);
      });
    }

    setClearState();
  }

  document.addEventListener('DOMContentLoaded', function () {
    autoDismissAlerts();
    initResearchTab();
  });

  // Realtime reactivity: auto-refresh log table on new log entries
  document.addEventListener('realtime:research', function () {
    var form = document.getElementById('filterFormR');
    if (!form) return;
    var q = document.getElementById('searchInputR');
    var page = document.getElementById('pageFieldR');
    var scrollWrap = document.getElementById('mainContentScroll');
    var endpoint = (scrollWrap && scrollWrap.dataset && scrollWrap.dataset.endpoint)
      ? scrollWrap.dataset.endpoint
      : 'coor-activity_logs.php';
    loadResearchList(endpoint, { qR: q ? q.value : '', pageR: page ? page.value : 1 });
  });
  document.addEventListener('realtime:user', function () {
    // If on account tab, could refresh, but for now just rely on tab switch
  });
})();
