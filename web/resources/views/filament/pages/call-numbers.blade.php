{{-- How well calls are heard, one week (App\Filament\Admin\Pages\CallNumbersPage). Counts only; never a line for all languages. --}}
@php
    $head = 'padding:.5rem .625rem;text-align:right;vertical-align:bottom';
    $cell = 'padding:.5rem .625rem;border-top:1px solid color-mix(in oklab, currentColor 11%, transparent);vertical-align:top;';
    $num = $cell.'text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap;';
    // A table wider than its window: the engine's name stays, and the edge is shaded while there is more behind it.
    $stays = 'position:sticky;left:0;background-color:var(--surface);';
    $scroll = 'overflow-x:auto;background:linear-gradient(to left, var(--surface) 40%, transparent) right / 3rem 100% no-repeat local, linear-gradient(to left, color-mix(in srgb, currentColor 14%, transparent), transparent) right / .875rem 100% no-repeat scroll';
    $muted = 'display:block;font-size:.75rem;color:var(--text-muted)';
    $n = fn (int $v): string => number_format($v);
    $usd = fn (float $v): string => '$'.number_format($v, $v > 0 && $v < 1 ? 4 : 2);
    $of = fn (int $part, int $all): string => $all > 0 ? number_format(100 * $part / $all, 0).'%' : '—';
    $time = fn (float $s): string => $s < 60 ? number_format($s, 0).' s' : ($s < 3600 ? number_format($s / 60, 1).' min' : number_format($s / 3600, 1).' h');
    // The one number a customer cares about, in the same words wherever it stands; null when nobody knows it yet.
    $missed = fn (?array $s): ?array => $s === null || $s['checked'] === 0 ? null : [$n($s['wrong']).' of '.$n($s['checked']),
        '95% sure: at most '.number_format(ceil(round(100 * $s['share']['most_wrong'], 6)) / 100, 2).'%, '.($s['share']['proven'] ? 'proven' : 'not proven yet'), $s['share']['proven']];
    $unknown = 'Not known yet: no clear fact was checked later';
    $rate = fn (array $l): float => ($l['screen']['checked'] ?? 0) > 0 ? $l['screen']['wrong'] / $l['screen']['checked'] : -1.0;
    $worstFirst = collect($languages)->sort(fn (array $a, array $b): int => [$rate($b), $b['screen']['share']['most_wrong'] ?? 0] <=> [$rate($a), $a['screen']['share']['most_wrong'] ?? 0]);
    $reasons = ['timeout' => 'too late', 'rate_limited' => 'too busy', 'auth' => 'key refused', 'refused' => 'refused', 'network' => 'not reached', 'bad_answer' => 'not readable', 'cannot_tell' => 'could not tell', 'other' => 'other'];
