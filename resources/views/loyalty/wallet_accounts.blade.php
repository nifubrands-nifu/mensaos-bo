@extends('layouts.app')
@section('title', 'Wallet accounts')
@section('content')
<h1>Wallet accounts</h1>
@if(session('ok'))<div class="card ok">{{ session('ok') }}</div>@endif @if($errors->has('form'))<div class="card err">{{ $errors->first('form') }}</div>@endif
<form method="get" class="row" style="gap:8px;margin-bottom:10px"><select name="program" onchange="this.form.submit()"><option value="">All programs</option>@foreach($programs as $p)<option value="{{ $p->code }}" @selected(request('program')===$p->code)>{{ $p->name }}</option>@endforeach</select><input name="q" value="{{ request('q') }}" placeholder="Guest name or number"><button class="btn">Find</button> <a class="btn" href="{{ route('loyalty.wallet.programs') }}">Programs</a></form>
<div class="card"><table class="nodt"><thead><tr><th>Guest</th><th>Program</th><th>Status</th><th class="n">Balance</th><th class="n">Held</th><th></th></tr></thead><tbody>
@foreach($accounts as $a)<tr><td>{{ $a->display_name }} <span class="muted">{{ $a->number }}</span></td><td>{{ $a->program_name }}</td><td>{{ ucfirst($a->status) }}</td><td class="n">{{ number_format($a->balance/100,2) }} {{ $a->currency }}</td><td class="n">{{ number_format($a->held/100,2) }}</td><td><a href="{{ route('loyalty.wallet.account', $a->id) }}">Open</a></td></tr>@endforeach</tbody></table></div>
@if($can)<form method="post" action="{{ route('loyalty.wallet.enroll') }}" class="card" style="max-width:640px">@csrf<h3 style="margin-top:0">Open wallets</h3><p class="muted">Give guests a wallet in a program (needed for limit programs; a deposit wallet also opens on a guest's first top-up at a till). Paste guest numbers.</p>
<select name="program">@foreach($programs as $p)<option value="{{ $p->code }}">{{ $p->name }}</option>@endforeach</select><textarea name="numbers" rows="3" placeholder="C-000012, C-000044"></textarea><p><button class="btn primary">Open wallets</button></p></form>@endif
@endsection
