{{-- When the relay asks the answer's backup model too, and where that comes from (App\Services\Assist\HedgeTiming). --}}
@php
    $h = $hedge;
    $value = $h['ms'] === 0 ? 'Never' : number_format($h['ms']).' ms';
    $measured = $h['measured_ms'] === 0 ? 'never' : number_format($h['measured_ms']).' ms';
    $days = \App\Services\Assist\HedgeTiming::DAYS;
    $hint = match ($h['source']) {
        'override' => 'worked out, it would be '.$measured.'.',
        'automatic' => 'this hour, from '.number_format($h['answers']).' answers of the last '.$days.' days ('.number_format($h['slow']).' answered by the backup model), so about 1 in 20 asks both.',
        default => $h['ms'] === 0 ? 'turned off in the configuration.' : 'until '.number_format(\App\Services\Assist\HedgeTiming::MIN_ANSWERS).' answers of the last '.$days.' days are counted ('.number_format($h['answers']).' so far).',
    };
@endphp
<x-filament::section compact data-hedge-source="{{ $h['source'] }}">
    <div style="font-size:.8125rem;color:var(--text-muted)">Backup model asked after</div>
    <div style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $value }}</div>
    <div style="font-size:.75rem;color:var(--text-muted)">{{ \App\Services\Assist\HedgeTiming::SOURCES[$h['source']] }}: {{ $hint }}</div>
</x-filament::section>
