(function () {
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

  var flash = document.getElementById('flash');
  if (flash) {
    fadeOutAndRemove(flash, 4000);
  }

  document.addEventListener('DOMContentLoaded', function () {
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
  });
})();
