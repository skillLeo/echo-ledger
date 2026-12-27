{{-- The project's subfolders, then its recordings (search and sort since v1.5), as Library rows. --}}
<div style="display: flex; flex-direction: column; gap: var(--space-4); max-width: 880px">
    @if (\App\Livewire\Madad\OldCalls::shownFor($client))
        {{-- What reading its earlier calls costs, how far it is, and which voice is the person's (MM-15c). --}}
        @livewire(\App\Livewire\Madad\OldCalls::class, ['clientId' => (string) $client->id], key('old-calls-'.$client->id))
    @endif
    @if ($subfolders->isNotEmpty())
        <section aria-label="{{ __('Subfolders') }}">
            <h3 class="el-card-title" style="margin-bottom: var(--space-2)">{{ __('Subfolders') }}</h3>
            <div class="el-chips" role="list">
                @foreach ($subfolders as $folder)
                    <a role="listitem" class="el-chip" href="{{ \App\Filament\Resources\Clients\ClientResource::getUrl('view', ['record' => $folder]) }}" wire:navigate wire:key="subfolder-{{ $folder->id }}">
                        @svg('heroicon-o-folder', ['aria-hidden' => 'true'])
                        <span>{{ $folder->name }}</span>
                        <span class="el-chip-count">{{ $folder->capture_sessions_count }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <div style="display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center">
        <label class="el-sr" for="project-search">{{ __('Search in this project') }}</label>
        <input id="project-search" type="search" class="el-field-input" style="flex: 1 1 14rem" placeholder="{{ __('Search in :name', ['name' => $client->name]) }}"
            wire:model.live.debounce.400ms="search">
        <label class="el-sr" for="project-sort">{{ __('Sort') }}</label>
        <select id="project-sort" class="el-field-input" style="flex: 0 0 auto" wire:model.live="sort">
            @foreach ($sorts as $value => $label)
                <option value="{{ $value }}">{{ __($label) }}</option>
            @endforeach
        </select>
        @if ($canNest && $subfolders->isNotEmpty())
            {{-- The new Library's (the apps' RecordingsTab): its subfolders' recordings too; each row's line names its folder. --}}
            <label class="el-include-folders" style="display: inline-flex; gap: var(--space-2); align-items: center" data-include-folders>
                <input type="checkbox" class="fi-checkbox-input" wire:model.live="withFolders">
                <span>{{ __('Include its folders') }}</span>
            </label>
        @endif
    </div>

    @if ($recordings->isEmpty())
        <div class="el-empty">
            <span class="el-empty-icon">@svg('heroicon-o-film', ['aria-hidden' => 'true'])</span>
            @if (trim($this->search) !== '')
                <p class="el-empty-title">{{ __('No recordings match “:search”', ['search' => $this->search]) }}</p>
                <p class="el-empty-text">{{ __('Try other words: titles, callers and transcripts are searched.') }}</p>
            @else
                <p class="el-empty-title">{{ __('No recordings yet') }}</p>
                <p class="el-empty-text">{{ __('Recordings filed under :name show here, from the phone, the computer or Upload.', ['name' => $client->name]) }}</p>
            @endif
        </div>
    @else
        {{-- The Library's own rows, live as in the Library (filament.v2.live-watch); a row new since the last drawing is
             highlighted. Sorted by date, under the Library's day headings. --}}
        <div data-project-rows>
            {{-- With projects_v2: under Today, Yesterday, This week and Earlier (ProjectPageV2::period), as the apps. --}}
            @php
                $groups = match (true) {
                    $byPeriod ?? false => $recordings->groupBy(fn ($session): string => \App\Filament\Support\ProjectPageV2::period($session->started_at)),
                    $byDay => $recordings->groupBy(fn ($session): string => \App\Filament\Support\LibraryView::dayKey($session)),
                    default => collect(['all' => $recordings]),
                };
            @endphp
            @foreach ($groups as $day => $rows)
                <section class="el-row-group" wire:key="client-day-{{ $day }}" @if ($byPeriod ?? false) data-period="{{ $day }}" @endif>
                    @if ($byPeriod ?? false)
                        <h3 class="el-row-day">{{ __(\App\Filament\Support\ProjectPageV2::PERIODS[$day]) }}</h3>
                    @elseif ($byDay)
                        <h3 class="el-row-day">{{ \App\Filament\Support\LibraryView::dayTitle($rows->first()) }}</h3>
                    @endif
                    <ul class="el-rows" role="list">
                        @foreach ($rows as $session)
                            <li @class(['el-row-item', 'el-row-new' => in_array((string) $session->id, $fresh, true)]) wire:key="client-recording-{{ $session->id }}"
                                @if (in_array((string) $session->id, $fresh, true)) data-new @endif>
                                <a href="{{ \App\Filament\Resources\CaptureSessions\CaptureSessionResource::getUrl('view', ['record' => $session]) }}" @class(['el-row-btn', 'el-project-row', 'is-v2' => $v2Rows]) wire:navigate>
                                    @include($v2Rows ? 'filament.v2.library-row' : 'filament.library.row', ['getRecord' => fn () => $session])
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
        @if ($recordings->count() >= 100)
            <a class="el-text-btn" href="{{ $libraryUrl }}" style="margin-top: var(--space-3)">{{ __('See them all in the Library') }}</a>
        @endif
    @endif
</div>
