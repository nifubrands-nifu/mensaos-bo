@extends('layouts.app')
@section('title', $def['label'].' template')
@section('content')
@php
    $h = $cfg['header']; $b = $cfg['body']; $f = $cfg['footer']; $sg = $cfg['signatures']; $wm = $cfg['watermark'];
    $fields = \App\Services\Documents\DocumentRegistry::fields($type);
    $kinds = ['party' => 'Parties (who it is for / from)', 'meta' => 'Details', 'total' => 'Totals'];
    $sigText = implode("\n", $sg['labels'] ?: ($def['signatures'] ?? []));
    $sel = fn ($v, $cur) => (string) $v === (string) $cur ? 'selected' : '';
@endphp
<p class="muted" style="margin:0"><a href="{{ route('doctpl.index') }}">← Document templates</a></p>
<h1 style="margin-top:4px">{{ $def['label'] }}</h1>
@if(session('ok'))<p class="flash ok">{{ session('ok') }}</p>@endif
@if($errors->any())<p class="flash bad">{{ $errors->first() }}</p>@endif
<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px">
@foreach($list as $t)<a class="btn {{ $t->id === $tpl->id ? 'primary' : '' }}" href="{{ route('doctpl.edit', [$type, 't' => $t->id]) }}">{{ $t->name }}@if($t->is_default) ★@endif @if(! $t->is_active)<small>(off)</small>@endif @if($t->site_id)<small>· {{ $sites->firstWhere('id', $t->site_id)->code ?? 'site' }}</small>@endif</a>@endforeach
<form method="post" action="{{ route('doctpl.create', $type) }}" class="row" style="gap:6px;flex-wrap:nowrap">@csrf<input type="hidden" name="copy_from" value="{{ $tpl->id }}"><input type="text" name="name" placeholder="New layout name (copies this one)" maxlength="80" required style="min-width:230px"><button class="btn">Add layout</button></form>
</div>
<div style="display:grid;grid-template-columns:minmax(340px,480px) minmax(0,1fr);gap:18px;align-items:start" class="dt-split">
<div>
<form method="post" action="{{ route('doctpl.update', $tpl) }}" id="tplform">@csrf @method('PUT')
<div class="card"><div class="row"><div><label>Layout name</label><input type="text" name="name" value="{{ old('name', $tpl->name) }}" maxlength="80" required></div>
<div><label>Use at</label><select name="site_id"><option value="">All sites</option>@foreach($sites as $s)<option value="{{ $s->id }}" {{ $sel($s->id, $tpl->site_id) }}>{{ $s->name }} only</option>@endforeach</select></div></div>
<label class="check" style="margin-top:8px"><input type="checkbox" name="is_active" value="1" {{ $tpl->is_active ? 'checked' : '' }}> Available when printing</label></div>

