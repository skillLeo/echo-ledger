{{--
    A row's quiet line (V2RecordingRow): its source with the device and the person, or "from <the file's name>" while the
    recording has a title of its own and is not opened (OnTheWay::from). Of that only the name gets shorter, at its own end
    and in its own direction; the word stays, before it or after it as the language has it. $more follows both.
--}}
@php($more ??= '')
@if ($row['from'] !== null)
    <span class="v2-row-meta v2-row-from" title="{{ implode('', $row['from']) }}"><span>{{ $row['from'][0] }}</span><bdi class="is-name">@include('filament.v2.name', ['name' => $row['from'][1]])</bdi><span>{{ $row['from'][2].$more }}</span></span>
@elseif ($row['line'].$more !== '')
    <span class="v2-row-meta" dir="auto">{{ $row['line'].$more }}</span>
@endif
