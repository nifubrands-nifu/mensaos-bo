// Collapsible tree tables. A row is <tr data-n="key" data-p="parentKey">; group rows hold a .tcaret button.
// Without script every row simply shows, so nothing is lost. Search keeps matching rows and the groups above them open.
(function () {
  function init(table) {
    var rows = Array.prototype.slice.call(table.querySelectorAll('tbody > tr[data-n]'));
    if (!rows.length) return;
    var byKey = {}, kids = {};
    rows.forEach(function (r) { byKey[r.dataset.n] = r; var p = r.dataset.p || ''; (kids[p] = kids[p] || []).push(r); });
    var collapsed = {};
    function visible(r) {
      for (var p = r.dataset.p; p; p = byKey[p] && byKey[p].dataset.p) { if (collapsed[p]) return false; }
      return true;
    }
    function paint() {
      rows.forEach(function (r) {
        var show = visible(r) && !r.classList.contains('t-nomatch');
        r.classList.toggle('t-hide', !show);
        var c = r.querySelector('.tcaret');
        if (c) { c.textContent = collapsed[r.dataset.n] ? '▸' : '▾'; c.setAttribute('aria-expanded', collapsed[r.dataset.n] ? 'false' : 'true'); }
      });
    }
    table.addEventListener('click', function (e) {
      var b = e.target.closest('.tcaret'); if (!b) return;
      var k = b.closest('tr').dataset.n; collapsed[k] = !collapsed[k]; paint();
    });
    var bar = table.previousElementSibling && table.previousElementSibling.classList.contains('treebar') ? table.previousElementSibling : null;
    function all(open) { rows.forEach(function (r) { if (kids[r.dataset.n]) collapsed[r.dataset.n] = !open; }); paint(); }
    if (bar) {
      var ex = bar.querySelector('[data-tree-expand]'), co = bar.querySelector('[data-tree-collapse]'), q = bar.querySelector('[data-tree-search]');
      ex && ex.addEventListener('click', function () { all(true); });
      co && co.addEventListener('click', function () { all(false); });
      q && q.addEventListener('input', function () {
        var t = q.value.trim().toLowerCase();
        rows.forEach(function (r) { r.classList.remove('t-nomatch'); });
        if (t) {
          var keep = {};
          rows.forEach(function (r) {
            if (r.textContent.toLowerCase().indexOf(t) !== -1) { for (var x = r; x; x = byKey[x.dataset.p]) { keep[x.dataset.n] = true; if (!x.dataset.p) break; } }
          });
          rows.forEach(function (r) { if (!keep[r.dataset.n]) r.classList.add('t-nomatch'); else if (kids[r.dataset.n]) collapsed[r.dataset.n] = false; });
        }
        paint();
      });
    }
    // very long lists open with only the top level showing
    if (rows.length > 300) { all(false); } else { paint(); }
  }
  document.addEventListener('DOMContentLoaded', function () { document.querySelectorAll('table.tree').forEach(init); });
})();
