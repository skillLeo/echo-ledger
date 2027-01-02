{{--
    One v2.0 Library row: the source's own mark with the device it came from, the unread dot and the title, then one status (only
    what needs you), the second line (the source, the device, the project or caller) and its labels' colour dots, then
    "Audio · N days left" and a snippet of what was said; the star when it is important; the pin pins it to the top (PIN-01:
    a pinned row shows the pin at rest, and on hover or focus Unpin with the pin slashed, what a press does);
    at the end the time above the length. From 1024 px a plain click opens the recording beside the list, as in the
    classic Library (Ctrl, Cmd, Shift and middle clicks open its page). data-important, data-pinned and data-kept feed
    which of the selection's Mark as important / Not important, Pin / Unpin and Keep forever / Delete with plan show; with data-opened, data-state, data-project, data-labels, data-audio and data-ai it is what the row's right-click menu
    shows (UX-22, filament.v2.context-menu). On its way (uploading, transcribed, improved) its mark stands in a thin ring, as
    far as the server knows, line 2 says what goes on, and its time gives way to when it will be ready
    (filament.v2.on-the-way-script). One that failed says what, with its one Try again at the end of the row. Since 2.0.0-p a click on the source's mark or a label's dot filters the Library by it (another
    click takes it away), and the select box has its own place before the mark, shown on the row's hover.
    Since 2.0.0-cf (row_menu_v2, ROW_MENU.md): no hover pin or box; the state is drawn (the pin beside the time, the
    title bold while unread, at most 3 label dots after the title, then "+2"), and one arrow under the time, shown on
    hover or focus (always on a touch screen), opens the row's menu, as a right-click does.
--}}
@php($row = \App\Filament\Support\V2RecordingRow::for($getRecord()))
@php($rowMenu = \App\Filament\Support\ConsoleV2::rowMenu())
@php($shownLabels = $rowMenu ? $row['labels'] : [])
@php($moreLabels = $rowMenu ? $row['more_labels'] : [])
@php($way = $row['way'])
{{-- What failed has one Try again, in one place: a transcription, or the view it opens in. --}}
@php($again = \App\Services\Workspaces\ConsoleAccess::readOnly() ? null : ($row['again'] ? 'transcribeAgain' : ($row['status'] === null && ($row['converting']['state'] ?? null) === 'failed' ? 'retryViews' : null)))
<div class="v2-lib-row" data-recording="{{ $row['id'] }}" data-important="{{ $row['important'] ? '1' : '0' }}" data-pinned="{{ $row['pinned'] ? '1' : '0' }}" data-kept="{{ $row['kept'] ? '1' : '0' }}" data-opened="{{ $row['unread'] ? '0' : '1' }}"
    @if (! \App\Services\Workspaces\ConsoleAccess::readOnly()) draggable="true" @endif
    @if ($way !== null) data-on-the-way="{{ json_encode($way) }}" data-on-the-way-id="{{ $row['id'] }}" @endif
    data-state="{{ $row['state'] }}" data-project="{{ $row['project'] ?? '' }}" data-labels="{{ json_encode($row['label_keys'], JSON_UNESCAPED_UNICODE) }}" data-audio="{{ $row['audio'] ? '1' : '0' }}" data-ai="{{ $row['ai'] ? '1' : '0' }}"
    x-on:click="if (window.matchMedia('(min-width: 1024px)').matches && ! ($event.ctrlKey || $event.metaKey || $event.shiftKey || $event.button !== 0) && typeof $wire.selectRecording === 'function') { $event.preventDefault(); $wire.selectRecording('{{ $row['id'] }}') }">
    {{-- The app's own mark and the device badge (the design's source-logo); a click shows only that source's recordings. --}}
    <button type="button" @class(['v2-row-tile', 'is-way' => $way !== null]) title="{{ __('Show only :source recordings', ['source' => $row['quick_source_words']]) }}" style="background-color: transparent"
        x-on:click.prevent.stop="$wire.quickFilter('source', @js($row['quick_source']))" data-quick-source="{{ $row['quick_source'] }}">
        @include('filament.v2.components.source-logo', ['app' => $row['app'], 'device' => $row['device_kind'], 'label' => $row['source_words'], 'fallback' => $row['icon']])
        @if ($way !== null)
            @include('filament.v2.ring', ['percent' => $way['percent'], 'label' => $way['line']])
        @endif
    </button>
    <span class="v2-row-main">
        <span class="v2-lib-line">
            @if ($row['unread'])
                <span class="v2-unread-dot" role="img" aria-label="{{ __('Not opened yet') }}" title="{{ __('Not opened yet') }}" data-unread></span>
            @endif
            @if ($row['file_title'])
                <span class="v2-row-title is-name" dir="auto" title="{{ $row['title'] }}">@include('filament.v2.name', ['name' => $row['title']])</span>
            @else
                <span class="v2-row-title" dir="auto">{{ $row['title'] }}</span>
            @endif
            @foreach ($shownLabels as $label)
                @include('filament.v2.library-row-label', ['label' => $label])
            @endforeach
            @if ($moreLabels !== [])
                @php($moreNames = implode(', ', $moreLabels))
                <span class="v2-label-more" role="img" aria-label="{{ __(':count more labels: :names', ['count' => count($moreLabels), 'names' => $moreNames]) }}" title="{{ $moreNames }}" data-labels-more>+{{ count($moreLabels) }}</span>
            @endif
        </span>
        <span class="v2-lib-line">
            @if ($way !== null)
                <span class="v2-status is-quiet is-way" @if ($way['step'] === 'views') data-converting @endif data-way-line>{{ $way['line'] }}</span>
            @elseif ($row['status'] !== null)
                <span @class(['v2-status', 'is-'.$row['status']['tone']])>
                    <x-el.v2.icon :name="$row['status']['icon']" />{{ $row['status']['label'] }}
                </span>
            @elseif (($row['converting']['state'] ?? null) === 'failed')
                <span class="v2-status is-danger" data-convert-failed><x-el.v2.icon name="warning" />{{ $row['converting']['label'] }}</span>
            @endif
            {{-- Its Try again stands where its length would: how long it is follows what happened. --}}
            @include('filament.v2.row-line', ['more' => $again !== null && $row['length'] !== '' ? ' · '.$row['length'] : ''])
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
                @if ($way !== null)<span class="v2-row-soon" data-ready-in></span>@endif
                <time datetime="{{ $row['iso'] }}" title="{{ $row['full_time'] }}">{{ $row['time'] }}</time>
            </span>
            <span class="v2-row-when">
                <span @class(['v2-row-length', 'v2-sr' => $again !== null])>{{ $row['length'] }}</span>
                @includeWhen($again !== null, 'filament.v2.library-row-again', ['row' => $row, 'action' => $again])
                {{-- Its place is kept while hidden, so nothing moves when it shows. --}}
                <button type="button" class="v2-row-more" aria-label="{{ __('More for :name', ['name' => $row['title']]) }}" title="{{ __('More') }}" aria-haspopup="menu" aria-expanded="false"
                    x-on:click.prevent.stop="window.elV2ContextMenu && window.elV2ContextMenu.openFromButton($el, $event)" data-row-more><x-el.v2.icon name="chevron-down" /></button>
            </span>
        @else
            @if ($way !== null)<span class="v2-row-soon" data-ready-in></span>@endif
            <time datetime="{{ $row['iso'] }}" title="{{ $row['full_time'] }}">{{ $row['time'] }}</time>
            <span @class(['v2-row-length', 'v2-sr' => $again !== null])>{{ $row['length'] }}</span>
            @includeWhen($again !== null, 'filament.v2.library-row-again', ['row' => $row, 'action' => $again])
        @endif
    </span>
</div>
