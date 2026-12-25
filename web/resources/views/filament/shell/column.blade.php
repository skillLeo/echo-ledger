{{--
    The nested column of the Library and the project pages (since v1.6, P4.2), as in the desktop app: All · Waiting ·
    Pinned · Failed uploads, the smart folders with their counts, then the projects with "+ New project". Recordings
    dragged onto the Inbox or a project move there, onto Pinned they are pinned. Shown from 1200 px; below that the
    Library's Show and Folder menus do the same.
--}}
@php
    use App\Filament\Resources\Clients\ClientResource;
    use App\Filament\Support\Shell;
    use App\Services\Workspaces\ConsoleAccess;

    $places ??= [];
    $active ??= null;
    $projects ??= [];
    $currentProject ??= null;
    $placeAction ??= null;
    $canMove = ConsoleAccess::full() && ! ConsoleAccess::readOnly();
    $canCreate = ClientResource::canAccess() && ClientResource::canCreate() && ! ConsoleAccess::readOnly();
@endphp
<aside class="el-col" aria-label="{{ $places !== [] ? __('Library places and projects') : __('Projects') }}">
    @if ($places !== [])
        <ul class="el-col-list" aria-label="{{ __('Library') }}">
            @foreach ($places as $p)
                @php($on = $active === $p['key'])
                <li @if ($canMove && $p['drop']) data-el-drop="{{ $p['drop'] }}" @endif>
                    {{-- Shared with me and Submissions are pages of their own: links, not a change of the list. --}}
                    @if ($placeAction !== null && ! in_array($p['key'], ['shared', 'submissions'], true))
                        <button type="button" @class(['el-col-item', 'el-on' => $on]) @if ($on) aria-current="true" @endif
                            wire:click="{{ $placeAction }}('{{ $p['key'] }}')" data-place="{{ $p['key'] }}">
                            @svg(Shell::placeIcon($p['icon'], $on), ['aria-hidden' => 'true'])
                            <span class="el-col-label">{{ __($p['label']) }}</span>
                            @if (($p['count'] ?? 0) > 0)
                                <span class="el-col-count">{{ number_format($p['count']) }}</span>
                            @endif
                        </button>
                    @else
                        <a href="{{ $p['url'] }}" @class(['el-col-item', 'el-on' => $on]) @if ($on) aria-current="true" @endif data-place="{{ $p['key'] }}">
                            @svg(Shell::placeIcon($p['icon'], $on), ['aria-hidden' => 'true'])
                            <span class="el-col-label">{{ __($p['label']) }}</span>
                            @if (($p['count'] ?? 0) > 0)
                                <span class="el-col-count">{{ number_format($p['count']) }}</span>
                            @endif
                        </a>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if (ClientResource::canAccess())
        <div class="el-col-head">
            <p class="el-col-heading">{{ __('Projects') }}</p>
            @if ($canCreate)
                <a href="{{ ClientResource::getUrl('create') }}" class="el-col-add" title="{{ __('New project') }}" aria-label="{{ __('New project') }}">
                    @svg('heroicon-o-plus', ['aria-hidden' => 'true'])
                </a>
            @endif
        </div>
        @if ($projects === [])
            <p class="el-col-empty">{{ __('No projects yet.') }}</p>
        @else
            <ul class="el-col-list" aria-label="{{ __('Projects') }}">
                @foreach ($projects as $project)
                    @php($on = $currentProject === $project['id'])
                    <li @if ($canMove) data-el-drop="project:{{ $project['id'] }}" @endif style="--depth: {{ $project['depth'] }}">
                        <a href="{{ $project['url'] }}" @class(['el-col-item', 'el-col-project', 'el-on' => $on]) @if ($on) aria-current="page" @endif title="{{ $project['name'] }}">
                            @svg(($on ? 'heroicon-s-' : 'heroicon-o-').'folder', ['aria-hidden' => 'true'])
                            <span class="el-col-label">{{ $project['name'] }}</span>
                            @if ($project['count'] > 0)
                                <span class="el-col-count">{{ number_format($project['count']) }}</span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($canCreate)
            <a href="{{ ClientResource::getUrl('create') }}" class="el-col-new">@svg('heroicon-o-plus', ['aria-hidden' => 'true']) {{ __('New project') }}</a>
        @endif
        @if ($canMove && $places !== [])
            <p class="el-col-hint">{{ __('Drag recordings onto the Inbox or a project to move them.') }}</p>
        @endif
    @endif
</aside>
