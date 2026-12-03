// MensaOS Back Office: every data table becomes a DataTable (search, sort, page length, paging).
// - A plain table whose first row is all <th> is upgraded in place. Rows that only say "nothing here" are removed so the empty message is DataTables'.
// - A table with data-dt-server="URL" loads its rows from the server a page at a time (large registers). data-dt-filters is the filter form's values,
//   data-dt-columns describes the columns: [{"data": "site"}, {"data": "order", "kind": "link"}, {"data": "total", "kind": "money"}, {"data": "status", "kind": "status"}].
// - Add class "nodt" to a table to leave it alone. If the DataTables library cannot load (offline), the tables stay as plain tables.
(function () {
  'use strict';
  if (!window.DataTable) return;
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var LANG = { search: 'Search:', lengthMenu: 'Show _MENU_', info: 'Showing _START_ to _END_ of _TOTAL_', infoEmpty: 'Nothing to show', infoFiltered: '(filtered from _MAX_)', zeroRecords: 'Nothing matches that search.', paginate: { previous: '‹', next: '›' } };
  var LENGTHS = [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']];

  function headerCells(t) {
    var rows = t.querySelectorAll(':scope > thead > tr, :scope > tbody > tr, :scope > tr');
    var first = rows[0];
    if (!first || !first.children.length) return null;
    for (var i = 0; i < first.children.length; i++) if (first.children[i].tagName !== 'TH') return null;
    return { row: first, rows: rows };
  }

  function colDefs(ths) {
    var defs = [];
    ths.forEach(function (th, i) {
      var d = { targets: i };
      if (th.classList.contains('n')) { d.type = 'num-fmt'; d.className = 'dt-right'; }
      if (!th.textContent.trim()) { d.orderable = false; d.searchable = false; }
      defs.push(d);
    });
    return defs;
  }

  function upgrade(t) {
    var h = headerCells(t);
    if (!h) return;
    var ths = Array.prototype.slice.call(h.row.children), n = ths.length, emptyText = null, body = [];
    for (var i = 1; i < h.rows.length; i++) {
      var r = h.rows[i], cells = r.children;
      if (cells.length === 1 && cells[0].colSpan > 1) { emptyText = cells[0].textContent.trim(); continue; }   // the "nothing here" row
      if (cells.length !== n) return;                                                                          // irregular table: leave it plain
      body.push(r);
    }
    if (!t.tHead) {
      var thead = document.createElement('thead');
      thead.appendChild(h.row);
      t.insertBefore(thead, t.firstChild);
    }
    var tbody = t.tBodies[0] || t.appendChild(document.createElement('tbody'));
    if (!t.tBodies.length) t.appendChild(tbody);
    Array.prototype.slice.call(t.querySelectorAll(':scope > tr')).forEach(function (r) { r.remove(); });
    body.forEach(function (r) { tbody.appendChild(r); });
    Array.prototype.slice.call(tbody.children).forEach(function (r) { if (r.children.length === 1 && r.children[0].colSpan > 1) r.remove(); });
    var lang = Object.assign({}, LANG, { emptyTable: emptyText || 'Nothing to show.' });
    new DataTable(t, { columnDefs: colDefs(ths), order: [], pageLength: 25, lengthMenu: LENGTHS, language: lang, autoWidth: false });
    t.classList.add('dt-ready');
  }

  function server(t) {
    var ths = Array.prototype.slice.call(t.querySelectorAll('thead th')), spec = JSON.parse(t.dataset.dtColumns || '[]'), filters = JSON.parse(t.dataset.dtFilters || '{}');
    var columns = spec.map(function (c, i) {
      var col = { data: c.data, className: ths[i] && ths[i].classList.contains('n') ? 'dt-right' : '', orderable: c.orderable !== false };
      if (c.kind === 'link') col.render = function (v, type, row) { return type === 'display' ? '<a href="' + esc(row.url) + '">' + esc(v) + '</a>' : v; };
      else if (c.kind === 'status') col.render = function (v, type) { return type === 'display' && v ? '<span class="badge ' + esc(v.class) + '">' + esc(v.label) + '</span>' : (v ? v.label : ''); };
      else col.render = function (v, type) { return type === 'display' ? esc(v) : v; };
      return col;
    });
    new DataTable(t, {
      serverSide: true, processing: true, columns: columns, order: [[2, 'desc']], pageLength: 25, lengthMenu: LENGTHS, language: Object.assign({}, LANG, { emptyTable: 'No sales match.' }), autoWidth: false,
      ajax: { url: t.dataset.dtServer, data: function (d) { Object.keys(filters).forEach(function (k) { if (filters[k] !== null && filters[k] !== '') d[k] = filters[k]; }); } },
    });
    t.classList.add('dt-ready');
  }

  function init() {
    document.querySelectorAll('main table').forEach(function (t) {
      if (t.classList.contains('nodt') || t.classList.contains('dt-ready')) return;
      try { t.dataset.dtServer ? server(t) : upgrade(t); } catch (e) { if (window.console) console.warn('DataTable skipped', e); }
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
