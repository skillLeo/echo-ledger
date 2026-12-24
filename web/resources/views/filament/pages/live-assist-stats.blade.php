{{-- Call Assistant's numbers for the super admin (App\Filament\Admin\Pages\LiveAssistStats). Numbers only. --}}
@php
    $t = $stats['totals'];
    $head = 'padding:.5rem .75rem;text-align:right';
    $cell = 'padding:.5rem .75rem;border-top:1px solid color-mix(in oklab, currentColor 11%, transparent);';
    $num = $cell.'text-align:right;font-variant-numeric:tabular-nums;';
    $usd = fn (?float $v): string => $v === null ? '—' : '$'.number_format($v, $v < 1 ? 4 : 2);
    $pct = fn (?float $p): string => $p === null ? '—' : number_format($p, 1).'%';
    $ms = fn (?float $v): string => $v === null ? '—' : number_format($v, $v < 100 ? 1 : 0).' ms';
    $tokens = fn (int $n): string => number_format($n);
    $modeNames = ['fast' => 'Fast', 'balanced' => 'Balanced', 'deep' => 'Deep', 'max' => 'Max', 'practice' => 'Practice'];
@endphp
<div style="display:flex;flex-direction:column;gap:1.5rem" data-live-assist-stats>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(11rem,1fr));gap:1rem">
        @foreach ([
            ['Cost', $usd($t['cost_usd']), number_format($t['calls']).' model calls'],
            ['Assist time', number_format($t['hours'], 1).' h', number_format($t['sessions']).' sessions'],
            ['Cost per hour', $usd($t['hours'] > 0 ? $t['cost_usd'] / $t['hours'] : null), 'all modes together'],
            ['Cache hits', $pct($t['cache_hit_percent']), 'of the input read from the prompt cache'],
            ['Errors', $pct($stats['error_share']), 'of the suggestions'],
        ] as [$label, $value, $hint])
            <x-filament::section compact>
                <div style="font-size:.8125rem;color:var(--text-muted)">{{ $label }}</div>
                <div style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $value }}</div>
                <div style="font-size:.75rem;color:var(--text-muted)">{{ $hint }}</div>
            </x-filament::section>
        @endforeach
    </div>

    {{-- Since V23-31: speed and cost per route, the counters, Get ready, refusals. Numbers and codes only. --}}
    @php
        $routeName = fn (string $r): string => isset(\App\Services\Assist\AssistStats::ROUTES[$r]) ? __(\App\Services\Assist\AssistStats::ROUTES[$r]) : $r;
        $pair = fn (array $q): string => $q['p50'] === null ? '—' : $ms($q['p50']).' / '.$ms($q['p90']);
        $bare = fn (array $q): string => $q['p50'] === null ? '—' : number_format($q['p50']).' / '.number_format($q['p90']);
        $dailyRoutes = collect($stats['daily'])->flatMap(fn (array $day): array => array_keys($day))->unique()
            ->sortBy(fn (string $r): int => array_search($r, array_keys(\App\Services\Assist\AssistStats::ROUTES), true))->values()->all();
        $planKeys = collect($stats['route_plans'])->flatMap(fn (array $p): array => array_keys($p))->unique()->sort()->values()->all();
        $planNames = \App\Models\Plan::query()->pluck('name', 'key')->all();
        $units = fn (float $n): string => rtrim(rtrim(number_format($n, 1), '0'), '.');
    @endphp
    <x-filament::section :heading="__('Speed and cost by route')" :description="__('First word p50 / p90: from the end of their question to the first word (the relay), and to the first word on screen (the apps).')" data-assist-routes>
        @if ($stats['routes'] === [])
            <p style="margin:0;color:var(--text-muted)">{{ __('No Call Assistant in this period.') }}</p>
        @else
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('Speed and cost by route') }}"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">{{ __('Route') }}</th>
                    <th scope="col" style="{{ $head }}">{{ __('First word, relay') }}</th><th scope="col" style="{{ $head }}">{{ __('On screen, apps') }}</th>
                    <th scope="col" style="{{ $head }}">{{ __('Measured, relay / apps') }}</th><th scope="col" style="{{ $head }}">{{ __('Calls') }}</th><th scope="col" style="{{ $head }}">{{ __('Cost') }}</th></tr></thead>
                <tbody>
                @foreach ($stats['routes'] as $row)
                    <tr><td style="{{ $cell }}">{{ $routeName($row['route']) }}</td>
                        <td style="{{ $num }}">{{ $pair($row['first_word']) }}</td><td style="{{ $num }}">{{ $pair($row['on_screen']) }}</td>
                        <td style="{{ $num }}">{{ number_format($row['first_word']['n']).' / '.number_format($row['on_screen']['n']) }}</td><td style="{{ $num }}">{{ number_format($row['calls']) }}</td>
                        <td style="{{ $num }}">{{ $usd($row['cost_usd']) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            @if ($stats['timed_cut'] !== null)
                <p style="margin:.75rem 0 0;font-size:.8125rem;color:var(--text-muted)" data-assist-timed-cut>{{ __('Timed from the newest :count calls only: :day may be incomplete and earlier days are left out.', ['count' => number_format(\App\Services\Assist\AssistStats::MAX_TIMED_ROWS), 'day' => \Illuminate\Support\Carbon::parse($stats['timed_cut'])->format('j M')]) }}</p>
            @endif
        @endif
    </x-filament::section>

    @if ($stats['daily'] !== [])
        <x-filament::section :heading="__('First word by day')" :description="__('p50 / p90 in ms: from the relay per route, and on screen in the apps for every route together.')" collapsible data-assist-daily>
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('First word by day') }}"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">{{ __('Day') }}</th>
                    @foreach ($dailyRoutes as $r)<th scope="col" style="{{ $head }}">{{ $routeName($r) }}</th>@endforeach
                    <th scope="col" style="{{ $head }}">{{ __('On screen, apps') }}</th></tr></thead>
                <tbody>
                @foreach (array_reverse($stats['daily'], true) as $day => $byRoute)
                    <tr><td style="{{ $cell }}white-space:nowrap">{{ \Illuminate\Support\Carbon::parse($day)->format('j M') }}</td>
                        @foreach ($dailyRoutes as $r)<td style="{{ $num }}white-space:nowrap">{{ isset($byRoute[$r]) ? $bare($byRoute[$r]) : '—' }}</td>@endforeach
                        <td style="{{ $num }}white-space:nowrap">{{ isset($stats['daily_on_screen'][$day]) ? $bare($stats['daily_on_screen'][$day]) : '—' }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </x-filament::section>
    @endif

    <x-filament::section :heading="__('Cost by route and plan')" :description="__('What each route cost on each plan, and what each budget paid.')" data-assist-route-plans>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:1rem;margin-bottom:1rem">
            @foreach (\App\Services\Assist\AssistStats::BUDGETS as $key => $label)
                <div><div style="font-size:.8125rem;color:var(--text-muted)">{{ __($label) }}</div>
                    <div style="font-size:1.25rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $usd($stats['budgets'][$key]) }}</div></div>
            @endforeach
        </div>
        @if ($stats['route_plans'] !== [])
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('Cost by route and plan') }}"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">{{ __('Route') }}</th>
                    @foreach ($planKeys as $plan)<th scope="col" style="{{ $head }}">{{ match ($plan) { 'unknown' => __('No plan recorded'), \App\Services\Assist\AssistStats::SUPER_ADMIN => __('Super admin'), default => $planNames[$plan] ?? $plan } }}</th>@endforeach</tr></thead>
                <tbody>
                @foreach ($stats['route_plans'] as $r => $byPlan)
                    <tr><td style="{{ $cell }}">{{ $routeName($r) }}</td>
                        @foreach ($planKeys as $plan)<td style="{{ $num }}">{{ isset($byPlan[$plan]) ? $usd($byPlan[$plan]) : '—' }}</td>@endforeach</tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-filament::section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr));gap:1rem">
        <x-filament::section :heading="__('Counted this period')" :description="__('A Go deeper or a Get ready on Best counts 2.5.')" data-assist-counts>
            <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem"></th>
                    <th scope="col" style="{{ $head }}">{{ __('All') }}</th><th scope="col" style="{{ $head }}">{{ __('On a free trial') }}</th></tr></thead>
                <tbody>
                @foreach (['go_deeper' => __('Go deeper'), 'screen_looks' => __('Screen looks'), 'get_ready' => __('Get ready')] as $key => $label)
                    <tr><td style="{{ $cell }}">{{ $label }}</td><td style="{{ $num }}">{{ $units($stats['counts'][$key]['all']) }}</td>
                        <td style="{{ $num }}">{{ $units($stats['counts'][$key]['trial']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </x-filament::section>

        <x-filament::section :heading="__('Get ready')" data-assist-prep>
            <dl style="display:grid;grid-template-columns:1fr auto;gap:.35rem 1rem;margin:0;font-size:.875rem">
                <dt>{{ __('Builds') }}</dt><dd style="margin:0;text-align:right;font-variant-numeric:tabular-nums">{{ number_format($stats['prep']['builds']) }}</dd>
                <dt>{{ __('Model calls that failed') }}</dt><dd style="margin:0;text-align:right;font-variant-numeric:tabular-nums">{{ number_format($stats['prep']['failed_calls']) }}</dd>
                <dt>{{ __('Wait on the prep queue, p50 / p90') }}</dt><dd style="margin:0;text-align:right;font-variant-numeric:tabular-nums">{{ $pair($stats['prep']['queue']) }}</dd>
            </dl>
            @if ($stats['prep']['failures'] !== [])
                <h3 style="font-weight:600;margin:1rem 0 .35rem;font-size:.875rem">{{ __('Preps that failed, by reason') }}</h3>
                <ul style="margin:0;padding-inline-start:1.25rem;list-style:disc;font-size:.875rem">
                    @foreach ($stats['prep']['failures'] as $code => $count)<li><code>{{ $code }}</code>: {{ number_format($count) }}</li>@endforeach
                </ul>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('Refusals and errors')" data-assist-refusals>
            <p style="margin:0 0 .5rem;font-size:.875rem">{{ $stats['upgrades']['percent'] === null ? __('No automatic upgrades.') : __(':percent of automatic upgrades thrown away (:discarded of :all)', ['percent' => $pct($stats['upgrades']['percent']), 'discarded' => number_format($stats['upgrades']['discarded']), 'all' => number_format($stats['upgrades']['all'])]) }}</p>
            @foreach ([[__('Refusals'), $stats['refusals']], [__('Errors'), $stats['errors']]] as [$label, $list])
                <h3 style="font-weight:600;margin:.75rem 0 .35rem;font-size:.875rem">{{ $label }}</h3>
                @if ($list === [])
                    <p style="margin:0;color:var(--text-muted);font-size:.875rem">{{ __('None') }}</p>
                @else
                    <ul style="margin:0;padding-inline-start:1.25rem;list-style:disc;font-size:.875rem">
                        @foreach ($list as $code => $count)<li><code>{{ $code }}</code>: {{ number_format($count) }}</li>@endforeach
                    </ul>
                @endif
            @endforeach
        </x-filament::section>
    </div>

    <x-filament::section heading="By plan" description="The sold plan the session started on, with the Call Assistant tier it gives." data-assist-plans>
        @if ($stats['plans'] === [])
            <p style="margin:0;color:var(--text-muted)">No Call Assistant in this period.</p>
        @else
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="By plan"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">Plan</th><th scope="col" style="padding:.5rem .75rem">Tier</th>
                    <th scope="col" style="{{ $head }}">Sessions</th><th scope="col" style="{{ $head }}">Hours</th><th scope="col" style="{{ $head }}">Calls</th>
                    <th scope="col" style="{{ $head }}">Cost</th><th scope="col" style="{{ $head }}">Per hour</th><th scope="col" style="{{ $head }}">Cache hits</th></tr></thead>
                <tbody>
                @foreach ($stats['plans'] as $row)
                    <tr><td style="{{ $cell }}">{{ $row['name'] }}</td><td style="{{ $cell }}">{{ $row['tier'] !== null ? ucfirst($row['tier']) : '—' }}</td>
                        <td style="{{ $num }}">{{ number_format($row['sessions']) }}</td><td style="{{ $num }}">{{ number_format($row['hours'], 1) }}</td>
                        <td style="{{ $num }}">{{ number_format($row['calls']) }}</td><td style="{{ $num }}">{{ $usd($row['cost_usd']) }}</td>
                        <td style="{{ $num }}">{{ $usd($row['cost_per_hour_usd']) }}</td><td style="{{ $num }}">{{ $pct($row['cache_hit_percent']) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-filament::section>

    <x-filament::section heading="By model" data-assist-models>
        @if ($stats['models'] === [])
            <p style="margin:0;color:var(--text-muted)">No model calls in this period.</p>
        @else
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="By model"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">Model</th>
                    <th scope="col" style="{{ $head }}">Calls</th><th scope="col" style="{{ $head }}">Input</th><th scope="col" style="{{ $head }}">Cached</th>
                    <th scope="col" style="{{ $head }}">Written</th><th scope="col" style="{{ $head }}">Output</th><th scope="col" style="{{ $head }}">Cache hits</th><th scope="col" style="{{ $head }}">Cost</th></tr></thead>
                <tbody>
                @foreach ($stats['models'] as $row)
                    <tr><td style="{{ $cell }}">{{ $row['model'] }} <span style="color:var(--text-muted)">{{ $row['provider'] }}</span></td>
                        <td style="{{ $num }}">{{ number_format($row['calls']) }}</td><td style="{{ $num }}">{{ $tokens($row['input_tokens']) }}</td>
                        <td style="{{ $num }}">{{ $tokens($row['cached_tokens']) }}</td><td style="{{ $num }}">{{ $tokens($row['written_tokens']) }}</td>
                        <td style="{{ $num }}">{{ $tokens($row['output_tokens']) }}</td><td style="{{ $num }}">{{ $pct($row['cache_hit_percent']) }}</td>
                        <td style="{{ $num }}">{{ $usd($row['cost_usd']) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Cost per hour by mode" description="A session's model calls count with its mode; Practice apart." data-assist-modes>
        @if ($stats['modes'] === [])
            <p style="margin:0;color:var(--text-muted)">No sessions in this period.</p>
        @else
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="Cost per hour by mode"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">Mode</th><th scope="col" style="{{ $head }}">Sessions</th>
                    <th scope="col" style="{{ $head }}">Hours</th><th scope="col" style="{{ $head }}">Cost</th><th scope="col" style="{{ $head }}">Per hour</th></tr></thead>
                <tbody>
                @foreach ($stats['modes'] as $row)
                    <tr><td style="{{ $cell }}">{{ $modeNames[$row['mode']] ?? $row['mode'] }}</td><td style="{{ $num }}">{{ number_format($row['sessions']) }}</td>
                        <td style="{{ $num }}">{{ number_format($row['hours'], 1) }}</td><td style="{{ $num }}">{{ $usd($row['cost_usd']) }}</td>
                        <td style="{{ $num }}">{{ $usd($row['cost_per_hour_usd']) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Latency" :description="'p50 and p95 of '.number_format($stats['latency']['rows']).' suggestions (the newest '.number_format(\App\Services\Assist\AssistStats::MAX_TIMED_ROWS).' at most). Targets: first word p50 ≤ 1.5 s Fast, relay overhead p95 ≤ 30 ms.'" data-assist-latency>
        <div style="overflow-x:auto" tabindex="0" role="region" aria-label="Latency"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
            <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">Stage</th><th scope="col" style="{{ $head }}">p50</th>
                <th scope="col" style="{{ $head }}">p95</th><th scope="col" style="{{ $head }}">Measured</th></tr></thead>
            <tbody>
            @foreach ($stages as $key => $label)
                @php($p = $stats['latency']['all'][$key])
                <tr><td style="{{ $cell }}">{{ $label }}</td><td style="{{ $num }}">{{ $ms($p['p50']) }}</td><td style="{{ $num }}">{{ $ms($p['p95']) }}</td><td style="{{ $num }}">{{ number_format($p['n']) }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @if ($stats['latency']['models'] !== [])
            <h3 style="font-weight:600;margin:1.25rem 0 .5rem">Per model: end of turn → first token</h3>
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="Per model: end of turn → first token"><table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left"><th scope="col" style="padding:.5rem .75rem">Model</th><th scope="col" style="{{ $head }}">p50</th>
                    <th scope="col" style="{{ $head }}">p95</th><th scope="col" style="{{ $head }}">Relay overhead p95</th><th scope="col" style="{{ $head }}">Measured</th></tr></thead>
                <tbody>
                @foreach ($stats['latency']['models'] as $model => $byStage)
                    @php($p = $byStage['end_of_turn_to_first_token_ms'])
                    <tr><td style="{{ $cell }}">{{ $model }}</td><td style="{{ $num }}">{{ $ms($p['p50']) }}</td><td style="{{ $num }}">{{ $ms($p['p95']) }}</td>
                        <td style="{{ $num }}">{{ $ms($byStage['relay_overhead_ms']['p95']) }}</td><td style="{{ $num }}">{{ number_format($p['n']) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-filament::section>

    @if ($stats['outcomes'] !== [])
        <x-filament::section heading="How suggestions ended" data-assist-outcomes>
            <ul style="margin:0;padding-left:1.25rem;list-style:disc">
                @foreach ($stats['outcomes'] as $outcome => $count)
                    <li>{{ ucfirst(str_replace('_', ' ', $outcome)) }}: {{ number_format($count) }}</li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</div>
