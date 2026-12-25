{{--
    A client's workspace: Overview · Recordings · Files · Ask. The page refreshes by itself while something is being
    made (the brief, a file being read, call notes being written), and follows the Library live (filament.v2.live-watch):
    its recordings, files, header and counts change as they change elsewhere.
--}}
<div @class(['el-workspace', 'v2-pp-page' => \App\Filament\Support\ConsoleV2::projectsV2()]) @if ($pending) wire:poll.{{ $poll }}="refreshWorkspace" @endif>
    @include('filament.v2.live-watch')
    <nav class="el-tabbar" role="tablist" aria-label="{{ $client->name }}">
        @foreach ($tabs as $key => $label)
            <button type="button" role="tab" id="tab-{{ $key }}" aria-controls="panel-{{ $key }}" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                wire:click="setTab('{{ $key }}')" wire:key="client-tab-{{ $key }}">{{ __($label) }}@if ($key === 'ask' && $aiLocked) {!! $aiBadge?->toHtml() !!}@elseif ($key === 'screens' && $screensLocked) {!! $screensBadge?->toHtml() !!}@endif@if (($tabCounts[$key] ?? 0) > 0)<span class="el-tab-count" aria-label=", {{ $tabCounts[$key] }}">{{ number_format($tabCounts[$key]) }}</span>@endif</button>
        @endforeach
    </nav>

    <div role="tabpanel" id="panel-{{ $tab }}" aria-labelledby="tab-{{ $tab }}" wire:key="client-panel-{{ $tab }}">
        @include('filament.clients.tab-'.($tabView ?? $tab))
    </div>
</div>
