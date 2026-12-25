{{--
    One v2.0 Library row: the source's own mark with the device it came from, the unread dot and the title, then one status (only
    what needs you), the second line (the source, the device, the project or caller) and its labels' colour dots, then
    "Audio · N days left" and a snippet of what was said; the star when it is important; the pin pins it to the top (PIN-01:
    a pinned row shows the pin at rest, and on hover or focus Unpin with the pin slashed, what a press does);
    at the end the time above the length. From 1024 px a plain click opens the recording beside the list, as in the
    classic Library (Ctrl, Cmd, Shift and middle clicks open its page). data-important, data-pinned and data-kept feed
    which of the selection's Mark as important / Not important, Pin / Unpin and Keep forever / Delete with plan show; with data-opened, data-state, data-project, data-labels, data-audio and data-ai it is what the row's right-click menu
    shows (UX-22, filament.v2.context-menu). Since 2.0.0-p a click on the source's mark or a label's dot filters the Library by it (another
    click takes it away), and the select box has its own place before the mark, shown on the row's hover.
    Since 2.0.0-cf (row_menu_v2, ROW_MENU.md): no hover pin or box; the state is drawn (the pin beside the time, the
    title bold while unread, at most 3 label dots after the title, then "+2"), and one arrow under the time, shown on
    hover or focus (always on a touch screen), opens the row's menu, as a right-click does.
--}}
@php($row = \App\Filament\Support\V2RecordingRow::for($getRecord()))
@php($rowMenu = \App\Filament\Support\ConsoleV2::rowMenu())
@php($shownLabels = $rowMenu ? $row['labels'] : [])
@php($moreLabels = $rowMenu ? $row['more_labels'] : [])
<div class="v2-lib-row" data-recording="{{ $row['id'] }}" data-important="{{ $row['important'] ? '1' : '0' }}" data-pinned="{{ $row['pinned'] ? '1' : '0' }}" data-kept="{{ $row['kept'] ? '1' : '0' }}" data-opened="{{ $row['unread'] ? '0' : '1' }}"
    @if (! \App\Services\Workspaces\ConsoleAccess::readOnly()) draggable="true" @endif
    data-state="{{ $row['state'] }}" data-project="{{ $row['project'] ?? '' }}" data-labels="{{ json_encode($row['label_keys'], JSON_UNESCAPED_UNICODE) }}" data-audio="{{ $row['audio'] ? '1' : '0' }}" data-ai="{{ $row['ai'] ? '1' : '0' }}"
    x-on:click="if (window.matchMedia('(min-width: 1024px)').matches && ! ($event.ctrlKey || $event.metaKey || $event.shiftKey || $event.button !== 0) && typeof $wire.selectRecording === 'function') { $event.preventDefault(); $wire.selectRecording('{{ $row['id'] }}') }">
    {{-- The app's own mark and the device badge (the design's source-logo); a click shows only that source's recordings. --}}
    <button type="button" class="v2-row-tile" title="{{ __('Show only :source recordings', ['source' => $row['quick_source_words']]) }}" style="background-color: transparent"
        x-on:click.prevent.stop="$wire.quickFilter('source', @js($row['quick_source']))" data-quick-source="{{ $row['quick_source'] }}">
        @include('filament.v2.components.source-logo', ['app' => $row['app'], 'device' => $row['device_kind'], 'label' => $row['source_words'], 'fallback' => $row['icon']])
    </button>
    <span class="v2-row-main">
        <span class="v2-lib-line">
            @if ($row['unread'])
                <span class="v2-unread-dot" role="img" aria-label="{{ __('Not opened yet') }}" title="{{ __('Not opened yet') }}" data-unread></span>
            @endif
            <span class="v2-row-title" dir="auto">{{ $row['title'] }}</span>
            @foreach ($shownLabels as $label)
                @include('filament.v2.library-row-label', ['label' => $label])
            @endforeach
            @if ($moreLabels !== [])
                @php($moreNames = implode(', ', $moreLabels))
                <span class="v2-label-more" role="img" aria-label="{{ __(':count more labels: :names', ['count' => count($moreLabels), 'names' => $moreNames]) }}" title="{{ $moreNames }}" data-labels-more>+{{ count($moreLabels) }}</span>
            @endif
        </span>
        <span class="v2-lib-line">
            @if ($row['status'] !== null)
                <span @class(['v2-status', 'is-'.$row['status']['tone']])>
                    <x-el.v2.icon :name="$row['status']['icon']" />{{ $row['status']['label'] }}
                </span>
            @elseif ($row['converting'] !== null)
                @if ($row['converting']['state'] === 'failed')
                    <span class="v2-status is-danger" data-convert-failed><x-el.v2.icon name="alert" />{{ $row['converting']['label'] }}</span>
                    @unless (\App\Services\Workspaces\ConsoleAccess::readOnly())
                        <button type="button" class="v2-row-retry" x-on:click.stop="$wire.retryViews('{{ $row['id'] }}')" data-retry-views="{{ $row['id'] }}">{{ __('Try again') }}</button>
                    @endunless
                @else
                    <span class="v2-status is-neutral" data-converting><span class="v2-spinner" aria-hidden="true"></span>{{ $row['converting']['label'] }}</span>
                @endif
            @endif
            <span class="v2-row-meta" dir="auto">{{ $row['line'] }}</span>
            @unless ($rowMenu)
                @foreach ($row['labels'] as $label)
                    @include('filament.v2.library-row-label', ['label' => $label])
                @endforeach
            @endunless
        </span>
        {{-- A line of its own, so on a phone the days stay whole beside the status; the snippet follows and ends in "…". --}}
        @if ($row['left'] !== null || $row['snippet'] !== null)
            <span class="v2-lib-line">
                @if ($row['left'] !== null)
                    <span @class(['v2-status', $row['left']['soon'] ? 'is-warning' : 'is-neutral']) data-days-left><x-el.v2.icon name="clock" />{{ $row['left']['text'] }}</span>
                @endif
                @if ($row['snippet'] !== null)
                    <span class="v2-row-meta" dir="auto" data-snippet>{{ $row['snippet'] }}</span>
                @endif
            </span>
        @endif
    </span>
    @if ($row['important'])
        <span class="v2-status is-warning" role="img" aria-label="{{ __('Important') }}" title="{{ __('Important') }}" data-important-flag>
            <x-el.v2.icon name="star" :filled="true" />
        </span>
    @endif
    @unless ($rowMenu || \App\Services\Workspaces\ConsoleAccess::readOnly())
        <button type="button" @class(['v2-row-pin', 'is-on' => $row['pinned']]) x-on:click.stop="$wire.togglePin('{{ $row['id'] }}')"
            aria-label="{{ $row['pinned'] ? __('Unpin') : __('Pin') }}" title="{{ $row['pinned'] ? __('Unpin') : __('Pin') }}" data-pin="{{ $row['id'] }}">
            <x-el.v2.icon name="pin" class="v2-row-pin-on" />
            @if ($row['pinned'])
                <x-el.v2.icon name="pin-off" class="v2-row-pin-off" />
            @endif
        </button>
    @endunless
    {{-- One value span either way, the row's last child, so the row ends the same with either menu. --}}
    <span class="v2-row-value">
        @if ($rowMenu)
            <span class="v2-row-when">
                @if ($row['pinned'])
                    <span class="v2-row-pinned" role="img" aria-label="{{ __('Pinned') }}" title="{{ __('Pinned') }}" data-pinned-mark><x-el.v2.icon name="pin" /></span>
                @endif
                <time datetime="{{ $row['iso'] }}" title="{{ $row['full_time'] }}">{{ $row['time'] }}</time>
            </span>
            <span class="v2-row-when">
                <span class="v2-row-length">{{ $row['length'] }}</span>
                {{-- Its place is kept while hidden, so nothing moves when it shows. --}}
                <button type="button" class="v2-row-more" aria-label="{{ __('More for :name', ['name' => $row['title']]) }}" title="{{ __('More') }}" aria-haspopup="menu" aria-expanded="false"
                    x-on:click.prevent.stop="window.elV2ContextMenu && window.elV2ContextMenu.openFromButton($el, $event)" data-row-more><x-el.v2.icon name="chevron-down" /></button>
            </span>
        @else
            <time datetime="{{ $row['iso'] }}" title="{{ $row['full_time'] }}">{{ $row['time'] }}</time>
            <span class="v2-row-length">{{ $row['length'] }}</span>
        @endif
    </span>
</div>
