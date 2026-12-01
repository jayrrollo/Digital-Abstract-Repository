// /dtr/js/pages/coor-upload_research.js
// Moved from inline JS of coor-upload_research.php
// ✅ FIX: prevents same filename from being used for Abstract and Manuscript before submit

(function () {
  var CFG = window.CoorUploadResearch || {};
  var AJAX_ENDPOINT = CFG.ajaxEndpoint || window.location.pathname;

  $(function () {

    // Auto-dismiss flashes after ~2s (page-level)
    setTimeout(function () {
      $('.alert.auto-dismiss').fadeTo(300, 0).slideUp(200, function () { $(this).remove(); });
    }, 2000);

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

    /* =========================
       Live title duplicate check
       ========================= */
    var titleIsUnique = true;
    var titleCheckTimer = null;
    var $titleInput = $('#titleInput');
    var $titleDupMsg = $('#titleDuplicateMsg');

    function runTitleCheck() {
      var val = ($titleInput.val() || '').trim();

      titleIsUnique = true;
      $titleInput.removeClass('is-invalid');
      $titleDupMsg.addClass('d-none');

      if (!val.length) return;
      if (val.length < 3) return;

      if (titleCheckTimer) clearTimeout(titleCheckTimer);
      titleCheckTimer = setTimeout(function () {
        $.getJSON(AJAX_ENDPOINT, { ajax: 'check_title', title: val }, function (resp) {
          if (!resp) return;
          if (resp.exists) {
            titleIsUnique = false;
            $titleInput.addClass('is-invalid');
            $titleDupMsg.removeClass('d-none');
          } else {
            titleIsUnique = true;
            $titleInput.removeClass('is-invalid');
            $titleDupMsg.addClass('d-none');
          }
        });
      }, 400);
    }

    $titleInput.on('input', runTitleCheck);
    $titleInput.on('blur', runTitleCheck);

    /* =========================
       Wizard step validation
       ========================= */
    function validateStep1() {
      var $title = $('[name="title"]');
      var $authors = $('[name="authors"]');

      if (!validateEl($title)) return false;

      // Synchronous duplicate check to prevent double-click bypass
      var val = ($titleInput.val() || '').trim();
      if (val.length >= 3) {
        var dup = false;
        $.ajax({
          url: AJAX_ENDPOINT,
          data: { ajax: 'check_title', title: val },
          dataType: 'json',
          async: false,
          success: function (resp) { if (resp && resp.exists) dup = true; }
        });

        if (dup) {
          titleIsUnique = false;
          $titleInput.addClass('is-invalid');
          $titleDupMsg.removeClass('d-none');
        } else {
          titleIsUnique = true;
          $titleInput.removeClass('is-invalid');
          $titleDupMsg.addClass('d-none');
        }
      }

      if (!titleIsUnique) {
        $title.focus();
        return false;
      }

      if (!validateEl($authors)) return false;
      return true;
    }

    function validateStep2() {
      return validateEl($('[name="program_id"]')) &&
        validateEl($('[name="adviser"]')) &&
        validateEl($('[name="year"]')) &&
        validateEl($('[name="publish_status"]'));
    }

    var MAX_PDF_BYTES = 50 * 1024 * 1024; // 50MB (must match PHP MAX_PDF_BYTES)

    function formatBytes(bytes) {
      if (bytes >= 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1) + 'MB';
      if (bytes >= 1024) return (bytes / 1024).toFixed(1) + 'KB';
      return bytes + 'B';
    }

    function checkFileSize(file) {
      return file && file.size > MAX_PDF_BYTES ? 'File exceeds 50MB limit (' + formatBytes(file.size) + ').' : '';
    }

    // ✅ FIX: client-side validation for file pair
    function clearPdfPairValidity() {
      var abs = $('#abstractUpload')[0];
      var man = $('#manuscriptUpload')[0];
      if (abs) abs.setCustomValidity('');
      if (man) man.setCustomValidity('');
    }

    function validateStep3() {
      clearPdfPairValidity();

      var $abs = $('#abstractUpload');
      var $man = $('#manuscriptUpload');

      if (!validateEl($abs)) return false;
      if (!validateEl($man)) return false;

      var absFile = ($abs[0] && $abs[0].files && $abs[0].files[0]) ? $abs[0].files[0] : null;
      var manFile = ($man[0] && $man[0].files && $man[0].files[0]) ? $man[0].files[0] : null;

      // Abstract is required; Manuscript is optional — only present when
      // the coordinator actually chose a file for it.
      if (!absFile) return false;

      var absErr = checkFileSize(absFile);
      if (absErr) {
        $abs[0].setCustomValidity(absErr);
        $abs[0].reportValidity();
        $abs.focus();
        return false;
      }

      if (manFile) {
        var manErr = checkFileSize(manFile);
        if (manErr) {
          $man[0].setCustomValidity(manErr);
          $man[0].reportValidity();
          $man.focus();
          return false;
        }

        var absName = (absFile.name || '').trim().toLowerCase();
        var manName = (manFile.name || '').trim().toLowerCase();

        if (absName && manName && absName === manName) {
          $man[0].setCustomValidity('Abstract PDF and Manuscript PDF cannot have the same filename.');
          $man[0].reportValidity();
          $man.focus();
          return false;
        }
      }

      return true;
    }

    function goToStep(step) {
      $('.form-step').addClass('d-none');
      $('#step' + step).removeClass('d-none');
      $('.progress-step').removeClass('active');
      $('.progress-step[data-step="' + step + '"]').addClass('active');
      $('#addResearchModal .modal-body').scrollTop(0);
    }

    $('.next-step').on('click', function () {
      var next = $(this).data('next');

      if (next === 2) {
        if (!validateStep1()) return;
      } else if (next === 3) {
        if (!validateStep2()) return;
      }

      goToStep(next);
    });

    $('.prev-step').on('click', function () {
      var prev = $(this).data('prev');
      goToStep(prev);
    });

    /* =========================
       File inputs: label + preview
       ========================= */
    $('#abstractUpload, #manuscriptUpload').on('change', function () {
      clearPdfPairValidity();

      var fileName = (this.files && this.files[0]) ? this.files[0].name : 'Choose file';
      $(this).next('.custom-file-label').text(fileName);

      var pv = '#' + this.id + 'Preview';
      if ($(pv).length) {
        if (this.files && this.files[0]) {
          $(pv).removeClass('d-none').find('.file-name').text(fileName);
        } else {
          $(pv).addClass('d-none');
        }
      }

      // ✅ FIX: immediate file-size + same-name warning while selecting files
      var abs = $('#abstractUpload')[0];
      var man = $('#manuscriptUpload')[0];
      var absFile = (abs && abs.files && abs.files[0]) ? abs.files[0] : null;
      var manFile = (man && man.files && man.files[0]) ? man.files[0] : null;

      // Check size of the file just selected
      var self = this;
      var selfFile = (self.files && self.files[0]) ? self.files[0] : null;
      if (selfFile) {
        var sizeErr = checkFileSize(selfFile);
        if (sizeErr) {
          self.setCustomValidity(sizeErr);
          self.reportValidity();
          return;
        }
      }

      if (absFile && manFile) {
        var absName = (absFile.name || '').trim().toLowerCase();
        var manName = (manFile.name || '').trim().toLowerCase();

        if (absName && manName && absName === manName) {
          man.setCustomValidity('Abstract PDF and Manuscript PDF cannot have the same filename.');
          man.reportValidity();
        }
      }
    });

    $(document).on('click', '.remove-file', function () {
      clearPdfPairValidity();

      var wrap = $(this).closest('.file-preview');
      var inputId = (wrap.attr('id') || '').replace('Preview', '');
      $('#' + inputId).val('').next('.custom-file-label').text('Choose file');
      wrap.addClass('d-none');
    });

    /* =========================
       Tags selection: chips + remove
       ========================= */
    function updateSelectedTags() {
      var c = $('#selectedTagsContainer');
      c.empty();

      var sel = $('.tag-check:checked');
      if (!sel.length) {
        c.html('<small class="text-muted">No tags selected</small>');
        return;
      }

      sel.each(function () {
        var id = $(this).val();
        var name = $(this).next('.tag-pill').text().trim();
        c.append(
          '<div class="selected-tag">' +
          $('<div>').text(name).html() +
          '<span class="remove-tag" data-tag-id="' + id + '"><i class="fas fa-times"></i></span>' +
          '</div>'
        );
      });
    }

    $(document).on('change', '.tag-check', updateSelectedTags);

    $(document).on('click', '.remove-tag', function () {
      var id = $(this).data('tag-id');
      $('#tag-' + id).prop('checked', false).trigger('change');
    });

    $('#clearTagsBtn').on('click', function () {
      $('.tag-check').prop('checked', false);
      updateSelectedTags();
      $(this).blur(); // remove focus glow
    });

    updateSelectedTags();

    /* =========================
       Year clamp (2000..max) – text input
       ========================= */
    var $year = $('[name="year"]');
    var minY = 2000;
    var maxY = parseInt($year.attr('max'), 10) || (new Date().getFullYear());

    $year.on('input', function () {
      this.value = this.value.replace(/[^0-9]/g, '');
    });

    $year.on('blur', function () {
      var v = parseInt(this.value, 10);
      if (isNaN(v) || this.value === '') return;
      if (v < minY) this.value = minY;
      if (v > maxY) this.value = maxY;
    });

    /* =========================
       Rows dropdown (server-side pagination)
       ========================= */
    var $rowsSelect = $('#rowsSelect');
    if ($rowsSelect.length) {
      $rowsSelect.on('change', function () {
        var v = this.value;
        var params = new URLSearchParams(window.location.search);
        params.set('rows', v);
        params.delete('coor_page');
        window.location.href = '?' + params.toString();
      });
    }

    /* =========================
       Modal reset behavior
       - X close: reset wizard
       - Backdrop: keep data
       ========================= */
    function resetWizardToStep1() {
      var form = $('#uploadForm')[0];
      if (form) form.reset();

      // Reset tags
      $('#selectedTagsContainer').html('<small class="text-muted">No tags selected</small>');
      $('.tag-check').prop('checked', false);

      // Reset file inputs
      $('#abstractUpload').val('').next('.custom-file-label').text('Choose abstract PDF');
      $('#manuscriptUpload').val('').next('.custom-file-label').text('Choose manuscript PDF');
      $('#abstractUploadPreview, #manuscriptUploadPreview').addClass('d-none');

      // Reset duplicate title UI
      titleIsUnique = true;
      $titleInput.removeClass('is-invalid');
      $titleDupMsg.addClass('d-none');

      // ✅ FIX: reset file custom validity
      clearPdfPairValidity();

      // Reset steps
      goToStep(1);
    }

    var closedByX = false;
    $('#addResearchModal').on('click', '.close', function () {
      closedByX = true;
    });

    $('#addResearchModal').on('hidden.bs.modal', function () {
      if (closedByX) {
        resetWizardToStep1();
        closedByX = false;
      }
    });

    /* =========================
       Add Tag modal (AJAX create + UI append)
       ========================= */
    function showTagModalAlert(type, msg) {
      var area = $('#tagModalAlertArea');
      if (!area.length) return;

      var cls = (type === 'success') ? 'success' : (type === 'warning') ? 'warning' : 'danger';
      var html = '<div class="alert alert-' + cls + ' fade show auto-dismiss" role="alert">'
        + $('<div>').text(msg || '').html()
        + '</div>';
      area.html(html);

      setTimeout(function () {
        area.find('.alert.auto-dismiss').fadeTo(300, 0).slideUp(200, function () { $(this).remove(); });
      }, 2000);
    }

    function addTagToUI(tag) {
      if (!tag || !tag.id) return;

      // mini list
      var mini = $('#tagListMini');
      if (mini.length) {
        if (mini.find('.text-muted').length) mini.empty();
        mini.append(
          '<span class="badge badge-info badge-pill px-3 py-2">'
          + '<i class="fas fa-tag mr-1 small"></i>' + $('<div>').text(tag.tag_name).html()
          + '</span>'
        );
      }

      // upload tag cloud
      var cloud = $('#uploadTagsCloud');
      if (cloud.length) {
        var tid = parseInt(tag.id, 10);
        var safeName = $('<div>').text(tag.tag_name || '').html();

        var html = ''
          + '<div class="tag-item" data-tag-id="' + tid + '">'
          + '  <input type="checkbox" class="tag-check" id="tag-' + tid + '" name="tag_ids[]" value="' + tid + '" checked>'
          + '  <label class="tag-pill" for="tag-' + tid + '"><i class="fas fa-tag mr-1"></i>' + safeName + '</label>'
          + '</div>';

        cloud.append(html);
        updateSelectedTags();
      }
    }

    $('#manageTagsModal').on('show.bs.modal', function () {
      $('#newTagName').val('').removeClass('is-invalid');
      $('#tagModalAlertArea').empty();
    });

    $('#createTagAjaxForm').on('submit', function (e) {
      e.preventDefault();

      var $inp = $('#newTagName');
      var name = ($inp.val() || '').trim();

      if (!name) {
        $inp.addClass('is-invalid');
        showTagModalAlert('danger', 'Tag name is required.');
        return false;
      }

      $inp.removeClass('is-invalid');

      $.ajax({
        url: AJAX_ENDPOINT + (AJAX_ENDPOINT.indexOf('?') >= 0 ? '&' : '?') + 'ajax=create_tag',
        method: 'POST',
        dataType: 'json',
        data: { tag_name: name },
        success: function (resp) {
          if (!resp || !resp.success) {
            showTagModalAlert('danger', (resp && resp.message) ? resp.message : 'Failed to add tag.');
            return;
          }
          showTagModalAlert('success', 'Tag added successfully.');
          addTagToUI(resp.tag);
          $inp.val('');
        },
        error: function (xhr) {
          var msg = 'Network/Server error while adding tag.';
          try {
            if (xhr && xhr.responseText) {
              msg += ' (' + xhr.status + ')';
              var t = ('' + xhr.responseText).replace(/\s+/g, ' ').trim();
              if (t.length) msg += ' ' + t.substring(0, 180);
            }
          } catch (e) {}
          showTagModalAlert('danger', msg);
        }
      });

      return false;
    });

    $('#manageTagsModal').on('hidden.bs.modal', function () {
      updateSelectedTags();
    });

    // ✅ FIX: final submit guard for all steps, especially files
    $('#uploadForm').on('submit', function (e) {
      if (!validateStep1() || !validateStep2() || !validateStep3()) {
        e.preventDefault();
        return false;
      }
      return true;
    });

    /* =========================
       Reopen modal if server error
       ========================= */
    if (CFG.reopenModal) {
      $('#addResearchModal').modal('show');
      goToStep(parseInt(CFG.errorStep || 1, 10));
    }

  });
})();
