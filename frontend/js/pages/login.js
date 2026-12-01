// /dtr/js/pages/login.js
// Login page UI helpers:
// - BFCache safety
// - Auto-dismiss flash + sys banners + clean URL params
// - Input focus micro-interaction
// - Show/Hide password toggle

(function () {
  // BFCache safety (Chrome may keep old cached login)
  window.addEventListener('pageshow', function (e) {
    if (e && e.persisted) location.reload();
  });

  function fadeOutAndRemove(el, ms) {
    if (!el) return;
    setTimeout(function () {
      el.classList.add('fade-out');
      setTimeout(function () {
        if (el && el.parentNode) el.parentNode.removeChild(el);
      }, 400);
    }, ms);
  }

  function removeQueryParam(param) {
    try {
      var url = new URL(window.location.href);
      url.searchParams.delete(param);
      history.replaceState({}, '', url);
    } catch (e) {}
  }

  // auto-dismiss flash in 2s
  fadeOutAndRemove(document.getElementById('flash'), 2000);

  // auto-dismiss system notice in 2s + clean URL (?deactivated=1)
  (function () {
    var n = document.getElementById('sys-note');
    if (!n) return;
    setTimeout(function () {
      n.classList.add('fade-out');
      setTimeout(function () {
        if (n && n.parentNode) n.parentNode.removeChild(n);
        removeQueryParam('deactivated');
      }, 400);
    }, 2000);
  })();

  // auto-dismiss logout success in 2s + clean URL (?loggedout=1)
  (function () {
    var s = document.getElementById('sys-ok');
    if (!s) return;
    setTimeout(function () {
      s.classList.add('fade-out');
      setTimeout(function () {
        if (s && s.parentNode) s.parentNode.removeChild(s);
        removeQueryParam('loggedout');
      }, 400);
    }, 2000);
  })();

  // Enhanced input interactions + password toggle
  document.addEventListener('DOMContentLoaded', function () {
    // input micro-interaction
    var inputs = document.querySelectorAll('.apple-input');
    for (var i = 0; i < inputs.length; i++) {
      (function (input) {
        input.addEventListener('focus', function () {
          input.style.transform = 'scale(1.02)';
        });
        input.addEventListener('blur', function () {
          input.style.transform = 'scale(1)';
        });
      })(inputs[i]);
    }

    // show/hide password toggle
    var pwd = document.getElementById('password');
    var btn = document.getElementById('togglePassword');
    if (pwd && btn) {
      btn.addEventListener('click', function () {
        var isHidden = pwd.getAttribute('type') === 'password';
        pwd.setAttribute('type', isHidden ? 'text' : 'password');

        var icon = btn.querySelector('i');
        if (icon) {
          // When showing text => eye-slash
          icon.classList.toggle('fa-eye', !isHidden);
          icon.classList.toggle('fa-eye-slash', isHidden);
        }

        btn.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        btn.setAttribute('title', isHidden ? 'Hide password' : 'Show password');
      });
    }
  });
})();
