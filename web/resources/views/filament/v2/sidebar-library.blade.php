{{--
    The Library's part of the v2.0 sidebar (docs/PLAN_LIBRARY_FILTERS.md section 1, contract 2.0.0-p): LIBRARY (All,
    Needs you, Unread, Important, Audio only, then Shared, whose pages are its tabs With me · By me since UX-05),
    MY VIEWS (the person's saved views and + New view; each one's ⋯ renames, moves or deletes it, and
    a drag reorders them) and LABELS (the person's lists with their colours, + New label). Counts are quiet; only Needs
    you and Unread are strong. The first nine places answer ⌘1…⌘9 (Alt+1…9 where the browser keeps ⌘ for its tabs).
--}}
@php
    $nav = \App\Filament\Support\LibraryFilterBar::sidebar($this->here ?? null);
    $readOnly = \App\Services\Workspaces\ConsoleAccess::readOnly();
@endphp
@if ($nav['places'] !== [])
    <div class="v2-sb-lib" data-sidebar-library>
        @if ($inPanel ?? false)
            {{-- In the Library's panel (docs/PLAN_NAV_3_LEVELS.md section 3) the places are its Views. --}}
            <p class="v2-panel-group-title" id="v2-panel-views">{{ __('Views') }}</p>
        @endif
        <ul class="v2-sb-sub" aria-label="{{ ($inPanel ?? false) ? __('Views') : __('Library') }}">
            @foreach ($nav['places'] as $place)
                @php
                    // Its right-click menu (Sidebar::OBJECT_ACTIONS 'place'): Open, and Unread's Mark all as read or Audio only's
                    // Transcribe all… while it lists something.
                    $placeNot = trim(($place['key'] === 'unread' && $place['count'] > 0 ? '' : 'view.markAllRead').' '.($place['key'] === 'audio_only' && $place['count'] > 0 ? '' : 'view.transcribeAll'));
                @endphp
                <li data-v2-object="place" data-v2-object-id="{{ $place['key'] }}" data-v2-object-not="{{ $placeNot }}">
                    <a href="{{ $place['url'] }}" @class(['v2-sb-subitem', 'is-on' => $place['active']]) @if ($place['active']) aria-current="page" @endif
                        data-place="{{ $place['key'] }}" data-shortcut="{{ $place['shortcut'] }}">
                        <x-el.v2.icon :name="$place['icon']" />
                        <span class="v2-sb-label">{{ $place['label'] }}</span>
                        @if ($place['count'] > 0)
                            <span @class(['v2-sb-subcount', 'is-strong' => $place['strong']])>{{ \Illuminate\Support\Number::format($place['count']) }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
            @foreach ($nav['shared'] as $item)
                {{-- Shared (UX-05): one place; With me · By me are the tabs of its pages. Then Submissions (request_messages). --}}
                <li>
                    <a href="{{ $item['url'] }}" @class(['v2-sb-subitem', 'is-on' => $item['active']]) @if ($item['active']) aria-current="page" @endif data-place="{{ $item['key'] }}">
                        <x-el.v2.icon :name="$item['icon']" />
                        <span class="v2-sb-label">{{ $item['label'] }}</span>
                        @if ($item['count'] > 0)
                            <span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format($item['count']) }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>

        {{-- MY VIEWS and LABELS fold (native disclosures, open until folded); + sits beside each heading. --}}
        <div class="v2-sb-group">
            <details class="v2-sb-fold" open data-views-fold>
                <summary class="v2-sb-group-title">{{ __('My views') }}</summary>
                <ul class="v2-sb-sub" id="v2-sb-views" aria-label="{{ __('My views') }}"
                    x-data="{ dragging: null, drop(target) { if (! this.dragging || this.dragging === target) return; const ids = Array.from($el.querySelectorAll('[data-view-id]')).map((e) => e.dataset.viewId);
                        const from = ids.indexOf(this.dragging); ids.splice(from, 1); ids.splice(ids.indexOf(target) + (from <= ids.indexOf(target) ? 1 : 0), 0, this.dragging); $wire.orderViews(ids); this.dragging = null } }">
                @forelse ($nav['views'] as $i => $view)
                    {{-- UX-22 3b: its right-click menu, its ⋯ and Shift+F10 open the same menu (filament.v2.context-menu-script). --}}
                    <li class="v2-sb-view" data-view-id="{{ $view['id'] }}" draggable="{{ $readOnly ? 'false' : 'true' }}" x-on:dragstart="dragging = @js($view['id'])" x-on:dragover.prevent x-on:drop.prevent="drop(@js($view['id']))"
                        data-v2-object="view" data-v2-object-id="{{ $view['id'] }}" data-v2-object-not="{{ trim(($i === 0 ? 'view.moveUp' : '').' '.($i === count($nav['views']) - 1 ? 'view.moveDown' : '')) }}">
                        <a href="{{ $view['url'] }}" @class(['v2-sb-subitem', 'is-on' => $view['active']]) @if ($view['active']) aria-current="page" @endif
                            data-view="{{ $view['id'] }}" data-shortcut="{{ $view['shortcut'] ?? '' }}">
                            <x-el.v2.icon name="tune" />
                            <span class="v2-sb-label" dir="auto">{{ $view['label'] }}</span>
                            @if ($view['count'] > 0)
                                <span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format($view['count']) }}</span>
                            @endif
                        </a>
                        {{-- A read-only console changes no view, so the ⋯ would open an empty menu. --}}
                        @unless ($readOnly)
                            <button type="button" class="v2-icon-btn v2-sb-more" aria-label="{{ __('More for :name', ['name' => $view['label']]) }}" aria-haspopup="menu" aria-expanded="false"
                                data-view-menu="{{ $view['id'] }}" x-on:click="window.elV2ContextMenu && window.elV2ContextMenu.openObjectFromButton($el, $event)">
                                <x-el.v2.icon name="dots" />
                            </button>
                        @endunless
                    </li>
                @empty
                    <li class="v2-sb-empty">{{ __('Save filters as a view to keep them here.') }}</li>
                @endforelse
                </ul>
            </details>
            <a href="{{ \App\Filament\Resources\CaptureSessions\CaptureSessionResource::getUrl('index', ['compose' => 'view']) }}" class="v2-icon-btn v2-sb-add"
                x-on:click="if (document.querySelector('.v2-library')) { $event.preventDefault(); window.dispatchEvent(new CustomEvent('el-new-view')) }"
                aria-label="{{ __('New view') }}" title="{{ __('New view') }}" data-new-view>
                <x-el.v2.icon name="plus" />
            </a>
        </div>

