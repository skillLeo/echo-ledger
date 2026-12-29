{{-- One line of the white page. Its words are those the other person will read; the minute and the question stand outside of them. --}}
@php
    $isAsked = $question !== null && $question['id'] === $line['id'] && $edit === '' && $may;
    $isOpen = $edit === $line['id'] && $may;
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
                @if ($group === 'tasks')<span class="face" aria-hidden="true">{{ $shown['who'] === '' ? '?' : mb_strtoupper(mb_substr(trim($shown['who'], "\u{2068}\u{2069} "), 0, 1)) }}</span>@endif
                <span class="v">@if ($shown['who'] !== '')<b>{{ $shown['who'] }}</b> · @endif{{ $shown['says'] }}</span>
            @endif
            @foreach (array_filter([$shown['more'], $shown['note'], $shown['added'] ? $w['added'] : '']) as $small)
                <span class="s">{{ $small }}</span>
            @endforeach
        </{{ $may ? 'a' : 'div' }}>
        <span class="beside" lang="{{ $language }}" dir="{{ $dir }}">
            @if ($line['start_ms'] !== null)
                @include('madad.check.minute')
            @elseif ($line['mine'])
                <span class="minute mine">{{ $say('added_you') }}</span>
            @endif
        </span>
        @if ($line['only_you'] !== [] && $may)
            {{-- What was said about it. The person who gets the page never sees this. --}}
            <div class="yours" lang="{{ $language }}" dir="{{ $dir }}">
                <span class="eyes">@include('madad.check.icon', ['icon' => 'lock'])<span>{{ $say('only') }}</span></span>
                @foreach ($line['only_you'] as $said)
                    <p dir="auto">{{ $said }}</p>
                @endforeach
            </div>
        @endif
        @if ($isAsked)
            @include('madad.check.question')
        @elseif ($line['waits'])
            <p class="held" lang="{{ $language }}" dir="{{ $dir }}">{{ $say('waits_price') }}</p>
        @elseif (! $isReady && $may)
            <p class="held" lang="{{ $language }}" dir="{{ $dir }}">{{ $say('has_question') }}</p>
        @elseif ($may && ($line['gift'] === 'in_price' || $check::canBeInPrice($line)))
            {{-- Something free stands there with its name alone. Only this tap says that it is in the price. --}}
            <div class="gift" lang="{{ $language }}" dir="{{ $dir }}">
                @include('madad.check.press', ['do' => $line['gift'] === 'said' ? 'in_price' : 'as_said', 'id' => $line['id'], 'fields' => ['is' => $check->seen($line)], 'text' => $say($line['gift'] === 'said' ? 'in_price' : 'as_said'), 'class' => 'link'])
            </div>
        @endif
    @endif
</div>
