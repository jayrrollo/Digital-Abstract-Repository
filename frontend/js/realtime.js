// js/realtime.js
// Central realtime reactivity engine for all pages.
// Polls api/check_updates.php every N seconds, dispatches custom events,
// and toasts notifications for relevant changes.

(function () {
  'use strict';

  var POLL_INTERVAL = 10000; // 10 seconds
  var ENDPOINT = 'api/check_updates.php';

  // This is a multi-page app: clicking a nav tab is a full page reload,
  // which re-runs this whole script from scratch. Keeping lastChecked only
  // in a JS variable meant every navigation forgot what had already been
  // shown, so recent-but-already-seen notifications replayed on every click.
  // sessionStorage survives page loads (but not a closed tab/window), so
  // the "since" cursor now carries forward across navigation.
  var STORAGE_KEY = 'realtime_lastChecked';
  var lastChecked = '';
  try {
    lastChecked = sessionStorage.getItem(STORAGE_KEY) || '';
  } catch (e) {
    // sessionStorage unavailable (privacy mode, etc.) — fall back to blank
    lastChecked = '';
  }
  var pollTimer = null;
  var isRunning = false;

  // Track last-seen notification IDs per page session so we don't re-toast
  var seenIds = {};

  // ========================
  //  Toast UI
  // ========================
  function createToastContainer() {
    var existing = document.getElementById('realtimeToastContainer');
    if (existing) return existing;
    var c = document.createElement('div');
    c.id = 'realtimeToastContainer';
    c.className = 'realtime-toast-container';
    document.body.appendChild(c);
    return c;
  }

  function showToast(entityType, action, label, departmentId) {
    var container = createToastContainer();
    var iconMap = {
      research: 'fa-file-alt',
      user: 'fa-user',
      department: 'fa-building',
      program: 'fa-graduation-cap',
      tag: 'fa-tag',
      log: 'fa-history',
    };
    var icon = iconMap[entityType] || 'fa-bell';
    var colorMap = {
      CREATE: 'success',
      UPDATE: 'info',
      PUBLISH: 'success',
      UNPUBLISH: 'warning',
      ARCHIVE: 'secondary',
      RESTORE: 'info',
      LOGIN: 'primary',
      LOGOUT: 'secondary',
      DELETE: 'danger',
    };
    var color = colorMap[action] || 'info';
    var timeStr = new Date().toLocaleTimeString();

    var toast = document.createElement('div');
    toast.className = 'realtime-toast toast-' + color;
    toast.innerHTML =
      '<div class="realtime-toast-icon"><i class="fas ' + icon + '"></i></div>' +
      '<div class="realtime-toast-body">' +
        '<div class="realtime-toast-msg">' + label + '</div>' +
        '<div class="realtime-toast-time">' + timeStr + '</div>' +
      '</div>' +
      '<button class="realtime-toast-close" onclick="this.parentElement.remove()">&times;</button>';

    container.appendChild(toast);

    // Auto-remove after 6 seconds
    setTimeout(function () {
      if (toast && toast.parentNode) {
        toast.classList.add('fading');
        setTimeout(function () {
          if (toast && toast.parentNode) toast.parentNode.removeChild(toast);
        }, 400);
      }
    }, 6000);
  }

  // ========================
  //  Event Dispatch
  // ========================
  function dispatchChange(type, data) {
    var evt = new CustomEvent('realtime:' + type, { detail: data, bubbles: true });
    document.dispatchEvent(evt);
    // Also dispatch generic change
    var generic = new CustomEvent('realtime:change', { detail: data, bubbles: true });
    document.dispatchEvent(generic);
  }

  // ========================
  //  Change Processing
  // ========================
  function processChanges(changes) {
    if (!changes || !changes.length) return;

    var currentUserId = window._realtimeUser ? window._realtimeUser.userId : null;

    changes.forEach(function (ch) {
      var id = ch.id;
      if (seenIds[id]) return;
      seenIds[id] = true;

      var entityType = ch.entity_type || '';
      var action = ch.action || '';
      var actorId = parseInt(ch.actor_id, 10) || null;
      var deptId = parseInt(ch.department_id, 10) || null;
      var entityId = parseInt(ch.entity_id, 10) || null;
      var meta = ch.metadata || '';
      var label = makeLabel(entityType, action, meta, entityId);

      // Dispatch typed event for page handlers
      dispatchChange(entityType, {
        id: id,
        entityType: entityType,
        entityId: entityId,
        action: action,
        actorId: actorId,
        departmentId: deptId,
        metadata: meta,
        label: label,
      });

      // Toast unless it's LOGIN/LOGOUT/VIEW (too noisy)
      var skipToast = (action === 'LOGIN' || action === 'LOGOUT' || action === 'VIEW');
      if (!skipToast) {
        showToast(entityType, action, label, deptId);
      }
    });
  }

  function makeLabel(entityType, action, metadata, entityId) {
    var typeLabel = entityType.charAt(0).toUpperCase() + entityType.slice(1);
    var actionLabel = action.charAt(0) + action.slice(1).toLowerCase();
    var desc = metadata || typeLabel + ' ID ' + entityId;
    return actionLabel + ': ' + desc;
  }

  // ========================
  //  Polling
  // ========================
  function poll() {
    if (!isRunning) return;

    var url = ENDPOINT + '?_=' + Date.now();
    if (lastChecked) {
      url += '&since=' + encodeURIComponent(lastChecked);
    }

    fetch(url, {
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data) return;
        if (data.server_time) {
          lastChecked = data.server_time;
          try {
            sessionStorage.setItem(STORAGE_KEY, lastChecked);
          } catch (e) {
            // ignore if storage isn't available
          }
        }
        if (data.changes && data.changes.length) {
          processChanges(data.changes);
        }
        scheduleNext();
      })
      .catch(function () {
        // Silently retry
        scheduleNext();
      });
  }

  function scheduleNext() {
    if (!isRunning) return;
    pollTimer = setTimeout(poll, POLL_INTERVAL);
  }

  // ========================
  //  Public API
  // ========================
  window.Realtime = {
    start: function (opts) {
      if (isRunning) return;
      opts = opts || {};
      if (opts.pollInterval) POLL_INTERVAL = opts.pollInterval;
      if (opts.endpoint) ENDPOINT = opts.endpoint;

      isRunning = true;
      poll(); // immediate first poll
    },

    stop: function () {
      isRunning = false;
      if (pollTimer) {
        clearTimeout(pollTimer);
        pollTimer = null;
      }
    },

    getLastChecked: function () {
      return lastChecked;
    },
  };

  // ========================
  //  Auto-start for authenticated pages
  // ========================
  document.addEventListener('DOMContentLoaded', function () {
    var authMarker = document.getElementById('realtimeAuthMarker');
    if (authMarker) {
      // Store current user info for self-action detection
      window._realtimeUser = {
        userId: parseInt(authMarker.dataset.userId, 10) || null,
      };
      var opts = {};
      if (authMarker.dataset.pollInterval) {
        opts.pollInterval = parseInt(authMarker.dataset.pollInterval, 10) || 10000;
      }
      window.Realtime.start(opts);
    }
  });
})();