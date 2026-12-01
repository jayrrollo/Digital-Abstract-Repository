/* js/pages/head-manage_accounts.js */
(function () {
  "use strict";

  // Read config injected by PHP
  const CFG = window.HEAD_MANAGE_ACCOUNTS || {};
  const openGeneral = CFG.openGeneral || null;
  const shouldOpenAddModal = !!CFG.shouldOpenAddModal;

  const PAGE_ENDPOINT =
    (CFG.ajax && (CFG.ajax.resetTemp || CFG.ajax.usernameCheck)) ||
    "head-manage_accounts.php";

  const GEN_ENDPOINT =
    (CFG.ajax && CFG.ajax.generator) || "includes/account_credentials.php";

  const hasJQ = typeof window.$ !== "undefined";

  // ✅ pending reset info (for confirm modal)
  let pendingResetTemp = null;

  // ------------------------------------------------------------
  // Helpers
  // ------------------------------------------------------------
  function closeOpenDropdown(btn) {
    const dd = btn.closest(".dropdown");
    if (!dd) return;
    const menu = dd.querySelector(".dropdown-menu");
    if (menu) menu.classList.remove("show");
    const toggler = dd.querySelector(".dropdown-toggle");
    if (toggler) toggler.classList.remove("show");
  }

  function legacyCopy(input) {
    input.select();
    input.setSelectionRange(0, 99999);
    try {
      document.execCommand("copy");
      flashHint("Copied to clipboard!");
    } catch (e) {
      flashHint("Press Ctrl/Cmd+C to copy.");
    }
  }

  function flashHint(msg) {
    const h = document.getElementById("tempPwHint");
    if (!h) return;
    const orig = h.dataset.origText || h.textContent;
    h.dataset.origText = orig;
    h.textContent = msg;
    setTimeout(function () {
      h.textContent = h.dataset.origText;
    }, 1500);
  }

  // ------------------------------------------------------------
  // Phone validation
  // ------------------------------------------------------------
  const PH_PHONE_REGEX = /^\+63\d{10}$/;

  function sanitizePhone(value) {
    value = (value || "").replace(/\s+/g, "");
    if (value.startsWith("+63")) {
      return "+63" + value.slice(3).replace(/\D/g, "").slice(0, 10);
    }
    if (value.startsWith("0")) {
      return "+63" + value.slice(1).replace(/\D/g, "").slice(0, 10);
    }
    value = value.replace(/\D/g, "");
    if (value.length === 10 || value.length === 11) {
      if (value.length === 11 && value[0] === "0") value = value.slice(1);
      return "+63" + value.slice(0, 10);
    }
    return "+63" + value.slice(0, 10);
  }

  function findInvalidFeedback(inputEl) {
    const group = inputEl.closest(".input-group");
    if (!group) {
      return inputEl.nextElementSibling &&
        inputEl.nextElementSibling.classList.contains("invalid-feedback")
        ? inputEl.nextElementSibling
        : null;
    }
    let sib = group.nextElementSibling;
    while (sib && !sib.classList.contains("invalid-feedback")) {
      sib = sib.nextElementSibling;
    }
    return sib || null;
  }

  function setInvalid(el, invalid) {
    const fb = findInvalidFeedback(el);
    if (invalid) {
      el.classList.add("is-invalid");
      if (fb) fb.classList.add("d-block");
    } else {
      el.classList.remove("is-invalid");
      if (fb) fb.classList.remove("d-block");
    }
  }

  function validatePhoneInput(el) {
    el.value = sanitizePhone(el.value);
    const ok = PH_PHONE_REGEX.test(el.value);
    setInvalid(el, !ok);
  }

  // ------------------------------------------------------------
  // Password validation + hints
  // ------------------------------------------------------------
  const PW_REGEX = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/;

  function pwRulesCheck(str) {
    return {
      length: str.length >= 8,
      upper: /[A-Z]/.test(str),
      lower: /[a-z]/.test(str),
      number: /\d/.test(str),
      special: /[\W_]/.test(str),
    };
  }

  function updatePwHintsForInput(inputEl) {
    if (!inputEl) return;
    const form = inputEl.closest("form");
    if (!form) return;
    const box = form.querySelector("[data-pw-hints]");
    if (!box) return;

    const strengthBox = form.querySelector(".password-strength");
    const barInner = strengthBox
      ? strengthBox.querySelector("[data-strength-inner]")
      : null;
    const barText = strengthBox
      ? strengthBox.querySelector("[data-strength-text]")
      : null;

    const val = inputEl.value || "";
    const rules = pwRulesCheck(val);
    const items = box.querySelectorAll("li[data-rule]");
    let satisfied = 0;

    items.forEach(function (li) {
      const ruleName = li.getAttribute("data-rule");
      if (!ruleName || typeof rules[ruleName] === "undefined") return;
      if (rules[ruleName]) {
        satisfied++;
        li.classList.add("password-ok");
        li.classList.remove("text-muted");
      } else {
        li.classList.remove("password-ok");
        li.classList.add("text-muted");
      }
    });

    const label = box.querySelector("[data-pw-label]");
    let text = "Weak Password";
    let cls = "text-muted";

    if (val.length === 0) {
      text = "Weak Password";
      cls = "text-muted";
    } else if (satisfied <= 2) {
      text = "Weak Password";
      cls = "text-danger";
    } else if (satisfied >= 3 && satisfied <= 4) {
      text = "Fair Password";
      cls = "text-warning";
    } else if (satisfied === 5) {
      text = "Strong Password";
      cls = "text-success";
    }

    if (label) {
      label.textContent = text;
      label.className = "pw-label " + cls;
    }

    if (barInner || barText) {
      let level = 0;
      if (!val.length) level = 0;
      else if (satisfied <= 2) level = 1;
      else if (satisfied >= 3 && satisfied <= 4) level = 2;
      else if (satisfied === 5) level = 3;

      const widths = [0, 33, 66, 100];
      const colors = ["#e9ecef", "#dc3545", "#fd7e14", "#28a745"];

      if (barInner) {
        barInner.style.width = widths[level] + "%";
        barInner.style.backgroundColor = colors[level];
      }
      if (barText) {
        barText.textContent = val.length === 0 ? "Password strength" : text;
        barText.className = "strength-text small " + (cls || "text-muted");
      }
    }
  }

  function resetPwHintsForForm(form) {
    if (!form) return;
    const box = form.querySelector("[data-pw-hints]");
    if (!box) return;

    const label = box.querySelector("[data-pw-label]");
    if (label) {
      label.textContent = "Weak Password";
      label.className = "pw-label text-muted";
    }

    const items = box.querySelectorAll("li[data-rule]");
    items.forEach(function (li) {
      li.classList.remove("password-ok", "text-success");
      li.classList.add("text-muted");
    });

    const strengthBox = form.querySelector(".password-strength");
    if (strengthBox) {
      const inner = strengthBox.querySelector("[data-strength-inner]");
      const txt = strengthBox.querySelector("[data-strength-text]");
      if (inner) {
        inner.style.width = "0";
        inner.style.backgroundColor = "#e9ecef";
      }
      if (txt) {
        txt.textContent = "Password strength";
        txt.className = "strength-text small text-muted";
      }
    }
  }

  function checkConfirm(confirmEl) {
    const mainId = confirmEl.dataset.main;
    const mainEl = mainId ? document.getElementById(mainId) : null;
    const ok = mainEl
      ? confirmEl.value === mainEl.value && PW_REGEX.test(mainEl.value)
      : true;
    setInvalid(confirmEl, !ok);
  }

  function checkPassword(pwEl) {
    const ok = PW_REGEX.test(pwEl.value);
    setInvalid(pwEl, !ok);
    const confirmId = pwEl.dataset.confirm;
    if (confirmId) {
      const confirmEl = document.getElementById(confirmId);
      if (confirmEl) checkConfirm(confirmEl);
    }
  }

  // ------------------------------------------------------------
  // Expose functions used by inline HTML attributes
  // ------------------------------------------------------------
  window.toggleDept = function (id) {
    let roleEl, dept;
    if (id === "add") {
      roleEl = document.getElementById("role-add");
      dept = document.getElementById("dept-group-add");
    } else {
      roleEl = document.getElementById("role-" + id);
      dept = document.getElementById("dept-group-" + id);
    }
    if (!dept) return;

    // Research Head oversees all departments, so there's nothing to pick
    // for that role. Only Research Coordinator needs a department.
    const role = roleEl ? roleEl.value : null;
    if (role === "Research Head") {
      dept.style.display = "none";
      const sel = dept.querySelector("select[name='department']");
      if (sel) sel.value = "";
    } else {
      dept.style.display = "";
    }
  };

  window.validateFormSubmit = function (form) {
    let allOk = true;
    form.querySelectorAll(".js-pw").forEach(function (pwEl) {
      checkPassword(pwEl);
      if (pwEl.classList.contains("is-invalid")) allOk = false;
    });
    form.querySelectorAll(".js-pw-confirm").forEach(function (cfEl) {
      checkConfirm(cfEl);
      if (cfEl.classList.contains("is-invalid")) allOk = false;
    });
    const phone = form.querySelector(".js-phone");
    if (phone) {
      validatePhoneInput(phone);
      if (phone.classList.contains("is-invalid")) allOk = false;
    }
    if (!allOk) {
      const firstBad = form.querySelector(".is-invalid");
      if (firstBad) firstBad.focus();
    }
    return allOk;
  };

  // ------------------------------------------------------------
  // Generate Username + Password
  // ------------------------------------------------------------
  async function generateAccountCredentials() {
    const btn = document.getElementById("btnGenerateAccount");
    const err = document.getElementById("genAccountError");

    const uEl = document.getElementById("addUsername");
    const pEl = document.getElementById("addPassword");
    const cEl = document.getElementById("addConfirmPassword");

    const fnEl = document.getElementById("addFirstname");
    const mnEl = document.getElementById("addMiddlename");
    const lnEl = document.getElementById("addLastname");

    if (err) {
      err.classList.add("d-none");
      err.textContent = "";
    }
    if (!btn || !uEl || !pEl || !cEl) return;

    const fn = fnEl ? (fnEl.value || "").trim() : "";
    const ln = lnEl ? (lnEl.value || "").trim() : "";
    const mn = mnEl ? (mnEl.value || "").trim() : "";

    if (!fn || !ln) {
      if (err) {
        err.classList.remove("d-none");
        err.textContent = "Fill up First Name and Last Name first (Step 1).";
      }
      return;
    }

    btn.disabled = true;
    const oldHtml = btn.innerHTML;
    btn.innerHTML =
      '<span class="spinner-border spinner-border-sm mr-1"></span> Generating...';

    try {
      const fd = new FormData();
      fd.append("generate_account", "1");
      fd.append("firstname", fn);
      fd.append("middlename", mn);
      fd.append("lastname", ln);

      const res = await fetch(GEN_ENDPOINT + "?_=" + Date.now(), {
        method: "POST",
        body: fd,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
        credentials: "same-origin",
        cache: "no-store",
      });

      const txt = await res.text();
      let data = {};
      try {
        data = JSON.parse(txt);
      } catch (_) {}

      if (!data || data.success !== true) {
        if (err) {
          err.classList.remove("d-none");
          err.textContent =
            (data && (data.error || data.message)) ||
            "Failed to generate credentials.";
        }
        return;
      }

      uEl.value = (data.username || "").trim();
      pEl.value = (data.password || "").trim();
      cEl.value = pEl.value; // hidden confirm

      const dupMsg = document.getElementById("usernameDuplicateMsg");
      if (dupMsg) dupMsg.classList.add("d-none");

      checkPassword(pEl);
    } catch (e) {
      if (err) {
        err.classList.remove("d-none");
        err.textContent = "Network error. Please try again.";
      }
    } finally {
      btn.disabled = false;
      btn.innerHTML = oldHtml;
    }
  }

  // ------------------------------------------------------------
  // Reset Password TEMP (AJAX)
  // ------------------------------------------------------------
  async function doResetTemp(btn, userId, uname) {
    const usernameEl = document.getElementById("tempPwUsername");
    const input = document.getElementById("tempPwInput");
    const errBox = document.getElementById("tempPwError");
    const hint = document.getElementById("tempPwHint");

    if (usernameEl) usernameEl.textContent = uname;
    if (input) {
      input.value = "";
      input.type = "password";
    }
    if (errBox) {
      errBox.classList.add("d-none");
      errBox.textContent = "";
    }
    if (hint) hint.textContent = "Generating secure temporary password...";

    // Open modal
    if (hasJQ) {
      try {
        $("#tempPwModal").modal("show");
      } catch (e2) {}
    }

    btn.disabled = true;

    try {
      const fd = new FormData();
      fd.append("reset_password_ajax", "1");
      fd.append("edit_id", userId);

      const res = await fetch(PAGE_ENDPOINT, {
        method: "POST",
        body: fd,
        headers: {
          "X-Requested-With": "XMLHttpRequest",
          Accept: "application/json",
        },
        credentials: "same-origin",
        cache: "no-store",
      });

      const txt = await res.text();
      let data = {};
      try {
        data = JSON.parse(txt);
      } catch (_) {}

      if (!data.success) {
        if (errBox) {
          errBox.classList.remove("d-none");
          errBox.textContent =
            data.message || "Unexpected error. Please try again.";
        }
        if (hint) hint.textContent = "Could not generate password.";
        return;
      }

      if (input) {
        input.value = data.temp_password || "";
        input.type = "password";
      }
      if (hint)
        hint.textContent =
          "Keep this password safe and share it securely with the user.";

    } catch (err) {
      if (errBox) {
        errBox.classList.remove("d-none");
        errBox.textContent = "Network error. Please try again.";
      }
      if (hint) hint.textContent = "Could not generate password.";
    } finally {
      btn.disabled = false;
    }
  }

  // ------------------------------------------------------------
  // Events (Clicks)
  // ------------------------------------------------------------
  document.addEventListener("click", function (e) {
    // Generate credentials
    const genBtn = e.target.closest("#btnGenerateAccount");
    if (genBtn) {
      e.preventDefault();
      generateAccountCredentials();
      return;
    }

    // Toggle password show/hide
    const toggle = e.target.closest(".toggle-password");
    if (toggle) {
      const targetId = toggle.getAttribute("data-target");
      if (!targetId) return;
      const input = document.getElementById(targetId);
      if (!input) return;
      input.type = input.type === "password" ? "text" : "password";
      const icon = toggle.querySelector("i");
      if (icon) {
        icon.classList.toggle("fa-eye");
        icon.classList.toggle("fa-eye-slash");
      }
      return;
    }

    // ✅ Click: Reset Password (temp) -> show Bootstrap confirm modal
    const resetBtn = e.target.closest(".js-reset-temp");
    if (resetBtn) {
      e.preventDefault();
      closeOpenDropdown(resetBtn);

      const userId = resetBtn.getAttribute("data-user-id");
      const uname = resetBtn.getAttribute("data-username") || "user";

      pendingResetTemp = { btn: resetBtn, userId, uname };

      const nameEl = document.getElementById("confirmResetTempUsername");
      if (nameEl) nameEl.textContent = uname;

      if (hasJQ && $("#confirmResetTempModal").length) {
        $("#confirmResetTempModal").modal("show");
      } else {
        // fallback if modal missing
        const ok = confirm(
          `Reset password (temp) for "${uname}"?\nThey will be required to change it on next login.`
        );
        if (ok) doResetTemp(resetBtn, userId, uname);
      }
      return;
    }

    // ✅ Click YES on confirm modal
    const yesBtn = e.target.closest("#btnResetTempYes");
    if (yesBtn) {
      e.preventDefault();

      if (!pendingResetTemp) return;

      const payload = pendingResetTemp;
      pendingResetTemp = null;

      if (hasJQ && $("#confirmResetTempModal").length) {
        // Wait until confirm modal fully closes before opening tempPwModal
        $("#confirmResetTempModal")
          .one("hidden.bs.modal", function () {
            doResetTemp(payload.btn, payload.userId, payload.uname);
          })
          .modal("hide");
      } else {
        doResetTemp(payload.btn, payload.userId, payload.uname);
      }
      return;
    }

    // Temp password modal show/hide button
    const toggleBtn = e.target.closest("#btnTogglePw");
    if (toggleBtn) {
      const i = document.getElementById("tempPwInput");
      if (!i) return;
      i.type = i.type === "password" ? "text" : "password";
      const icon = toggleBtn.querySelector("i");
      if (icon) {
        icon.classList.toggle("fa-eye");
        icon.classList.toggle("fa-eye-slash");
      }
      return;
    }

    // Copy temp password
    const copyBtn = e.target.closest("#btnCopyPw");
    if (copyBtn) {
      const i = document.getElementById("tempPwInput");
      if (!i) return;
      const val = i.value || "";
      if (!val) return;

      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(val).then(
          function () {
            flashHint("Copied to clipboard!");
          },
          function () {
            legacyCopy(i);
          }
        );
      } else {
        legacyCopy(i);
      }
      return;
    }
  });

  // ------------------------------------------------------------
  // Events (Input)
  // ------------------------------------------------------------
  document.addEventListener("input", function (e) {
    const el = e.target;

    // Mirror Add-Account password into hidden confirm FIRST
    if (el && el.id === "addPassword") {
      const cEl = document.getElementById("addConfirmPassword");
      if (cEl) cEl.value = el.value || "";
    }

    if (el.classList && el.classList.contains("js-pw")) checkPassword(el);
    if (el.classList && el.classList.contains("js-pw-confirm")) checkConfirm(el);

    if (el && el.name === "new_password") updatePwHintsForInput(el);

    if (el.classList && el.classList.contains("js-phone")) validatePhoneInput(el);
  });

  // ------------------------------------------------------------
  // DOM Ready
  // ------------------------------------------------------------
  document.addEventListener("DOMContentLoaded", function () {
    // Clear pending reset if modal closed
    if (hasJQ && $("#confirmResetTempModal").length) {
      $("#confirmResetTempModal").on("hidden.bs.modal", function () {
        pendingResetTemp = null;
      });
    }

    // Open Add modal if PHP said so
    if (shouldOpenAddModal && hasJQ) {
      try {
        $("#addAccountModal").modal("show");
      } catch (e) {}
    }

    // Auto-close alerts
    const alerts = document.querySelectorAll(".alert");
    if (alerts.length) {
      setTimeout(function () {
        if (hasJQ) {
          try {
            $(".alert").alert("close");
            return;
          } catch (e) {}
        }
        alerts.forEach(function (a) {
          a.parentNode && a.parentNode.removeChild(a);
        });
      }, 3000);
    }

    // Auto-open Account Profile modal after POST
    if (openGeneral && openGeneral.id && hasJQ) {
      const modalId = "modalGeneral" + openGeneral.id;
      const modalSelector = "#" + modalId;

      if (typeof $(modalSelector).modal === "function") {
        $(modalSelector).modal("show");

        if (openGeneral.tab) {
          const tabPrefix =
            openGeneral.tab === "password"
              ? "#user-password-tab"
              : "#user-account-tab";
          const tabSelector = tabPrefix + openGeneral.id;
          if (typeof $(tabSelector).tab === "function") {
            $(tabSelector).tab("show");
          }
        }
      }
    }

    // init dept display
    window.toggleDept("add");
    const roleAdd = document.getElementById("role-add");
    if (roleAdd)
      roleAdd.addEventListener("change", function () {
        window.toggleDept("add");
      });

    // Add Account wizard (needs jQuery)
    if (hasJQ) {
      $(function () {
        function validateEl($el) {
          if (!$el.length) return true;
          const el = $el[0];
          if (!el.checkValidity()) {
            el.reportValidity();
            $el.focus();
            return false;
          }
          return true;
        }

        function goToAccStep(step) {
          $(".form-step").addClass("d-none");
          $("#accStep" + step).removeClass("d-none");
          $(".progress-step").removeClass("active");
          $('.progress-step[data-step="' + step + '"]').addClass("active");
        }

        function showErr(msg) {
          $("#genAccountError")
            .removeClass("d-none")
            .text(msg || "Something went wrong.");
        }
        function clearErr() {
          $("#genAccountError").addClass("d-none").text("");
        }

        goToAccStep(1);

        function clearGenerated() {
          $("#addUsername").val("");
          $("#addPassword").val("");
          $("#addConfirmPassword").val("");
          $("#usernameDuplicateMsg").addClass("d-none");
        }

        $("#addFirstname,#addMiddlename,#addLastname").on("input", function () {
          clearGenerated();
          clearErr();
        });

        // live username duplicate check
        let unameTimer = null;
        function runUsernameCheck() {
          const u = $("#addUsername").val().trim();
          $("#usernameDuplicateMsg").addClass("d-none");
          if (!u) return;

          if (unameTimer) clearTimeout(unameTimer);
          unameTimer = setTimeout(function () {
            $.getJSON(PAGE_ENDPOINT, { ajax: "check_username", username: u }, function (resp) {
              if (resp && resp.exists) $("#usernameDuplicateMsg").removeClass("d-none");
            });
          }, 300);
        }
        $("#addUsername").on("input blur", runUsernameCheck);

        function validateStep1() {
          return (
            validateEl($("#addFirstname")) &&
            validateEl($("#addLastname")) &&
            validateEl($("#addContact"))
          );
        }

        function validateStep2_syncDuplicateBlock() {
          if (!validateEl($("#addUsername"))) return false;
          if (!validateEl($("#addPassword"))) return false;

          let dup = false;
          $.ajax({
            url: PAGE_ENDPOINT,
            data: { ajax: "check_username", username: $("#addUsername").val().trim() },
            dataType: "json",
            async: false,
            success: function (resp) {
              if (resp && resp.exists) dup = true;
            },
          });

          if (dup) {
            $("#usernameDuplicateMsg").removeClass("d-none");
            showErr("Username already exists. Click Generate again or edit the username.");
            $("#addUsername").focus();
            return false;
          }
          return true;
        }

        $(".acc-next").on("click", function () {
          clearErr();
          const next = parseInt($(this).data("next"), 10);

          if (next === 2 && !validateStep1()) return;
          if (next === 3 && !validateStep2_syncDuplicateBlock()) return;

          goToAccStep(next);
        });

        $(".acc-prev").on("click", function () {
          clearErr();
          const prev = parseInt($(this).data("prev"), 10);
          goToAccStep(prev);
        });

        let closedByX = false;
        $("#addAccountModal").on("click", ".close", function () {
          closedByX = true;
        });
        $("#addAccCancelBtn").on("click", function () {
          closedByX = true;
        });

        $("#addAccountModal").on("hidden.bs.modal", function () {
          if (closedByX) {
            const form = $(this).find("form")[0];
            if (form) form.reset();
            clearGenerated();
            clearErr();
            goToAccStep(1);
            closedByX = false;
          }
        });

        window.toggleDept("add");
      });
    }
  });
})();

