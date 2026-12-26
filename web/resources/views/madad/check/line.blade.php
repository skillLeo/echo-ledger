{{-- One line of the white page. Its words are those the other person will read; the minute and the question stand outside of them. --}}
@php
    $isAsked = $question !== null && $question['id'] === $line['id'] && $edit === '' && $may;
    $isOpen = $edit === $line['id'] && $may;
    $minute = $line['start_ms'] === null ? null : $clock($line['start_ms']);
@endphp
<div id="line-{{ $line['id'] }}" @class(['line', 'waits' => ! $isReady, 'open' => $isOpen || $isAsked])>
    @if ($isOpen)
        @include('madad.check.edit')
    @else
        <{{ $may ? 'a' : 'div' }} class="words" @if ($may) data-stay href="{{ $here('.check', ['edit' => $line['id']]) }}#line-{{ $line['id'] }}" @endif>
            @if ($group === 'price_dates')
                @if ($shown['who'].$shown['about'] !== '')<span class="k">@if ($shown['who'] !== ''){{ $shown['who'] }} · @endif{{ $shown['about'] }}</span>@endif
                <span class="v">{{ $shown['says'] }}</span>
            @else
                <span class="v">@if ($shown['who'] !== '')<b>{{ $shown['who'] }}</b> · @endif{{ $shown['says'] }}</span>
            @endif
            @foreach (array_filter([$shown['more'], $shown['note'], $shown['added'] ? $w['added'] : '']) as $small)
                <span class="s">{{ $small }}</span>
            @endforeach
        </{{ $may ? 'a' : 'div' }}>
        <span class="beside" lang="{{ $language }}" dir="{{ $dir }}">
            @if ($minute !== null && $sound !== null)
                <button type="button" class="minute" data-hear="{{ $line['start_ms'] }}" data-end="{{ $line['end_ms'] }}" aria-label="{{ $say('hear', ['time' => $minute]) }}">@include('madad.check.icon', ['icon' => 'play']){{ $minute }}</button>
            @elseif ($minute !== null)
                <span class="minute">{{ $minute }}</span>
            @elseif ($line['mine'])
                <span class="minute mine">{{ $say('added_you') }}</span>
            @endif
        </span>
        @if ($isAsked)
            @include('madad.check.question')
        @elseif ($line['waits'])
            <p class="held" lang="{{ $language }}" dir="{{ $dir }}">{{ $say('waits_price') }}</p>
        @endif
    @endif
</div>
