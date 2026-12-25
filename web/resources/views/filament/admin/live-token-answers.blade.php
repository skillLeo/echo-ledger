{{-- Admin › Settings › Monthly limit (since 2.0.0-ca): live sessions apps asked for, given and refused by reason, and by
     app and version (App\Services\Usage\LiveTokenAnswers). Counts only. Through __(): reads in Urdu in an Urdu request. --}}
@php
    $reasons = [
        \App\Services\Usage\LiveTokenAnswers::REPORTS_ALL => __('Update needed'),
        \App\Services\Usage\LiveTokenAnswers::HOURLY => __('Hourly limit'),
        \App\Services\Usage\LiveTokenAnswers::OPEN => __('Too many open'),
        \App\Services\Usage\LiveTokenAnswers::MONTHLY => __('Monthly limit'),
        \App\Services\Usage\LiveTokenAnswers::PLAN => __('Not in the plan'),
        \App\Services\Usage\LiveTokenAnswers::BUSY => __('Busy (app retries)'),
        \App\Services\Usage\LiveTokenAnswers::OTHER => __('Other'),
    ];
    $given = \App\Services\Usage\LiveTokenAnswers::GRANTED;
    $names = ['android' => 'Android', 'ios' => 'iPhone', 'macos' => 'Mac', 'windows' => 'Windows', 'linux' => 'Linux'];
    $line = 'border-bottom:1px solid color-mix(in srgb, currentColor 10%, transparent)';
    $cell = 'padding:.375rem .5rem;text-align:end;font-variant-numeric:tabular-nums;white-space:nowrap';
    $head = 'padding:.375rem .5rem;font-size:.8125rem;font-weight:500;color:var(--text-muted);white-space:nowrap';
    $danger = 'color:var(--el-role-danger-default,#dc2626)';
    $n = fn (int $count): string => number_format($count);
@endphp
<div style="display:flex;flex-direction:column;gap:1rem" data-live-token-answers>
    @if ($alert['raised'])
        {{-- The rule of thumb in docs/runbooks/RELEASE_DAY_COSTS.md, shown where the switch is. --}}
        <div class="el-banner el-banner-danger" role="alert" data-live-token-alert>@svg('heroicon-o-exclamation-circle', ['aria-hidden' => 'true'])<span class="el-banner-body">
            {{ __(':count paying accounts were asked to update in the last :minutes minutes (more than :over). If the apps that report every live session are not out for everyone yet, turn off "Only apps that report every live session".', ['count' => $n($alert['paid_accounts']), 'minutes' => $alert['minutes'], 'over' => $alert['over']]) }}
        </span></div>
    @endif

    <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('Live sessions given and refused') }}">
        <table style="width:100%;border-collapse:collapse;font-size:.875rem" data-live-token-windows>
            <thead>
                <tr style="{{ $line }}">
                    <th style="{{ $head }};text-align:start"></th>
                    <th style="{{ $head }};text-align:end">{{ __('Last hour') }}</th>
                    <th style="{{ $head }};text-align:end">{{ __('Last 24 hours') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr style="{{ $line }}">
                    <td style="padding:.375rem .5rem;font-weight:600">{{ __('Given') }}</td>
                    <td style="{{ $cell }}" data-count="hour-{{ $given }}">{{ $n($hour['answers'][$given]) }}</td>
                    <td style="{{ $cell }}" data-count="day-{{ $given }}">{{ $n($day['answers'][$given]) }}</td>
                </tr>
                <tr style="{{ $line }}">
                    <td style="padding:.375rem .5rem;font-weight:600">{{ __('Refused') }}</td>
                    <td style="{{ $cell }};font-weight:600" data-count="hour-refused">{{ $n($hour['refused']) }}</td>
                    <td style="{{ $cell }};font-weight:600" data-count="day-refused">{{ $n($day['refused']) }}</td>
                </tr>
                @foreach ($reasons as $reason => $label)
                    <tr style="{{ $line }}">
                        <td style="padding:.375rem .5rem .375rem 1.5rem;color:var(--text-muted)">{{ $label }}</td>
                        <td style="{{ $cell }}" data-count="hour-{{ $reason }}">{{ $n($hour['answers'][$reason]) }}</td>
                        <td style="{{ $cell }}" data-count="day-{{ $reason }}">{{ $n($day['answers'][$reason]) }}</td>
                    </tr>
                @endforeach
                <tr style="{{ $line }}">
                    <td style="padding:.375rem .5rem">{{ __('Accounts refused') }}</td>
                    <td style="{{ $cell }}" data-count="hour-accounts">{{ $n($hour['accounts']) }}</td>
                    <td style="{{ $cell }}" data-count="day-accounts">{{ $n($day['accounts']) }}</td>
                </tr>
                <tr>
                    <td style="padding:.375rem .5rem">{{ __('Paying accounts refused') }}</td>
                    <td style="{{ $cell }}{{ $hour['paid_accounts'] > 0 ? ';'.$danger : '' }}" data-count="hour-paid-accounts">{{ $n($hour['paid_accounts']) }}</td>
                    <td style="{{ $cell }}{{ $day['paid_accounts'] > 0 ? ';'.$danger : '' }}" data-count="day-paid-accounts">{{ $n($day['paid_accounts']) }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div style="display:flex;flex-direction:column;gap:.5rem">
        <span style="font-size:.875rem;font-weight:600">{{ __('By app and version, last 24 hours') }}</span>
        @if ($apps === [])
            <p style="font-size:.875rem;color:var(--text-muted)">{{ __('No app asked for a live session in the last 24 hours.') }}</p>
        @else
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('By app and version, last 24 hours') }}">
                <table style="width:100%;border-collapse:collapse;font-size:.875rem" data-live-token-apps>
                    <thead>
                        <tr style="{{ $line }}">
                            <th style="{{ $head }};text-align:start">{{ __('App') }}</th>
                            <th style="{{ $head }};text-align:start">{{ __('Version') }}</th>
                            <th style="{{ $head }};text-align:end">{{ __('Given') }}</th>
                            @foreach ($reasons as $label)
                                <th style="{{ $head }};text-align:end">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($apps as $row)
                            <tr style="{{ $loop->last ? '' : $line }}" data-app="{{ $row['platform'] }}-{{ $row['version'] }}">
                                <td style="padding:.375rem .5rem;white-space:nowrap">{{ $names[$row['platform']] ?? __('Unknown') }}</td>
                                <td style="padding:.375rem .5rem;white-space:nowrap;font-variant-numeric:tabular-nums">{{ $row['version'] !== '' ? $row['version'] : '—' }}</td>
                                <td style="{{ $cell }}">{{ $n($row['answers'][$given]) }}</td>
                                @foreach ($reasons as $reason => $label)
                                    <td style="{{ $cell }}{{ $reason === \App\Services\Usage\LiveTokenAnswers::REPORTS_ALL && $row['answers'][$reason] > 0 ? ';'.$danger : '' }}" data-count="{{ $reason }}">{{ $n($row['answers'][$reason]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
