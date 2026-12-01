// /dtr/js/pages/search_abstract.js
// Search Abstracts page:
// - Enable/disable Reset button live
// - Scope dropdown handling (active/archived/all)
// - Client-side search + highlight + empty state
// - PDF.js modal rendering
// - Log view POST (rewrite-safe endpoint from data-log-endpoint)

(function () {
  function qs(sel, root) { return (root || document).querySelector(sel); }
  function qsa(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  var page = qs('#searchAbstractPage');
  var logEndpoint = page ? (page.getAttribute('data-log-endpoint') || '') : '';

  // ------- Enable/Disable RESET button (only if something is selected) -------
  (function () {
    var form  = qs('#filterForm');
    var reset = qs('#filterResetBtn');
    if (!form || !reset) return;

    function isDefaultFilters() {
      var statusAll = qs('#status_all', form);
      var tagChecks = qsa('.tag-check', form);
      var anyTag = tagChecks.some(function (cb) { return cb.checked; });
      var statusDefault = statusAll ? statusAll.checked : true;
      return statusDefault && !anyTag;
    }

    function setResetState() {
      var def = isDefaultFilters();
      if (def) {
        reset.classList.add('disabled');
        reset.setAttribute('aria-disabled', 'true');
        reset.setAttribute('tabindex', '-1');
      } else {
        reset.classList.remove('disabled');
        reset.setAttribute('aria-disabled', 'false');
        reset.removeAttribute('tabindex');
      }
    }

    setResetState();
    form.addEventListener('change', setResetState);

    reset.addEventListener('click', function (e) {
      if (reset.classList.contains('disabled') || reset.getAttribute('aria-disabled') === 'true') {
        e.preventDefault();
        e.stopPropagation();
      }
    });
  })();

  // ------- Research scope dropdown (active / archived / all) -------
  (function () {
    var items = qsa('.js-scope-item');
    if (!items.length) return;

    items.forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();

        var view = (a.getAttribute('data-view') || '').trim();
        var url = new URL(window.location.href);
        var sp = url.searchParams;

        if (view === '') sp.delete('view');
        else sp.set('view', view);

        url.search = sp.toString();
        window.location.href = url.toString();
      });
    });
  })();

  // ------- Client-side search (Title / Adviser / Author / Year) -------
  (function () {
    var input    = qs('#searchInput');
    var clearBtn = qs('#clearSearchBtn');
    var cards    = qsa('.result-item');
    var empty    = qs('#noResultsMessage');

    if (!input || !cards.length) return;

    function escapeReg(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

    function unmark(el) {
      if (!el) return;
      // Restore original plain text
      el.innerHTML = el.textContent;
    }

    function mark(el, q) {
      if (!q || !el) return;
      var re = new RegExp('(' + escapeReg(q) + ')', 'gi');
      el.innerHTML = el.textContent.replace(re, '<span class="result-highlight">$1</span>');
    }

    function doSearch() {
      var q = (input.value || '').trim().toLowerCase();
      var any = false;

      cards.forEach(function (card) {
        var titleEl = qs('.js-title', card);
        var yearEl  = qs('.js-year', card);
        var authEl  = qs('.js-authors', card);
        var advEl   = qs('.js-adviser', card);

        [titleEl, yearEl, authEl, advEl].forEach(unmark);

        var hay = (
          (titleEl ? titleEl.textContent : '') + ' ' +
          (advEl   ? advEl.textContent   : '') + ' ' +
          (authEl  ? authEl.textContent  : '') + ' ' +
          (yearEl  ? yearEl.textContent  : '')
        ).toLowerCase();

        var show = !q || hay.indexOf(q) !== -1;
        card.style.display = show ? '' : 'none';

        if (show) {
          any = true;
          mark(titleEl, q);
          mark(yearEl, q);
          mark(authEl, q);
          mark(advEl, q);
        }
      });

      if (empty) empty.style.display = any ? 'none' : '';
    }

    input.addEventListener('input', doSearch);
    input.addEventListener('keypress', function (e) {
      if (e.key === 'Enter') doSearch();
    });

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        input.value = '';
        doSearch();
      });
    }
  })();

  // ------- PDF viewer (View Abstract) + LOG VIEW -------
  document.addEventListener('DOMContentLoaded', function () {
    if (typeof pdfjsLib === 'undefined') return;

    var pdfDoc = null;
    var pdfModal = qs('#pdfModal');
    var canvas = qs('#pdfCanvas');
    if (!pdfModal || !canvas) return;

    var ctx = canvas.getContext('2d');

    function renderPage(num) {
      if (!pdfDoc) return;
      pdfDoc.getPage(num).then(function (page) {
        var container = canvas.parentElement;
        var maxW = container ? container.clientWidth : 900;

        var view1 = page.getViewport({ scale: 1.0 });
        var scale = maxW / view1.width;

        var viewport = page.getViewport({ scale: scale });
        canvas.height = viewport.height;
        canvas.width = viewport.width;

        page.render({ canvasContext: ctx, viewport: viewport });
      });
    }

    pdfModal.addEventListener('show.bs.modal', function (e) {
      var btn = e.relatedTarget;
      if (!btn) return;

      var url = btn.getAttribute('data-pdf') || '';
      var title = btn.getAttribute('data-title') || 'Abstract Preview';
      var rid = parseInt(btn.getAttribute('data-id') || '0', 10);

      var titleSpan = qs('#pdfModalLabel .js-pdf-title');
      if (titleSpan) titleSpan.textContent = title;

      // Log view (best-effort)
      if (logEndpoint && rid > 0) {
        fetch(logEndpoint, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
          body: 'rid=' + encodeURIComponent(rid)
        }).catch(function () {});
      }

      ctx.clearRect(0, 0, canvas.width, canvas.height);

      pdfjsLib.getDocument(url).promise.then(function (pdf) {
        pdfDoc = pdf;
        renderPage(1);
      }).catch(function () {
        alert('Unable to load PDF. Check that the file exists and the path is correct:\n' + url);
      });
    });

    pdfModal.addEventListener('hidden.bs.modal', function () {
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      pdfDoc = null;
    });

    window.addEventListener('resize', function () {
      if (pdfDoc && document.body.classList.contains('modal-open')) {
        renderPage(1);
      }
    });
  });
})();