<details class="card" open><summary><b>Page</b></summary><div class="row" style="margin-top:8px">
<div><label>Paper</label><select name="paper">@foreach(\App\Services\Documents\TemplateConfig::PAPERS as $k => $l)<option value="{{ $k }}" {{ $sel($k, $cfg['paper']) }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Orientation</label><select name="orientation"><option value="portrait" {{ $sel('portrait', $cfg['orientation']) }}>Portrait</option><option value="landscape" {{ $sel('landscape', $cfg['orientation']) }}>Landscape</option></select></div>
<div><label>Margin (mm)</label><input type="number" name="margin_mm" min="4" max="40" value="{{ $cfg['margin_mm'] }}"></div>
<div><label>Font</label><select name="font">@foreach(\App\Services\Documents\TemplateConfig::FONTS as $k => $l)<option value="{{ $k }}" {{ $sel($k, $cfg['font']) }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Text size (px)</label><input type="number" name="font_size" min="8" max="16" value="{{ $cfg['font_size'] }}"></div>
<div><label>Accent colour</label><input type="color" name="accent" value="{{ $cfg['accent'] }}"></div>
<div><label>Text colour</label><input type="color" name="text_color" value="{{ $cfg['text_color'] }}"></div></div></details>

<details class="card"><summary><b>Header</b></summary>
<div class="row" style="margin-top:8px"><div><label>Layout</label><select name="header[layout]">@foreach(\App\Services\Documents\TemplateConfig::HEADER_LAYOUTS as $k => $l)<option value="{{ $k }}" {{ $sel($k, $h['layout']) }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Company name</label><select name="header[name_position]"><option value="below" {{ $sel('below', $h['name_position'] ?? 'below') }}>Below the logo</option><option value="beside" {{ $sel('beside', $h['name_position'] ?? 'below') }}>Beside the logo</option></select></div>
<div><label>Logo side (split layout)</label><select name="header[logo_side]"><option value="left" {{ $sel('left', $h['logo_side']) }}>Left of the name</option><option value="right" {{ $sel('right', $h['logo_side']) }}>Right of the name</option></select></div>
<div><label>Logo height (px)</label><input type="number" name="header[logo_height]" min="20" max="160" value="{{ $h['logo_height'] }}"></div></div>
<div class="row" style="margin-top:6px">@foreach(['show_logo' => 'Logo', 'show_name' => 'Business name', 'show_address' => 'Address', 'show_phone' => 'Phone', 'show_email' => 'Email', 'show_pin' => 'Tax PIN', 'show_site' => 'Site name'] as $k => $l)
<label class="check" style="flex:0 0 46%"><input type="checkbox" name="header[{{ $k }}]" value="1" {{ ! empty($h[$k]) ? 'checked' : '' }}> {{ $l }}</label>@endforeach</div>
<div class="row" style="margin-top:6px"><div><label>Document title (blank = "{{ $def['title'] }}")</label><input type="text" name="header[title_text]" maxlength="60" value="{{ $h['title_text'] }}"></div></div>
<label>Extra header text (for example a tagline or registration number)</label><textarea name="header[custom_text]" rows="2" maxlength="300">{{ $h['custom_text'] }}</textarea></details>

<details class="card"><summary><b>Details, parties and totals</b></summary><p class="muted">Tick what to print and rename the labels.</p>
@foreach($kinds as $kind => $kl)@php($rows = collect($fields)->where('kind', $kind))@if($rows->isNotEmpty())
<p style="margin:10px 0 4px"><b>{{ $kl }}</b></p>
@foreach($rows as $k => $fd)@php($fc = $cfg['fields'][$k] ?? ['show' => true, 'label' => ''])
<div class="row" style="flex-wrap:nowrap;align-items:center;margin-bottom:4px"><label class="check" style="flex:0 0 22px"><input type="checkbox" name="fields[{{ $k }}][show]" value="1" {{ ! empty($fc['show']) ? 'checked' : '' }}></label>
<input type="text" name="fields[{{ $k }}][label]" value="{{ $fc['label'] ?? '' }}" placeholder="{{ $fd['label'] }}" maxlength="40"></div>@endforeach @endif @endforeach</details>

<details class="card"><summary><b>Table columns</b></summary><p class="muted">Tick the columns to print, rename them, and set their order (lowest number first).</p>
@foreach($def['tables'] as $tk => $tb)
<p style="margin:10px 0 4px"><b>{{ $tb['title'] }}</b></p>
@php($order = $cfg['column_order'][$tk] ?? array_keys($tb['cols']))@php($pos = array_flip($order))
@foreach($tb['cols'] as $ck => $col)@php($cc = $cfg['columns'][$tk][$ck] ?? ['show' => true, 'label' => ''])
<div class="row" style="flex-wrap:nowrap;align-items:center;margin-bottom:4px"><label class="check" style="flex:0 0 22px"><input type="checkbox" name="columns[{{ $tk }}][{{ $ck }}][show]" value="1" {{ ! empty($cc['show']) ? 'checked' : '' }}></label>
<input type="text" name="columns[{{ $tk }}][{{ $ck }}][label]" value="{{ $cc['label'] ?? '' }}" placeholder="{{ $col['label'] }}" maxlength="40"><input type="number" name="columns[{{ $tk }}][{{ $ck }}][pos]" value="{{ ($pos[$ck] ?? count($pos)) + 1 }}" min="1" max="30" style="flex:0 0 64px" title="Order"></div>@endforeach @endforeach
<div style="margin-top:8px"><div class="row"><div><label>Table style</label><select name="body[table_style]">@foreach(\App\Services\Documents\TemplateConfig::TABLE_STYLES as $k => $l)<option value="{{ $k }}" {{ $sel($k, $b['table_style']) }}>{{ $l }}</option>@endforeach</select></div>
<div><label>Column heading fill</label><select name="body[header_fill]"><option value="light" {{ $sel('light', $b['header_fill']) }}>Light grey</option><option value="accent" {{ $sel('accent', $b['header_fill']) }}>Accent colour</option><option value="none" {{ $sel('none', $b['header_fill']) }}>None</option></select></div></div>
<label class="check"><input type="checkbox" name="body[row_numbers]" value="1" {{ ! empty($b['row_numbers']) ? 'checked' : '' }}> Number the rows</label>
<label class="check"><input type="checkbox" name="body[compact]" value="1" {{ ! empty($b['compact']) ? 'checked' : '' }}> Compact rows (more per page)</label>
<label class="check"><input type="checkbox" name="body[show_status]" value="1" {{ ! empty($b['show_status']) ? 'checked' : '' }}> Show the status (Draft, Approved, Void…)</label>
@if(! empty($def['money']))<label class="check"><input type="checkbox" name="body[amount_in_words]" value="1" {{ ! empty($b['amount_in_words']) ? 'checked' : '' }}> Print the total in words</label>@endif</div></details>

<details class="card"><summary><b>Text, terms and footer</b></summary>
<p class="muted">You can use {company} {number} {date} {site} {title} {printed_by} {printed_at} in any text.</p>
<label>Introduction (above the table)</label><textarea name="intro_text" rows="2" maxlength="600">{{ $cfg['intro_text'] }}</textarea>
<label>Payment details (bank, paybill, till number…)</label><textarea name="footer[bank_details]" rows="2" maxlength="400">{{ $f['bank_details'] }}</textarea>
<label>Terms and conditions</label><textarea name="footer[terms]" rows="3" maxlength="1500">{{ $f['terms'] }}</textarea>
<label>Footer line</label><input type="text" name="footer[text]" maxlength="300" value="{{ $f['text'] }}">
<label class="check"><input type="checkbox" name="footer[page_numbers]" value="1" {{ ! empty($f['page_numbers']) ? 'checked' : '' }}> Page numbers</label>
<label class="check"><input type="checkbox" name="footer[printed_by]" value="1" {{ ! empty($f['printed_by']) ? 'checked' : '' }}> Printed by (name)</label>
<label class="check"><input type="checkbox" name="footer[printed_at]" value="1" {{ ! empty($f['printed_at']) ? 'checked' : '' }}> Printed on (date and time)</label></details>

<details class="card"><summary><b>Signatures and watermark</b></summary>
<label class="check" style="margin-top:8px"><input type="checkbox" name="signatures[show]" value="1" {{ ! empty($sg['show']) ? 'checked' : '' }}> Print signature lines</label>
<label>One signature per line (up to 6)</label><textarea name="signatures[labels]" rows="3">{{ $sigText }}</textarea>
<div class="row"><div><label>Watermark text (blank = none)</label><input type="text" name="watermark[text]" maxlength="20" value="{{ $wm['text'] }}"></div></div>
<label class="check"><input type="checkbox" name="watermark[by_status]" value="1" {{ ! empty($wm['by_status']) ? 'checked' : '' }}> Stamp DRAFT or VOID automatically</label></details>

<p style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn primary">Save layout</button></p>
</form>
<div style="display:flex;gap:8px;flex-wrap:wrap">
@unless($tpl->is_default)<form method="post" action="{{ route('doctpl.default', $tpl) }}">@csrf<button class="btn">Make this the default{{ $tpl->site_id ? ' for its site' : '' }}</button></form>@endunless
<form method="post" action="{{ route('doctpl.reset', $tpl) }}" onsubmit="return confirm('Put this layout back to the standard settings?')">@csrf<button class="btn">Reset to standard</button></form>
@unless($tpl->is_default && $list->count() > 1)<form method="post" action="{{ route('doctpl.destroy', $tpl) }}" onsubmit="return confirm('Delete this layout?')">@csrf @method('DELETE')<button class="btn">Delete</button></form>@endunless</div>
<p class="muted" style="margin-top:10px">Saved layouts are used by the Print button on each document. Changes are written to the audit log.</p>
</div>
<div style="position:sticky;top:8px">
<div style="display:flex;gap:8px;align-items:center;justify-content:space-between;margin-bottom:6px;flex-wrap:wrap"><b>Preview</b><span class="muted" id="pvsrc"></span>
<span><label class="check" style="display:inline-flex"><input type="checkbox" id="pvsample" {{ $hasRecord ? '' : 'checked disabled' }}> Made-up data</label> <select id="pvzoom" aria-label="Zoom"><option value="0.5">50%</option><option value="0.65" selected>65%</option><option value="0.8">80%</option><option value="1">100%</option></select></span></div>
<iframe id="pv" title="Preview" style="width:100%;height:78vh;border:1px solid var(--line);border-radius:10px;background:#e9edf2"></iframe></div>
</div>
<style>@media(max-width:1000px){.dt-split{grid-template-columns:1fr!important}}details.card>summary{cursor:pointer}details.card textarea,details.card input[type=text],details.card select,details.card input[type=number]{width:100%}</style>
<script>
(function(){
  var form=document.getElementById('tplform'),pv=document.getElementById('pv'),zoom=document.getElementById('pvzoom'),sample=document.getElementById('pvsample'),src=document.getElementById('pvsrc'),t=null,busy=false,again=false;
  function z(){var v=parseFloat(zoom.value);pv.style.zoom=v;pv.style.width=(100/v)+'%';pv.style.height=(78/v)+'vh';}
  function run(){
    if(busy){again=true;return;} busy=true;
    var fd=new FormData(form);fd.delete('_method');if(sample.checked)fd.append('sample','1');
    fetch(@json(route('doctpl.preview', $type)),{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){src.textContent=r.headers.get('X-Preview-Source')==='record'?'newest real record':'made-up data';return r.text();})
      .then(function(h){pv.srcdoc=h;}).catch(function(){src.textContent='preview unavailable';}).finally(function(){busy=false;if(again){again=false;run();}});
  }
  function soon(){clearTimeout(t);t=setTimeout(run,350);}
  form.addEventListener('input',soon);form.addEventListener('change',soon);zoom.addEventListener('change',z);sample.addEventListener('change',run);z();run();
})();
</script>
@endsection
