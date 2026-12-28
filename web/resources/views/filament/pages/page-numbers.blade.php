{{-- The pages after a call, day by day (App\Filament\Admin\Pages\PageNumbersPage). Counts only. Days on which nothing happened are left out. --}}
@php
    use Illuminate\Support\Carbon;

    $head = 'padding:.5rem .625rem;text-align:right;vertical-align:bottom;font-weight:500;color:var(--text-muted)';
    $cell = 'padding:.5rem .625rem;border-top:1px solid color-mix(in oklab, currentColor 11%, transparent);';
    $num = $cell.'text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap;';
    // A table wider than its window: the day stays, and the edge is shaded while there is more behind it.
    $stays = 'position:sticky;left:0;background-color:var(--surface);text-align:left;white-space:nowrap;';
    $scroll = 'overflow-x:auto;background:linear-gradient(to left, var(--surface) 40%, transparent) right / 3rem 100% no-repeat local, linear-gradient(to left, color-mix(in srgb, currentColor 14%, transparent), transparent) right / .875rem 100% no-repeat scroll';
    $steps = ['pages' => 'Made', 'sent' => 'Sent', 'opened' => 'Opened', 'yes' => 'Yes', 'changes' => 'Changes', 'no' => 'No'];
    $cents = fn (?float $v): string => $v === null ? '—' : number_format($v, 1).' ¢';
    $time = function (?int $m): string {
        if ($m === null) {
            return '—';
        }
        [$days, $hours, $minutes] = [intdiv($m, 1440), intdiv($m % 1440, 60), $m % 60];

        return $days > 0 ? "{$days} d {$hours} h" : ($hours > 0 ? "{$hours} h {$minutes} min" : "{$minutes} min");
    };
    $shown = array_filter($days, fn (array $row): bool => array_sum(array_intersect_key($row, $steps)) > 0);
    $rows = [['name' => 'All '.count($days).' days', 'isTotal' => true] + $total, ...array_map(fn (array $row): array => ['name' => Carbon::parse($row['day'])->format('D j M'), 'isTotal' => false] + $row, $shown)];
@endphp
<div style="display:flex;flex-direction:column;gap:1.5rem" data-page-numbers>
    <x-filament::section>
        @if ($shown === [])
            <p style="margin:0">No page was made in the last {{ count($days) }} days.</p>
        @else
            <div style="{{ $scroll }}" tabindex="0" role="region" aria-label="Pages after a call, day by day">
                <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                    <thead>
                        <tr>
                            <th scope="col" style="{{ $head }};{{ $stays }}">Day</th>
                            @foreach ($steps as $name)
                                <th scope="col" style="{{ $head }}">{{ $name }}</th>
                            @endforeach
                            <th scope="col" style="{{ $head }}">Until the answer</th>
                            <th scope="col" style="{{ $head }}">Cost of a page</th>
                            <th scope="col" style="{{ $head }}">Reading its call</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr @style(['font-weight:600' => $row['isTotal']])>
                                <th scope="row" style="{{ $cell }}{{ $stays }}font-weight:inherit">{{ $row['name'] }}</th>
                                @foreach ($steps as $key => $name)
                                    <td style="{{ $num }}">{{ number_format($row[$key]) }}</td>
                                @endforeach
                                <td style="{{ $num }}">{{ $time($row['minutes']) }}</td>
                                <td style="{{ $num }}">{{ $cents($row['cents_a_page']) }}</td>
                                <td style="{{ $num }}">{{ $cents($row['reading_cents']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
    <p style="margin:0;font-size:.8125rem;color:var(--text-muted)">Until the answer: the middle time from sent to the first yes, change or no. Cost of a page: writing it, checking it and changes that were spoken, in US cents, on the day the page was made; a try that gave no page is in it too. Reading its call: paid for the project of the call, with or without a page.</p>
</div>
