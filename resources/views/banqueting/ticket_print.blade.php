<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $o->number }} tickets</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;margin:0;background:#eef2f6;color:#14212f}
.bar{display:flex;gap:10px;align-items:center;justify-content:space-between;padding:12px 18px;background:#fff;border-bottom:1px solid #e3e9f0}
.bar button,.bar a{font:inherit;font-weight:600;padding:8px 16px;border-radius:10px;border:1px solid #d6dee8;background:#fff;cursor:pointer;text-decoration:none;color:inherit}.bar .p{background:#0e5266;border-color:#0e5266;color:#fff}
.sheet{display:grid;gap:14px;grid-template-columns:repeat(auto-fill,minmax(560px,1fr));padding:18px}
.tk{display:grid;grid-template-columns:1fr 190px;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 8px 24px -14px rgba(15,37,64,.4);break-inside:avoid;page-break-inside:avoid}
.main{padding:18px 20px}.main small{color:#64748b;text-transform:uppercase;letter-spacing:.07em;font-size:11px}.main h2{margin:2px 0 10px;font-size:21px}.main p{margin:3px 0;font-size:14px}
.type{display:inline-block;background:#0e5266;color:#fff;border-radius:99px;padding:3px 12px;font-weight:700;font-size:13px;margin-bottom:8px}
.stub{border-left:2px dashed #cbd5e1;padding:14px;text-align:center;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px}.stub b{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:15px;letter-spacing:.08em}
.void{opacity:.45}
@media print{body{background:#fff}.bar{display:none}.sheet{grid-template-columns:1fr;padding:0;gap:10px}.tk{box-shadow:none;border:1px solid #cbd5e1}}
</style></head><body>
<div class="bar"><div><b>{{ $o->number }}</b> · {{ $o->buyer_name }} · {{ $tickets->count() }} ticket(s)@if($o->status === 'refunded') · <b style="color:#b3342a">REFUNDED</b>@endif</div><div><a href="{{ route('bq.tickets', $e) }}">Back</a> <button class="p" onclick="window.print()">Print tickets</button></div></div>
@if(session('ok'))<div style="padding:10px 18px;background:#dff3ea">{{ session('ok') }}</div>@endif
<div class="sheet">
@foreach($tickets as $t)
<div class="tk {{ $t->status === 'void' ? 'void' : '' }}"><div class="main"><small>{{ $site->name }}</small><h2>{{ $e->name }}</h2><span class="type">{{ $types[$t->ticket_type_id] ?? 'Ticket' }}</span>
<p><b>{{ $e->starts_at->copy()->setTimezone($tz)->format('D j M Y, H:i') }}</b></p><p>{{ $venue?->name }}</p><p>{{ $t->holder_name }}</p><p style="color:#64748b;font-size:12.5px">{{ $o->number }} · {{ $t->price_cents ? number_format($t->price_cents / 100, 2) : 'Free' }}@if($t->status === 'void') · VOID @endif</p></div>
<div class="stub"><div class="qr" data-code="{{ $t->code }}"></div><b>{{ $t->code }}</b></div></div>
@endforeach</div>
<script src="{{ asset('js/bo-qr.js') }}"></script>
<script>document.querySelectorAll('.qr').forEach(function(el){el.innerHTML=window.mentorQR(el.dataset.code,150)||el.dataset.code;});</script>
</body></html>
