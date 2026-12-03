@extends('layouts.app')
@section('title', $def['label'])
@section('content')
<h1>{{ $row ? 'Edit '.$def['singular'] : 'New '.$def['singular'] }}</h1><p class="sub">{{ $def['help'] }}</p>
<div class="card" style="max-width:720px">
<form method="post" enctype="multipart/form-data" action="{{ $row ? route('config.update', [$entity, $row]) : route('config.store', $entity) }}">@csrf @if($row) @method('PUT') <input type="hidden" name="revision" value="{{ $row->revision }}"> @endif
@if(empty($def['auto_code']))<label>Code</label><input type="text" name="code" value="{{ old('code', $row?->code) }}" {{ $row || !empty($def['code_prefix']) ? ($row ? 'readonly' : '') : 'required' }} placeholder="{{ !empty($def['code_prefix']) ? 'Leave blank for '.\App\Services\ConfigService::nextCode($entity, $def['code_prefix']) : 'e.g. CASH' }}"><small class="muted">Identifies it on the POS and in reports. Fixed once created.@if(!empty($def['code_prefix']) && !$row) Leave it blank to get the next number automatically.@endif</small>@endif
<label>Name</label><input type="text" name="name" value="{{ old('name', $row?->name) }}" required>
@foreach($def['fields'] as $k => $f)
 @php($v = old($k, $row?->data[$k] ?? (! $row && $k === 'parent' && $entity === 'category' ? strtoupper((string) request('parent')) ?: null : null)))
 @if($f['type']==='bool')<label class="check mt"><input type="checkbox" name="{{ $k }}" value="1" {{ $v ? 'checked' : '' }}> {{ $f['label'] }}</label>
 @elseif($f['type']==='color')<label>{{ $f['label'] }}</label><div style="display:flex;gap:8px;align-items:center"><input type="color" value="{{ $v ?: '#888888' }}" oninput="this.nextElementSibling.value=this.value" style="width:56px;padding:2px"><input type="text" name="{{ $k }}" value="{{ $v }}" placeholder="#rrggbb, blank = none" maxlength="7" style="width:140px" oninput="if(/^#[0-9a-fA-F]{6}$/.test(this.value))this.previousElementSibling.value=this.value"></div>
 @elseif($f['type']==='image')<label>{{ $f['label'] }}</label>@if($v)<div style="display:flex;gap:10px;align-items:center;margin-bottom:6px"><img src="{{ route('menu-images.show', $v) }}" alt="" style="width:120px;height:90px;object-fit:cover;border-radius:8px;border:1px solid #ddd"><label class="check"><input type="checkbox" name="{{ $k }}_remove" value="1"> Remove this picture</label></div>@endif<input type="file" name="{{ $k }}" accept="image/png,image/jpeg,image/webp"><small class="muted">PNG, JPEG or WebP up to 4 MB. It is cropped to 4:3 and shrunk, so every button looks the same.</small>
 @elseif($f['type']==='textarea')<label>{{ $f['label'] }}</label><textarea name="{{ $k }}" rows="{{ $f['rows'] ?? 5 }}" style="width:100%;font-family:ui-monospace,Menlo,Consolas,monospace" placeholder="{{ $f['placeholder'] ?? '' }}">{{ $v }}</textarea>
 @elseif($f['type']==='multiselect')<label>{{ $f['label'] }}</label><select name="{{ $k }}[]" multiple size="{{ min(10, max(4, count($f['options']))) }}" style="width:100%">@foreach($f['options'] as $ov => $ol)<option value="{{ $ov }}" {{ in_array($ov, (array) $v) ? 'selected' : '' }}>{{ $ol }}</option>@endforeach</select><small class="muted">Hold Ctrl (or Cmd) to pick more than one.</small>
 @elseif($f['type']==='select')<label>{{ $f['label'] }}</label><select name="{{ $k }}"><option value="">{{ $f['blank'] ?? '—' }}</option>@foreach($f['options'] as $ov => $ol)<option value="{{ $ov }}" {{ (string)$v === (string)$ov ? 'selected' : '' }}>{{ $ol }}</option>@endforeach</select>
 @else<label>{{ $f['label'] }}</label><input type="{{ in_array($f['type'],['number','int']) ? 'number' : 'text' }}" @if(in_array($f['type'],['number','int']))step="{{ $f['type']==='int' ? '1' : 'any' }}"@endif name="{{ $k }}" value="{{ $v }}">@endif
@endforeach
@if(!empty($def['scope']))<label>Applies to</label><div class="muted" style="font-size:13px">Leave all unticked for every site.</div>
@foreach($sites as $s)<label class="check"><input type="checkbox" name="site_ids[]" value="{{ $s->id }}" {{ in_array($s->id, (array) old('site_ids', $row?->site_ids ?? [])) ? 'checked' : '' }}> {{ $s->name }} <span class="muted">{{ $s->code }}</span></label>@endforeach @endif
<div class="row mt"><div><label>Effective from (UTC, optional)</label><input type="datetime-local" name="effective_from" value="{{ old('effective_from', $row?->effective_from?->format('Y-m-d\TH:i')) }}"></div>
<div><label>Effective until (UTC, optional)</label><input type="datetime-local" name="effective_to" value="{{ old('effective_to', $row?->effective_to?->format('Y-m-d\TH:i')) }}"></div></div>
<p class="mt"><button class="btn primary">Save</button> <a class="btn" href="{{ route('config.index', $entity) }}">Cancel</a></p></form></div>
@endsection
