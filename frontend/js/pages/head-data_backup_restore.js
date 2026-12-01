(function () {
  var CFG = window.HeadDbBackupRestore || {};
  var AUTO_MS = parseInt(CFG.autoDismissMs || 2500, 10);

  document.addEventListener('DOMContentLoaded', function () {

    setTimeout(function () {
      var el = document.getElementById('pageFlash');
      if (!el) return;
      try {
        if (window.jQuery && typeof $(el).alert === 'function') $(el).alert('close');
        else el.remove();
      } catch (e) {
        try { el.remove(); } catch (e2) { if (el && el.parentNode) el.parentNode.removeChild(el); }
      }
    }, AUTO_MS);

    var input = document.getElementById('importFile');
    var form = document.getElementById('restoreForm');
    var backupForm = document.getElementById('backupForm');
    var label = input ? input.nextElementSibling : null;

    var confirmBtn = document.getElementById('confirmRestoreBtn');
    var ack = document.getElementById('confirmAck');

    var passwordInput = document.getElementById('passwordInput');
    var confirmPwBtn = document.getElementById('confirmPasswordBtn');

    var pendingForm = null;

    function setLabel(name) {
      if (label) label.textContent = name || 'Choose .sql file';
    }

    function showValidation(msgHtml) {
      var el = document.getElementById('uploadValidationText');
      if (el) el.innerHTML = msgHtml;
      if (window.jQuery) $('#uploadValidationModal').modal('show');
    }

    function resetConfirmState() {
      if (ack) ack.checked = false;
      if (confirmBtn) confirmBtn.disabled = true;
    }

    function resetPasswordModal() {
      if (passwordInput) passwordInput.value = '';
    }

    if (ack && confirmBtn) {
      ack.addEventListener('change', function () {
        confirmBtn.disabled = !this.checked;
      });
    }

    if (input) {
      input.addEventListener('change', function () {
        var fileName = (this.files && this.files[0]) ? this.files[0].name : '';
        setLabel(fileName);

        if (!fileName) return;

        if (!fileName.toLowerCase().endsWith('.sql')) {
          showValidation("Invalid file type. Please upload a <code>.sql</code> file only.");
          this.value = '';
          setLabel('');
        }
      });
    }

    if (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();

        if (!input || !input.files || !input.files[0]) {
          showValidation("Please choose a <code>.sql</code> file before importing.");
          return;
        }

        var fileName = input.files[0].name || '';
        if (!fileName.toLowerCase().endsWith('.sql')) {
          showValidation("Invalid file type. Please upload a <code>.sql</code> file only.");
          input.value = '';
          setLabel('');
          return;
        }

        var info = document.getElementById('confirmFileName');
        if (info) info.textContent = 'Selected file: ' + fileName;

        resetConfirmState();
        if (window.jQuery) $('#restoreConfirmModal').modal('show');
      });
    }

    if (confirmBtn) {
      confirmBtn.addEventListener('click', function () {
        if (ack && !ack.checked) return;

        if (window.jQuery) $('#restoreConfirmModal').modal('hide');
        pendingForm = form;
        setTimeout(function () {
          resetPasswordModal();
          if (window.jQuery) $('#passwordConfirmModal').modal('show');
        }, 200);
      });
    }

    if (backupForm) {
      backupForm.addEventListener('submit', function (e) {
        e.preventDefault();
        pendingForm = backupForm;
        resetPasswordModal();
        if (window.jQuery) $('#passwordConfirmModal').modal('show');
      });
    }

    if (confirmPwBtn) {
      confirmPwBtn.addEventListener('click', function () {
        var pw = passwordInput ? passwordInput.value : '';
        if (!pw || !pendingForm) return;

        var pwHidden = pendingForm.querySelector('input[name="password"]');
        if (pwHidden) pwHidden.value = pw;

        if (window.jQuery) $('#passwordConfirmModal').modal('hide');
        setTimeout(function () {
          pendingForm.submit();
        }, 150);
      });
    }

    if (window.jQuery) {
      $('#restoreConfirmModal').on('hidden.bs.modal', function () {
        resetConfirmState();
      });

      $('#passwordConfirmModal').on('hidden.bs.modal', function () {
        resetPasswordModal();
        pendingForm = null;
      });
    }

  });
})();