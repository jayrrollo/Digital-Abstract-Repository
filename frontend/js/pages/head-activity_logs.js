/* js/pages/head-activity_logs.js
   Head Activity Logs - AJAX live search for Research tab
   - clamps search to 50 chars
   - userlogs tab has NO JS search (server paging only)
*/
(function () {
  function getEndpoint() {
    var app = document.getElementById('headActivityLogsApp');
    return (app && app.dataset && app.dataset.endpoint) ? app.dataset.endpoint : 'head-activity_logs.php';
  }

  var endpoint = getEndpoint();

  function buildResearchUrl(q, dept, page) {
    var qq = (q || '').slice(0, 50);
    var url = endpoint + '?ajax=1&tab=research';
    url += '&qR=' + encodeURIComponent(qq);
    url += '&deptR=' + encodeURIComponent(dept || 0);
    url += '&pageR=' + encodeURIComponent(page || 1);
    return url;
  }

  function loadResearchList(paramsOrUrl) {
    var url = (typeof paramsOrUrl === 'string')
      ? paramsOrUrl
      : buildResearchUrl(paramsOrUrl.qR, paramsOrUrl.deptR, paramsOrUrl.pageR);

    // ensure ajax & tab
    if (url.indexOf('ajax=1') === -1) url += (url.indexOf('?') >= 0 ? '&' : '?') + 'ajax=1';
    if (url.indexOf('tab=research') === -1) url += '&tab=research';

    fetch(url)
      .then(function (r) { return r.json(); })
      .then(function (resp) {
        if (!resp) return;
        var body = document.querySelector('#researchLogsBody');
        var pager = document.querySelector('#pagerR');
        if (body) body.innerHTML = resp.rows || '';
        if (pager) pager.innerHTML = resp.pager || '';
      })
      .catch(function () { /* silent */ });
  }

  document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('filterFormR');
    if (!form) return; // not on research tab

    var q = document.getElementById('searchInputR');
    var dept = document.getElementById('deptFilterR');
    var page = document.getElementById('pageFieldR');
    var clearBtn = document.getElementById('btnClearR');
    var pagerWrap = document.getElementById('pagerR');
    var debounceTimer;

    function clampInput() {
      if (!q) return;
      q.value = (q.value || '').slice(0, 50);
    }

    function setClearDisabled() {
      if (!clearBtn) return;
      var qv = (q ? q.value.trim() : '');
      var dv = (dept ? String(dept.value) : '0');
      clearBtn.disabled = (qv === '' && dv === '0');
    }

    function triggerLoad(resetPage) {
      clampInput();
      if (resetPage && page) page.value = 1;

      loadResearchList({
        qR: q ? q.value : '',
        deptR: dept ? dept.value : 0,
        pageR: page ? (page.value || 1) : 1
      });

      setClearDisabled();
    }

    if (q) {
      q.addEventListener('input', function () {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(function () { triggerLoad(true); }, 600);
      });
    }

    if (dept) {
      dept.addEventListener('change', function () { triggerLoad(true); });
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      triggerLoad(true);
    });

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        if (q) q.value = '';
        if (dept) dept.value = '0';
        if (page) page.value = 1;
        setClearDisabled();
        triggerLoad(true);
      });
    }

    if (pagerWrap) {
      pagerWrap.addEventListener('click', function (e) {
        var a = e.target.closest('a.page-link');
        if (!a) return;

        var href = a.getAttribute('href');
        if (!href || href === '#') return;

        e.preventDefault();

        // Prefer data-page (most reliable)
        var pgAttr = a.getAttribute('data-page');
        if (pgAttr && page) page.value = pgAttr;

        triggerLoad(false);
      });
    }

    // initial state
    clampInput();
    setClearDisabled();
  });

  // Realtime reactivity: auto-refresh log table
  document.addEventListener('realtime:research', function () {
    var form = document.getElementById('filterFormR');
    if (!form) return;
    var q = document.getElementById('searchInputR');
    var page = document.getElementById('pageFieldR');
    var dept = document.getElementById('deptFilterR');
    loadResearchList({
      qR: q ? q.value : '',
      deptR: dept ? dept.value : 0,
      pageR: page ? (page.value || 1) : 1
    });
  });
})();
