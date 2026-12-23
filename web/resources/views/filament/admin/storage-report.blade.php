{{-- Admin panel → Storage (STO-B): people above each level and the server disk; sizes only. --}}
@php
    $kpi = 'display:flex;flex-direction:column;gap:.25rem;padding:1rem;border:1px solid var(--border);border-radius:.75rem';
    $fmt = fn (?int $b): string => $b === null ? '—' : \App\Support\Formats::size($b);
    $hot = $disk['percent'] !== null && $disk['percent'] >= $alertAt;
@endphp
<div style="display:flex;flex-direction:column;gap:1rem" data-storage-report>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:.75rem">
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Above {{ $percents['notice'] }}%</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums" data-count="notice">{{ number_format(array_sum($counts)) }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Above {{ $percents['warning'] }}%</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums" data-count="warning">{{ number_format($counts['warning'] + $counts['urgent'] + $counts['full']) }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">Full</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums;{{ $counts['full'] > 0 ? 'color:var(--el-role-danger-default,#dc2626)' : '' }}" data-count="full">{{ number_format($counts['full']) }}</span></div>
        <div style="{{ $kpi }}"><span style="font-size:.8125rem;color:var(--text-muted)">All accounts hold</span><span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $fmt($disk['accounts_bytes']) }}</span></div>
        <div style="{{ $kpi }}{{ $hot ? ';border-color:var(--el-role-danger-default,#dc2626)' : '' }}" data-disk>
            <span style="font-size:.8125rem;color:var(--text-muted)">Server disk</span>
            @if ($disk['percent'] === null)
                <span style="font-size:1rem;font-weight:600">Not measured</span>
                <span style="font-size:.75rem;color:var(--text-muted)">The recordings are in a bucket the server cannot measure.</span>
            @else
                <span style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums;{{ $hot ? 'color:var(--el-role-danger-default,#dc2626)' : '' }}">{{ rtrim(rtrim(number_format($disk['percent'], 1), '0'), '.') }}% used</span>
                <span style="font-size:.75rem;color:var(--text-muted)">{{ $fmt($disk['disk_used']) }} of {{ $fmt($disk['disk_total']) }} · alert at {{ $alertAt }}%</span>
            @endif
        </div>
    </div>
    @if ($hot)
        {{-- The theme's danger banner: its soft red and icon follow light and dark (BW-54). --}}
        <div class="el-banner el-banner-danger" role="alert">@svg('heroicon-o-exclamation-circle', ['aria-hidden' => 'true'])<span class="el-banner-body">
            The server disk is {{ rtrim(rtrim(number_format($disk['percent'], 1), '0'), '.') }}% full. Add disk space or lower the plans' storage before it fills: once it is full, nobody's recordings can be saved. The super admins are emailed once a day while it lasts.
        </span></div>
    @endif
</div>
