// /dtr/js/pages/head-department_manage.js
// JS extracted from head-department_manage.php (Bootstrap 4 + jQuery)
// Handles:
// - Fill modals (edit dept/program)
// - Add Program prefill/lock department
// - Page size "Show N"
// - Confirm modal for enable/disable
// - Auto-dismiss alerts

(function () {
  if (typeof window.jQuery !== 'function') return;
  var $ = window.jQuery;

  // Fill edit department modal
  $(document).on('click', '[data-target="#editDepartmentModal"]', function () {
    var t = $(this);
    $('#edit_department_id').val(t.data('dept-id'));
    $('#edit_department_name').val(t.data('dept-name'));
  });

  // Add Program Modal (prefill + lock department when launched from Manage menu)
  $('#addProgramModal').on('show.bs.modal', function (e) {
    var btn = $(e.relatedTarget);
    var deptId = btn && btn.data('dept-id');
    var deptName = btn && btn.data('dept-name');

    var $sel = $('#program_department');
    var $hint = $('#program_dept_hint');
    var $hidden = $('#program_department_hidden');

    if (deptId) {
      $sel.val(String(deptId)).prop('disabled', true);
      $hidden.val(String(deptId));
      $hint.text('Adding under: ' + (deptName || 'Selected Department'));
    } else {
      $sel.prop('disabled', false).val('');
      $hidden.val('');
      $hint.text('');
    }
  });

  $('#addProgramModal').on('hidden.bs.modal', function () {
    var f = document.getElementById('addProgramForm');
    if (f) f.reset();
    $('#program_department').prop('disabled', false);
    $('#program_department_hidden').val('');
    $('#program_dept_hint').text('');
  });

  // Fill edit program modal (department is read-only text)
  $(document).on('click', '[data-target="#editProgramModal"]', function () {
    var t = $(this);
    $('#edit_program_id').val(t.data('prog-id'));
    $('#edit_program_name').val(t.data('prog-name'));
    $('#edit_program_department_name').val(t.data('prog-dept-name') || '');
    $('#edit_program_department').val(String(t.data('prog-dept-id') || ''));
  });

  // Show dropdown -> server-side redirect
  $(document).on('change', '#deptPageSize', function () {
    var params = new URLSearchParams(window.location.search);
    params.set('show', this.value);
    params.delete('dept_page');
    window.location.href = '?' + params.toString();
  });

  // Guard: ensure program ID present before submit (edit)
  $('#editProgramForm').on('submit', function (e) {
    if (!$('#edit_program_id').val()) {
      e.preventDefault();
      alert('Missing program ID. Please click Edit again.');
    }
  });

  // Confirm modal helper
  function setConfirmModal(opts) {
    // opts: {action, kind, id, name, deptName}
    var action = opts.action || '';
    var name = opts.name || '-';

    // reset hidden fields
    $('#confirmActionInput').val(action);
    $('#confirmDeptId').val('');
    $('#confirmProgramId').val('');

    if (opts.kind === 'dept') $('#confirmDeptId').val(String(opts.id || ''));
    if (opts.kind === 'program') $('#confirmProgramId').val(String(opts.id || ''));

    var title = 'Confirm';
    var bodyHtml = '';
    var headerClass = 'bg-secondary text-white';
    var btnClass = 'btn-secondary';
    var btnText = 'Confirm';
    var icon = 'fas fa-question-circle';

    function esc(s) { return $('<div>').text(s || '').html(); }

    if (action === 'disable_department') {
      title = 'Disable Department';
      icon = 'fas fa-ban';
      headerClass = 'bg-warning text-dark';
      btnClass = 'btn-warning';
      btnText = 'Disable';
      bodyHtml =
        "<p class='mb-2'>Disable <strong>" + esc(name) + "</strong>?</p>" +
        "<small class='text-muted'>This will also disable all programs under this department.</small>";
    } else if (action === 'enable_department') {
      title = 'Enable Department';
      icon = 'fas fa-check';
      headerClass = 'bg-success text-white';
      btnClass = 'btn-success';
      btnText = 'Enable';
      bodyHtml =
        "<p class='mb-2'>Enable <strong>" + esc(name) + "</strong>?</p>" +
        "<small class='text-muted'>Programs will remain as-is. Enable programs individually if needed.</small>";
    } else if (action === 'disable_program') {
      title = 'Disable Program';
      icon = 'fas fa-ban';
      headerClass = 'bg-warning text-dark';
      btnClass = 'btn-warning';
      btnText = 'Disable';
      bodyHtml =
        "<p class='mb-2'>Disable <strong>" + esc(name) + "</strong>?</p>" +
        (opts.deptName ? "<small class='text-muted'>Department: " + esc(opts.deptName) + "</small>" : "");
    } else if (action === 'enable_program') {
      title = 'Enable Program';
      icon = 'fas fa-check';
      headerClass = 'bg-success text-white';
      btnClass = 'btn-success';
      btnText = 'Enable';
      bodyHtml =
        "<p class='mb-2'>Enable <strong>" + esc(name) + "</strong>?</p>" +
        (opts.deptName ? "<small class='text-muted'>Department: " + esc(opts.deptName) + "</small>" : "");
    }

    $('#confirmActionLabel i').attr('class', icon + ' mr-2');
    $('#confirmActionTitle').text(title);
    $('#confirmActionBody').html(bodyHtml);

    $('#confirmActionHeader')
      .attr('class', 'modal-header ' + headerClass);

    $('#confirmActionSubmit')
      .removeClass('btn-warning btn-success btn-secondary btn-danger btn-primary')
      .addClass(btnClass)
      .text(btnText);
  }

  // Open confirm modal
  $(document).on('click', '.js-confirm-action', function () {
    var $t = $(this);
    setConfirmModal({
      action: $t.data('action'),
      kind: $t.data('kind'),
      id: $t.data('id'),
      name: $t.data('name'),
      deptName: $t.data('dept-name') || ''
    });
    $('#confirmActionModal').modal('show');
  });

  // Auto-dismiss flash alerts after 2 seconds
  $(function () {
    setTimeout(function () {
      try {
        $('.alert.alert-dismissible').alert('close');
      } catch (e) {
        $('.alert.alert-dismissible').remove();
      }
    }, 2000);
  });

})();
