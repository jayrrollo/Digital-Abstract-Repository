// /dtr/js/pages/home.js
// Help modal VIDEO support only (idle overlay removed).

(function () {
  var helpModalEl = document.getElementById('helpModal');
  var helpVideo = document.getElementById('helpVideo');

  /* =========================
     Help modal (VIDEO)
     - Opening: play help video
     - Closing: pause + reset help video
     ========================= */
  if (helpModalEl) {
    helpModalEl.addEventListener('shown.bs.modal', function () {
      if (helpVideo) {
        try { helpVideo.disablePictureInPicture = true; } catch (e) {}

        try {
          helpVideo.currentTime = 0;
          var p = helpVideo.play();
          if (p && typeof p.catch === 'function') p.catch(function(){});
        } catch (e) {}
      }
    });

    helpModalEl.addEventListener('hidden.bs.modal', function () {
      if (helpVideo) {
        try {
          helpVideo.pause();
          helpVideo.currentTime = 0;
        } catch (e) {}
      }
    });
  }
})();