<?php if (\App\Support\Labels\LabelsV2::on()): ?>
        {{-- labels_v2 (LABELS.md 2): each label's colour (or its icon, once the console draws them), name and count; a
             click shows its recordings, the chevron, a right-click and Shift+F10 open one menu (Show recordings, Edit
             label…, Move up, Move down, Delete label…), and a drag sets the order the apps share. --}}
        <div class="v2-sb-group" data-labels-v2>
            <details class="v2-sb-fold" open data-labels-fold>
                <summary class="v2-sb-group-title">{{ __('Labels') }}</summary>
                <ul class="v2-sb-sub" id="v2-sb-labels" aria-label="{{ __('Labels') }}"
                    x-data="{ dragging: null, over: null, drop(target) { const from = this.dragging; this.dragging = null; this.over = null; if (! from || from === target) return;
                        const keys = Array.from($el.querySelectorAll('[data-label-key]')).map((e) => e.dataset.labelKey); const at = keys.indexOf(from); keys.splice(at, 1);
                        keys.splice(keys.indexOf(target) + (at <= keys.indexOf(target) ? 1 : 0), 0, from); $wire.orderLabels(keys) } }">
                @foreach ($nav['labels'] as $i => $label)
                    @php($look = \App\Support\Labels\DataColours::look($label['hex'] ?? null))
                    <li class="v2-sb-view" data-label-key="{{ $label['key'] }}" draggable="{{ $readOnly ? 'false' : 'true' }}"
                        x-on:dragstart="dragging = @js($label['key'])" x-on:dragend="dragging = null; over = null" x-on:dragover.prevent="over = @js($label['key'])"
                        x-on:drop.prevent="drop(@js($label['key']))" x-bind:class="{ 'is-dragging': dragging === @js($label['key']), 'is-drop': dragging && dragging !== @js($label['key']) && over === @js($label['key']) }"
                        data-v2-object="label" data-v2-object-id="{{ $label['key'] }}" data-v2-object-not="{{ trim(($i === 0 ? 'view.moveUp' : '').' '.($i === count($nav['labels']) - 1 ? 'view.moveDown' : '')) }}">
                        <a href="{{ $label['url'] }}" @class(['v2-sb-subitem', 'is-on' => $label['active']]) @if ($label['active']) aria-current="page" @endif data-label="{{ $label['key'] }}">
                            <span @class(['v2-lbl', 'v2-lbl-dot', $look['class']]) aria-hidden="true" @if ($look['style'] !== null) style="{{ $look['style'] }}" @endif></span>
                            <span class="v2-sb-label" dir="auto">{{ $label['label'] }}</span>
                            @if ($label['count'] > 0)
                                <span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format($label['count']) }}</span>
                            @endif
                        </a>
                        @unless ($readOnly)
                            <button type="button" class="v2-icon-btn v2-sb-more" aria-label="{{ __('More for :name', ['name' => $label['label']]) }}" aria-haspopup="menu" aria-expanded="false"
                                data-label-menu="{{ $label['key'] }}" x-on:click="window.elV2ContextMenu && window.elV2ContextMenu.openObjectFromButton($el, $event)">
                                <x-el.v2.icon name="chevron-down" />
                            </button>
                        @endunless
                    </li>
                @endforeach
                @if ($nav['labels'] === [])
                    <li class="v2-sb-empty" data-labels-empty>{{ __('Labels help you sort recordings.') }}</li>
                @endif
                @unless ($readOnly)
                    <li>
                        <button type="button" class="v2-sb-subitem v2-sb-new-label" x-on:click="Livewire.dispatch('el-label-new')" data-new-label>
                            <x-el.v2.icon name="plus" />
                            <span class="v2-sb-label">{{ __('New label') }}</span>
                        </button>
                    </li>
                @endunless
                </ul>
            </details>
        </div>
