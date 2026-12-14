<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('title', 'Back Office') — MensaOS Back Office</title>
<link rel="icon" href="{{ asset('favicon.ico') }}"><link rel="icon" type="image/png" sizes="32x32" href="{{ asset('brand/icon-32.png') }}"><link rel="apple-touch-icon" href="{{ asset('brand/icon-180.png') }}"><meta name="theme-color" content="#072D59">
<link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{--ink:#0B1633;--muted:#5b6778;--line:#dbe2ea;--bg:#F3F9FC;--panel:#fff;--navy:#072D59;--accent:#072D59;--ok:#17634a;--warn:#8a4b10;--bad:#a4281b}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 Inter,system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:var(--accent)}.shell{display:flex;min-height:100vh}
aside.side{width:236px;flex:0 0 236px;background:var(--navy);color:#d6e2f3;display:flex;flex-direction:column;position:sticky;top:0;height:100vh;overflow-y:auto;transition:margin-left .18s ease}
.shell.collapsed aside.side{margin-left:-236px}
aside.side .brand{font-weight:800;letter-spacing:.1em;color:#DBF2FC;padding:16px 18px 12px;font-size:14px}
aside.side a.item,aside.side summary{display:flex;align-items:center;gap:10px;color:#d6e2f3;text-decoration:none;padding:9px 18px;font-size:14px;cursor:pointer;list-style:none}
aside.side summary::-webkit-details-marker{display:none}aside.side summary::after{content:'▸';margin-left:auto;font-size:11px;opacity:.7}details[open]>summary::after{content:'▾'}
aside.side a.item:hover,aside.side summary:hover{background:#0F3F72;color:#fff}aside.side a.item.on{background:#0F4A86;color:#fff;box-shadow:inset 3px 0 0 #DBF2FC}
aside.side .sub a{display:block;padding:6px 18px 6px 46px;font-size:13px;color:#b9cadf;text-decoration:none}aside.side .sub a:hover{color:#fff;background:#0F3F72}aside.side .sub a.on{color:#fff;font-weight:700}
aside.side details.grp>summary{padding:6px 18px 6px 34px;font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:#8fa6c4}aside.side details.grp>summary::after{font-size:9px}aside.side details.grp a{padding-left:46px}aside.side .ic{width:18px;text-align:center;opacity:.85}aside.side .grow{flex:1}
aside.side .me{padding:12px 18px;border-top:1px solid #1A4170;font-size:13px}aside.side .me form{margin:8px 0 0}aside.side .me button{background:none;border:1px solid #56698a;color:#d6e2f3;border-radius:6px;padding:5px 11px;cursor:pointer;width:100%}
.content{flex:1;min-width:0}.bar{display:flex;align-items:center;gap:12px;background:#fff;border-bottom:1px solid var(--line);padding:8px 16px;position:sticky;top:0;z-index:5}
.bar button{background:none;border:1px solid var(--line);border-radius:7px;padding:5px 10px;cursor:pointer;font-size:18px;line-height:1}.bar .t{font-weight:650}
@media(max-width:860px){aside.side{position:fixed;z-index:20;left:0;margin-left:-236px;box-shadow:0 0 30px #0006}.shell.open aside.side{margin-left:0}.shell.collapsed aside.side{margin-left:-236px}.shell.open.collapsed aside.side{margin-left:0}}
main{max-width:1200px;margin:22px auto;padding:0 18px 50px}h1{font-size:1.5rem;margin:0 0 4px}h2{font-size:1.1rem;margin:0 0 10px}.sub{color:var(--muted);margin:0 0 16px}
.card{background:var(--panel);border:1px solid var(--line);border-radius:11px;padding:18px;margin-bottom:16px}.grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(230px,1fr))}
.stat b{display:block;font-size:1.6rem}.stat span{color:var(--muted);font-size:13px}
table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;padding:8px 9px;border-bottom:1px solid var(--line);vertical-align:top}th{background:#f3f6fa;font-weight:650}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums}
.badge{display:inline-block;border-radius:99px;padding:2px 9px;font-size:12px;font-weight:700;background:#e7eefb;color:#204d91}.badge.ok{background:#dcf3e8;color:var(--ok)}.badge.warn{background:#fff1dc;color:var(--warn)}.badge.bad{background:#fbe1dd;color:var(--bad)}.badge.off{background:#e8ebef;color:#4a5565}
.btn{display:inline-block;border:1px solid var(--line);background:#fff;color:var(--ink);border-radius:7px;padding:7px 13px;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none}.btn.primary{background:var(--accent);color:#fff;border-color:var(--accent)}.btn.danger{color:var(--bad)}.btn.sm{padding:3px 9px;font-size:13px}
form.inline{display:inline}label{display:block;font-weight:600;font-size:13px;margin:12px 0 3px}input[type=text],input[type=email],input[type=password],input[type=number],input[type=date],input[type=datetime-local],select,textarea{width:100%;padding:8px 10px;border:1px solid #c5cfdb;border-radius:7px;font:inherit;background:#fff}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.row>*{flex:1;min-width:140px}.row .btn{flex:0 0 auto}.check{display:flex;align-items:center;gap:8px;font-weight:500}.check input{width:auto}
.flash{padding:10px 14px;border-radius:8px;margin-bottom:14px}.flash.ok{background:#dcf3e8;color:var(--ok)}.flash.warn{background:#fff1dc;color:var(--warn)}.flash.bad{background:#fbe1dd;color:var(--bad)}.flash.token{background:#fff7e0;color:#5a4300;word-break:break-all}
code{background:#eef2f7;padding:1px 5px;border-radius:4px}.muted{color:var(--muted)}.right{text-align:right}.mt{margin-top:14px}
@media(max-width:760px){table{display:block;overflow-x:auto}header.top nav a{padding:10px 8px}}
/* DataTables, in the Back Office look */
.dt-container{font-size:14px}.dt-container .dt-search input,.dt-container .dt-length select{width:auto;display:inline-block;padding:5px 8px;margin:0 4px}
.dt-container .dt-layout-row{margin:8px 0}.dt-container .dt-paging .dt-paging-button{border-radius:6px!important;padding:3px 10px!important}
.dt-container .dt-paging .dt-paging-button.current{background:var(--accent)!important;color:#fff!important;border-color:var(--accent)!important}
table.dataTable thead th{background:#f3f6fa;cursor:pointer}table.dataTable thead th.dt-orderable-none{cursor:default}table.dataTable.dt-ready{border-collapse:collapse}
table.dataTable th.dt-right,table.dataTable td.dt-right,table.dataTable th.n,table.dataTable td.n{text-align:right}.dt-container .dt-layout-row:has(table){overflow-x:auto}
@media(max-width:760px){table.dataTable{display:table}}
</style>
@php($dtLocal = file_exists(public_path('vendor/datatables/dataTables.min.js')))
@if($dtLocal)<link rel="stylesheet" href="{{ asset('vendor/datatables/dataTables.dataTables.min.css') }}">@else<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/datatables.net-dt@2.1.8/css/dataTables.dataTables.min.css">@endif
<link rel="stylesheet" href="{{ asset('css/bo-tree.css') }}">
<link rel="stylesheet" href="{{ asset('css/bo-ui.css') }}">
<link rel="stylesheet" href="{{ asset('css/bo-hr.css') }}">
<link rel="stylesheet" href="{{ asset('css/bo-tiles.css') }}">
@stack('head')</head><body>
@auth
@php($u = auth()->user())
<div class="shell" id="shell">
<aside class="side" id="side">
 <div class="brand">@if(\App\Services\BrandingService::get('bo'))<img src="{{ route('brand.logo','bo') }}" alt="Back Office" style="max-width:190px;max-height:48px;display:block;background:#fff;border-radius:6px;padding:3px">@else<img class="mensa" src="{{ asset('brand/logo-horizontal-dark.png') }}" alt="MensaOS Back Office">@endif</div>
 <details class="sec" {{ request()->routeIs('dashboard', 'business.indicators', 'business.labour', 'forecast.index', 'foh.index') ? 'open' : '' }}><summary><span class="ic">◧</span>Business</summary><div class="sub"><a class="{{ request()->routeIs('business.indicators') ? 'on' : '' }}" href="{{ route('business.indicators') }}">Business indicators</a><a class="{{ request()->routeIs('dashboard') ? 'on' : '' }}" href="{{ route('dashboard') }}">Business overview</a>@if($u->allows('purchasing.view'))<a href="{{ route('inventory.dashboard') }}">Inventory overview</a>@endif @if($u->allows('sales.view'))<a href="{{ route('mdash.show','sales') }}">Sales overview</a><a class="{{ request()->routeIs('foh.index') ? 'on' : '' }}" href="{{ route('foh.index') }}">Front of house</a><a class="{{ request()->routeIs('forecast.index') ? 'on' : '' }}" href="{{ route('forecast.index') }}">Forecast</a>@endif @if($u->allows('hr.view'))<a class="{{ request()->routeIs('business.labour') ? 'on' : '' }}" href="{{ route('business.labour') }}">Labour overview</a>@endif</div></details>
 @php($tree = collect(\App\Support\Modules::tree($u))->keyBy('key'))
 @php($mod = fn ($k) => $tree[$k] ?? null)
 {{-- Seven module sections, shut until one is opened (opening one shuts the others), then Administration --}}
 @if($u->allows('sales.view'))<details class="sec" {{ request()->routeIs('sales.*', 'till.*', 'house.*', 'reports.*', 'config.*', 'prices.*', 'online.*') ? 'open' : '' }}><summary><span class="ic">▤</span>Sales Management</summary><div class="sub"><a class="{{ request()->routeIs('mdash.show') && request()->route('module') === 'sales' ? 'on' : '' }}" href="{{ route('mdash.show','sales') }}">▮ Dashboard &amp; analytics</a>
   <a class="{{ request()->routeIs('sales.register') || request()->routeIs('sales.show') ? 'on' : '' }}" href="{{ route('sales.register') }}">Sales register</a>
   @if($u->allows('shifts.view'))<a class="{{ request()->routeIs('till.*') ? 'on' : '' }}" href="{{ route('till.index') }}">Till shifts</a>@endif
   <a class="{{ request()->routeIs('reports.*') ? 'on' : '' }}" href="{{ route('reports.index') }}">Reports &amp; analytics</a>
   <a class="{{ request()->routeIs('sales.reports', 'sales.report') ? 'on' : '' }}" href="{{ route('sales.reports') }}">Quick reports</a>
   <a class="{{ request()->routeIs('house.*') ? 'on' : '' }}" href="{{ route('house.index') }}">House accounts</a>
   @if($u->allows('sales.reprocess'))<a class="{{ request()->routeIs('sales.reprocess*') ? 'on' : '' }}" href="{{ route('sales.reprocess') }}">Reprocess by shift</a>@endif
   @if($u->allows('config.view'))<a class="{{ request()->routeIs('kitchen.routing*') ? 'on' : '' }}" href="{{ route('kitchen.routing') }}">Kitchen routing</a>@endif
   @if($u->allows('config.view'))<a class="{{ request()->routeIs('taxes.*') || (request()->routeIs('config.*') && in_array(request()->route('entity'), ['tax','service_fee'])) ? 'on' : '' }}" href="{{ route('taxes.setup') }}">Taxes &amp; levies</a>@endif
   @if($u->allows('config.view'))<details class="grp" {{ request()->routeIs('config.*') && ! in_array(request()->route('entity'), ['category','item']) || request()->routeIs('prices.*') ? 'open' : '' }}><summary>Menu &amp; price setup</summary>
   @foreach(collect(config('entities'))->reject(fn($d) => $d['hidden'] ?? false)->filter(fn($d) => ($d['group'] ?? 'sale') === 'sale') as $k => $d)<a class="{{ request()->route('entity') === $k ? 'on' : '' }}" href="{{ route('config.index', $k) }}">{{ $d['label'] }}</a>@endforeach
   <a class="{{ request()->routeIs('prices.schedule') ? 'on' : '' }}" href="{{ route('prices.schedule') }}">Price schedule</a></details>@endif
   @if($u->allows('config.view'))<details class="grp" {{ request()->routeIs('online.*') ? 'open' : '' }}><summary>Online ordering &amp; QR</summary>
   <a class="{{ request()->routeIs('online.index', 'online.create', 'online.edit', 'online.store', 'online.update', 'online.qr') ? 'on' : '' }}" href="{{ route('online.index') }}">Websites &amp; QR codes</a>
   <a class="{{ request()->routeIs('online.menu*') ? 'on' : '' }}" href="{{ route('online.menus') }}">Web menus</a>
   <a class="{{ request()->routeIs('online.zone*') ? 'on' : '' }}" href="{{ route('online.zones') }}">Delivery zones</a>
   <a class="{{ request()->routeIs('online.orders', 'online.order.*') ? 'on' : '' }}" href="{{ route('online.orders') }}">Online orders</a></details>@endif</div></details>@endif
 @if($m = $mod('purchase'))<details class="sec" {{ $m['open'] ? 'open' : '' }}><summary><span class="ic">{{ $m['icon'] }}</span>Purchase Manager</summary><div class="sub"><a class="{{ request()->routeIs('business.purchase') ? 'on' : '' }}" href="{{ route('business.purchase') }}">Purchase process</a><a class="{{ request()->routeIs('mdash.show') && request()->route('module') === 'purchase' ? 'on' : '' }}" href="{{ route('mdash.show','purchase') }}">▮ Dashboard &amp; analytics</a>
   @foreach($m['groups'] as $g)<details class="grp" {{ $g['open'] ? 'open' : '' }}><summary>{{ $g['label'] }}</summary>@foreach($g['items'] as $it)<a class="{{ $it['on'] ? 'on' : '' }}" href="{{ $it['url'] }}">{{ $it['label'] }}</a>@endforeach</details>@endforeach</div></details>@endif
 @if($m = $mod('inventory'))@php($m2 = $mod('stocklist'))<details class="sec" {{ $m['open'] || ($m2 && $m2['open']) ? 'open' : '' }}><summary><span class="ic">{{ $m['icon'] }}</span>Inventory</summary><div class="sub"><a class="{{ request()->routeIs('inventory.dashboard') ? 'on' : '' }}" href="{{ route('inventory.dashboard') }}">▮ Dashboard &amp; analytics</a>
   @foreach(array_filter([$m, $m2]) as $mm)@foreach($mm['groups'] as $g)<details class="grp" {{ $g['open'] ? 'open' : '' }}><summary>{{ $mm['key'] === 'stocklist' ? 'Stocklist: ' : '' }}{{ $g['label'] }}</summary>@foreach($g['items'] as $it)<a class="{{ $it['on'] ? 'on' : '' }}" href="{{ $it['url'] }}">{{ $it['label'] }}</a>@endforeach</details>@endforeach @endforeach</div></details>@endif
 @if($m = $mod('finances'))<details class="sec" {{ $m['open'] || request()->routeIs('mpesa.*', 'pesapal.*', 'expenses.*') ? 'open' : '' }}><summary><span class="ic">{{ $m['icon'] }}</span>Finance</summary><div class="sub"><a class="{{ request()->routeIs('mdash.show') && request()->route('module') === 'finance' ? 'on' : '' }}" href="{{ route('mdash.show','finance') }}">▮ Dashboard &amp; analytics</a>
   @foreach($m['groups'] as $g)<details class="grp" {{ $g['open'] ? 'open' : '' }}><summary>{{ $g['label'] }}</summary>@foreach($g['items'] as $it)<a class="{{ $it['on'] ? 'on' : '' }}" href="{{ $it['url'] }}">{{ $it['label'] }}</a>@endforeach</details>@endforeach
   @if($u->allows('finance.view'))<details class="grp" {{ request()->routeIs('mpesa.*', 'pesapal.*') ? 'open' : '' }}><summary>Payments</summary><a class="{{ request()->routeIs('mpesa.*') ? 'on' : '' }}" href="{{ route('mpesa.index') }}">M-Pesa</a><a class="{{ request()->routeIs('pesapal.*') ? 'on' : '' }}" href="{{ route('pesapal.index') }}">Card payments</a></details>@endif
   @if($u->allows('expenses.claim') && ! $u->allows('finance.view'))<a class="{{ request()->routeIs('expenses.*') ? 'on' : '' }}" href="{{ route('expenses.index') }}">Expenses</a>@endif</div></details>
 @elseif($u->allows('expenses.claim'))<a class="item {{ request()->routeIs('expenses.*') ? 'on' : '' }}" href="{{ route('expenses.index') }}"><span class="ic">$</span>Expenses</a>@endif
 @if($u->allows('hr.view') || $u->allows('payroll.view'))<details class="sec" {{ request()->routeIs('hr.*', 'leave.*', 'roster.*', 'time.*', 'payroll.*', 'tasks.*', 'inspections.*', 'sops.*') ? 'open' : '' }}><summary><span class="ic">@</span>HR</summary><div class="sub">@if($u->allows('hr.view'))<a class="{{ request()->routeIs('mdash.show') && request()->route('module') === 'hr' ? 'on' : '' }}" href="{{ route('mdash.show','hr') }}">▮ Dashboard &amp; analytics</a>@endif
   @if($u->allows('hr.view'))<details class="grp" {{ request()->routeIs('hr.*', 'leave.*', 'roster.*', 'time.*', 'tasks.*', 'inspections.*', 'sops.*') ? 'open' : '' }}><summary>People</summary>
   <a class="{{ request()->routeIs('hr.index') ? 'on' : '' }}" href="{{ route('hr.index') }}">Overview</a>
   <a class="{{ request()->routeIs('hr.employees', 'hr.show', 'hr.new', 'hr.edit') ? 'on' : '' }}" href="{{ route('hr.employees') }}">Employees</a>
   <a class="{{ request()->routeIs('leave.*') ? 'on' : '' }}" href="{{ route('leave.index') }}">Leave</a>
   @if($u->allows('hr.documents'))<a class="{{ request()->routeIs('hr.compliance*') ? 'on' : '' }}" href="{{ route('hr.compliance') }}">Certificates &amp; tests</a>@endif
   <a class="{{ request()->routeIs('roster.*') ? 'on' : '' }}" href="{{ route('roster.week') }}">Rota</a>
   <a class="{{ request()->routeIs('time.live') ? 'on' : '' }}" href="{{ route('time.live') }}">Live attendance</a>
   <a class="{{ request()->routeIs('hr.teams*') ? 'on' : '' }}" href="{{ route('hr.teams') }}">Waiter teams</a>
   @if($u->allows('hr.manage'))<a class="{{ request()->routeIs('sops.*') ? 'on' : '' }}" href="{{ route('sops.index') }}">Procedures (SOPs)</a>@endif
   @if($u->allows('tasks.manage'))<a class="{{ request()->routeIs('tasks.board', 'tasks.create', 'tasks.check') ? 'on' : '' }}" href="{{ route('tasks.board') }}">Tasks</a>
   <a class="{{ request()->routeIs('tasks.templates', 'tasks.template.*') ? 'on' : '' }}" href="{{ route('tasks.templates') }}">Task templates</a>
   <a class="{{ request()->routeIs('inspections.index', 'inspections.new', 'inspections.store') ? 'on' : '' }}" href="{{ route('inspections.index') }}">Inspections</a>
   <a class="{{ request()->routeIs('inspections.templates', 'inspections.template.*') ? 'on' : '' }}" href="{{ route('inspections.templates') }}">Inspection forms</a>@endif
   <a class="{{ request()->routeIs('time.attendance') ? 'on' : '' }}" href="{{ route('time.attendance') }}">Attendance</a>
   <a class="{{ request()->routeIs('time.timesheet') ? 'on' : '' }}" href="{{ route('time.timesheet') }}">Timesheets</a>
   <a class="{{ request()->routeIs('time.labour') ? 'on' : '' }}" href="{{ route('time.labour') }}">Labour &amp; sales</a>
   <a class="{{ request()->routeIs('hr.setup') ? 'on' : '' }}" href="{{ route('hr.setup') }}">Titles &amp; POS roles</a>
   @if($u->allows('access.view') || $u->allows('hr.approve'))<a class="{{ request()->routeIs('hr.perms*') ? 'on' : '' }}" href="{{ route('hr.perms') }}">Till permissions</a>@endif</details>@endif
   @if($u->allows('payroll.view'))<details class="grp" {{ request()->routeIs('payroll.*') ? 'open' : '' }}><summary>Payroll</summary>
   <a class="{{ request()->routeIs('payroll.index', 'payroll.show', 'payroll.slip') ? 'on' : '' }}" href="{{ route('payroll.index') }}">Pay runs</a>
   <a class="{{ request()->routeIs('payroll.people', 'payroll.employee') ? 'on' : '' }}" href="{{ route('payroll.people') }}">Pay profiles</a>
   <a class="{{ request()->routeIs('payroll.charges') ? 'on' : '' }}" href="{{ route('payroll.charges') }}">Staff charges</a>
   <a class="{{ request()->routeIs('payroll.rates') ? 'on' : '' }}" href="{{ route('payroll.rates') }}">Statutory rates</a>
   <a class="{{ request()->routeIs('payroll.components') ? 'on' : '' }}" href="{{ route('payroll.components') }}">Pay components</a>
   <a class="{{ request()->routeIs('incentives.*') ? 'on' : '' }}" href="{{ route('incentives.index') }}">Incentive programs</a></details>@endif</div></details>@endif
 @if($u->allows('customers.view'))<details class="sec" {{ request()->routeIs('customers.*', 'programs.*', 'loyalty.*', 'fb.*') ? 'open' : '' }}><summary><span class="ic">&amp;</span>CRM</summary><div class="sub"><a class="{{ request()->routeIs('mdash.show') && request()->route('module') === 'crm' ? 'on' : '' }}" href="{{ route('mdash.show','crm') }}">▮ Dashboard &amp; analytics</a>
   <a class="{{ request()->routeIs('customers.index', 'customers.show', 'customers.new', 'customers.edit') ? 'on' : '' }}" href="{{ route('customers.index') }}">Directory</a>
   <a class="{{ request()->routeIs('customers.duplicates') ? 'on' : '' }}" href="{{ route('customers.duplicates') }}">Duplicates</a>
   <a class="{{ request()->routeIs('fb.*') ? 'on' : '' }}" href="{{ route('fb.index') }}">Guest feedback</a>
   @if($u->allows('customers.manage'))<a class="{{ request()->routeIs('customers.import.form', 'customers.import') ? 'on' : '' }}" href="{{ route('customers.import.form') }}">Import</a>@endif
   <a class="{{ request()->routeIs('customers.retention') ? 'on' : '' }}" href="{{ route('customers.retention') }}">Retention review</a>
   <a class="{{ request()->routeIs('programs.account*') ? 'on' : '' }}" href="{{ route('programs.accounts') }}">Corporate accounts</a>
   <a class="{{ request()->routeIs('programs.limits') ? 'on' : '' }}" href="{{ route('programs.limits') }}">Credit limit requests</a>
   <a class="{{ request()->routeIs('programs.loyalty*') ? 'on' : '' }}" href="{{ route('programs.loyalty') }}">Loyalty</a>
   <a class="{{ request()->routeIs('loyalty.*') ? 'on' : '' }}" href="{{ route('loyalty.campaigns') }}">Loyalty campaigns</a>
   <a class="{{ request()->routeIs('loyalty.wallet.*') ? 'on' : '' }}" href="{{ route('loyalty.wallet.programs') }}">Wallets</a>
   <a class="{{ request()->routeIs('loyalty.combos*') ? 'on' : '' }}" href="{{ route('loyalty.combos') }}">Combos</a>
   <a class="{{ request()->routeIs('loyalty.categories*') ? 'on' : '' }}" href="{{ route('loyalty.categories') }}">Guest categories</a>
   <a class="{{ request()->routeIs('loyalty.messages*', 'loyalty.eceipt*', 'loyalty.webhooks*') ? 'on' : '' }}" href="{{ route('loyalty.messages') }}">Guest messaging</a>
   <a class="{{ request()->routeIs('loyalty.chains*') ? 'on' : '' }}" href="{{ route('loyalty.chains') }}">Chains</a>
   <a class="{{ request()->routeIs('loyalty.audience*') ? 'on' : '' }}" href="{{ route('loyalty.audience') }}">Marketing audience</a>
   <a class="{{ request()->routeIs('loyalty.reports*') ? 'on' : '' }}" href="{{ route('loyalty.reports') }}">Loyalty reports</a>
   @if($u->allows('settings.manage'))<a class="{{ request()->routeIs('loyalty.options*') ? 'on' : '' }}" href="{{ route('loyalty.options') }}">Programme options</a>@endif
   <a class="{{ request()->routeIs('programs.voucher*') ? 'on' : '' }}" href="{{ route('programs.vouchers') }}">Vouchers</a>
   <a class="{{ request()->routeIs('programs.card*') ? 'on' : '' }}" href="{{ route('programs.cards') }}">Gift cards</a></div></details>@endif
 @if($u->allows('bookings.view'))<details class="sec" {{ request()->routeIs('bq.*') ? 'open' : '' }}><summary><span class="ic">♛</span>Banqueting</summary><div class="sub"><a class="{{ request()->routeIs('bq.analytics') ? 'on' : '' }}" href="{{ route('bq.analytics') }}">▮ Dashboard &amp; analytics</a>
   <a class="{{ request()->routeIs('bq.calendar') ? 'on' : '' }}" href="{{ route('bq.calendar') }}">Calendar</a>
   <a class="{{ request()->routeIs('bq.reservations', 'bq.reservation') ? 'on' : '' }}" href="{{ route('bq.reservations') }}">Reservations</a>
   <a class="{{ request()->routeIs('bq.timeline') ? 'on' : '' }}" href="{{ route('bq.timeline') }}">Timeline</a>
   <a class="{{ request()->routeIs('bq.waitlist') ? 'on' : '' }}" href="{{ route('bq.waitlist') }}">Waitlist</a>
   <a class="{{ request()->routeIs('bq.analytics') ? 'on' : '' }}" href="{{ route('bq.analytics') }}">Reservation analytics</a>
   <a class="{{ request()->routeIs('bq.activity') ? 'on' : '' }}" href="{{ route('bq.activity') }}">Reservation activity</a>
   <a class="{{ request()->routeIs('bq.events', 'bq.event', 'bq.event.new', 'bq.event.edit', 'bq.invoice') ? 'on' : '' }}" href="{{ route('bq.events') }}">Events</a>
   <a class="{{ request()->routeIs('bq.event.ticketed*') ? 'on' : '' }}" href="{{ route('bq.event.ticketed') }}">New ticketed event</a>
   <a class="{{ request()->routeIs('bq.online*') ? 'on' : '' }}" href="{{ route('bq.online') }}">Online booking</a>
   <a class="{{ request()->routeIs('bq.tickets.designs*') ? 'on' : '' }}" href="{{ route('bq.tickets.designs') }}">Ticket designs</a>
   <a class="{{ request()->routeIs('bq.deposits*') ? 'on' : '' }}" href="{{ route('bq.deposits') }}">Deposit rules</a>
   <a class="{{ request()->routeIs('bq.message*') ? 'on' : '' }}" href="{{ route('bq.messages') }}">Guest messages</a>
   <a class="{{ request()->routeIs('bq.setup') ? 'on' : '' }}" href="{{ route('bq.setup') }}">Setup</a>
 </div></details>@endif
 <details class="sec admin" {{ request()->routeIs('packages.*', 'sync.*', 'sites.*', 'users.*', 'integrations.*', 'smartops.*', 'ops.*', 'audit', 'settings', 'apps', 'modules.*', 'doctpl.*', 'access.*', 'imports.*') ? 'open' : '' }}><summary><span class="ic">⚙</span>Administration</summary><div class="sub">
   @if($u->allows('config.view'))<a class="{{ request()->routeIs('packages.*') ? 'on' : '' }}" href="{{ route('packages.index') }}">Publishing</a>@endif
   @if($u->allows('sites.view'))<a class="{{ request()->routeIs('sites.*') ? 'on' : '' }}" href="{{ route('sites.index') }}">Sites</a><a class="{{ request()->routeIs('sync.*') ? 'on' : '' }}" href="{{ route('sync.index') }}">Sync status</a>@endif
   @if($u->allows('users.manage'))<a class="{{ request()->routeIs('users.*') ? 'on' : '' }}" href="{{ route('users.index') }}">Users</a>@endif
   @if($u->allows('config.view'))<details class="grp" {{ request()->routeIs('tools.*') || in_array(request()->route('entity'), ['device','place_setup']) ? 'open' : '' }}><summary>Tools: devices &amp; printers</summary>
   <a class="{{ request()->routeIs('config.*') && request()->route('entity') === 'device' ? 'on' : '' }}" href="{{ route('config.index', 'device') }}">Devices &amp; printers</a>
   <a class="{{ request()->routeIs('config.*') && request()->route('entity') === 'place_setup' ? 'on' : '' }}" href="{{ route('config.index', 'place_setup') }}">Production place setup</a>
   <a class="{{ request()->routeIs('tools.*') ? 'on' : '' }}" href="{{ route('tools.devices') }}">Device status &amp; test print</a></details>@endif
   @if($u->allows('ops.view'))<a class="{{ request()->routeIs('smartops.*') ? 'on' : '' }}" href="{{ route('smartops.index') }}">Smart Ops</a>@endif
   @if($u->allows('integrations.view'))<a class="{{ request()->routeIs('integrations.*') ? 'on' : '' }}" href="{{ route('integrations.index') }}">Integrations</a>@endif
   @if($u->allows('ops.view'))<details class="grp" {{ request()->routeIs('ops.*') ? 'open' : '' }}><summary>System</summary>
     <a class="{{ request()->routeIs('ops.health') ? 'on' : '' }}" href="{{ route('ops.health') }}">Service health</a>
     <a class="{{ request()->routeIs('ops.backups') ? 'on' : '' }}" href="{{ route('ops.backups') }}">Backups &amp; recovery</a>
     <a class="{{ request()->routeIs('ops.data*') ? 'on' : '' }}" href="{{ route('ops.data') }}">Data checks</a>
     <a class="{{ request()->routeIs('ops.golive*') ? 'on' : '' }}" href="{{ route('ops.golive') }}">Go-live</a>
     <a class="{{ request()->routeIs('ops.diagnostics') ? 'on' : '' }}" href="{{ route('ops.diagnostics') }}">Diagnostics</a></details>@endif
   @if($u->allows('audit.view'))<a class="{{ request()->routeIs('audit') ? 'on' : '' }}" href="{{ route('audit') }}">Audit log</a>@endif
   @if($u->allows('settings.manage'))<a class="{{ request()->routeIs('settings') ? 'on' : '' }}" href="{{ route('settings') }}">Settings</a>@endif
   @if($u->allows('access.view'))<a class="{{ request()->routeIs('access.*') ? 'on' : '' }}" href="{{ route('access.grid') }}">Access control</a>@endif
   @if($u->allows('config.view'))<a class="{{ request()->routeIs('imports.*') ? 'on' : '' }}" href="{{ route('imports.index') }}">Imports</a>@endif
   <a class="{{ request()->is('account/mfa*') ? 'on' : '' }}" href="/account/mfa">Two-step sign-in</a>
   @if($u->allows('documents.manage'))<a class="{{ request()->routeIs('doctpl.*') ? 'on' : '' }}" href="{{ route('doctpl.index') }}">Document templates</a>@endif
   <a class="{{ request()->routeIs('apps') ? 'on' : '' }}" href="{{ route('apps') }}">Phone apps</a>
   <a class="{{ request()->routeIs('modules.*') ? 'on' : '' }}" href="{{ route('modules.index') }}">Module map</a></div></details>
 <div class="grow"></div>
 <div class="me">{{ $u->name }} <span style="opacity:.7">({{ $u->role }})</span><form method="post" action="{{ route('logout') }}">@csrf<button>Sign out</button></form></div>
</aside>
<div class="content">
<div class="bar"><button type="button" id="menuBtn" aria-label="Show or hide the menu" title="Show or hide the menu">☰</button><span class="t">@yield('title', 'Back Office')</span>@if($u->allows('config.view'))<a id="tillChip" href="{{ route('tools.devices') }}" title="Till connection: green = online, red = offline. Click for details." style="margin-left:auto;display:none;align-items:center;gap:6px;text-decoration:none;color:inherit;font-size:.85rem"><span id="tillDot" style="width:11px;height:11px;border-radius:50%;background:#94a3b8"></span><span id="tillTxt"></span></a>@endif</div>
@if($u->allows('config.view'))<script>(function(){var c=document.getElementById('tillChip');if(!c)return;function go(){fetch(@json(route('tools.status')),{headers:{Accept:'application/json'}}).then(function(r){return r.json()}).then(function(d){if(!d.ok||!(d.online+d.offline))return;c.style.display='inline-flex';document.getElementById('tillDot').style.background=d.offline?'#dc2626':'#16a34a';document.getElementById('tillTxt').textContent=d.online+' online'+(d.offline?' · '+d.offline+' offline':'')}).catch(function(){})}go();setInterval(go,15000)})();</script>@endif
@endauth
<main>
@php($__notice = \Illuminate\Support\Facades\Schema::hasTable('settings') ? \App\Models\Setting::get('maintenance_notice') : null)
@if($__notice)<div class="flash warn" role="status"><b>Maintenance:</b> {{ $__notice }}</div>@endif
@if(session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if(session('warn'))<div class="flash warn">{{ session('warn') }}</div>@endif
@if(session('token'))<div class="flash token"><b>Site token for {{ session('token.site') }} — copy it now, it is shown once:</b><br><code>{{ session('token.value') }}</code><br><small>Enter it where the till asks for the site token. Anyone holding it can send data as this site; rotate it if it leaks.</small></div>@endif
@if($errors->any())<div class="flash bad">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
@php($lic = \App\Services\LicenseGate::status())
@if($lic['message'] && auth()->check())<div class="flash {{ in_array($lic['state'], ['expired','invalid','revoked','missing']) ? 'bad' : 'warn' }}">{{ $lic['message'] }}</div>@endif
@php($sup = auth()->check() ? \App\Services\SupportAccess::window() : null)
@if($sup)<div class="flash warn">MensaOS support ({{ $sup['op'] }}) has read-only access until {{ date('H:i', $sup['until']) }}. Reason: {{ $sup['reason'] }}
@if(auth()->user()->role === 'owner' || \App\Services\SupportAccess::isSupportUser(auth()->user()))<form method="post" action="{{ route('support.end') }}" style="display:inline">@csrf <button class="btn">End access now</button></form>@endif</div>@endif
@php($upd = \App\Services\UpdatePolicy::status())
@if($upd['message'] && auth()->check())<div class="flash {{ $upd['state'] === 'update_required' ? 'bad' : 'warn' }}">{{ $upd['message'] }}</div>@endif
@yield('content')
</main>
@auth
</div></div>
<script>
(function(){var sh=document.getElementById('shell'),b=document.getElementById('menuBtn');if(!sh||!b)return;
var small=function(){return window.matchMedia('(max-width:860px)').matches};
try{if(!small()&&localStorage.getItem('bo.menu')==='hidden')sh.classList.add('collapsed')}catch(e){}
var secs=document.querySelectorAll('aside.side details.sec');secs.forEach(function(d){d.addEventListener('toggle',function(){if(d.open)secs.forEach(function(o){if(o!==d)o.open=false})})});
b.addEventListener('click',function(){if(small()){sh.classList.toggle('open')}else{sh.classList.toggle('collapsed');try{localStorage.setItem('bo.menu',sh.classList.contains('collapsed')?'hidden':'shown')}catch(e){}}});
})();
</script>
@endauth
@auth
@if($dtLocal)<script src="{{ asset('vendor/datatables/jquery.min.js') }}"></script><script src="{{ asset('vendor/datatables/dataTables.min.js') }}"></script>@else<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script><script src="https://cdn.jsdelivr.net/npm/datatables.net@2.1.8/js/dataTables.min.js"></script>@endif
<script src="{{ asset('js/bo-tables.js') }}"></script>
<script src="{{ asset('js/bo-tree.js') }}"></script>
<script src="{{ asset('js/bo-charts.js') }}"></script>
@endauth
@stack('scripts')
</body></html>