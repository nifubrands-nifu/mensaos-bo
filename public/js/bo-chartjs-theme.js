/* One look for every Chart.js chart in the Back Office: smooth entrance, gradient fills, rounded bars, soft grid, and a dark tooltip that shows every series for the point.
   Load it right after Chart.js. It only sets defaults, so a chart that sets its own option keeps it. Animations stop when the person prefers reduced motion. */
(function () {
  if (typeof Chart === 'undefined') return;
  var still = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var D = Chart.defaults;
  D.font.family = getComputedStyle(document.body).fontFamily || 'system-ui, sans-serif';
  D.font.size = 12;
  D.color = '#5b6778';
  D.animation = still ? false : { duration: 900, easing: 'easeOutQuart' };
  D.interaction = { mode: 'index', intersect: false };
  D.elements.line.tension = 0.35;
  D.elements.line.borderWidth = 2.5;
  D.elements.line.borderCapStyle = 'round';
  D.elements.point.radius = 3;
  D.elements.point.hoverRadius = 6;
  D.elements.point.hoverBorderWidth = 2;
  D.elements.point.hoverBorderColor = '#fff';
  D.elements.bar.borderRadius = 6;
  D.elements.bar.borderSkipped = false;
  D.elements.arc.borderWidth = 2;
  D.elements.arc.borderColor = '#fff';
  D.elements.arc.hoverOffset = 8;
  D.scale.grid.color = 'rgba(24,34,48,.07)';
  D.scale.grid.drawTicks = false;
  D.scale.border = { display: false };
  D.plugins.legend.labels.usePointStyle = true;
  D.plugins.legend.labels.boxWidth = 8;
  D.plugins.legend.labels.padding = 14;
  var tt = D.plugins.tooltip;
  tt.backgroundColor = '#0B1633';
  tt.titleColor = '#fff';
  tt.bodyColor = '#fff';
  tt.padding = 10;
  tt.cornerRadius = 10;
  tt.boxPadding = 4;
  tt.usePointStyle = true;
  tt.caretSize = 6;

  ['scatter', 'doughnut', 'pie', 'bubble'].forEach(function (t) { if (Chart.overrides[t]) Chart.overrides[t].interaction = { mode: 'nearest', intersect: true }; });   // one point or slice at a time

  function rgba(hex, a) {
    if (typeof hex !== 'string') return null;
    var m = /^#([0-9a-f]{3}|[0-9a-f]{6})([0-9a-f]{2})?$/i.exec(hex); if (!m) return null;
    var h = m[1]; if (h.length === 3) h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2];
    return 'rgba(' + parseInt(h.slice(0, 2), 16) + ',' + parseInt(h.slice(2, 4), 16) + ',' + parseInt(h.slice(4, 6), 16) + ',' + a + ')';
  }

  /* gradient under lines and along bars, built from each series' own colour once the chart area is known */
  Chart.register({
    id: 'boGradient',
    beforeDatasetsDraw: function (chart) {
      var area = chart.chartArea; if (!area) return;
      chart.data.datasets.forEach(function (ds, i) {
        var type = ds.type || chart.config.type, meta = chart.getDatasetMeta(i); if (meta.hidden) return;
        if (ds._boBase === undefined) ds._boBase = ds.backgroundColor;
        var ctx = chart.ctx, g;
        if (type === 'line' && ds.fill) {
          var c = rgba(ds.borderColor, 1); if (!c) return;
          g = ctx.createLinearGradient(0, area.top, 0, area.bottom); g.addColorStop(0, rgba(ds.borderColor, 0.3)); g.addColorStop(1, rgba(ds.borderColor, 0));
          ds.backgroundColor = g;
        } else if (type === 'bar' && typeof ds._boBase === 'string' && rgba(ds._boBase.slice(0, 7), 1)) {
          var horiz = chart.options.indexAxis === 'y', base = ds._boBase.slice(0, 7);
          g = horiz ? ctx.createLinearGradient(area.left, 0, area.right, 0) : ctx.createLinearGradient(0, area.top, 0, area.bottom);
          g.addColorStop(0, rgba(base, horiz ? 0.78 : 1)); g.addColorStop(1, rgba(base, horiz ? 1 : 0.72));
          ds.backgroundColor = g;
        }
      });
    }
  });
})();
