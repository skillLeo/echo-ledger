{{--
    A client's workspace: Overview · Recordings · Files · Ask. The page refreshes by itself while something is being
    made (the brief, a file being read, call notes being written), and follows the Library live (filament.v2.live-watch):
    its recordings, files, header and counts change as they change elsewhere.
--}}
<div @class(['el-workspace', 'v2-pp-page' => \App\Filament\Support\ConsoleV2::projectsV2()]) @if ($pending) wire:poll.{{ $poll }}="refreshWorkspace" @endif>
    @include('filament.v2.live-watch')
    {{-- On a phone the bar scrolls sideways: the open tab is brought into sight when the page opens on it (a link or the
         bell to ?tab=…), and a tab cut at the edge comes fully into sight once pressed. Only the bar moves, never the page,
         so the place a link opened the page at (#…) stays where it is. scrollLeft grows to the right in both directions.
         The tabs can change width later (the Urdu font comes after the first drawing): the open tab is brought back into
         sight then, while the bar is where this left it (at); once the person has scrolled it, it stays put (BW-98). --}}
    <nav class="el-tabbar" role="tablist" aria-label="{{ $client->name }}"
        x-data="{ at: 0, open: () => $el.querySelector('[aria-selected=true]'), keep() { if ($el.scrollLeft === this.at) this.show(this.open()); }, show(tab) { if (! tab || $el.scrollWidth <= $el.clientWidth) return; const bar = $el.getBoundingClientRect(), at = tab.getBoundingClientRect(), room = 16; if (at.left < bar.left) $el.scrollLeft -= bar.left - at.left + room; else if (at.right > bar.right) $el.scrollLeft += at.right - bar.right + room; this.at = $el.scrollLeft; } }"
        x-init="$nextTick(() => { show(open()); const sizes = new ResizeObserver(() => keep()); [...$el.children].forEach((tab) => sizes.observe(tab)); })" x-on:click="show($event.target.closest('[role=tab]'))">
        @foreach ($tabs as $key => $label)
            <button type="button" role="tab" id="tab-{{ $key }}" aria-controls="panel-{{ $key }}" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                wire:click="setTab('{{ $key }}')" wire:key="client-tab-{{ $key }}">{{ __($label) }}@if ($key === 'ask' && $aiLocked) {!! $aiBadge?->toHtml() !!}@elseif ($key === 'screens' && $screensLocked) {!! $screensBadge?->toHtml() !!}@endif@if (($tabCounts[$key] ?? 0) > 0)<span class="el-tab-count" aria-label=", {{ $tabCounts[$key] }}">{{ number_format($tabCounts[$key]) }}</span>@endif</button>
        @endforeach
    </nav>

    <div role="tabpanel" id="panel-{{ $tab }}" aria-labelledby="tab-{{ $tab }}" wire:key="client-panel-{{ $tab }}">
        @include('filament.clients.tab-'.($tabView ?? $tab))
    </div>
</div>
