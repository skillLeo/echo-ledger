{{-- Minutes, tokens and cost per person (since v1.5): numbers only, never what they recorded. FIX-06: in the new console
     ($v2, from the console's Usage page; never the admin panel's) the heading row is marked (v2-plain-thead) for its
     contrast; plain PHP writes it, so Livewire adds no block markers and classic keeps its markup byte for byte. --}}
@php
    $head = 'padding:.5rem .75rem;text-align:right';
    $cell = 'padding:.5rem .75rem;border-top:1px solid var(--border);';
    $num = $cell.'text-align:right;font-variant-numeric:tabular-nums;';
    // A customer's Usage passes its number format (whole from 10 up, as its tiles); staff keep one decimal.
    $whole ??= fn (float $n): string => number_format($n, 1);
@endphp
<x-filament::section :heading="__('By person')" :description="$description ?? __('Dollars from the price table. Never what anyone recorded.')">
    @if ($people === [])
        <p style="color:var(--text-muted)">{{ __('Nobody has used anything in this period.') }}</p>
    @else
        <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('By person') }}">
            <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left;color:var(--text-muted)"<?php if ($v2 ?? false): ?> class="v2-plain-thead"<?php endif; ?>><th style="padding:.5rem .75rem">{{ __('Person') }}</th><th style="{{ $head }}">{{ __('Minutes') }}</th><th style="{{ $head }}">{{ __('Tokens read') }}</th><th style="{{ $head }}">{{ __('Tokens written') }}</th><th style="{{ $head }}">{{ __('Cost') }}</th><th style="{{ $head }}">{{ __('% of plan minutes') }}</th></tr></thead>
                <tbody>
                    @foreach ($people as $person)
                        <tr>
                            <td style="{{ $cell }}">{{ $person['name'] }}<div style="font-size:.75rem;color:var(--text-muted)">{{ $person['email'] }}</div></td>
                            <td style="{{ $num }}">{{ $whole((float) $person['minutes']) }}</td>
                            <td style="{{ $num }}">{{ number_format($person['input_tokens']) }}</td>
                            <td style="{{ $num }}">{{ number_format($person['output_tokens']) }}</td>
                            <td style="{{ $num }}">${{ number_format($person['cost_usd'], 2) }}</td>
                            <td style="{{ $num }}">{{ $person['plan_percent'] === null ? '—' : $whole((float) $person['plan_percent']).'%' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament::section>
