{{--
    Projects' panel (docs/PLAN_NAV_3_LEVELS.md section 3): All projects, Pinned, Recent and + New project, then the
    projects (each folder before its subfolders) with how many recordings each holds; a search over them past ten.
    Archived (UX-09), folded and last, as on the desktop, open while the page shown is in it: right-click › Unarchive
    brings one back. Each name is isolated on its <bdi>, so a Latin name keeps the panel's side in Urdu. Recordings
    dragged from the Library are let go on a project to move them there.
--}}
@php
    $panel = \App\Filament\Support\NavFrame::projectsPanel();
    // Recordings dragged from the Library onto a project move there (App\Filament\Concerns\DropsRecordings), not in the small console.
    $canDrop = ! \App\Services\Workspaces\ConsoleAccess::readOnly();
@endphp
<ul class="v2-sb-sub" aria-label="{{ __('Views') }}">
    @foreach ($panel['views'] as $view)
        <li>
            <a href="{{ $view['url'] }}" @class(['v2-sb-subitem', 'is-on' => $view['active']]) @if ($view['active']) aria-current="page" @endif data-projects-view="{{ $view['key'] }}">
                <x-el.v2.icon :name="['all' => 'folder', 'pinned' => 'pin', 'recent' => 'clock'][$view['key']]" />
                <span class="v2-sb-label">{{ $view['label'] }}</span>
            </a>
        </li>
    @endforeach
    @if ($panel['create'] !== null)
        <li>
            <a href="{{ $panel['create'] }}" class="v2-sb-subitem" data-new-project>
                <x-el.v2.icon name="plus" />
                <span class="v2-sb-label">{{ __('New project') }}</span>
            </a>
        </li>
    @endif
</ul>
{{-- One search over both groups: "Find a project" finds an archived one too, and opens Archived to show it. --}}
@if ($panel['projects'] !== [] || $panel['archived'] !== [])
    <div class="v2-sb-projects" x-data="{ find: '' }">
        @php $findable = count($panel['projects']) + count($panel['archived']) > 10; @endphp
        @if ($panel['projects'] !== [])
            <div class="v2-sb-group">
                <p class="v2-panel-group-title">{{ \App\Support\PlaceNames::t('name') }}</p>
                @if ($findable)
                    <input type="search" class="v2-panel-find" x-model="find" placeholder="{{ __('Find a project') }}" aria-label="{{ __('Find a project') }}" data-panel-find>
                @endif
                <ul class="v2-sb-sub" aria-label="{{ \App\Support\PlaceNames::t('name') }}">
                    @foreach ($panel['projects'] as $project)
                        <li x-bind:hidden="find !== '' && ! @js(mb_strtolower($project['name'])).includes(find.toLowerCase())" @if ($canDrop) data-el-drop="project:{{ $project['id'] }}" @endif>
                            <a href="{{ $project['url'] }}" @class(['v2-sb-subitem', 'is-child' => $project['depth'] > 0, 'is-on' => $project['active']])
                                @if ($project['active']) aria-current="page" @endif
                                data-v2-object="project" data-v2-object-id="{{ $project['id'] }}" data-v2-object-pinned="{{ ! empty($project['pinned']) ? '1' : '0' }}" data-v2-object-archived="0" data-project="{{ $project['id'] }}">
                                <span class="v2-sb-label"><bdi>{{ $project['name'] }}</bdi></span>
                                @if ($project['count'] > 0)
                                    <span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format($project['count']) }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if ($panel['archived'] !== [])
            <div class="v2-sb-group" data-projects-archived>
                @if ($findable && $panel['projects'] === [])
                    <input type="search" class="v2-panel-find" x-model="find" placeholder="{{ __('Find a project') }}" aria-label="{{ __('Find a project') }}" data-panel-find>
                @endif
                <details class="v2-sb-fold" @if ($panel['archivedOpen']) open @endif x-effect="if (find !== '') $el.open = true">
                    <summary class="v2-sb-group-title">{{ __('Archived') }}&nbsp;<span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format(count($panel['archived'])) }}</span><x-el.v2.icon name="chevron-down" class="v2-sb-caret" /></summary>
                    <ul class="v2-sb-sub" aria-label="{{ __('Archived') }}">
                        @foreach ($panel['archived'] as $project)
                            <li x-bind:hidden="find !== '' && ! @js(mb_strtolower($project['name'])).includes(find.toLowerCase())">
                                <a href="{{ $project['url'] }}" @class(['v2-sb-subitem', 'is-child' => $project['depth'] > 0, 'is-on' => $project['active']])
                                    @if ($project['active']) aria-current="page" @endif
                                    data-v2-object="project" data-v2-object-id="{{ $project['id'] }}" data-v2-object-pinned="{{ ! empty($project['pinned']) ? '1' : '0' }}" data-v2-object-archived="1" data-project="{{ $project['id'] }}">
                                    <span class="v2-sb-label"><bdi>{{ $project['name'] }}</bdi></span>
                                    @if ($project['count'] > 0)
                                        <span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format($project['count']) }}</span>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </details>
            </div>
        @endif
    </div>
@endif
