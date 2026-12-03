@php
    $c = $cfg; $acc = $cfg['accent']; $fs = $cfg['font_size'] * ($cfg['body']['compact'] ? 0.92 : 1);
    $hdrFill = $cfg['body']['header_fill'] === 'accent' ? $acc : ($cfg['body']['header_fill'] === 'light' ? '#eef3f8' : 'transparent');
    $hdrInk = $cfg['body']['header_fill'] === 'accent' ? '#ffffff' : $cfg['text_color'];
    $style = $cfg['body']['table_style'];
    $layout = $cfg['header']['layout'];
    $pad = $cfg['body']['compact'] ? '3px 6px' : '6px 8px';
    $margin = $thermal ? 4 : $cfg['margin_mm'];
@endphp
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $title }} {{ $doc['number'] }}</title>
<style>
@page{size:{{ $pageSize }}{{ $landscape ? ' landscape' : '' }};margin:{{ $margin }}mm;@if(! $thermal && $cfg['footer']['page_numbers']) @bottom-right{content:"Page " counter(page);font:9px {{ $font }};color:#667} @endif}
*{box-sizing:border-box}
html{background:#e9edf2}
body{margin:0;font-family:{!! $font !!};font-size:{{ $fs }}px;color:{{ $cfg['text_color'] }};line-height:1.4}
.bar{display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;padding:10px 16px;background:#fff;border-bottom:1px solid #d9e1ea;font:14px Inter,Arial,sans-serif}
.bar a,.bar button,.bar select{font:inherit;padding:6px 14px;border-radius:8px;border:1px solid #c9d3de;background:#fff;color:#072D59;text-decoration:none;cursor:pointer}.bar .p{background:#072D59;color:#fff;border-color:#072D59}
.sheet{position:relative;background:#fff;margin:16px auto;padding:{{ $margin }}mm;width:{{ $thermal ? '80mm' : ($landscape ? ($cfg['paper'] === 'a5' ? '210mm' : ($cfg['paper'] === 'a4' ? '297mm' : '11in')) : ($cfg['paper'] === 'a5' ? '148mm' : ($cfg['paper'] === 'a4' ? '210mm' : '8.5in'))) }};min-height:{{ $thermal ? 'auto' : '40vh' }};box-shadow:0 6px 24px -12px rgba(7,13,34,.35)}
.hd{display:flex;gap:18px;justify-content:space-between;align-items:flex-start;margin-bottom:14px;padding-bottom:10px;border-bottom:2px solid {{ $acc }}}
.hd.center{flex-direction:column;align-items:center;text-align:center}.hd.left{flex-direction:column;align-items:flex-start}
.biz{display:flex;gap:12px;align-items:center}.biz.r{flex-direction:row-reverse}.hd.center .biz{flex-direction:column}
.biz.below{flex-direction:column;align-items:flex-start;gap:6px}.biz.below.r{align-items:flex-end;text-align:right}.hd.center .biz.below{align-items:center;text-align:center}
.biz img{height:{{ $cfg['header']['logo_height'] }}px;max-width:240px;object-fit:contain}
.biz .nm{font-size:1.5em;font-weight:700;color:{{ $acc }};line-height:1.15}.biz small{display:block;color:#4b5563}
.ttl{text-align:right}.hd.center .ttl,.hd.left .ttl{text-align:inherit}.ttl h1{margin:0;font-size:1.9em;letter-spacing:.02em;color:{{ $acc }};text-transform:uppercase}.ttl .no{font-size:1.15em;font-weight:600}
.badge{display:inline-block;margin-top:4px;padding:2px 10px;border-radius:99px;border:1px solid {{ $acc }};color:{{ $acc }};font-size:.8em;font-weight:600;text-transform:uppercase;letter-spacing:.05em}.badge.void{color:#b3261e;border-color:#b3261e}
.cust{margin:0 0 10px;color:#374151}
.info{display:flex;gap:24px;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap}.info>div{min-width:180px;flex:1}
.info h4{margin:0 0 3px;font-size:.78em;text-transform:uppercase;letter-spacing:.08em;color:{{ $acc }}}
.kv{display:grid;grid-template-columns:auto 1fr;gap:2px 14px}.kv dt{color:#6b7280}.kv dd{margin:0;font-weight:600}
h3.tt{margin:14px 0 4px;font-size:1em;color:{{ $acc }}}
table.t{width:100%;border-collapse:collapse;margin:4px 0 8px}
table.t th{background:{{ $hdrFill }};color:{{ $hdrInk }};text-align:left;padding:{{ $pad }};font-size:.88em;text-transform:uppercase;letter-spacing:.04em;{{ $style === 'grid' ? 'border:1px solid #9aa7b5;' : '' }}}
table.t td{padding:{{ $pad }};vertical-align:top;{{ $style === 'grid' ? 'border:1px solid #c5ced8;' : ($style === 'plain' ? '' : 'border-bottom:1px solid #dde4ec;') }}white-space:pre-line}
@if($style === 'striped') table.t tbody tr:nth-child(even) td{background:#f5f8fb} @endif
.r{text-align:right}.c{text-align:center}.n{width:28px;color:#6b7280}
.tot{margin-left:auto;margin-top:6px;min-width:46%;max-width:100%}.tot div{display:flex;justify-content:space-between;gap:24px;padding:3px 8px;border-bottom:1px solid #e5eaf0}
.tot .s{font-weight:700;font-size:1.12em;color:{{ $acc }};border-top:2px solid {{ $acc }};border-bottom:0;margin-top:2px}
.words{margin:8px 0;font-style:italic;color:#374151}
.note,.intro,.terms,.bank{margin:10px 0;white-space:pre-line}.terms h4,.bank h4,.note h4{margin:0 0 2px;font-size:.78em;text-transform:uppercase;letter-spacing:.08em;color:{{ $acc }}}.terms,.bank{font-size:.9em;color:#374151}
.sigs{display:flex;gap:22px;margin-top:34px;flex-wrap:wrap}.sigs div{flex:1;min-width:120px;border-top:1px solid #6b7280;padding-top:3px;font-size:.85em;color:#374151}
.ft{margin-top:16px;padding-top:6px;border-top:1px solid #d5dce5;font-size:.82em;color:#6b7280;display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
.wm{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;font-size:7em;font-weight:800;letter-spacing:.1em;color:rgba(120,130,145,.16);transform:rotate(-28deg);overflow:hidden}
@media print{html{background:#fff}.bar{display:none}.sheet{margin:0;padding:0;box-shadow:none;width:auto;min-height:0}.hd,table.t tr,.sigs{break-inside:avoid}table.t th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style></head><body>
@if(! empty($opts['toolbar']))
<div class="bar"><div><b>{{ $title }}</b> {{ $doc['number'] }}</div><div style="display:flex;gap:8px;align-items:center">
@if(! empty($opts['templates']) && count($opts['templates']) > 1)<form method="get" style="margin:0"><select name="template" onchange="this.form.submit()" aria-label="Layout">@foreach($opts['templates'] as $tid => $tn)<option value="{{ $tid }}" {{ (int) ($opts['current'] ?? 0) === (int) $tid ? 'selected' : '' }}>{{ $tn }}</option>@endforeach</select>@foreach(request()->except('template') as $qk => $qv)<input type="hidden" name="{{ $qk }}" value="{{ $qv }}">@endforeach</form>@endif
@if(! empty($opts['back']))<a href="{{ $opts['back'] }}">Back</a>@endif<button class="p" onclick="window.print()">Print</button></div></div>
@endif
<div class="sheet">
@if($watermark !== '')<div class="wm">{{ $watermark }}</div>@endif
<div class="hd {{ $layout === 'split' ? '' : $layout }}">
  <div class="biz {{ ($cfg['header']['name_position'] ?? 'below') === 'below' ? 'below' : '' }} {{ $cfg['header']['logo_side'] === 'right' && $layout === 'split' ? 'r' : '' }}">
    @if($logo)<img src="{{ $logo }}" alt="">@endif
    <div>@if($cfg['header']['show_name'])<div class="nm">{{ $biz['company_name'] }}</div>@endif
      @if($siteName)<small>{{ $siteName }}</small>@endif
      @foreach($addr as $l)<small>{{ $l }}</small>@endforeach
      @if($contact)<small>{{ implode(' · ', $contact) }}</small>@endif
      @if($customText)<small style="white-space:pre-line">{{ $customText }}</small>@endif</div></div>
  <div class="ttl"><h1>{{ $title }}</h1><div class="no">{{ $doc['number'] }}</div>@if($doc['date'])<div>{{ $doc['date'] }}</div>@endif
    @if($cfg['body']['show_status'] && $statusLabel !== '')<span class="badge {{ ! empty($doc['void']) ? 'void' : '' }}">{{ $statusLabel }}</span>@endif</div>
</div>
@if($intro !== '')<div class="intro">{{ $intro }}</div>@endif
@if($parties || $meta)
<div class="info">
@foreach($parties as $p)<div><h4>{{ $p['label'] }}</h4>@foreach($p['lines'] as $i => $l)<div @if($i === 0) style="font-weight:600" @endif>{{ $l }}</div>@endforeach</div>@endforeach
@if($meta)<div><dl class="kv">@foreach($meta as $m)<dt>{{ $m['label'] }}</dt><dd>{{ $m['value'] }}</dd>@endforeach</dl></div>@endif
</div>
@endif
@foreach($tables as $t)
@if(count($tables) > 1)<h3 class="tt">{{ $t['title'] }}</h3>@endif
<table class="t"><thead><tr>@if($cfg['body']['row_numbers'])<th class="n">#</th>@endif @foreach($t['cols'] as $col)<th class="{{ $col['align'] === 'r' ? 'r' : ($col['align'] === 'c' ? 'c' : '') }}">{{ $col['label'] }}</th>@endforeach</tr></thead>
<tbody>@forelse($t['rows'] as $i => $row)<tr>@if($cfg['body']['row_numbers'])<td class="n">{{ $i + 1 }}</td>@endif @foreach($t['cols'] as $col)<td class="{{ $col['align'] === 'r' ? 'r' : ($col['align'] === 'c' ? 'c' : '') }}">{{ $row[$col['key']] ?? '' }}</td>@endforeach</tr>
@empty<tr><td colspan="{{ count($t['cols']) + ($cfg['body']['row_numbers'] ? 1 : 0) }}" style="color:#6b7280">Nothing to list.</td></tr>@endforelse</tbody></table>
@endforeach
@if($totals)<div class="tot">@foreach($totals as $t)<div class="{{ $t['strong'] ? 's' : '' }}"><span>{{ $t['label'] }}</span><span>{{ $t['key'] === 'variance' || $t['key'] === 'debit' || $t['key'] === 'credit' ? '' : $doc['currency'].' ' }}{{ $t['value'] }}</span></div>@endforeach</div>@endif
@if($words)<div class="words">{{ $words }}</div>@endif
@if(! empty($doc['notes']))<div class="note"><h4>Notes</h4>{{ $doc['notes'] }}</div>@endif
@if($bank !== '')<div class="bank"><h4>Payment details</h4>{{ $bank }}</div>@endif
@if($terms !== '')<div class="terms"><h4>Terms and conditions</h4>{{ $terms }}</div>@endif
@if($sigLabels)<div class="sigs">@foreach($sigLabels as $s)<div>{{ $s }}<br>&nbsp;<br><span style="color:#9aa3af">Name · Signature · Date</span></div>@endforeach</div>@endif
@if($footerText !== '' || $printedBy || $printedAt)<div class="ft"><span>{{ $footerText }}</span><span>@if($printedBy)Printed by {{ $printedBy }}@endif @if($printedAt) {{ $printedBy ? 'on' : 'Printed' }} {{ $printedAt }}@endif</span></div>@endif
</div></body></html>
