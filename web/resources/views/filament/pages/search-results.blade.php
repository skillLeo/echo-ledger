@php
    $mark = function (string $snippet, array $ranges): string {
        $out = ''; $pos = 0;
        foreach ($ranges as [$start, $length]) {
            if ($start < $pos) { continue; }
            $out .= e(mb_substr($snippet, $pos, $start - $pos)).'<mark>'.e(mb_substr($snippet, $start, $length)).'</mark>';
            $pos = $start + $length;
        }

        return $out.e(mb_substr($snippet, $pos));
    };
@endphp
<div class="el-search">
    <style>
        .el-search { display: grid; gap: .75rem; font-size: .875rem; }
        .el-search .el-card { border: 1px solid var(--border); border-radius: var(--radius-md); padding: 12px 16px; background: var(--surface); }
        .el-search .el-title { font-weight: 600; font-size: 1rem; text-decoration: none; color: inherit; overflow-wrap: anywhere; }
        .el-search .el-title:hover { text-decoration: underline; }
        .el-search .el-hits { display: grid; gap: .35rem; margin-top: .5rem; }
        .el-search .el-hit { display: grid; grid-template-columns: 4rem minmax(0, 1fr); gap: .5rem; text-decoration: none; color: inherit; padding: 4px 8px; border-radius: var(--radius-sm); }
        .el-search .el-hit:hover { background: var(--accent-soft); }
        .el-search .el-hit .el-t { font-variant-numeric: tabular-nums; }
        .el-search .el-snip { overflow-wrap: anywhere; unicode-bidi: plaintext; }
        .el-search .el-snip strong { font-weight: 600; }
        .el-search mark { background: rgba(250,204,21,.45); color: inherit; border-radius: 3px; padding: 0 .1rem; }
        .el-search .el-pager { display: flex; gap: .5rem; justify-content: flex-end; }
        .el-search button { font: inherit; padding: 4px 12px; border-radius: var(--radius-sm); border: 1px solid var(--border-strong); background: transparent; color: inherit; cursor: pointer; }
    </style>
    @if (mb_strlen($query) < 2)
        <p class="el-muted">{{ __('Type at least two characters. Every word must match; filters narrow the results.') }}</p>
    @elseif ($items->isEmpty())
        <p class="el-muted">{{ __('Nothing found for “:query”. Try fewer words or other filters.', ['query' => $query]) }}</p>
    @else
        @foreach ($items as $session)
            @php($found = $hits[$session->id] ?? ['hits' => [], 'count' => 0])
            <div class="el-card">
                <a class="el-title" href="{{ $urlFor($session) }}" dir="auto">{{ $session->displayTitle() }}</a>
                <div class="el-muted">
                    {{ \App\Filament\Support\ConsoleDates::dateTime($session->started_at->copy()->setTimezone($tz), \App\Filament\Support\Shell::timeFormat()) }} · {{ __($session->source_app->getLabel()) }}
                    @if ($session->client) · {{ $session->client->name }} @endif
                    @if ($found['count'] > count($found['hits'])) · {{ trans_choice(':count match|:count matches', $found['count'], ['count' => $found['count']]) }} @endif
                </div>
                @if ($found['hits'] !== [])
                    <div class="el-hits">
                        @foreach ($found['hits'] as $hit)
                            <a class="el-hit" href="{{ $urlFor($session, $hit['start_ms']) }}" aria-label="{{ __('Play :title from :clock', ['title' => $session->displayTitle(), 'clock' => \App\Services\TranscriptExporter::clock($hit['start_ms'])]) }}">
                                <span class="el-t el-muted">{{ \App\Services\TranscriptExporter::clock($hit['start_ms']) }}</span>
                                <span class="el-snip" dir="auto"><strong>{{ ($hit['kind'] ?? null) === 'screen' ? __('Screen :n', ['n' => abs((int) $hit['segment_index'])]) : $hit['speaker'] }}:</strong> {!! $mark($hit['snippet'], $hit['highlights']) !!}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>
        @endforeach
        <div class="el-pager">
            @if ($page > 1)<button type="button" wire:click="previousPage">{{ __('library_context.search_newer') }}</button>@endif
            @if ($more)<button type="button" wire:click="nextPage">{{ __('library_context.search_older') }}</button>@endif
        </div>
    @endif
</div>
