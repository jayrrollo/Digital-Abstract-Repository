// /dtr/js/pages/coor-manage_research.js
// Moved from inline JS of coor-manage_research.php

(function () {
  var CFG = window.CoorManageResearch || {};
  var PAGE = CFG.pageName || 'coor-manage_research.php';
  var CURRENT_VIEW = (CFG.view === 'archived') ? 'archived' : 'active';

  /* =========================
     Flash auto-dismiss (~2.5s)
     ========================= */
  document.addEventListener('DOMContentLoaded', function () {
    setTimeout(function () {
      document.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
        try {
          if (typeof $ === 'function' && typeof $(el).alert === 'function') {
            $(el).alert('close');
          } else {
            el.classList.remove('show');
            setTimeout(function () {
              el.parentNode && el.parentNode.removeChild(el);
            }, 150);
          }
        } catch (e) {}
      });
    }, 2500);
  });

  /* =========================
     jQuery / Bootstrap handlers
     ========================= */
  $(function () {

    /* Update file input labels */
    $(document).on('change', '.custom-file-input', function () {
      var fileName = this.files && this.files[0] ? this.files[0].name : 'Choose file';
      $(this).next('.custom-file-label').text(fileName);
    });

    /* Prefill modal on Manage click */
    $(document).on('click', '.btn-manage', function () {
      var b = $(this), m = $('#manageModal');

      // IDs & text fields
      m.find('#m_research_id').val(b.attr('data-id') || '');
      m.find('#m_title').val(b.attr('data-title') || '');
      m.find('#m_authors').val(b.attr('data-authors') || '');
      m.find('#m_year').val(b.attr('data-year') || '');
      m.find('#m_month').val(b.attr('data-month') || '');
      m.find('#m_adviser').val(b.attr('data-adviser') || '');

      // Program select
      var prog = b.attr('data-program') || '';
      $('#m_program_id').val(prog);

      // Normalize status to DB's values
      var raw = (b.attr('data-status') || '').replace(/\s+/g, ' ').trim().toLowerCase();
      var value = (raw === 'publish') ? 'Publish' : 'Unpublish';
      var $sel = m.find('#m_status');
      $sel.prop('disabled', false).removeAttr('readonly').css('pointer-events', 'auto').val(value);

      // Files
      var absRel = b.attr('data-absrel') || '';
      var manRel = b.attr('data-manrel') || '';
      m.find('#m_current_abstract').val(absRel);
      m.find('#m_current_manuscript').val(manRel);

      function baseName(p) { return p ? p.split('/').pop().split('\\').pop() : ''; }

      // Abstract
      m.find('#m_abstractUpload').val('');
      m.find('label[for="m_abstractUpload"]').text(baseName(absRel) || 'Choose abstract PDF');
      if (absRel) {
        $('#m_curAbsWrap').removeClass('d-none');
        $('#currentAbstractName').text(baseName(absRel));
        $('#m_curAbsLink').attr('href', b.attr('data-absurl') || '#');
      } else {
        $('#m_curAbsWrap').addClass('d-none');
      }

      // Manuscript
      m.find('#m_manuscriptUpload').val('');
      m.find('label[for="m_manuscriptUpload"]').text(baseName(manRel) || 'Choose manuscript PDF');
      if (manRel) {
        $('#m_curManWrap').removeClass('d-none');
        $('#currentManuscriptName').text(baseName(manRel));
        $('#m_curManLink').attr('href', b.attr('data-manurl') || '#');
      } else {
        $('#m_curManWrap').addClass('d-none');
      }

      // Tags - clear then apply assigned ones
      $('.tag-check-assign').prop('checked', false);
      var tagsRaw = b.attr('data-tags') || '';
      if (tagsRaw.length) {
        tagsRaw.split(',').forEach(function (id) {
          id = (id || '').trim();
          if (!id) return;
          $('#mtag-' + id).prop('checked', true);
        });
      }

      // Start at step 1
      $('.form-step').addClass('d-none'); $('#step1').removeClass('d-none');
      $('.progress-step').removeClass('active'); $('.progress-step[data-step="1"]').addClass('active');
    });

    /* Ensure select is always interactive when modal shows */
    $('#manageModal').on('shown.bs.modal', function () {
      $('#m_status').prop('disabled', false).removeAttr('readonly').css('pointer-events', 'auto');
    });

    /* Step validation */
    function validateEl($el) {
      if (!$el.length) return true;
      var el = $el[0];
      if (!el.checkValidity()) {
        el.reportValidity();
        $el.focus();
        return false;
      }
      return true;
    }
    function validateManageStep1() {
      if (!validateEl($('#m_title'))) return false;
      if (!validateEl($('#m_authors'))) return false;
      if (!validateEl($('#m_program_id'))) return false;
      if (!validateEl($('#m_year'))) return false;
      if (!validateEl($('#m_status'))) return false;
      if (!validateEl($('#m_adviser'))) return false;
      return true;
    }

    // Next
    $('.next-step').on('click', function () {
      var nextStep = $(this).data('next');
      if (nextStep === 2) {
        if (!validateManageStep1()) return;
      }
      $('.form-step').addClass('d-none');
      $('#step' + nextStep).removeClass('d-none');
      $('.progress-step').removeClass('active');
      $('.progress-step[data-step="' + nextStep + '"]').addClass('active');
    });

    // Prev
    $('.prev-step').on('click', function () {
      var prevStep = $(this).data('prev');
      $('.form-step').addClass('d-none');
      $('#step' + prevStep).removeClass('d-none');
      $('.progress-step').removeClass('active');
      $('.progress-step[data-step="' + prevStep + '"]').addClass('active');
    });

    // File label updates + size validation
    $('#m_abstractUpload, #m_manuscriptUpload').on('change', function () {
      var fileName = (this.files && this.files[0]) ? this.files[0].name : 'Choose file';
      $(this).next('.custom-file-label').text(fileName);

      var file = this.files && this.files[0];
      if (file && file.size > 50 * 1024 * 1024) {
        this.setCustomValidity('File exceeds 50MB limit.');
        this.reportValidity();
      } else {
        this.setCustomValidity('');
      }
    });

    /* =======================================
       AJAX (search & pagination list loader)
       ======================================= */
    function currentRows() {
      return $('#rowsSelectTop').val() || '50';
    }

    function loadList(params) {
      var rows = (params && params.rows) ? params.rows : currentRows();
      var url;

      if (typeof params === 'string') {
        url = params;
        if (url.indexOf('ajax=1') === -1) url += (url.indexOf('?') >= 0 ? '&' : '?') + 'ajax=1';
        if (url.indexOf('view=') === -1) url += '&view=' + encodeURIComponent(CURRENT_VIEW);
        if (url.indexOf('rows=') === -1) url += '&rows=' + encodeURIComponent(rows);
      } else {
        var q = params.q || '';
        var p = params.page || 1;
        url = PAGE + '?ajax=1&view=' + encodeURIComponent(CURRENT_VIEW)
          + '&rows=' + encodeURIComponent(rows)
          + '&q=' + encodeURIComponent(q)
          + '&page=' + encodeURIComponent(p);
      }

      $.getJSON(url, function (resp) {
        if (!resp) return;
        $('#researchTableBody').html(resp.rows || '');
        $('#pager').html(resp.pager || '');
        $('#listTitleKind').text(CURRENT_VIEW === 'active' ? 'Active' : 'Archived');
      });
    }

    var $q = $('#searchInput');
    var $page = $('#pageField');
    var debounceTimer;

    // Debounced live search
    $q.on('input', function () {
      var val = $(this).val();
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(function () {
        $page.val(1);
        loadList({ q: val, page: 1, rows: currentRows() });
        $('#btnClear').prop('disabled', val.trim() === '');

        // keep URL in bar (for reload without losing rows)
        var params = new URLSearchParams(window.location.search);
        params.set('q', val || '');
        params.set('page', '1');
        params.set('rows', currentRows());
        params.set('view', CURRENT_VIEW);
        window.history.replaceState({}, document.title, PAGE + '?' + params.toString());
      }, 600);
    });

    // prevent accidental submit on Enter
    $('#filterForm').on('submit', function (e) {
      e.preventDefault();
      return false;
    });

    // Clear
    $('#btnClear').on('click', function () {
      $q.val(''); $page.val(1); $(this).prop('disabled', true);
      loadList({ q: '', page: 1, rows: currentRows() });

      var params = new URLSearchParams(window.location.search);
      params.set('q', '');
      params.set('page', '1');
      params.set('rows', currentRows());
      params.set('view', CURRENT_VIEW);
      window.history.replaceState({}, document.title, PAGE + '?' + params.toString());
    });

    // Pager click
    $('#pager').on('click', 'a.page-link', function (e) {
      var href = $(this).attr('href');
      if (!href || href === '#') return;
      e.preventDefault();

      var qv = $q.val();
      var url = href;

      if (url.indexOf('q=') === -1) url += (url.indexOf('?') >= 0 ? '&' : '?') + 'q=' + encodeURIComponent(qv);
      if (url.indexOf('view=') === -1) url += (url.indexOf('?') >= 0 ? '&' : '?') + 'view=' + encodeURIComponent(CURRENT_VIEW);
      if (url.indexOf('rows=') === -1) url += (url.indexOf('?') >= 0 ? '&' : '?') + 'rows=' + encodeURIComponent(currentRows());

      loadList(url);

      var pgAttr = $(this).attr('data-page');
      if (pgAttr) $('#pageField').val(pgAttr);
    });

    // View pills (Active/Archived)
    $('#viewTabs').on('click', 'a.nav-link', function (e) {
      e.preventDefault();

      var v = ($(this).data('view') === 'archived') ? 'archived' : 'active';
      if (v === CURRENT_VIEW) return;

      CURRENT_VIEW = v;
      $('#viewField').val(v);

      $('#viewTabs a.nav-link').removeClass('active');
      $(this).addClass('active');

      $('#pageField').val(1);
      loadList({ q: $q.val(), page: 1, rows: currentRows() });

      var params = new URLSearchParams(window.location.search);
      params.set('view', v);
      params.set('q', $q.val() || '');
      params.set('page', '1');
      params.set('rows', currentRows());
      window.history.replaceState({}, document.title, PAGE + '?' + params.toString());
    });

    // ROWS change
    $('#rowsSelectTop').on('change', function () {
      var val = $(this).val();
      $('#pageField').val(1);
      loadList({ q: $q.val(), page: 1, rows: val });

      var params = new URLSearchParams(window.location.search);
      params.set('rows', val);
      params.set('page', '1');
      params.set('q', $q.val() || '');
      params.set('view', CURRENT_VIEW);
      window.history.replaceState({}, document.title, PAGE + '?' + params.toString());

      // update fallback nav links
      $('.nav-pills .nav-link').each(function () {
        var href = this.getAttribute('href') || '';
        if (!href) return;

        var base = href.split('?')[0];
        var p = new URLSearchParams(href.split('?')[1] || '');
        p.set('rows', val);
        p.set('q', $q.val() || '');
        this.setAttribute('href', base + '?' + p.toString());
      });
    });

    // Manage Tags modal - open correct tab from hash
    if (window.location.hash === '#manage-tags' || window.location.hash === '#manage-tags-add') {
      $('#manageTagsModal').modal('show');
      $('#tagsTab a[href="#tabAdd"]').tab('show');
      history.replaceState("", document.title, window.location.pathname + window.location.search);
    }
    if (window.location.hash === '#manage-tags-rename') {
      $('#manageTagsModal').modal('show');
      $('#tagsTab a[href="#tabRename"]').tab('show');
      history.replaceState("", document.title, window.location.pathname + window.location.search);
    }

    // Rename tab helper
    $('#rename_tag_select').on('change', function () {
      var name = $(this).find(':selected').data('name') || '';
      $('#rename_tag_input').val(name);
    });

    /* =========================
       Year: strip non-digits, clamp on blur
       ========================= */
    var $mYear = $('#m_year');
    var minMY = 2000;
    var maxMY = parseInt($mYear.attr('max'), 10) || (new Date().getFullYear());

    $mYear.on('input', function () {
      this.value = this.value.replace(/[^0-9]/g, '');
    });

    $mYear.on('blur', function () {
      var v = parseInt(this.value, 10);
      if (isNaN(v) || this.value === '') return;
      if (v < minMY) this.value = minMY;
      if (v > maxMY) this.value = maxMY;
    });

    /* =========================
       Realtime reactivity: auto-refresh table on research changes
       ========================= */
    document.addEventListener('realtime:research', function (e) {
      if ($('#manageModal').hasClass('show')) return;
      if (window._realtimeResearchTimer) clearTimeout(window._realtimeResearchTimer);
      window._realtimeResearchTimer = setTimeout(function () {
        loadList({ q: $q.val(), page: $page.val(), rows: currentRows() });
      }, 2000);
    });
  });

  /* JavaScript: helper for CTA in empty state */
  window.switchToAddTab = function () {
    $('#tagsTab a[href="#tabAdd"]').tab('show');
  };
})();
