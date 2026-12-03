@php
    $__n = trim((string) ($name ?? ''));
    $__parts = $__n === '' ? [] : preg_split('/\s+/', $__n);
    $__ini = $__n === '' ? '?' : mb_strtoupper(mb_substr($__parts[0], 0, 1).(count($__parts) > 1 ? mb_substr(end($__parts), 0, 1) : ''));
    $__c = $__n === '' ? 1 : abs(crc32($__n)) % 6;
@endphp
<span class="av c{{ $__c }} {{ $size ?? '' }}" title="{{ $__n }}">{{ $__ini }}</span>
