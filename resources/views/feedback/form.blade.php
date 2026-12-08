@extends('layouts.app')
@section('title', $f ? 'Edit feedback form' : 'New feedback form')
@section('content')
<h1>{{ $f ? 'Edit' : 'New' }} feedback form</h1>
<p class="sub"><a href="{{ route('fb.forms') }}">← Forms</a></p>
@if($errors->any())<p class="err">{{ $errors->first() }}</p>@endif
<form method="post" class="card" action="{{ $f ? route('fb.form.update', $f) : route('fb.form.store') }}">@csrf
<label for="name">Form name (for you)</label><input id="name" name="name" required maxlength="120" value="{{ old('name', $f?->name) }}" placeholder="e.g. Westlands dining room">
<label for="site_id">Outlet</label><select id="site_id" name="site_id"><option value="">All outlets (the guest chooses)</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) old('site_id', $f?->site_id) === $s->id)>{{ $s->name }}</option>@endforeach</select>
<label for="title">Heading guests see</label><input id="title" name="title" maxlength="140" value="{{ old('title', $f?->title) }}" placeholder="How was your visit?">
<label for="intro">Short welcome</label><textarea id="intro" name="intro" rows="2" maxlength="600">{{ old('intro', $f?->intro) }}</textarea>
<label for="aspects">Things guests can rate, one per line (up to 12)</label><textarea id="aspects" name="aspects" rows="7" maxlength="800">{{ old('aspects', collect($f ? $f->aspects : $defaults)->pluck('label')->implode("\n")) }}</textarea>
<p class="muted small">For example Food, Drinks, Service, Ambience, Cleanliness, Value for money, Speed, Staff friendliness. Guests may skip any.</p>
<label class="check"><input type="checkbox" name="ask_recommend" value="1" @checked(old('ask_recommend', $f?->ask_recommend ?? true))> Ask how likely they are to recommend us (0 to 10)</label>
<label class="check"><input type="checkbox" name="ask_comment" value="1" @checked(old('ask_comment', $f?->ask_comment ?? true))> Ask for a comment</label>
<label class="check"><input type="checkbox" name="ask_contact" value="1" @checked(old('ask_contact', $f?->ask_contact ?? true))> Let guests leave their name, email or phone so we can reply</label>
<label for="thank_you">Thank-you message</label><textarea id="thank_you" name="thank_you" rows="2" maxlength="600">{{ old('thank_you', $f?->thank_you) }}</textarea>
<label for="review_url">Public review link (optional: Google, TripAdvisor…)</label><input id="review_url" name="review_url" type="url" maxlength="300" value="{{ old('review_url', $f?->review_url) }}" placeholder="https://g.page/r/…">
<label for="review_from">Offer the review link from</label><select id="review_from" name="review_from">@for($i = 3; $i <= 5; $i++)<option value="{{ $i }}" @selected((int) old('review_from', $f?->review_from ?? 5) === $i)>{{ $i }} stars and up</option>@endfor</select>
<label for="color">Accent colour</label><input id="color" name="color" type="color" value="{{ old('color', $f?->color ?: '#072D59') }}" style="max-width:90px;padding:2px">
<label class="check"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $f?->is_active ?? true))> Accepting feedback</label>
<button class="btn primary" type="submit" style="margin-top:14px">Save</button></form>
@endsection
