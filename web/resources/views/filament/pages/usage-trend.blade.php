{{-- The last six months, oldest first (since v1.5). A customer's Usage passes its minute format (whole from 10 up), staff keep one decimal. --}}
@php
    $whole ??= fn (float $n): string => number_format($n, 1);
    $most = max(1, ...array_map(fn (array $m): float => $m['minutes'], $trend));
    $cell = 'padding:.4rem .75rem;border-top:1px solid var(--border);';
@endphp
<x-filament::section :heading="__('Last six months')">
    <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('Last six months') }}">
        <table style="width:100%;font-size:.875rem;border-collapse:collapse">
            <tbody>
                @foreach ($trend as $month)
                    <tr>
                        <td style="{{ $cell }}white-space:nowrap">{{ $month['label'] }}</td>
                        <td style="{{ $cell }}width:60%">
                            <div role="img" aria-label="{{ __(':month: :n minutes', ['month' => $month['label'], 'n' => $whole((float) $month['minutes'])]) }}" style="height:.5rem;border-radius:999px;background:var(--surface-3);overflow:hidden">
                                <div style="height:100%;width:{{ round($month['minutes'] / $most * 100, 1) }}%;background:var(--primary-500);border-radius:999px"></div>
                            </div>
                        </td>
                        <td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap">{{ __(':n min', ['n' => $whole((float) $month['minutes'])]) }}</td>
                        <td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">${{ number_format($month['cost_usd'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-filament::section>
