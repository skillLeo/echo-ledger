{{--
    One project's row in the redesigned Projects panel (filament.v2.frame-panel-projects-v2): the chevron that shows what
    it holds (when it holds anything), its mark and name (its page), and its menu's chevron on hover or focus; open, its
    folders, then its newest recordings and "View all". The row is the project's object for the context menu
    (data-v2-object="project"); a recording let go on it moves there.
--}}
@php
    $id = $project['id'];
    $depth = (int) $project['depth'];
    $name = (string) $project['name'];
    // Said here, not inside the directives below (Livewire's compiler reads an apostrophe there as a string's start).
    $showWords = __("Show :name's recordings", ['name' => $name]);
    $hideWords = __("Hide :name's recordings", ['name' => $name]);
    $listWords = __(":name's recordings", ['name' => $name]);
    $moreWords = __('More for :name', ['name' => $name]);
@endphp
<li class="v2-pv2-item" style="--el-tree-depth: {{ $depth }}" @if ($canDrop && ! $archivedRow) data-el-drop="project:{{ $id }}" @endif>
    <div @class(['v2-pv2-row', 'is-on' => $project['active']]) data-v2-object="project" data-v2-object-id="{{ $id }}"
        data-v2-object-pinned="{{ $project['pinned'] ? '1' : '0' }}" data-v2-object-archived="{{ $archivedRow ? '1' : '0' }}">
        @if ($project['can_open'])
            <button type="button" class="v2-pv2-fold" tabindex="-1" aria-expanded="false" x-bind:aria-expanded="isOpen(@js($id)) ? 'true' : 'false'"
                aria-label="{{ $showWords }}" x-bind:aria-label="isOpen(@js($id)) ? @js($hideWords) : @js($showWords)"
                x-on:click="toggle(@js($id))" data-projects-fold="{{ $id }}">
                <x-el.v2.icon name="chevron-end" class="v2-pv2-caret" />
            </button>
        @else
            <span class="v2-pv2-fold-room" aria-hidden="true"></span>
        @endif
        <a href="{{ $project['url'] }}" class="v2-pv2-main" @if ($project['active']) aria-current="page" @endif data-project="{{ $id }}">
            <x-el.v2.project-icon :looks="$project['looks']" />
            <span class="v2-pv2-name" dir="auto">{{ $name }}</span>
        </a>
        <button type="button" class="v2-pv2-more" tabindex="-1" aria-haspopup="menu" aria-expanded="false"
            aria-label="{{ $moreWords }}" title="{{ $moreWords }}"
            x-on:click="window.elV2ContextMenu && window.elV2ContextMenu.openObjectFromButton($el, $event)" data-projects-more="{{ $id }}">
            <x-el.v2.icon name="chevron-down" />
        </button>
    </div>
    @if ($project['can_open'])
        <ul class="v2-pv2-sub" x-show="isOpen(@js($id))" x-cloak aria-label="{{ $listWords }}">
            @foreach ($project['folders'] as $folder)
                @include('filament.v2.projects-panel-row', ['project' => $folder, 'archivedRow' => $archivedRow])
            @endforeach
            @foreach ($project['items'] as $item)
                <li class="v2-pv2-rec" style="--el-tree-depth: {{ $depth + 1 }}">
                    <a href="{{ $item['url'] }}" class="v2-pv2-rec-hit" @if ($panel['recording'] === $item['id']) aria-current="page" @endif data-recording="{{ $item['id'] }}">
                        <x-el.v2.icon :name="$item['icon']" class="v2-pv2-rec-icon" />
                        <span class="v2-pv2-rec-title" dir="auto">{{ $item['title'] }}</span>
                        <time class="v2-pv2-rec-when" datetime="{{ $item['iso'] }}"><bdi>{{ $item['when'] }}</bdi></time>
                    </a>
                </li>
            @endforeach
            @if ($project['more'])
                <li class="v2-pv2-rec" style="--el-tree-depth: {{ $depth + 1 }}">
                    <a href="{{ $project['url'] }}" class="v2-pv2-rec-hit v2-pv2-view-all" data-projects-view-all="{{ $id }}">{{ __('View all :count', ['count' => \Illuminate\Support\Number::format($project['count'])]) }}</a>
                </li>
            @endif
        </ul>
    @endif
</li>
