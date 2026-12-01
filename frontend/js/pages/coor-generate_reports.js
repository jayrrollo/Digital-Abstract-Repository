// /dtr/js/pages/coor-generate_reports.js
// - Live filter submit (no Apply button) + Year To rebuild
// - Maxlen paste/input guard
// - Charts for all tabs (Chart.js v2)

(function () {
  var DATA = window.CoorReports || {};

  /* =============================
     FILTER AUTO-SUBMIT + YEAR TO
     ============================= */
  (function () {
    var form = document.getElementById('reportFilterForm');
    if (!form) return;

    var nowYear = parseInt(form.getAttribute('data-now-year') || String(DATA.nowYear || new Date().getFullYear()), 10);
    var minYear = 2000;

    var pageInput = document.getElementById('pageInput');
    var yearFrom  = document.getElementById('yearFrom');
    var yearTo    = document.getElementById('yearTo');

    var timer;

    function resetPage() {
      if (pageInput) pageInput.value = '1';
    }

    function scheduleSubmit() {
      resetPage();
      clearTimeout(timer);
      timer = setTimeout(function () {
        form.submit();
      }, 350);
    }

    function rebuildYearTo() {
      if (!yearFrom || !yearTo) return;

      var from = parseInt(yearFrom.value || String(minYear), 10);
      if (isNaN(from)) from = minYear;

      var prevTo = parseInt(yearTo.value || String(nowYear), 10);
      if (isNaN(prevTo)) prevTo = nowYear;

      yearTo.innerHTML = '';
      for (var y = nowYear; y >= from; y--) {
        var opt = document.createElement('option');
        opt.value = String(y);
        opt.textContent = String(y);
        yearTo.appendChild(opt);
      }

      var nextTo = (prevTo >= from) ? prevTo : from;
      yearTo.value = String(nextTo);
    }

    rebuildYearTo();

    if (yearFrom) {
      yearFrom.addEventListener('change', function () {
        rebuildYearTo();
        scheduleSubmit();
      });
    }
    if (yearTo) yearTo.addEventListener('change', scheduleSubmit);

    var autos = form.querySelectorAll('.js-auto-submit');
    autos.forEach(function (el) {
      if (el === yearFrom || el === yearTo) return;
      el.addEventListener('change', scheduleSubmit);
    });
  })();


  /* =============================
     MAXLEN GUARD (paste/input)
     ============================= */
  (function () {
    function getMaxLen(el) {
      var ml = el.getAttribute('maxlength');
      if (ml && !isNaN(parseInt(ml, 10))) return parseInt(ml, 10);
      var dm = el.getAttribute('data-maxlen');
      if (dm && !isNaN(parseInt(dm, 10))) return parseInt(dm, 10);
      return 0;
    }

    function trimToMax(el) {
      var max = getMaxLen(el);
      if (!max) return;
      var v = String(el.value || '');
      if (v.length > max) el.value = v.slice(0, max);
    }

    document.addEventListener('paste', function (e) {
      var t = e.target;
      if (!t) return;
      if (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA') {
        var max = getMaxLen(t);
        if (!max) return;
        setTimeout(function () { trimToMax(t); }, 0);
      }
    }, true);

    document.addEventListener('input', function (e) {
      var t = e.target;
      if (!t) return;
      if (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA') trimToMax(t);
    }, true);
  })();


  /* =============================
     CHART HELPERS
     ============================= */
  function truncate(str, n) {
    str = String(str || '');
    return (str.length > n) ? (str.slice(0, n - 1) + '…') : str;
  }

  function wrapLabel(str, maxPerLine, maxLines) {
    str = String(str || '').trim();
    if (!str) return '';
    maxPerLine = maxPerLine || 18;
    maxLines = maxLines || 2;

    if (str.length <= maxPerLine) return str;

    var words = str.split(/\s+/);
    var lines = [];
    var line = '';

    for (var i = 0; i < words.length; i++) {
      var w = words[i];
      var test = line ? (line + ' ' + w) : w;

      if (test.length <= maxPerLine) {
        line = test;
      } else {
        if (line) lines.push(line);
        line = w;
        if (lines.length >= maxLines - 1) break;
      }
    }
    if (line && lines.length < maxLines) lines.push(line);

    for (var j = 0; j < lines.length; j++) {
      if (lines[j].length > maxPerLine) lines[j] = truncate(lines[j], maxPerLine);
    }

    var joined = lines.join(' ');
    if (joined.length < str.length) {
      lines[lines.length - 1] = truncate(lines[lines.length - 1], maxPerLine);
    }

    return lines.length === 1 ? lines[0] : lines;
  }


  /* =============================
     CHARTS (Chart.js v2)
     ============================= */
  document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') {
      console.warn('Chart.js is not loaded. Check vendor/chart.js/Chart.min.js path or includes/scripts.php.');
      return;
    }

    if (Chart.defaults && Chart.defaults.global) {
      Chart.defaults.global.defaultFontFamily =
        'Nunito, -apple-system,system-ui,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif';
      Chart.defaults.global.defaultFontColor = '#858796';
    }

    /* Views Bar Chart */
    var viewsCanvas = document.getElementById('viewsBarChart');
    if (viewsCanvas) {
      var vLabels = DATA.viewsLabels || [];
      var vData   = DATA.viewsData || [];

      new Chart(viewsCanvas.getContext('2d'), {
        type: 'bar',
        data: {
          labels: vLabels.map(function (s) { return wrapLabel(truncate(s, 70), 18, 2); }),
          datasets: [{
            label: 'Views',
            data: vData,
            backgroundColor: 'rgba(78, 115, 223, 0.22)',
            borderColor: 'rgba(78, 115, 223, 1)',
            borderWidth: 1
          }]
        },
        options: {
          maintainAspectRatio: false,
          layout: { padding: { bottom: 8 } },
          scales: {
            yAxes: [{ ticks: { beginAtZero: true, precision: 0 } }],
            xAxes: [{
              ticks: { autoSkip: false, maxRotation: 0, minRotation: 0, fontSize: 10 }
            }]
          },
          tooltips: {
            callbacks: { title: function (items) { return vLabels[items[0].index] || ''; } }
          },
          legend: { display: false }
        }
      });
    }

    /* Overview Pie Chart */
    var ovPie = document.getElementById('overviewPieChart');
    if (ovPie) {
      var pub = parseInt(DATA.ovPublished || 0, 10);
      var unp = parseInt(DATA.ovUnpublished || 0, 10);

      new Chart(ovPie.getContext('2d'), {
        type: 'pie',
        data: {
          labels: ['Published', 'Unpublished'],
          datasets: [{
            data: [pub, unp],
            backgroundColor: ['rgba(28, 200, 138, 0.85)', 'rgba(246, 194, 62, 0.85)'],
            borderColor: ['rgba(28, 200, 138, 1)', 'rgba(246, 194, 62, 1)'],
            borderWidth: 1
          }]
        },
        options: {
          maintainAspectRatio: false,
          legend: { display: true, position: 'bottom' }
        }
      });
    }

    /* Program Totals Bar Chart */
    var progBar = document.getElementById('programBarChart');
    if (progBar) {
      var pLabels = DATA.progLabels || [];
      var pData   = DATA.progData || [];

      new Chart(progBar.getContext('2d'), {
        type: 'bar',
        data: {
          labels: pLabels.map(function (s) { return wrapLabel(truncate(s, 60), 18, 2); }),
          datasets: [{
            label: 'Total Research',
            data: pData,
            backgroundColor: 'rgba(54, 185, 204, 0.65)',
            borderColor: 'rgba(54, 185, 204, 1)',
            borderWidth: 1
          }]
        },
        options: {
          maintainAspectRatio: false,
          layout: { padding: { bottom: 8 } },
          scales: {
            yAxes: [{ ticks: { beginAtZero: true, precision: 0 } }],
            xAxes: [{ ticks: { autoSkip: true, maxTicksLimit: 10, fontSize: 10 } }]
          },
          legend: { display: false },
          tooltips: { callbacks: { title: function (items) { return pLabels[items[0].index] || ''; } } }
        }
      });
    }

    /* Inventory Donut */
    var invDonut = document.getElementById('invStatusDonut');
    if (invDonut) {
      var pub2 = parseInt(DATA.invPublishedCount || 0, 10);
      var unp2 = parseInt(DATA.invUnpublishedCount || 0, 10);

      if ((pub2 + unp2) > 0) {
        new Chart(invDonut.getContext('2d'), {
          type: 'doughnut',
          data: {
            labels: ['Published', 'Unpublished'],
            datasets: [{
              data: [pub2, unp2],
              backgroundColor: ['rgba(28, 200, 138, 0.85)', 'rgba(246, 194, 62, 0.85)'],
              borderColor: ['rgba(28, 200, 138, 1)', 'rgba(246, 194, 62, 1)'],
              borderWidth: 1
            }]
          },
          options: {
            maintainAspectRatio: false,
            cutoutPercentage: 70,
            legend: { display: true, position: 'bottom' }
          }
        });
      }
    }
  });
})();
