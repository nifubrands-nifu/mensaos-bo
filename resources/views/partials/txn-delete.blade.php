{{-- Delete button for a draft-stage document. Needs $type (key in TxnDelete::TYPES) and $m (the model). Shows nothing when the rules forbid it. --}}
@if(\App\Services\TxnDelete::can(auth()->user(), $type, $m))
<form method="post" action="{{ route('txn.delete', [$type, $m->id]) }}" style="display:inline" onsubmit="return confirm('Delete this {{ \App\Services\TxnDelete::type($type)[4] }}? This cannot be undone.');">@csrf<button class="btn" style="color:#b00020;min-height:44px" type="submit">Delete</button></form>
@endif
