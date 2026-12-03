@php $m = fn($c) => number_format($c/100, 2); $e = $s->snapshot['employee']; $cur = $s->snapshot['period']['currency']; $lines = collect($s->lines); @endphp
<div style="max-width:640px;font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#111">
<h2 style="margin:0 0 4px">Payslip {{ $s->number }}</h2>
<p style="margin:0 0 12px;color:#555">{{ \Carbon\Carbon::parse($s->snapshot['period']['start'])->format('F Y') }} ({{ $s->snapshot['period']['start'] }} to {{ $s->snapshot['period']['end'] }})</p>
<table style="width:100%;border-collapse:collapse;margin-bottom:12px"><tbody>
<tr><td>Employee</td><td><b>{{ $e['name'] }}</b> ({{ $e['number'] }})</td></tr>
@if($e['job_title'])<tr><td>Job title</td><td>{{ $e['job_title'] }}</td></tr>@endif
@if($e['kra_pin'])<tr><td>KRA PIN</td><td>{{ $e['kra_pin'] }}</td></tr>@endif
@if($e['nssf_number'])<tr><td>NSSF number</td><td>{{ $e['nssf_number'] }}</td></tr>@endif
@if($e['shif_number'])<tr><td>SHIF number</td><td>{{ $e['shif_number'] }}</td></tr>@endif</tbody></table>
<table style="width:100%;border-collapse:collapse"><thead><tr><th align="left" style="border-bottom:1px solid #999">Earnings</th><th align="right" style="border-bottom:1px solid #999">{{ $cur }}</th></tr></thead><tbody>
@foreach($lines->where('section', 'earning') as $l)<tr><td>{{ $l['label'] }}</td><td align="right">{{ $m($l['amount_cents']) }}</td></tr>@endforeach
<tr><td><b>Gross pay</b></td><td align="right"><b>{{ $m($s->gross_cents) }}</b></td></tr></tbody>
<thead><tr><th align="left" style="border-bottom:1px solid #999;padding-top:12px">Deductions</th><th align="right" style="border-bottom:1px solid #999">{{ $cur }}</th></tr></thead><tbody>
@foreach($lines->whereIn('section', ['statutory', 'deduction']) as $l)<tr><td>{{ $l['label'] }}</td><td align="right">{{ $m($l['amount_cents']) }}</td></tr>@endforeach
</tbody>
<tfoot><tr><td style="border-top:2px solid #111;padding-top:6px"><b>Net pay</b></td><td align="right" style="border-top:2px solid #111;padding-top:6px"><b>{{ $cur }} {{ $m($s->net_cents) }}</b></td></tr></tfoot></table>
<p style="color:#555;font-size:12px;margin-top:12px">Taxable pay {{ $m($s->taxable_cents) }}. Employer contributions (not deducted from you): NSSF {{ $m($s->nssf_employer_cents) }}, housing levy {{ $m($s->housing_employer_cents) }}.</p>
</div>
