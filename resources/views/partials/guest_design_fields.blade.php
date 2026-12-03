{{-- Colours, font, shape and layout of a guest page. Needs $d (cleaned design array), $field (name prefix, e.g. "design"), optional $withLayout. --}}
@php($f = fn ($k) => $field.'['.$k.']')
<div class="grid2" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
<div><label>Main colour (header, buttons)</label><input type="color" name="{{ $f('color') }}" value="{{ old($field.'.color', $d['color']) }}" style="width:90px;padding:2px;height:40px"></div>
<div><label>Highlight colour (chosen times, tables)</label><input type="color" name="{{ $f('accent') }}" value="{{ old($field.'.accent', $d['accent']) }}" style="width:90px;padding:2px;height:40px"></div>
</div>
<label>Light or dark</label><select name="{{ $f('mode') }}">@foreach(\App\Services\GuestBrandService::MODES as $k => $l)<option value="{{ $k }}" @selected(old($field.'.mode', $d['mode']) === $k)>{{ $l }}</option>@endforeach</select>
<label>Lettering</label><select name="{{ $f('font') }}">@foreach(\App\Services\GuestBrandService::FONTS as $k => $l)<option value="{{ $k }}" @selected(old($field.'.font', $d['font']) === $k)>{{ $l }}</option>@endforeach</select>
<label>Shape of cards and buttons</label><select name="{{ $f('radius') }}">@foreach(\App\Services\GuestBrandService::RADII as $k => $l)<option value="{{ $k }}" @selected(old($field.'.radius', $d['radius']) === $k)>{{ $l }}</option>@endforeach</select>
@if(! empty($withLayout))<label>How the menu is laid out</label><select name="{{ $f('layout') }}">@foreach(\App\Services\GuestBrandService::LAYOUTS as $k => $l)<option value="{{ $k }}" @selected(old($field.'.layout', $d['layout']) === $k)>{{ $l }}</option>@endforeach</select>@endif
<label class="check"><input type="hidden" name="{{ $f('show_gallery') }}" value="0"><input type="checkbox" name="{{ $f('show_gallery') }}" value="1" @checked(old($field.'.show_gallery', $d['show_gallery']))> Show the photo gallery on the page</label>
<label>Headline</label><input name="{{ $f('headline') }}" value="{{ old($field.'.headline', $d['headline']) }}" maxlength="120" placeholder="Fresh food, made to order">
<label>About us</label><textarea name="{{ $f('about') }}" rows="3" maxlength="600">{{ old($field.'.about', $d['about']) }}</textarea>
<label>Opening hours (shown to guests)</label><input name="{{ $f('hours') }}" value="{{ old($field.'.hours', $d['hours']) }}" maxlength="200" placeholder="Mon-Sun 08:00-22:00">
<label>Address</label><input name="{{ $f('address') }}" value="{{ old($field.'.address', $d['address']) }}" maxlength="200">
<label>Phone</label><input name="{{ $f('phone') }}" value="{{ old($field.'.phone', $d['phone']) }}" maxlength="40">
