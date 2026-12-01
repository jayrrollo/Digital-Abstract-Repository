/* report-autorefresh.js
 * Keeps the Generate Reports pages AND the dashboards (staff dashboard,
 * student dashboard) up to date without pressing F5.
 *
 *  - Reloads when research / program / department data changes (realtime events,
 *    e.g. a research is uploaded, published, archived) on pages that run
 *    js/realtime.js.
 *  - Reloads every 30 s (or window.AUTO_REFRESH_MS) so new abstract views and
 *    uploads are counted (views don't raise a realtime event).
 *  - Never reloads while the tab is hidden, a modal is open, you are typing /
 *    choosing in a filter, or you have text selected; it waits and tries again.
 *  - The URL (filters + tab) is kept, so you stay on the same view, and the
 *    scroll position is restored after the reload.
 */
(function () {
  'use strict';

  var POLL_MS = (typeof window.AUTO_REFRESH_MS === 'number' && window.AUTO_REFRESH_MS >= 10000)
    ? window.AUTO_REFRESH_MS : 30000;   // periodic refresh
  var DEBOUNCE_MS = 1500;               // wait for a burst of changes to finish
  var RETRY_MS = 5000;                  // retry when the user is busy
  var SCROLL_KEY = 'autorefresh_scroll:' + location.pathname + location.search;

  var timer = null;
  var pending = false;

  // ---- restore the scroll position saved just before an auto-refresh ----
  try {
    var saved = sessionStorage.getItem(SCROLL_KEY);
    if (saved !== null) {
      sessionStorage.removeItem(SCROLL_KEY);
      var pos = JSON.parse(saved);
      var restore = function () {
        window.scrollTo(0, pos.win || 0);
        var inner = document.getElementById('mainContentScroll');   // staff pages scroll inside this
        if (inner && pos.inner) inner.scrollTop = pos.inner;
      };
      if (document.readyState === 'complete') restore();
      else window.addEventListener('load', restore);
    }
  } catch (e) { /* sessionStorage unavailable: just reload at the top */ }

  function busy() {
    if (document.querySelector('.modal.show')) return true;
    var a = document.activeElement;
    if (a && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName)) return true;
    var sel = window.getSelection ? String(window.getSelection()) : '';
    if (sel.length > 0) return true;   // the user is selecting / copying text
    return false;
  }

  function refresh() {
    timer = null;
    if (document.hidden) { pending = true; return; }
    if (busy()) { schedule(RETRY_MS); return; }
    pending = false;
    try {
      var inner = document.getElementById('mainContentScroll');
      sessionStorage.setItem(SCROLL_KEY, JSON.stringify({
        win: window.pageYOffset || document.documentElement.scrollTop || 0,
        inner: inner ? inner.scrollTop : 0
      }));
    } catch (e) { /* ignore */ }
    window.location.reload();
  }

  function schedule(ms) {
    if (timer) clearTimeout(timer);
    timer = setTimeout(refresh, ms);
  }

  ['research', 'program', 'department'].forEach(function (type) {
    document.addEventListener('realtime:' + type, function () {
      schedule(DEBOUNCE_MS);
    });
  });

  setInterval(function () {
    if (!timer) schedule(0);
  }, POLL_MS);

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden && pending) schedule(500);
  });
})();
