<!doctype html><html><body style="margin:0;padding:16px">
<p style="font-family:Arial,sans-serif">Hello {{ explode(' ', $s->snapshot['employee']['name'])[0] }}, your payslip for {{ $run->period_start->format('F Y') }} is below. It is confidential. If anything looks wrong, reply to HR.</p>
@include('payroll._slip', ['s' => $s, 'run' => $run])
</body></html>
