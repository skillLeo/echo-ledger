{{-- The list of changes: what a line says now, struck through and with a minus, and what it would say, underlined and with a plus. --}}
<ul class="marks">
    @foreach ($marks->all() as $mark)
        <li>
            <span class="k">{{ $mark['kind'] === 'add' ? implode(' · ', array_filter([$say('new_line'), $mark['about']])) : ($mark['kind'] === 'pick' ? implode(' · ', array_filter([$say('your_pick'), $mark['about']])) : $mark['about']) }}</span>
            @include('agreement.after.pair', ['old' => $mark['kind'] === 'pick' ? '' : $mark['old'], 'new' => $mark['new']])
            @if ($mark['kind'] === 'remove')
                <span class="s">{{ $say('line_goes') }}</span>
            @endif
            @if ($mark['why'] !== '')
                <span class="s">{{ $say('kind_'.$mark['why']) }}</span>
            @endif
            @foreach ($mark['needs'] as $need)
                <span class="s need">@include('agreement.after.icon', ['icon' => 'link'])<span>{{ str_replace(':what', "\u{2068}".$need."\u{2069}", $say('only_if')) }}</span></span>
            @endforeach
            @if ($canEdit)
                <span class="acts">
                    <button class="small" form="edit" name="do" value="{{ $mark['kind'] === 'pick' ? 'unpick:'.$mark['which'] : 'drop:'.$mark['id'] }}">{{ $say('take_one') }}<span class="hear"> {{ $mark['about'] }}</span></button>
                    <button class="pen" form="edit" name="do" value="line:{{ $mark['which'] }}" aria-label="{{ str_replace(':what', $mark['about'] !== '' ? $mark['about'] : $mark['new'], $say('edit_line')) }}">@include('agreement.after.icon', ['icon' => 'pen'])</button>
                </span>
            @endif
        </li>
    @endforeach
</ul>
