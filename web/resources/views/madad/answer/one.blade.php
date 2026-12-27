{{--
    One change with its answer: what the page says now, struck through and with a minus, and what it would say, underlined and with a
    plus, so both are clear without a colour. Beside it, for the owner only, what the call says and what their own rules say.
--}}
@php
    $id = $one['id'];
    $chose = $chosen[$id] ?? '';
    $offered = $offers[$id] ?? [];
    $isBad = $no !== null && $no->change === $id;
    $said = $answer->saidOf($one['person'], $id, $language);
    $rules = $answer->rulesOf($one['person'], $id);
    $keeps = match ($one['kind']) {
        'add' => $say('keep_out'),
        default => $one['old'] !== '' && mb_strlen($one['old']) <= 34 ? $say('keep_old', ['old' => $one['old']]) : $say('keep'),
    };
    $was = fn (string $part): string => (string) ($offered[$part] ?? $one['typed'][$part] ?? '');
@endphp
<fieldset @class(['one', 'bad' => $isBad]) id="change-{{ $loop->index }}-{{ $loop->depth }}">
    <legend>{{ $one['kind'] === 'add' ? $say('new_line') : ($one['about'] !== '' ? $one['about'] : $say('says_now')) }}@if ($one['kind'] === 'add' && $one['about'] !== '') · {{ $one['about'] }}@endif</legend>
    <p class="t2">{{ $say('why_'.$one['why'], ['person' => $people[$one['person']]]) }}</p>
    @if ($one['isSpoken'])<p class="t2">{{ $say('by_voice', ['person' => $people[$one['person']]]) }}</p>@endif
    <div @class(['both', 'alone' => $one['old'] === ''])>
        @if ($one['old'] !== '')<div class="old"><small>{{ $say('before') }}</small><del><i aria-hidden="true">&minus;</i> {{ $one['old'] }}</del></div>@endif
        <div class="new"><small>{{ $say('after') }}</small>@if ($one['new'] !== '')<ins><i aria-hidden="true">+</i> {{ $one['new'] }}</ins>@else<span>{{ $say('goes') }}</span>@endif</div>
    </div>
    @if ($one['also'] !== [])
        <div class="note"><p>{{ $say('also_says') }}</p>
            @foreach ($one['also'] as $other => $text)<p lang="{{ $other }}" dir="auto">{{ $text }}</p>@endforeach
        </div>
    @endif
    @if ($one['does'] !== [])<p class="does">{{ implode(' · ', $one['does']) }}</p>@endif
    @foreach ($one['needs'] as $need)<p class="t2">{{ $say('only_if', ['what' => $need]) }}</p>@endforeach
    @if ($one['isWords'] && $one['kind'] !== 'remove')<p class="t2">{{ $say('exact_words') }}</p>@endif

    @if ($recording !== null || $rules !== [])
    <div class="secret">
        <p class="hush">@include('madad.answer.icon', ['icon' => 'lock'])<b>{{ $say('only') }}</b></p>
        @if ($recording === null)
            {{-- Which call it was is not known here: then nothing is said about it. --}}
        @elseif ($said === null)
            <p>{{ $say('call_words') }} <a href="{{ $recording }}" target="_blank" rel="noopener">{{ $say('listen') }}</a></p>
        @elseif (! $said['hasCall'])
            <p>{{ $say('call_none') }}</p>
        @else
            @foreach ([$said['new'], $said['old']] as $place)
                @if ($place !== null)
                    <p>{{ $say('call_said', ['what' => $place['says'], 'minute' => App\Services\Madad\Shown\Clock::at($place['start_ms'])]) }}
                        <a href="{{ $minute($place['start_ms']) }}" target="_blank" rel="noopener">{{ $say('listen') }}</a></p>
                    <blockquote dir="auto" @if ($place['lang'] !== null) lang="{{ $place['lang'] }}" @endif>“{{ $place['quote'] }}”</blockquote>
                    @unless ($place['sure'])<p class="care">{{ $say('call_unsure') }}</p>@endunless
                @endif
            @endforeach
            @if ($said['new'] === null && $said['old'] === null)<p>{{ $say('call_not') }}</p>@elseif ($said['new'] === null && $one['why'] === 'said' && $one['new'] !== '')<p>{{ $say('after') }}: {{ $say('call_not') }}</p>@endif
            @if ($said['until'] !== null)<p class="care">{{ $say('call_until', ['minute' => App\Services\Madad\Shown\Clock::at($said['until'])]) }}</p>@endif
        @endif
        @foreach ($rules as $rule)
            <p @class(['rule', 'care' => $rule['breaks']])>@include('madad.answer.icon', ['icon' => $rule['breaks'] ? 'warn' : 'lock'])<span><b>{{ $say($rule['breaks'] ? 'rule_breaks' : 'rule_limit') }}</b> <bdi>“{{ $rule['text'] }}”</bdi> {{ $say('rule_hidden') }}</span></p>
        @endforeach
    </div>
    @endif

    @if ($isBad)<p class="note" role="alert" @if ($no->word === 'breaks_rule') data-asks @endif>{{ $say($no->word, $no->with) }}</p>@endif
    <div class="ways">
        <label class="way"><input type="radio" name="a[{{ $id }}]" value="accept" required @checked($chose === 'accept')><span>{{ $say('accept') }}</span></label>
        <label class="way"><input type="radio" name="a[{{ $id }}]" value="keep" @checked($chose === 'keep')><span>{{ $keeps }}</span></label>
        @if ($one['fields'] !== [])
            <label class="way other"><input type="radio" name="a[{{ $id }}]" value="offer" @checked($chose === 'offer')><span>{{ $say('offer') }}</span></label>
            <div class="offer">
                <p><b>{{ $say('your_offer') }}</b>@if (in_array('money', $one['fields'], true) && in_array('percent', $one['fields'], true)) <span class="t2">{{ $say('one_is_enough') }}</span>@endif</p>
                <div class="cells">
                    @foreach ($one['fields'] as $part)
                        <label><span>{{ $say('f_'.$part) }}@if ($part === 'money') · <bdi>{{ $one['unit'] }}</bdi>@endif</span>
                            <input class="field" name="o[{{ $id }}][{{ $part }}]" value="{{ $was($part) }}" data-part="{{ $part }}" data-now="{{ $one['now'][$part] ?? '' }}" @if ($part === 'money') type="text" inputmode="decimal" dir="ltr" maxlength="24" data-unit="{{ $one['unit'] }}" @elseif ($part === 'percent') type="text" inputmode="numeric" dir="ltr" maxlength="6" @else type="{{ $part }}" @endif autocomplete="off" @if ($isBad && $chose === 'offer') aria-invalid="true" @endif></label>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</fieldset>
