@php($color = ($w->design ?? [])['color'] ?? '#072D59')
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Order {{ $o->number }} — {{ $w->name }}</title>
@include('public._style')<style>:root{--brand:{{ $color }}}.steps{display:flex;gap:6px;margin:16px 0}.steps i{flex:1;height:6px;border-radius:6px;background:var(--line)}.steps i.on{background:var(--brand)}.btn{background:var(--brand);color:#fff}</style></head>
<body><main>
<h1>Order {{ $o->number }}</h1><p class="muted">{{ $w->name }} · {{ $w->site->name }}</p>
@php($labels = ['new' => 'Order received', 'accepted' => 'The kitchen has your order', 'preparing' => 'Being prepared', 'ready' => $o->mode === 'delivery' ? 'Ready for the driver' : ($o->mode === 'pickup' ? 'Ready to collect' : 'Ready'), 'out' => 'On its way', 'completed' => $o->mode === 'dine_in' ? 'Enjoy your meal' : 'Done. Thank you!', 'cancelled' => 'Cancelled'])
<div class="card"><p class="big" id="st">{{ $o->payment_status === 'pending' ? 'Waiting for your payment…' : ($o->payment_status === 'failed' && $o->status === 'cancelled' ? 'Payment did not go through' : $labels[$o->status]) }}</p>
@php($order = ['new', 'accepted', 'preparing', 'ready', 'out', 'completed'])
@if($o->status !== 'cancelled')<div class="steps" aria-hidden="true">@foreach($order as $i => $s)<i class="{{ array_search($o->status, $order) >= $i ? 'on' : '' }}"></i>@endforeach</div>@endif
<p class="muted" id="note">@if($o->payment_status === 'pending')@if($o->payment_method === 'mpesa')Check your phone and enter your M-Pesa PIN. This page updates by itself.@else Finish the payment in the card window. This page updates by itself.@endif @elseif($o->payment_status === 'failed'){{ $o->payment_ref }}@elseif($o->promised_at && $o->mode !== 'dine_in' && ! in_array($o->status, ['completed','cancelled']))Expected around {{ $o->promised_at->setTimezone($w->site->timezone ?: 'UTC')->format('H:i') }}.@endif</p></div>
<div class="card"><b>{{ ['delivery' => 'Delivery', 'pickup' => 'Collection', 'dine_in' => 'Table '.$o->table_label][$o->mode] }}</b>@if($o->mode === 'delivery')<br><span class="muted">{{ data_get($o->address, 'street') }} {{ data_get($o->address, 'landmark') }}</span>@endif
<table style="width:100%;margin-top:10px">@foreach($o->lines as $l)<tr><td>{{ $l['qty'] }}× {{ $l['name'] }}@if($l['size']) <span class="muted">({{ $l['size'] }})</span>@endif</td><td style="text-align:right">{{ number_format($l['total'], 2) }}</td></tr>@endforeach
@if($o->fee_cents)<tr><td>Delivery</td><td style="text-align:right">{{ number_format($o->fee_cents / 100, 2) }}</td></tr>@endif
<tr><td><b>Total</b></td><td style="text-align:right"><b>{{ $w->site->currency }} {{ number_format($o->total_cents / 100, 2) }}</b></td></tr></table>
<p class="muted">Payment: {{ explode(' (', \App\Models\Website::PAYMENTS[$o->payment_method])[0] }} — {{ $o->payment_status === 'paid' ? 'paid' : ($o->payment_status === 'pending' ? 'waiting' : ($o->payment_status === 'failed' ? 'failed' : 'pay when you receive it')) }}</p></div>
@php($fb = \App\Models\FeedbackForm::where('is_active', true)->where(fn ($q) => $q->where('site_id', $w->site_id)->orWhereNull('site_id'))->orderByRaw('site_id is null')->first())
@if($fb && in_array($o->status, ['completed', 'ready', 'out'], true))<div class="card" style="text-align:center"><b>How was your order?</b><p class="muted" style="margin:4px 0 10px">Rate it in under a minute.</p><a class="btn" style="text-align:center;text-decoration:none" href="{{ route('fb.show', $fb->slug) }}?src=order&ref={{ $o->number }}&s={{ $w->site_id }}">Give feedback</a></div>@endif
<p><a class="btn" style="text-align:center;text-decoration:none" href="{{ route('web.show', $w->slug) }}">Back to the menu</a></p>
<script>
(function(){const L=@json($labels),st=document.getElementById('st'),url=@json(route('web.state',[$w->slug,$o->token]));let cur=@json($o->status.'|'.$o->payment_status);
async function tick(){try{const r=await fetch(url,{headers:{Accept:'application/json'}});const j=await r.json();const k=j.status+'|'+j.payment;if(k!==cur){cur=k;location.reload();return;}}catch(e){}if(!['completed','cancelled'].includes(@json($o->status)))setTimeout(tick,6000);}
if(!['completed','cancelled'].includes(@json($o->status)))setTimeout(tick,5000);})();
</script></main></body></html>
