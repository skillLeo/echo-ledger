{{-- Admin panel → a customer (since v1.6, P2.2): metadata and usage only; recordings only while Support access is on. --}}
@php
    $cell = 'padding:.5rem .75rem;border-top:1px solid var(--border);';
    $head = 'padding:.5rem .75rem;text-align:left;color:var(--text-muted);font-weight:500';
    $kpi = 'display:flex;flex-direction:column;gap:.25rem;padding:1rem;border:1px solid var(--border);border-radius:.75rem';
    $percent = $stats['plan_percent'];
@endphp
<div style="display:flex;flex-direction:column;gap:1.5rem">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:.75rem" data-customer-kpis>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Minutes this month</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ number_format($stats['minutes'], 1) }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Cost this month</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">${{ number_format($stats['cost_usd'], 2) }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Of the plan's minutes</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $percent === null ? 'No limit' : rtrim(rtrim(number_format($percent, 1), '0'), '.').'%' }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Storage</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ \App\Support\Formats::size($stats['storage_bytes']) }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Devices signed in</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $stats['devices'] }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Recordings</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ number_format($stats['recordings']) }}</span></div>
    </div>

    @if ($stats['providers'] !== [])
        <x-filament::section heading="Cost by provider this month" compact>
            <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr><th style="{{ $head }}">Provider</th><th style="{{ $head }};text-align:right">Minutes</th><th style="{{ $head }};text-align:right">Cost</th></tr></thead>
                <tbody>
                    @foreach ($stats['providers'] as $provider)
                        <tr><td style="{{ $cell }}">{{ $provider['label'] }}</td><td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">{{ number_format($provider['minutes'], 1) }}</td><td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">${{ number_format($provider['cost_usd'], 2) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    <x-filament::section heading="Plan" compact>
        <p style="font-size:.875rem">
            {!! \App\Filament\Support\PlanLock::badgeFor($plan, locked: false)->toHtml() !!} {{ $plan->name }}
            @if ($planUntil) · until {{ $planUntil->format('M j, Y') }}, then the default plan @endif
        </p>
        <p style="font-size:.875rem;color:var(--text-muted);margin-top:.5rem">Their own features and limits: {{ $overrides }}</p>
    </x-filament::section>

    {{-- Since STO-B: the person's storage, sizes and counts only. --}}
    @php
        $fmt = fn (int $b): string => \App\Support\Formats::size($b);
        $at = app(\App\Services\Storage\StorageAlertSettings::class)->percents();
        $levelNames = ['notice' => 'Notice ('.$at['notice'].'%)', 'warning' => 'Warning ('.$at['warning'].'%)', 'urgent' => 'Urgent ('.$at['urgent'].'%)', 'full' => 'Full'];
        // As the customer's own meter (Settings › Storage): the accent, then warning, then danger, by the theme's tokens.
        $barColor = match ($storage['level']) { 'full', 'urgent' => 'var(--danger)', 'warning' => 'var(--warning)', default => 'var(--accent)' };
    @endphp
    <x-filament::section heading="Storage" compact data-customer-storage>
        <p style="font-size:1rem;font-weight:600;font-variant-numeric:tabular-nums">
            {{ $fmt($storage['used']) }} of {{ $storage['total'] === null ? 'Unlimited' : $fmt($storage['total']) }}
            @if ($storage['percent'] !== null) · {{ rtrim(rtrim(number_format($storage['percent'], 1), '0'), '.') }}% @endif
            · {{ $storage['level'] === null ? 'No alert' : $levelNames[$storage['level']] }}
        </p>
        @if ($storage['percent'] !== null)
            <div style="height:.5rem;border-radius:999px;background:var(--surface-3);margin:.5rem 0;overflow:hidden" role="img" aria-label="{{ $storage['percent'] }}% used">
                <div style="height:100%;width:{{ min(100, $storage['percent']) }}%;background:{{ $barColor }}"></div>
            </div>
        @endif
        <table style="width:100%;font-size:.875rem;border-collapse:collapse;margin-top:.5rem">
            <tbody>
                <tr><td style="{{ $cell }}">Audio</td><td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">{{ $fmt($storage['parts']['audio']) }}</td></tr>
                <tr><td style="{{ $cell }}">Screen moments</td><td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">{{ $fmt($storage['parts']['screens']) }}</td></tr>
                <tr><td style="{{ $cell }}">Files</td><td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">{{ $fmt($storage['parts']['files']) }}</td></tr>
                <tr><td style="{{ $cell }}">Trash</td><td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">{{ $fmt($storage['parts']['trash']) }}</td></tr>
                <tr><td style="{{ $cell }}">Recordings</td><td style="{{ $cell }}text-align:right;font-variant-numeric:tabular-nums">{{ number_format($storage['recordings']) }}</td></tr>
            </tbody>
        </table>
        <p style="font-size:.875rem;color:var(--text-muted);margin-top:.5rem">
            Plan {{ $storage['plan'] === null ? 'Unlimited' : $fmt($storage['plan']) }}{{ $storage['own'] ? ' (their own limit)' : '' }}
            · bonus {{ $fmt($storage['bonus']) }} · add-ons {{ $fmt($storage['addons']) }}
        </p>
        @if ($storage['bonuses']->isNotEmpty())
            <table style="width:100%;font-size:.875rem;border-collapse:collapse;margin-top:.5rem" data-storage-bonuses>
                <thead><tr><th style="{{ $head }}">Bonus</th><th style="{{ $head }}">Until</th><th style="{{ $head }}">Reason</th><th style="{{ $head }}">By</th></tr></thead>
                <tbody>
                    @foreach ($storage['bonuses'] as $bonus)
                        <tr>
                            <td style="{{ $cell }}">{{ $fmt($bonus->bytes) }}</td>
                            <td style="{{ $cell }}">{{ $bonus->expires_at?->format('M j, Y') ?? 'No end' }}{{ $bonus->expires_at?->isPast() ? ' (ended)' : '' }}</td>
                            <td style="{{ $cell }}" dir="auto">{{ $bonus->reason }}</td>
                            <td style="{{ $cell }}color:var(--text-muted)">{{ $bonus->grantedBy?->name ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        {{-- Since STO-D: the storage add-ons they bought. --}}
        @if ($storage['addonList']->isNotEmpty())
            <table style="width:100%;font-size:.875rem;border-collapse:collapse;margin-top:.5rem" data-storage-addons>
                <thead><tr><th style="{{ $head }}">Add-on</th><th style="{{ $head }}">From</th><th style="{{ $head }}">Until</th><th style="{{ $head }}">State</th></tr></thead>
                <tbody>
                    @foreach ($storage['addonList'] as $addon)
                        <tr>
                            <td style="{{ $cell }}">+{{ $fmt($addon->bytes) }}{{ $addon->pack ? ' · '.$addon->pack->name : '' }}</td>
                            <td style="{{ $cell }}">{{ $addon->starts_at->format('M j, Y') }}</td>
                            <td style="{{ $cell }}">{{ $addon->ends_at?->format('M j, Y') ?? 'No end' }}</td>
                            <td style="{{ $cell }}">{{ $addon->isRunning() ? 'Running' : match ($addon->ended_reason) { 'refunded' => 'Refunded', 'ended' => 'Ended by staff', default => 'Ended' } }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="Devices" compact>
        @if ($devices->isEmpty())
            <p style="font-size:.875rem;color:var(--text-muted)">No devices.</p>
        @else
            <div style="overflow-x:auto" tabindex="0" role="region" aria-label="Devices">
                <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                    <thead><tr><th style="{{ $head }}">Device</th><th style="{{ $head }}">Status</th><th style="{{ $head }}">App</th><th style="{{ $head }}">Last seen</th><th style="{{ $head }}"></th></tr></thead>
                    <tbody>
                        @foreach ($devices as $device)
                            <tr>
                                <td style="{{ $cell }}">{{ $device->readableName() }}</td>
                                <td style="{{ $cell }}">{{ \App\Models\Device::STATUS_LABELS[$device->status()] }}</td>
                                <td style="{{ $cell }}">{{ $device->app_version ?? '—' }}</td>
                                <td style="{{ $cell }}">{{ $device->last_seen_at?->diffForHumans() ?? 'never' }}</td>
                                <td style="{{ $cell }}text-align:right">
                                    @if ($canSupport && $device->signed_out_at === null)
                                        <x-filament::button size="xs" color="danger" outlined wire:click="mountAction('revokeDevice', { device: '{{ $device->id }}' })">Revoke</x-filament::button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Workspaces" compact>
        <table style="width:100%;font-size:.875rem;border-collapse:collapse">
            <thead><tr><th style="{{ $head }}">Workspace</th><th style="{{ $head }}">Role</th><th style="{{ $head }}">Plan</th><th style="{{ $head }};text-align:right">People</th></tr></thead>
            <tbody>
                @forelse ($workspaces as $workspace)
                    <tr><td style="{{ $cell }}">{{ $workspace['name'] }}</td><td style="{{ $cell }}">{{ $workspace['role'] }}</td><td style="{{ $cell }}">{{ $workspace['plan'] }}</td><td style="{{ $cell }}text-align:right">{{ $workspace['members'] }}</td></tr>
                @empty
                    <tr><td style="{{ $cell }}" colspan="4">None.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Recordings" compact data-customer-recordings>
        @if (! $support)
            <p style="font-size:.875rem;color:var(--text-muted)">Recordings and transcripts are private. The person can let support see them for a while from their profile (Support access); each look is then in the activity log.</p>
        @else
            <p style="font-size:.875rem;margin-bottom:.5rem">Support access is on until {{ $supportUntil?->format('M j, Y H:i') }}. Every recording you open is in the activity log.</p>
            @if ($recordings->isEmpty())
                <p style="font-size:.875rem;color:var(--text-muted)">No recordings.</p>
            @else
                <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                    <tbody>
                        @foreach ($recordings as $recording)
                            <tr>
                                <td style="{{ $cell }}" dir="auto">{{ $recording->outsideTitle() }}</td>
                                <td style="{{ $cell }}">{{ $recording->started_at?->format('M j, Y H:i') }}</td>
                                <td style="{{ $cell }}text-align:right"><x-filament::button size="xs" color="gray" wire:click="mountAction('openRecording', { session: '{{ $recording->id }}' })">Open</x-filament::button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif
    </x-filament::section>

    <x-filament::section heading="Notes" description="For staff only." compact>
        @forelse ($notes as $note)
            <div style="{{ $loop->first ? '' : 'border-top:1px solid var(--border);' }}padding:.5rem 0">
                <p style="font-size:.8125rem;color:var(--text-muted)">{{ $note->author?->name ?? 'Someone' }} · {{ $note->created_at->format('M j, Y H:i') }}</p>
                <p style="font-size:.875rem;white-space:pre-wrap" dir="auto">{{ $note->body }}</p>
            </div>
        @empty
            <p style="font-size:.875rem;color:var(--text-muted)">No notes yet.</p>
        @endforelse
    </x-filament::section>

    <x-filament::section heading="Activity log" description="What happened on this account, newest first." compact>
        <table style="width:100%;font-size:.875rem;border-collapse:collapse">
            <tbody>
                @forelse ($audit as $event)
                    <tr><td style="{{ $cell }}white-space:nowrap">{{ \App\Filament\Support\ConsoleDates::day($event->created_at, 'en').$event->created_at->format(', H:i') }}</td><td style="{{ $cell }}">{{ \App\Services\AuditLog::forStaff($event) }}</td><td style="{{ $cell }}color:var(--text-muted)">{{ $event->actor }}</td></tr>
                @empty
                    <tr><td style="{{ $cell }}">Nothing yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-filament::section>
</div>