// ✅ Disallow numbers in name fields (First/Middle/Last)
(function () {
  const sel = '.js-no-digits';

  // Block typing digits
  document.addEventListener('keydown', function (e) {
    const el = e.target;
    if (!el || !el.matches || !el.matches(sel)) return;

    // Allow control keys
    if (e.ctrlKey || e.metaKey || e.altKey) return;

    // If user presses a digit, block it
    if (e.key && e.key.length === 1 && /[0-9]/.test(e.key)) {
      e.preventDefault();
    }
  });

  // Remove digits on paste / input
  document.addEventListener('input', function (e) {
    const el = e.target;
    if (!el || !el.matches || !el.matches(sel)) return;

    const v = el.value || '';
    const cleaned = v.replace(/[0-9]/g, '');
    if (cleaned !== v) el.value = cleaned;
  });
})();

//✅ Extra safety: block digits typing/paste for .js-no-digits (works even if you don't edit the JS file) -->//
(function () {
  function clean(el){ el.value = (el.value || '').replace(/[0-9]/g, ''); }

  document.addEventListener('keypress', function(e){
    var el = e.target;
    if (!el || !el.classList || !el.classList.contains('js-no-digits')) return;
    var ch = String.fromCharCode(e.which || e.keyCode);
    if (/[0-9]/.test(ch)) e.preventDefault();
  });

  document.addEventListener('input', function(e){
    var el = e.target;
    if (!el || !el.classList || !el.classList.contains('js-no-digits')) return;
    clean(el);
  });

  document.addEventListener('paste', function(e){
    var el = e.target;
    if (!el || !el.classList || !el.classList.contains('js-no-digits')) return;
    setTimeout(function(){ clean(el); }, 0);
  });
})();

