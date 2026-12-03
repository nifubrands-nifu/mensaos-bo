{{-- Invoice lines editor. Expects $revenue (revenue accounts), optional $old (list of lines) and $idp (id prefix). --}}
@php($idp = $idp ?? 'ln')
@php($seed = collect($old ?? [])->values()->all() ?: [[]])
@php($acctOpts = $revenue->map(fn ($a) => ['id' => $a->id, 'l' => $a->code.' '.$a->name])->values()->all())
<table class="lines"><thead><tr><th>Description</th><th style="width:80px">Qty</th><th style="width:110px">Unit price</th><th style="width:80px">Tax %</th><th>Revenue account</th></tr></thead><tbody id="{{ $idp }}-body"></tbody></table>
<p><button type="button" class="btn" id="{{ $idp }}-add">Add a line</button> <span class="muted">Leave tax % blank for the standard VAT rate. Leave the account blank for Sales.</span></p>
<script>
(function () {
  var accts = @json($acctOpts), seed = @json($seed), body = document.getElementById('{{ $idp }}-body');
  function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;'); }
  function add(v) {
    v = v || {}; var n = body.children.length, tr = document.createElement('tr');
    tr.innerHTML = '<td><input name="lines[' + n + '][description]" value="' + esc(v.description) + '" maxlength="200" style="width:100%"></td>'
      + '<td><input name="lines[' + n + '][qty]" value="' + esc(v.qty == null ? 1 : v.qty) + '" style="width:70px"></td>'
      + '<td><input name="lines[' + n + '][unit]" value="' + esc(v.unit) + '" style="width:100px"></td>'
      + '<td><input name="lines[' + n + '][tax_pct]" value="' + esc(v.tax_pct) + '" style="width:70px"></td>'
      + '<td><select name="lines[' + n + '][account]"><option value="">Sales</option>' + accts.map(function (a) { return '<option value="' + a.id + '"' + (String(v.account) === String(a.id) ? ' selected' : '') + '>' + esc(a.l) + '</option>'; }).join('') + '</select></td>';
    body.appendChild(tr);
  }
  seed.forEach(add);
  document.getElementById('{{ $idp }}-add').addEventListener('click', function () { add(); });
})();
</script>
