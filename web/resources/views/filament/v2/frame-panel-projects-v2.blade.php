{{--
    The redesigned Projects panel (projects_v2, PROJECTS_REDESIGN.md 1; the desktop's ProjectsSidebar), in place of
    filament.v2.frame-panel-projects while the flag is on: All projects, then Pinned, Projects (with Sort projects: Name
    or Recent) and Archived, folded. Each project row is its mark, its name and, when it holds anything, a chevron that
    shows its folders and its 5 newest recordings (the app's glyph, the title, a short time) with "View all"; which ones
    are open is kept in this browser. A row's menu is the project's (data-v2-object="project"): its chevron on hover or
    focus, a right-click, Shift+F10 or the menu key. The panel head's search finds a project by any part of its name
    (filament.v2.frame); its + is New project. Recordings dragged from the Library are let go on a project to move them
    there. App\Filament\Support\ProjectsPanelV2 reads it all; filament.v2.projects-panel-script does the rest.
--}}
@php
    $panel = \App\Filament\Support\ProjectsPanelV2::data();
    // Recordings dragged from the Library onto a project move there (App\Filament\Concerns\DropsRecordings), not in the small console.
    $canDrop = ! \App\Services\Workspaces\ConsoleAccess::readOnly();
    $flat = function (array $rows) use (&$flat): array {
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => $row['id'], 'name' => $row['name'], 'url' => $row['url'], 'drawn' => $row['looks']['drawn'], 'initials' => $row['looks']['initials'],
                // Its icon as the mark draws it (App\Support\IconDrawings), or null for its initials.
                'mark' => \App\Support\IconDrawings::svg($row['looks']['icon'] ?? null)];
            array_push($out, ...$flat($row['folders']));
        }

        return $out;
    };
    // Every project the search can find, each once (a pinned folder shows under Pinned only), archived ones too.
    $findable = collect($flat(array_merge($panel['pinned'], $panel['projects'], $panel['archived'])))->unique('id')->values()->all();
    $sorts = ['name' => __('Name'), 'recent' => __('Recent')];
    $sortWords = __('Sort projects: :sort', ['sort' => $sorts[$panel['sort']]]);
@endphp
@include('filament.v2.projects-panel-script')
<div class="v2-pv2" x-data="elProjectsPanel(@js($findable))" x-on:keydown="keys($event)" x-on:el-projects-find.window="startFind()" data-projects-v2>
    <div class="v2-pv2-find" x-show="searching" x-cloak>
        <input type="search" class="v2-panel-find" x-ref="find" x-model="find" placeholder="{{ __('Find a project') }}" aria-label="{{ __('Find a project') }}"
            x-on:keydown="findKeys($event)" data-panel-find>
    </div>
    <div x-show="find.trim() !== ''" x-cloak>
        <ul class="v2-pv2-list" aria-label="{{ __('Matches') }}">
            <template x-for="match in found()" x-bind:key="match.id">
                <li class="v2-pv2-item">
                    <div class="v2-pv2-row">
                        <span class="v2-pv2-fold-room" aria-hidden="true"></span>
                        <a x-bind:href="match.url" class="v2-pv2-main" x-bind:data-project="match.id">
                            <span class="v2-project-icon v2-project-icon--sm" x-bind:class="'v2-project-icon--' + match.drawn" aria-hidden="true"><span class="v2-project-icon-face" x-show="match.mark" x-html="match.mark"></span><span class="v2-project-icon-letters" dir="auto" x-show="! match.mark" x-text="match.initials"></span></span>
                            <span class="v2-pv2-name"><bdi x-text="match.name"></bdi></span>
                        </a>
                    </div>
                </li>
            </template>
        </ul>
        <p class="v2-pv2-none" x-show="found().length === 0" role="status">{{ __('No project matches') }}</p>
    </div>
    <div class="v2-pv2-body" x-show="find.trim() === ''">
        <a href="{{ $panel['all']['url'] }}" @class(['v2-pv2-all', 'is-on' => $panel['all']['active']]) @if ($panel['all']['active']) aria-current="page" @endif data-projects-all>
            <span class="v2-pv2-all-mark" aria-hidden="true"><x-el.v2.icon name="grid" /></span>
            <span class="v2-pv2-name">{{ __('All projects') }}</span>
        </a>
        @if ($panel['pinned'] !== [])
            <section class="v2-pv2-section" aria-label="{{ __('Pinned') }}" data-projects-section="pinned">
                <div class="v2-pv2-section-head">
                    <h3 class="v2-pv2-section-title">{{ __('Pinned') }}</h3>
                </div>
                <ul class="v2-pv2-list" aria-label="{{ __('Pinned') }}">
                    @foreach ($panel['pinned'] as $project)
                        @include('filament.v2.projects-panel-row', ['project' => $project, 'archivedRow' => false])
                    @endforeach
                </ul>
            </section>
        @endif
        @if ($panel['projects'] !== [])
            <section class="v2-pv2-section" aria-label="{{ \App\Support\PlaceNames::t('name') }}" data-projects-section="projects">
                <div class="v2-pv2-section-head">
                    <h3 class="v2-pv2-section-title">{{ \App\Support\PlaceNames::t('name') }}</h3>
                    <div class="v2-pv2-sort" x-data="{ menu: false }" x-on:keydown.escape.stop="menu = false" x-on:click.outside="menu = false">
                        <button type="button" class="v2-icon-btn v2-pv2-sort-btn" aria-haspopup="menu" aria-expanded="false" x-bind:aria-expanded="menu ? 'true' : 'false'"
                            x-on:click="menu = ! menu" aria-label="{{ $sortWords }}" title="{{ $sortWords }}" data-projects-sort>
                            <x-el.v2.icon name="sort" />
                        </button>
                        <div class="v2-pv2-sort-menu" role="menu" aria-label="{{ __('Sort projects') }}" x-show="menu" x-cloak>
                            @foreach ($sorts as $value => $label)
                                <button type="button" class="v2-pv2-sort-item" role="menuitemradio" aria-checked="{{ $panel['sort'] === $value ? 'true' : 'false' }}"
                                    wire:click="sortProjects('{{ $value }}')" x-on:click="menu = false" data-projects-sort-choice="{{ $value }}">
                                    <span class="v2-pv2-sort-check" aria-hidden="true">@if ($panel['sort'] === $value)<x-el.v2.icon name="check" />@endif</span>
                                    <span>{{ $label }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>
                <ul class="v2-pv2-list" aria-label="{{ \App\Support\PlaceNames::t('name') }}">
                    @foreach ($panel['projects'] as $project)
                        @include('filament.v2.projects-panel-row', ['project' => $project, 'archivedRow' => false])
                    @endforeach
                </ul>
            </section>
        @endif
        @if ($panel['archived'] !== [])
            <section class="v2-pv2-section" aria-label="{{ __('Archived') }}" data-projects-section="archived">
                <details class="v2-sb-fold v2-pv2-fold-section" @if ($panel['archivedOpen']) open @endif>
                    <summary class="v2-pv2-section-title v2-pv2-archived">{{ __('Archived') }}&nbsp;<span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format(count($panel['archived'])) }}</span><x-el.v2.icon name="chevron-down" class="v2-sb-caret" /></summary>
                    <ul class="v2-pv2-list" aria-label="{{ __('Archived') }}">
                        @foreach ($panel['archived'] as $project)
                            @include('filament.v2.projects-panel-row', ['project' => $project, 'archivedRow' => true])
                        @endforeach
                    </ul>
                </details>
            </section>
        @endif
    </div>
</div>
