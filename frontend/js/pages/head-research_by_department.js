// js/pages/head-research_by_department.js
// Head Research by Department - AJAX filtering + paging + abstract view logging
(function () {
  function $(id) { return document.getElementById(id); }

  function getScroller() {
    return document.getElementById('mainContentScroll') || document.documentElement;
  }

  function scrollToTopOfPage() {
    var scroller = getScroller();
    try { scroller.scrollTo({ top: 0, behavior: 'smooth' }); }
    catch (e) { scroller.scrollTop = 0; }

    // backup (some layouts still scroll window a bit)
    try { window.scrollTo({ top: 0, behavior: 'smooth' }); }
    catch (e2) { window.scrollTo(0, 0); }
  }

  function ensureHidden(form, name, value) {
    if (!form) return null;
    var el = form.querySelector('input[name="' + name + '"]');
    if (!el) {
      el = document.createElement('input');
      el.type = 'hidden';
      el.name = name;
      form.appendChild(el);
    }
    el.value = (value == null ? '' : String(value));
    return el;
  }

  function ensurePageInput(form) {
    return ensureHidden(form, 'page', '1');
  }

  function normalizeYears(yearFrom, yearTo) {
    if (!yearFrom || !yearTo) return;
    var yf = parseInt(yearFrom.value || '0', 10);
    var yt = parseInt(yearTo.value || '0', 10);
    if (yf && yt && yf > yt) yearTo.value = String(yf);
  }

  function clampInput(inputEl, maxLen) {
    if (!inputEl) return;
    if (inputEl.value.length > maxLen) inputEl.value = inputEl.value.slice(0, maxLen);
  }

  function buildAjaxUrl(endpoint, form) {
    var params = new URLSearchParams(new FormData(form));
    params.set('ajax', '1');
    return endpoint + '?' + params.toString();
  }

  function updateUrlNoAjax(endpoint, form) {
    var params = new URLSearchParams(new FormData(form));
    params.delete('ajax');
    history.replaceState(null, '', endpoint + '?' + params.toString());
  }

  function syncPageSizeFormFromFilters(filterForm, pageSizeForm) {
    if (!filterForm || !pageSizeForm) return;
    var fd = new FormData(filterForm);

    ensureHidden(pageSizeForm, 'department_id', fd.get('department_id') || '0');
    ensureHidden(pageSizeForm, 'program_id',    fd.get('program_id') || '0');
    ensureHidden(pageSizeForm, 'year_from',     fd.get('year_from') || '');
    ensureHidden(pageSizeForm, 'year_to',       fd.get('year_to') || '');
    ensureHidden(pageSizeForm, 'status',        fd.get('status') || '');
    ensureHidden(pageSizeForm, 'q',             fd.get('q') || '');
    ensureHidden(pageSizeForm, 'page',          '1');
  }

  function fetchResults(endpoint, filterForm, opts) {
    opts = opts || {};
    var tbody = $('resultsTbody');
    var pager = $('resultsPager');
    var meta  = $('resultsMeta');
    var prog  = $('programSelect');

    var url = buildAjaxUrl(endpoint, filterForm);

    return fetch(url)
      .then(function (r) { return r.json(); })
      .then(function (resp) {
        if (!resp) return;

        if (tbody) tbody.innerHTML = resp.tbody || '';
        if (pager) pager.innerHTML = resp.pager || '';
        if (meta)  meta.textContent = resp.meta || '';

        if (prog && typeof resp.programOptions === 'string' && resp.programOptions !== '') {
          prog.innerHTML = resp.programOptions;
        }

        if (opts.pushUrl) updateUrlNoAjax(endpoint, filterForm);
        if (opts.scrollTop) scrollToTopOfPage();
      })
      .catch(function () {
        if (opts.fallbackHref && opts.fallbackHref !== '#') window.location.href = opts.fallbackHref;
      });
  }

  function init() {
    var wrap = $('mainContentScroll');
    if (!wrap) return;

    var endpoint = wrap.dataset.endpoint || 'head-research_by_department.php';
    var logEndpoint = wrap.dataset.logEndpoint || (endpoint + '?action=log_view');
    var maxQ = parseInt(wrap.dataset.maxQ || '100', 10);
    if (!maxQ || maxQ < 1) maxQ = 100;

    var form  = $('filterForm');
    var kw    = $('kwInput');
    var autos = Array.prototype.slice.call(document.querySelectorAll('.js-auto-submit'));
    var pager = $('resultsPager');
    var prog  = $('programSelect');

    var pageSizeForm   = $('pageSizeForm');
    var pageSizeHidden = $('pageSizeHidden');

    var yearFrom = $('yearFromSelect');
    var yearTo   = $('yearToSelect');

    if (!form) return;

    // Initial sync
    syncPageSizeFormFromFilters(form, pageSizeForm);
    normalizeYears(yearFrom, yearTo);

    // Keep page size inside filter form consistent
    if (pageSizeHidden && pageSizeForm) {
      var pageSizeSelect = pageSizeForm.querySelector('select[name="page_size"]');
      if (pageSizeSelect) pageSizeHidden.value = pageSizeSelect.value;
    }

    var timer;

    function doFetch(resetPage) {
      var pageInput = ensurePageInput(form);
      if (resetPage) pageInput.value = '1';

      if (kw) clampInput(kw, maxQ);

      // sync hidden page_size from the page size dropdown
      if (pageSizeHidden && pageSizeForm) {
        var pageSizeSelect = pageSizeForm.querySelector('select[name="page_size"]');
        if (pageSizeSelect) pageSizeHidden.value = pageSizeSelect.value;
      }

      fetchResults(endpoint, form, { pushUrl: true, scrollTop: true });
      syncPageSizeFormFromFilters(form, pageSizeForm);
    }

    function debounceFetch(ms) {
      clearTimeout(timer);
      timer = setTimeout(function () { doFetch(true); }, ms);
    }

    // Keyword input (debounced)
    if (kw) {
      kw.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          doFetch(true);
        }
      });

      kw.addEventListener('input', function () {
        clampInput(kw, maxQ);
        debounceFetch(400);
      });
    }

    // Filter changes
    autos.forEach(function (el) {
      el.addEventListener('change', function () {
        if (el === yearFrom || el === yearTo) normalizeYears(yearFrom, yearTo);

        // If department changes, reset program to 0 (All Programs in Department)
        if (el.name === 'department_id' && prog) {
          prog.value = '0';
        }

        doFetch(true);
      });
    });

    // Pager click (AJAX)
    if (pager) {
      pager.addEventListener('click', function (e) {
        var a = e.target.closest('a.page-link');
        if (!a) return;

        var href = a.getAttribute('href');
        if (!href || href === '#') return;

        var li = a.closest('.page-item');
        if (li && li.classList.contains('disabled')) return;

        e.preventDefault();

        try {
          var u = new URL(href, window.location.href);
          var p = parseInt(u.searchParams.get('page') || '1', 10);
          if (!p || p < 1) p = 1;

          ensurePageInput(form).value = String(p);

          fetchResults(endpoint, form, {
            pushUrl: true,
            scrollTop: true,
            fallbackHref: href
          });

          syncPageSizeFormFromFilters(form, pageSizeForm);
        } catch (err) {
          window.location.href = href;
        }
      });
    }

    // Log abstract view (delegated, works after AJAX)
    document.addEventListener('click', function (e) {
      var a = e.target.closest('.js-log-abstract');
      if (!a) return;

      var rid = a.getAttribute('data-log-id');
      if (!rid) return;

      try {
        fetch(logEndpoint, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: 'rid=' + encodeURIComponent(rid)
        });
      } catch (e2) {}
    });
  }

  document.addEventListener('DOMContentLoaded', init);

  // Realtime reactivity: auto-refresh results table on research changes
  var _realtimeRefreshTimer;
  document.addEventListener('realtime:research', function () {
    var wrap = document.getElementById('mainContentScroll');
    if (!wrap) return;
    var form = document.getElementById('filterForm');
    if (!form) return;
    var endpoint = wrap.dataset.endpoint || 'head-research_by_department.php';

    clearTimeout(_realtimeRefreshTimer);
    _realtimeRefreshTimer = setTimeout(function () {
      var pageInput = form.querySelector('input[name="page"]');
      if (!pageInput) {
        pageInput = document.createElement('input');
        pageInput.type = 'hidden';
        pageInput.name = 'page';
        form.appendChild(pageInput);
      }
      // Don't reset page - stay on current page
      fetchResults(endpoint, form, { pushUrl: false, scrollTop: false });
    }, 2000);
  });
})();