<?php else: ?>
        <div class="v2-sb-group">
            <details class="v2-sb-fold" open data-labels-fold>
                <summary class="v2-sb-group-title">{{ __('Labels') }}</summary>
                <ul class="v2-sb-sub" id="v2-sb-labels" aria-label="{{ __('Labels') }}">
                @forelse ($nav['labels'] as $label)
                    {{-- Its colour's name (one of the eight, else none), for Colour › to tick the one it has. --}}
                    <li class="v2-sb-view" data-v2-object="label" data-v2-object-id="{{ $label['key'] }}" data-v2-object-colour="{{ $label['colour'] ?? '' }}">
                        <a href="{{ $label['url'] }}" @class(['v2-sb-subitem', 'is-on' => $label['active']]) @if ($label['active']) aria-current="page" @endif data-label="{{ $label['key'] }}">
                            <span class="v2-label-dot {{ $label['dot'] }}" aria-hidden="true" @if ($label['own'] !== null) style="--label-own: {{ $label['own'] }}" @endif></span>
                            <span class="v2-sb-label" dir="auto">{{ $label['label'] }}</span>
                            @if ($label['count'] > 0)
                                <span class="v2-sb-subcount">{{ \Illuminate\Support\Number::format($label['count']) }}</span>
                            @endif
                        </a>
                        @unless ($readOnly)
                            <button type="button" class="v2-icon-btn v2-sb-more" aria-label="{{ __('More for :name', ['name' => $label['label']]) }}" aria-haspopup="menu" aria-expanded="false"
                                data-label-menu="{{ $label['key'] }}" x-on:click="window.elV2ContextMenu && window.elV2ContextMenu.openObjectFromButton($el, $event)">
                                <x-el.v2.icon name="dots" />
                            </button>
                        @endunless
                    </li>
                @empty
                    <li class="v2-sb-empty">{{ __('No labels yet.') }}</li>
                @endforelse
                </ul>
            </details>
            @unless ($readOnly)
                <button type="button" class="v2-icon-btn v2-sb-add" wire:click="mountAction('newLabel')" aria-label="{{ __('New label') }}" title="{{ __('New label') }}" data-new-label>
                    <x-el.v2.icon name="plus" />
                </button>
            @endunless
        </div>
<?php endif; ?>
    </div>
@endif
