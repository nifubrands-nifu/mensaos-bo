@extends('layouts.app')
@section('title','Settings')
@section('content')
<h1>Settings</h1>
@if(session('ok'))<p class="ok">{{ session('ok') }}</p>@endif
<div class="card" style="max-width:640px"><form method="post" action="{{ route('settings') }}">@csrf @method('PUT')
<label class="check"><input type="checkbox" name="auto_publish" value="1" {{ $autoPublish ? 'checked' : '' }}> Send every change to the tills immediately (no prepare / approve / publish). The Owner is never held up by the second-approver rule.</label>
@if($autoPublish && ($autoStatus['ok'] ?? true) === false)<div class="flash bad">Not sent to the tills yet: {{ implode(' ', $autoStatus['problems'] ?? []) }}</div>@endif
<label class="check"><input type="checkbox" name="require_second_approver" value="1" {{ $second ? 'checked' : '' }}> A second person must approve what someone else prepares (purchases, journals, rates…). The Owner is exempt.</label>
<p class="muted">Recommended. Turn it off only for a single-person operation.</p>
<label class="check"><input type="checkbox" name="negative_stock" value="1" {{ $negative ? 'checked' : '' }}> Allow stock to go below zero (only for people with the negative-stock permission)</label>
<p class="muted">A negative balance means something was recorded wrongly. Leave this off unless you must post before a delivery is booked in.</p>
<div class="row" style="gap:12px"><div><label>Scale barcode prefix, by weight</label><input type="text" name="scale_prefix_weight" value="{{ $prefixW }}" maxlength="2" size="3"></div>
<div><label>Scale barcode prefix, by piece</label><input type="text" name="scale_prefix_piece" value="{{ $prefixP }}" maxlength="2" size="3"></div></div>
<p><button class="btn primary">Save</button></p></form></div>
<h2 style="margin-top:22px">Logos and sign-in pictures</h2>
@foreach($logos as $k => $l)
<div class="card" style="max-width:640px"><b>{{ $l['label'] }}</b>
@php($pic = in_array($k, \App\Services\BrandingService::IMAGE_KINDS, true))
@if($l['row'])<p><img src="{{ $k === 'bo' ? route('brand.logo','bo') : ($k === 'pos_hero' ? route('brand.hero') : ($k === 'bo_bg' ? route('brand.bg') : $l['row']->dataUri())) }}" alt="" style="max-width:{{ $pic ? '420' : '220' }}px;max-height:{{ $pic ? '240' : '90' }}px;background:#f3f6fa;border:1px solid var(--line);padding:6px;border-radius:8px"><br><span class="muted">{{ $l['row']->width }}×{{ $l['row']->height }} px, saved {{ $l['row']->updated_at?->diffForHumans() }}</span></p>
@else<p class="muted">{{ $pic ? 'No picture yet.' : 'No logo yet.' }} {{ ['pos' => 'The POS sign-in shows its word mark.', 'pos_hero' => 'The POS sign-in shows its built-in artwork.', 'bo_bg' => 'The sign-in page shows the plain background.'][$k] ?? 'The sign-in page and menu show the word mark.' }}</p>@endif
@error('logo_'.$k)<p class="flash bad">{{ $message }}</p>@enderror
<form method="post" action="{{ route('settings.logo', $k) }}" enctype="multipart/form-data" class="row">@csrf
<div><label>{{ $pic ? 'Choose a PNG, JPEG or WebP, up to 10 MB. The Back Office turns it, scales it to at most 2560 px and compresses it for you.' : 'Choose a PNG, JPEG or WebP (up to 200 KB, 32–2000 px)' }}</label><input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required></div><button class="btn primary">Upload</button></form>
@if($l['row'])<form method="post" action="{{ route('settings.logo.remove', $k) }}" onsubmit="return confirm('Remove this logo?')">@csrf @method('DELETE')<button class="btn">Remove</button></form>@endif
@if($k === 'pos' || $k === 'pos_hero')<p class="muted">The POS {{ $k === 'pos' ? 'logo' : 'picture' }} is sent to the tills in the next published package (Sale Manager &gt; Packages), so it follows the same approval as other changes.</p>@endif</div>
@endforeach
@endsection
