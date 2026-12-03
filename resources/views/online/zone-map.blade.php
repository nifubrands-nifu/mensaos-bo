@extends('layouts.app')
@section('title', $z->name)
@section('content')
@php($d = $z->data ?? [])
<h1>{{ $z->name }}: shape on the map</h1>
<p class="sub"><a href="{{ route('online.zones') }}">← Zones</a></p>
@if($errors->any())<p class="err" role="alert">{{ $errors->first() }}</p>@endif
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<form method="post" action="{{ route('online.zone.save', $z->id) }}" class="card">@csrf
<label>How this zone is decided</label><select name="shape" id="shape"><option value="district" @selected(($d['shape'] ?? 'district') === 'district')>District name only</option><option value="radius" @selected(($d['shape'] ?? '') === 'radius')>Radius around the outlet</option><option value="polygon" @selected(($d['shape'] ?? '') === 'polygon')>Area drawn on the map</option></select>
<div id="radiusBox" style="display:none"><label>Radius in metres</label><input name="radius_m" id="radius" type="number" min="50" max="100000" value="{{ old('radius_m', $d['radius_m'] ?? 3000) }}"></div>
<div id="polyBox" style="display:none"><p class="muted">Click the map to add corners in order. Drag a corner to move it; click it to remove it.</p><textarea name="polygon" id="polygon" rows="4" style="font-family:monospace">{{ old('polygon', $d['polygon'] ?? '') }}</textarea><button type="button" class="btn sm" id="clear">Clear corners</button></div>
<div id="map" style="height:420px;margin-top:12px;border-radius:12px;border:1px solid var(--line, #ddd)"></div>
<p class="muted">Map data © OpenStreetMap contributors. @if(! $site || $site->latitude === null)Set the outlet's latitude and longitude on <a href="{{ route('sites.index') }}">Sites</a> to see it here.@else Marker: {{ $site->name }}.@endif</p>
@if($canEdit)<p class="mt"><button class="btn primary">Save zone</button></p>@endif
</form>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function(){
  const home=@json($site && $site->latitude !== null ? [(float) $site->latitude, (float) $site->longitude] : [-1.2921, 36.8219]);
  const map=L.map('map').setView(home,13);L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(map);
  @if($site && $site->latitude !== null)L.marker(home).addTo(map).bindPopup(@json($site->name));@endif
  const shape=document.getElementById('shape'),radius=document.getElementById('radius'),ta=document.getElementById('polygon');
  let circle=null,poly=null,pts=[],marks=[];
  function parse(){pts=ta.value.split(/\n/).map(l=>l.trim().split(/[,;\s]+/).map(Number)).filter(p=>p.length===2&&!p.some(isNaN));}
  function sync(){ta.value=pts.map(p=>p[0].toFixed(6)+','+p[1].toFixed(6)).join('\n');}
  function draw(){
    document.getElementById('radiusBox').style.display=shape.value==='radius'?'block':'none';document.getElementById('polyBox').style.display=shape.value==='polygon'?'block':'none';
    circle&&map.removeLayer(circle);poly&&map.removeLayer(poly);marks.forEach(m=>map.removeLayer(m));marks=[];
    if(shape.value==='radius'){circle=L.circle(home,{radius:+radius.value||0,color:'#FD6E88'}).addTo(map);map.fitBounds(circle.getBounds());}
    if(shape.value==='polygon'){parse();if(pts.length>=2){poly=L.polygon(pts,{color:'#FD6E88'}).addTo(map);}
      pts.forEach((p,i)=>{const m=L.marker(p,{draggable:true}).addTo(map);m.on('dragend',e=>{const l=e.target.getLatLng();pts[i]=[l.lat,l.lng];sync();draw();});m.on('click',()=>{pts.splice(i,1);sync();draw();});marks.push(m);});
      if(pts.length>=3)map.fitBounds(L.polygon(pts).getBounds());}
  }
  map.on('click',e=>{if(shape.value!=='polygon')return;parse();pts.push([e.latlng.lat,e.latlng.lng]);sync();draw();});
  document.getElementById('clear').onclick=()=>{pts=[];sync();draw();};
  shape.onchange=draw;radius.oninput=draw;ta.oninput=draw;draw();
})();
</script>
@endsection