//<!-- ✅ EXTRA: Hard-block digits in all name fields (Add + Edit). Prevent typing + sanitize paste + final submit guard -->
(function () {
  function isNoDigits(el) {
    return el && el.classList && el.classList.contains('js-no-digits');
  }
  function sanitize(el) {
    if (!el || typeof el.value !== 'string') return;
    const cleaned = el.value.replace(/[0-9]/g, '');
    if (cleaned !== el.value) el.value = cleaned;
  }

  // Block direct typing of digits (desktop keyboards)
  document.addEventListener('keydown', function (e) {
    const el = e.target;
    if (!isNoDigits(el)) return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    if (/^[0-9]$/.test(e.key)) e.preventDefault();
  }, true);

  // Sanitize any digits that slip in (mobile keyboards / autofill / programmatic)
  document.addEventListener('input', function (e) {
    const el = e.target;
    if (!isNoDigits(el)) return;
    sanitize(el);
    try { el.setCustomValidity(''); } catch (_) {}
  }, true);

  // Sanitize paste into name fields
  document.addEventListener('paste', function (e) {
    const el = e.target;
    if (!isNoDigits(el)) return;

    e.preventDefault();
    const text = (e.clipboardData || window.clipboardData).getData('text') || '';
    const clean = text.replace(/[0-9]/g, '');

    const start = (typeof el.selectionStart === 'number') ? el.selectionStart : el.value.length;
    const end   = (typeof el.selectionEnd === 'number') ? el.selectionEnd : el.value.length;

    el.value = el.value.slice(0, start) + clean + el.value.slice(end);
    const pos = start + clean.length;
    try { el.setSelectionRange(pos, pos); } catch (_) {}
  }, true);

  // Final guard on submit (Add Account + Edit Account)
  document.addEventListener('submit', function (e) {
    const form = e.target;
    if (!form || !form.querySelectorAll) return;

    const inputs = form.querySelectorAll('.js-no-digits');
    let bad = false;

    inputs.forEach(function (el) {
      sanitize(el);
      if (/[0-9]/.test(el.value || '')) {
        bad = true;
        try { el.setCustomValidity('Numbers are not allowed in names.'); } catch (_) {}
        el.classList.add('is-invalid');
      } else {
        try { el.setCustomValidity(''); } catch (_) {}
      }
    });

    if (bad) {
      e.preventDefault();
      e.stopPropagation();
      const box = document.getElementById('genAccountError');
      if (box) {
        box.textContent = 'Please remove numbers from First/Middle/Last Name.';
        box.classList.remove('d-none');
      }
    }
  }, true);
})();
