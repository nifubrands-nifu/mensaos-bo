@extends('layouts.app')
@section('title', 'Store look in the guest app')
@section('content')
<h1>Store look in the guest app</h1>
<p class="sub">Guests use one web app on their phone. Each store gives it its own name, colours, logo and picture. A store appears in the app only once you tick Published. Logo: PNG, JPEG or WebP up to 300 KB. Picture: up to 12 MB, reduced for phones.</p>
@if($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
@foreach($sites as $s)@php($b = $brands[$s->id] ?? null)
<form method="post" action="{{ route('loyalty.brand.save', $s) }}" enctype="multipart/form-data" class="card" style="max-width:900px">@csrf
<h3 style="margin-top:0">{{ $s->name }} <span class="muted">{{ $b?->published ? 'Published' : 'Not published' }}</span></h3>
<div class="row" style="gap:12px;flex-wrap:wrap"><div style="flex:1"><label>Name guests see</label><input name="display_name" maxlength="80" value="{{ $b->display_name ?? $s->name }}"></div><div style="flex:1"><label>Tagline</label><input name="tagline" maxlength="140" value="{{ $b->tagline ?? '' }}"></div></div>
<label>Welcome words</label><textarea name="welcome_text" rows="2" maxlength="400">{{ $b->welcome_text ?? '' }}</textarea>
<div class="row" style="gap:12px;flex-wrap:wrap;align-items:end"><div><label>Main colour</label><input type="color" name="primary_color" value="{{ $b->primary_color ?? '#072D59' }}"></div><div><label>Accent colour</label><input type="color" name="accent_color" value="{{ $b->accent_color ?? '#FD6E88' }}"></div>
<div><label>Logo</label>@if($b?->logo_data)<img src="/api/v1/app/member/brand/{{ rawurlencode($s->code) }}/logo?v={{ $b->version }}" alt="" style="height:40px;vertical-align:middle"> <label><input type="checkbox" name="remove_logo" value="1"> remove</label>@endif<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></div>
<div><label>Picture</label>@if($b?->hero_data)<img src="/api/v1/app/member/brand/{{ rawurlencode($s->code) }}/hero?v={{ $b->version }}" alt="" style="height:40px;vertical-align:middle"> <label><input type="checkbox" name="remove_hero" value="1"> remove</label>@endif<input type="file" name="hero" accept="image/png,image/jpeg,image/webp"></div></div>
<p><label><input type="checkbox" name="published" value="1" @checked($b?->published)> Published in the guest app</label> <span class="muted">Link: {{ url('/app/member/') }}?store={{ rawurlencode($s->code) }}</span></p>
@if($can)<button class="btn primary">Save {{ $s->name }}</button>@endif</form>@endforeach
@endsection
