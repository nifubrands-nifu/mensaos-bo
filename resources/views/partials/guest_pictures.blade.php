{{-- Logo, cover and gallery of a guest page. Needs $pics (GuestBrandService::images), $canEdit, $uploadUrl, $removeUrl (fn(id): string), $imgUrl (fn(BrandImage): string). --}}
<div class="card" style="max-width:720px;margin-top:14px">
<h3 style="margin-top:0">Pictures</h3>
<p class="muted">The <b>logo</b> sits on the header, the <b>cover</b> is the wide picture behind it, and the <b>gallery</b> is a strip of photos guests can open. PNG, JPEG or WebP up to 8 MB; we resize them for fast phones. A logo with a see-through background (PNG) looks best.</p>
<div style="display:flex;gap:14px;flex-wrap:wrap;align-items:flex-start">
@foreach(['logo' => 'Logo', 'cover' => 'Cover'] as $role => $label)
<div style="min-width:150px"><b>{{ $label }}</b><br>
@if($pics[$role])<img src="{{ $imgUrl($pics[$role]) }}" alt="{{ $label }}" style="max-width:{{ $role === 'logo' ? 140 : 220 }}px;max-height:90px;background:#fff;border:1px solid #ccd;border-radius:8px;margin:6px 0;display:block">
@if($canEdit)<form method="post" action="{{ $removeUrl($pics[$role]->id) }}">@csrf<button class="btn sm">Remove</button></form>@endif
@else<span class="muted">None yet</span>@endif</div>
@endforeach
</div>
<b style="display:block;margin-top:14px">Gallery ({{ count($pics['gallery']) }}/{{ \App\Services\GuestBrandService::MAX_GALLERY }})</b>
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:6px">
@forelse($pics['gallery'] as $g)<figure style="margin:0;width:120px"><img src="{{ $imgUrl($g) }}" alt="{{ $g->caption ?: 'Gallery photo' }}" style="width:120px;height:80px;object-fit:cover;border-radius:8px;border:1px solid #ccd"><figcaption class="muted" style="font-size:12px">{{ $g->caption }}</figcaption>
@if($canEdit)<form method="post" action="{{ $removeUrl($g->id) }}">@csrf<button class="btn sm">Remove</button></form>@endif</figure>
@empty<span class="muted">No photos yet.</span>@endforelse
</div>
@if($canEdit)
<form method="post" action="{{ $uploadUrl }}" enctype="multipart/form-data" style="margin-top:14px">@csrf @if(isset($siteId))<input type="hidden" name="site_id" value="{{ $siteId }}">@endif
<label>Add a picture</label><input type="file" name="image" accept="image/png,image/jpeg,image/webp" required>
<label>It is the</label><select name="role"><option value="gallery">Gallery photo (adds to the strip)</option><option value="logo">Logo (replaces the current one)</option><option value="cover">Cover (replaces the current one)</option></select>
<label>Caption (gallery only, optional)</label><input name="caption" maxlength="120" placeholder="The terrace at sunset">
@error('image')<p class="err">{{ $message }}</p>@enderror
<p class="mt"><button class="btn primary">Upload</button></p></form>
@endif
</div>