@endphp
<div style="display:flex;flex-direction:column;gap:1.5rem" data-call-numbers>
    @if ($languages === [])
        <x-filament::section>
            <p style="margin:0">Nothing was counted in this week.</p>
        </x-filament::section>
    @endif
    @if (count($languages) > 1)
        <x-filament::section heading="Wrong without a mark" description="Of the clear facts that were checked after the call. The worst first; a press goes to the language." data-overview>
            <ul style="list-style:none;margin:0;padding:0">
                @foreach ($worstFirst as $l)
                    @php($m = $missed($l['screen']))
                    <li @style(['border-top:1px solid color-mix(in oklab, currentColor 11%, transparent)' => ! $loop->first])>
                        <a href="#calls-{{ $l['language'] }}" style="display:flex;flex-wrap:wrap;align-items:baseline;gap:.125rem 1rem;padding:.625rem 0">
                            <span style="flex:1 1 9rem;font-weight:500">{{ $l['name'] }}</span>
                            @if ($m === null)
                                <span style="flex:0 1 25rem;font-size:.8125rem;color:var(--text-muted)">{{ $unknown }}</span>
                            @else
                                <span style="flex:0 0 7rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $m[0] }}</span>
                                <span style="flex:0 1 17rem;font-size:.8125rem;color:var({{ $m[2] ? '--success' : '--text-muted' }})">{{ $m[1] }}</span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
    @foreach ($languages as $l)
        <x-filament::section :heading="$l['name']" id="calls-{{ $l['language'] }}" style="scroll-margin-top:5rem" data-language="{{ $l['language'] }}">
            @php($m = $missed($l['screen']))
            <div style="margin-bottom:1.25rem">
                <div style="font-size:.875rem;color:var(--text-muted)">Wrong without a mark</div>
                @if ($m === null)
                    <div style="margin-top:.25rem;font-weight:500">{{ $unknown }}</div>
                @else
                    <div style="font-size:2.25rem;line-height:1.25;font-weight:600;font-variant-numeric:tabular-nums">{{ $m[0] }}</div>
                    <div style="font-size:.875rem;color:var({{ $m[2] ? '--success' : '--text-muted' }})">{{ $m[1] }}</div>
                @endif
            </div>
            @if ($l['screen'] !== null)
                @php($s = $l['screen'])
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(8.5rem,1fr));gap:1rem;margin-bottom:1.25rem" data-screen>
                    @foreach ([
                        ['Shown clear', $n($s['clear']), 'key facts'],
                        ['With a red line or a question', $n($s['marked'] + $s['question']), $n($s['marked']).' red, '.$n($s['question']).' asked'],
                        ['Not checked', $n($s['unchecked']), 'key facts'],
                        ['Red lines gone in 6 s', $of($s['red_gone'], $s['red_lines']), $n($s['red_gone']).' of '.$n($s['red_lines'])],
                        ['Speech', $n((int) round($s['minutes'])).' min', 'heard in this language'],
                    ] as [$label, $value, $hint])
                        <div>
                            <div style="font-size:.8125rem;color:var(--text-muted)">{{ $label }}</div>
                            <div style="font-weight:600;font-variant-numeric:tabular-nums">{{ $value }}</div>
                            <div style="font-size:.75rem;color:var(--text-muted)">{{ $hint }}</div>
                        </div>
                    @endforeach
                </div>
            @endif
            @if ($l['lines'] !== [])
                <div style="{{ $scroll }}" tabindex="0" role="region" aria-label="{{ $l['name'] }}: engines"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                    <thead><tr><th scope="col" style="padding:.5rem .625rem;text-align:left;vertical-align:bottom;{{ $stays }}">Engine</th>
                        @foreach (['Right', 'Wrong', 'Could not tell', 'Right of those told', 'Tries', 'In 1.2, 2.5, 6 s', 'No answer', 'Same after the call', 'Sound', 'Money'] as $label)
                            <th scope="col" style="{{ $head }}">{{ $label }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                    @foreach ($l['lines'] as $line)
                        <tr>
                            <th scope="row" style="{{ $cell }}text-align:left;font-weight:500;white-space:nowrap;{{ $stays }}">{{ $line['engine'] }} <span style="{{ $muted }};font-weight:400">{{ $line['job'] }}</span></th>
                            {{-- A job that is asked about no facts (What to say) has none right and none wrong: no 0 there. --}}
                            @foreach (['right', 'wrong', 'unknown'] as $told)
                                <td style="{{ $num }}">{{ $line['asked'] > 0 ? $n($line[$told]) : '—' }}</td>
                            @endforeach
                            <td style="{{ $num }}">
                                @if ($line['share']['percent'] === null)
                                    —
                                @else
                                    {{ number_format($line['share']['percent'], 1) }}%
                                    <span style="{{ $muted }}">of {{ $n($line['share']['of']) }}: {{ number_format($line['share']['range'][0], 1) }} to {{ number_format($line['share']['range'][1], 1) }}%</span>
                                    @unless ($line['share']['proven'])<span style="{{ $muted }}">not proven yet</span>@endunless
                                @endif
                            </td>
                            <td style="{{ $num }}">{{ $n($line['tries']) }}</td>
                            <td style="{{ $num }}">{{ implode(' ', array_map(fn (int $answers): string => $of($answers, $line['tries']), $line['within'])) }}</td>
                            <td style="{{ $num }}">{{ $n(array_sum($line['silent'])) }}
                                @foreach ($line['silent'] as $reason => $count)
                                    <span style="{{ $muted }}">{{ $n($count) }} {{ $reasons[$reason] }}</span>
                                @endforeach
                            </td>
                            <td style="{{ $num }}">{{ $of($line['final_same'], $line['final_checked']) }} @if ($line['final_checked'] > 0)<span style="{{ $muted }}">of {{ $n($line['final_checked']) }}</span>@endif</td>
                            <td style="{{ $num }}">{{ $time($line['seconds']) }}</td>
                            <td style="{{ $num }}">{{ $usd($line['cost_usd']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-filament::section>
    @endforeach
    <p style="margin:0;font-size:.8125rem;color:var(--text-muted)">"Not proven yet": the count does not show with 95% certainty that at most 1 in 100 is wrong. That takes 299 facts without a mistake, 473 with one, 628 with two. The range under a percentage is where the true one lies, 95 times in 100.</p>
</div>
