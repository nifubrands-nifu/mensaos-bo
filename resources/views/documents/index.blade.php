@extends('layouts.app')
@section('title','Document templates')
@section('content')
<h1>Document templates</h1>
<p class="muted">Design how every printed document looks: LPOs, GRNs, invoices, vouchers, payslips, rotas, stock sheets and more. Each document type has a standard layout you can change, and you can keep several layouts per type and choose one when printing.</p>
@if(session('ok'))<p class="flash ok">{{ session('ok') }}</p>@endif
@error('template')<p class="flash bad">{{ $message }}</p>@enderror
<div class="card" style="max-width:760px"><h2 style="margin-top:0">Business details on documents</h2>
<p class="muted">Printed in the header of every document. The logo is the Back Office logo from Settings.</p>
<form method="post" action="{{ route('doctpl.business') }}">@csrf
<div class="row">@foreach($labels as $k => $label)<div style="{{ $k === 'company_address' ? 'flex-basis:100%' : '' }}"><label>{{ $label }}</label>
@if($k === 'company_address')<textarea name="{{ $k }}" rows="2" maxlength="300">{{ old($k, $business[$k]) }}</textarea>@else<input type="text" name="{{ $k }}" value="{{ old($k, $business[$k]) }}" maxlength="120">@endif</div>@endforeach
<button class="btn primary">Save</button></div></form></div>
@foreach(\App\Services\Documents\DocumentRegistry::GROUPS as $gk => $gl)
@if(isset($groups[$gk]))
<h2 style="margin-top:22px">{{ $gl }}</h2>
<div class="card" style="padding:0"><table><thead><tr><th>Document</th><th>Default layout</th><th class="n">Layouts</th><th></th></tr></thead><tbody>
@foreach($groups[$gk] as $type => $d)
<tr><td><b>{{ $d['label'] }}</b></td><td>{{ $defaults[$type] ?? 'Built-in standard' }}</td><td class="n">{{ $counts[$type] ?? 0 }}</td><td class="n"><a class="btn" href="{{ route('doctpl.edit', $type) }}">Design</a></td></tr>
@endforeach</tbody></table></div>
@endif
@endforeach
<p class="muted" style="margin-top:18px">Event tickets with their QR stubs, POS receipts and kitchen tickets are designed elsewhere. Reports print with the report screen.</p>
@endsection
