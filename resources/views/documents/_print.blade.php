@php($__d = \App\Services\Documents\DocumentRegistry::get($type))
@if($__d && auth()->user()->allows($__d['perm']))<a class="btn" href="{{ route('documents.print', array_filter(['type' => $type, 'id' => $id, 'week' => $week ?? null])) }}" target="_blank" rel="noopener">{{ $label ?? 'Print' }}</a>@endif
