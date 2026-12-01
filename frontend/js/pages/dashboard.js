// /dtr/js/pages/dashboard.js
// Moved from inline JS in dashboard.php (flash auto-hide + charts)

(function () {
  var CFG = window.DashboardPage || {};

  // Flash auto-hide
  (function () {
    var f = document.getElementById('flash');
    if (!f) return;
    setTimeout(function () {
      f.classList.add('fade-out');
      setTimeout(function () {
        try { f.remove(); } catch (e) { if (f && f.parentNode) f.parentNode.removeChild(f); }
      }, 400);
    }, 2000);
  })();

  // Charts
  (function () {
    if (typeof Chart === 'undefined') return;

    // SB Admin 2 default font settings (Chart.js v2)
    if (Chart.defaults && Chart.defaults.global) {
      Chart.defaults.global.defaultFontFamily =
        'Nunito, -apple-system, system-ui, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif';
      Chart.defaults.global.defaultFontColor = '#858796';
    }

    // ===== Top Viewed Abstracts (Bar) =====
    var topLabelsShort = CFG.topViewLabelsShort || [];
    var topCounts = CFG.topViewCounts || [];
    var topLabelsFull = CFG.topViewLabelsFull || [];

    var ctxTop = document.getElementById('topViewsChart');
    if (ctxTop && topCounts && topCounts.length) {
      new Chart(ctxTop, {
        type: 'bar',
        data: {
          labels: topLabelsShort,
          datasets: [{
            label: 'Views',
            data: topCounts,
            backgroundColor: "rgba(139, 28, 28, 0.25)",
            borderColor: "rgba(139, 28, 28, 1)",
            borderWidth: 1
          }]
        },
        options: {
          maintainAspectRatio: false,
          layout: { padding: { left: 10, right: 20, top: 10, bottom: 0 } },
          scales: {
            xAxes: [{
              gridLines: { display: false, drawBorder: false },
              ticks: { maxRotation: 0, minRotation: 0 }
            }],
            yAxes: [{
              ticks: { beginAtZero: true, padding: 10, maxTicksLimit: 6 },
              gridLines: {
                color: "rgb(234, 236, 244)",
                zeroLineColor: "rgb(234, 236, 244)",
                drawBorder: false,
                borderDash: [2],
                zeroLineBorderDash: [2]
              }
            }]
          },
          legend: { display: false },
          tooltips: {
            backgroundColor: "rgb(255,255,255)",
            bodyFontColor: "#858796",
            titleFontColor: "#6e707e",
            borderColor: "#dddfeb",
            borderWidth: 1,
            xPadding: 15,
            yPadding: 15,
            displayColors: false,
            callbacks: {
              title: function (tooltipItem, data) {
                var idx = tooltipItem[0].index;
                return topLabelsFull[idx] || data.labels[idx] || '';
              },
              label: function (tooltipItem) {
                return 'Views: ' + tooltipItem.yLabel;
              }
            }
          }
        }
      });
    }

    // ===== Doughnut: Breakdown =====
    var statusLabels = [
      'Publish Research',
      'Unpublish Research',
      'Active',
      'Archived'
    ];
    var statusData = [
      parseInt(CFG.published || 0, 10),
      parseInt(CFG.unpublished || 0, 10),
      parseInt(CFG.activeRecent || 0, 10),
      parseInt(CFG.archived || 0, 10)
    ];

    var ctxPie = document.getElementById('statusBreakdownChart');
    if (ctxPie) {
      new Chart(ctxPie, {
        type: 'doughnut',
        data: {
          labels: statusLabels,
          datasets: [{
            data: statusData,
            backgroundColor: [
              "rgba(28, 200, 138, 1)",
              "rgba(246, 194, 62, 1)",
              "rgba(54, 185, 204, 1)",
              "rgba(133, 135, 150, 1)"
            ],
            hoverBackgroundColor: [
              "rgba(28, 200, 138, 0.9)",
              "rgba(246, 194, 62, 0.9)",
              "rgba(54, 185, 204, 0.9)",
              "rgba(133, 135, 150, 0.9)"
            ],
            borderWidth: 1,
            borderColor: "#fff"
          }]
        },
        options: {
          maintainAspectRatio: false,
          cutoutPercentage: 70,
          legend: { display: true, position: 'bottom' },
          tooltips: {
            backgroundColor: "rgb(255,255,255)",
            bodyFontColor: "#858796",
            borderColor: "#dddfeb",
            borderWidth: 1,
            xPadding: 15,
            yPadding: 15,
            displayColors: true,
            caretPadding: 10
          }
        }
      });
    }

    // ===== Research Uploads per Year (Line) =====
    var yearLabels = CFG.yearChartLabels || [];
    var yearCounts = CFG.yearChartCounts || [];

    var ctxYear = document.getElementById('yearTrendChart');
    if (ctxYear && yearCounts.length) {
      new Chart(ctxYear, {
        type: 'line',
        data: {
          labels: yearLabels,
          datasets: [{
            label: 'Research Uploaded',
            data: yearCounts,
            lineTension: 0.3,
            backgroundColor: "rgba(139, 28, 28, 0.08)",
            borderColor: "rgba(139, 28, 28, 1)",
            pointBackgroundColor: "rgba(139, 28, 28, 1)",
            pointBorderColor: "#fff",
            pointHoverBackgroundColor: "#fff",
            pointHoverBorderColor: "rgba(139, 28, 28, 1)",
            pointRadius: 4,
            pointHoverRadius: 6,
            fill: true,
            borderWidth: 2
          }]
        },
        options: {
          maintainAspectRatio: false,
          layout: { padding: { left: 10, right: 20, top: 10, bottom: 0 } },
          scales: {
            xAxes: [{ gridLines: { display: false, drawBorder: false } }],
            yAxes: [{
              ticks: { beginAtZero: true, padding: 10, maxTicksLimit: 6, precision: 0 },
              gridLines: {
                color: "rgb(234, 236, 244)",
                zeroLineColor: "rgb(234, 236, 244)",
                drawBorder: false,
                borderDash: [2],
                zeroLineBorderDash: [2]
              }
            }]
          },
          legend: { display: false },
          tooltips: {
            backgroundColor: "rgb(255,255,255)",
            bodyFontColor: "#858796",
            titleFontColor: "#6e707e",
            borderColor: "#dddfeb",
            borderWidth: 1,
            xPadding: 15,
            yPadding: 15,
            displayColors: false,
            callbacks: {
              label: function (tooltipItem) {
                return tooltipItem.yLabel + ' research record(s)';
              }
            }
          }
        }
      });
    }

    // ===== SDG Alignment (Horizontal Bar, per-SDG official colors) =====
    var sdgLabels = CFG.sdgChartLabels || [];
    var sdgFull = CFG.sdgChartFull || [];
    var sdgCounts = CFG.sdgChartCounts || [];
    var sdgColors = CFG.sdgChartColors || [];

    var ctxSdg = document.getElementById('sdgChart');
    if (ctxSdg && sdgCounts.length) {
      new Chart(ctxSdg, {
        type: 'horizontalBar',
        data: {
          labels: sdgLabels,
          datasets: [{
            label: 'Research Count',
            data: sdgCounts,
            backgroundColor: sdgColors,
            borderWidth: 0
          }]
        },
        options: {
          maintainAspectRatio: false,
          layout: { padding: { left: 10, right: 20, top: 10, bottom: 0 } },
          scales: {
            xAxes: [{
              ticks: { beginAtZero: true, precision: 0 },
              gridLines: {
                color: "rgb(234, 236, 244)",
                drawBorder: false,
                borderDash: [2]
              }
            }],
            yAxes: [{ gridLines: { display: false, drawBorder: false } }]
          },
          legend: { display: false },
          tooltips: {
            backgroundColor: "rgb(255,255,255)",
            bodyFontColor: "#858796",
            titleFontColor: "#6e707e",
            borderColor: "#dddfeb",
            borderWidth: 1,
            xPadding: 15,
            yPadding: 15,
            displayColors: false,
            callbacks: {
              title: function (tooltipItem) {
                var idx = tooltipItem[0].index;
                return sdgFull[idx] || '';
              },
              label: function (tooltipItem) {
                return tooltipItem.xLabel + ' research record(s)';
              }
            }
          }
        }
      });
    }

    // ===== Research Category Breakdown (Horizontal Bar) =====
    var categoryLabels = CFG.categoryChartLabels || [];
    var categoryCounts = CFG.categoryChartCounts || [];

    var ctxCategory = document.getElementById('categoryChart');
    if (ctxCategory && categoryCounts.length) {
      new Chart(ctxCategory, {
        type: 'horizontalBar',
        data: {
          labels: categoryLabels,
          datasets: [{
            label: 'Research Count',
            data: categoryCounts,
            backgroundColor: "rgba(54, 185, 204, 0.75)",
            borderWidth: 0
          }]
        },
        options: {
          maintainAspectRatio: false,
          layout: { padding: { left: 10, right: 20, top: 10, bottom: 0 } },
          scales: {
            xAxes: [{
              ticks: { beginAtZero: true, precision: 0 },
              gridLines: {
                color: "rgb(234, 236, 244)",
                drawBorder: false,
                borderDash: [2]
              }
            }],
            yAxes: [{ gridLines: { display: false, drawBorder: false } }]
          },
          legend: { display: false },
          tooltips: {
            backgroundColor: "rgb(255,255,255)",
            bodyFontColor: "#858796",
            titleFontColor: "#6e707e",
            borderColor: "#dddfeb",
            borderWidth: 1,
            xPadding: 15,
            yPadding: 15,
            displayColors: false,
            callbacks: {
              label: function (tooltipItem) {
                return tooltipItem.xLabel + ' research record(s)';
              }
            }
          }
        }
      });
    }

    // ===== Research by Department (Bar, Research Head only) =====
    var deptLabels = CFG.deptChartLabels || [];
    var deptCounts = CFG.deptChartCounts || [];

    var ctxDept = document.getElementById('deptChart');
    if (ctxDept && deptCounts.length) {
      new Chart(ctxDept, {
        type: 'bar',
        data: {
          labels: deptLabels,
          datasets: [{
            label: 'Research Count',
            data: deptCounts,
            backgroundColor: "rgba(246, 194, 62, 0.75)",
            borderColor: "rgba(246, 194, 62, 1)",
            borderWidth: 1
          }]
        },
        options: {
          maintainAspectRatio: false,
          layout: { padding: { left: 10, right: 20, top: 10, bottom: 0 } },
          scales: {
            xAxes: [{
              gridLines: { display: false, drawBorder: false },
              ticks: { maxRotation: 0, minRotation: 0 }
            }],
            yAxes: [{
              ticks: { beginAtZero: true, padding: 10, maxTicksLimit: 6, precision: 0 },
              gridLines: {
                color: "rgb(234, 236, 244)",
                zeroLineColor: "rgb(234, 236, 244)",
                drawBorder: false,
                borderDash: [2],
                zeroLineBorderDash: [2]
              }
            }]
          },
          legend: { display: false },
          tooltips: {
            backgroundColor: "rgb(255,255,255)",
            bodyFontColor: "#858796",
            titleFontColor: "#6e707e",
            borderColor: "#dddfeb",
            borderWidth: 1,
            xPadding: 15,
            yPadding: 15,
            displayColors: false,
            callbacks: {
              label: function (tooltipItem) {
                return tooltipItem.yLabel + ' research record(s)';
              }
            }
          }
        }
      });
    }

  })();

  // ===========================
  // Realtime reactivity
  // ===========================
  (function () {
    var KPI_ENDPOINT = 'api/dashboard_kpi.php';

    function updateKpiCards(data) {
      if (!data) return;

      var kpiSelectors = {};
      var cards = document.querySelectorAll('.card.border-left-primary, .card.border-left-info, .card.border-left-success, .card.border-left-warning, .card.border-left-secondary');
      cards.forEach(function (card) {
        if (card.classList.contains('border-left-primary')) kpiSelectors.total = card.querySelector('.h5');
        if (card.classList.contains('border-left-info')) kpiSelectors.activeRecent = card.querySelector('.h5');
        if (card.classList.contains('border-left-success')) kpiSelectors.published = card.querySelector('.h5');
        if (card.classList.contains('border-left-warning')) kpiSelectors.unpublished = card.querySelector('.h5');
        if (card.classList.contains('border-left-secondary')) kpiSelectors.archived = card.querySelector('.h5');
      });

      if (data.total !== undefined && kpiSelectors.total) {
        kpiSelectors.total.textContent = Number(data.total).toLocaleString();
      }
      if (data.active_recent !== undefined && kpiSelectors.activeRecent) {
        kpiSelectors.activeRecent.textContent = Number(data.active_recent).toLocaleString();
      }
      if (data.published !== undefined && kpiSelectors.published) {
        kpiSelectors.published.textContent = Number(data.published).toLocaleString();
      }
      if (data.unpublished !== undefined && kpiSelectors.unpublished) {
        kpiSelectors.unpublished.textContent = Number(data.unpublished).toLocaleString();
      }
      if (data.archived !== undefined && kpiSelectors.archived) {
        kpiSelectors.archived.textContent = Number(data.archived).toLocaleString();
      }

      // Coordinator count (Head only)
      if (data.coorCount !== undefined) {
        document.querySelectorAll('.card.border-left-dark .h5').forEach(function (el) {
          el.textContent = Number(data.coorCount).toLocaleString();
        });
      }
    }

    function fetchKpiAndUpdate() {
      fetch(KPI_ENDPOINT + '?_=' + Date.now(), {
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data) updateKpiCards(data);
        })
        .catch(function () {});
    }

    document.addEventListener('realtime:research', function () {
      fetchKpiAndUpdate();
    });
    document.addEventListener('realtime:user', function () {
      fetchKpiAndUpdate();
    });

    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) {
        fetchKpiAndUpdate();
      }
    });
  })();
})();
