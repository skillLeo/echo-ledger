{{-- The one open question, in its line, with everything it needs to be answered by one tap. --}}
@php
    $ask = $question['ask'];
    $isDay = $ask === 'ask two days are possible';
    $isWho = $ask === 'ask who does it';
    $isBroken = $ask === \App\Services\Madad\Checking\CheckPage::BROKEN;
    $picks = $question['options'];
    $isPick = $isDay || in_array($ask, ['ask two readings of the amount', 'ask which money was meant', 'ask a part of which price', 'ask two answers in the call'], true);
    $id = $line['id'];
    $isWhole = $ask === \App\Services\Madad\Checking\CheckPage::WHOLE;
    // The words of the line as its owner reads them, whichever language of the page is shown.
    $in = static fn (array $words): string => $words[$language] ?? $words['en'] ?? array_values($words)[0] ?? '';
    $wording = implode(': ', array_filter([$in($line['label']), $in($line['text']), $sheet->answer($line['value'], $language)]));
    $seen = $check->seen($line);
@endphp
<section class="ask" data-question lang="{{ $language }}" dir="{{ $dir }}">
    <p class="count">{{ $say('count', ['n' => $question['n'], 'of' => $question['of']]) }}</p>
    <h4>{{ $isWhole ? $say('ask_whole') : $asks($ask, $language, $line) }}</h4>
    @if ($line['quote'] !== '')<p class="heard-as" dir="auto">“{{ $line['quote'] }}”</p>@endif
    @if ($ask === \App\Services\Madad\Agreed\Draft\Problem::BothLanguages->value)
        {{-- The page shows one language at a time, and the tap lets both out: so both are read here. --}}
        @foreach (array_keys([...$line['label'], ...$line['text']]) as $one)
            <p class="v" lang="{{ $one }}" dir="{{ $one === 'en' ? 'ltr' : 'rtl' }}"><span class="s">{{ ['en' => 'English', 'ar' => 'العربية', 'ur' => 'اردو'][$one] }}</span><br>@if (($line['label'][$one] ?? '') !== '')<b>{{ $line['label'][$one] }}{{ ($line['text'][$one] ?? '') === '' ? '' : ':' }}</b> @endif{{ $line['text'][$one] ?? '' }}</p>
        @endforeach
    @endif
    @if ($isWhole)
        <dl class="parts">
            @foreach ($question['parts'] as $part => $is)
                <dt>{{ $asks($part, $language, $line) }}</dt>
                <dd><mark dir="auto">{{ match (true) {
                    is_array($is) => $sheet->answer($is, $language),
                    is_string($is) => $is === 'me' ? $say('me') : $them,
                    $part === 'ask which money was meant' => $sheet->answer($line['value'], $language),
                    default => $wording,
                } }}</mark></dd>
            @endforeach
        </dl>
    @endif
    <div class="acts">
        @if ($isWhole)
            @include('madad.check.press', ['do' => 'right', 'id' => $id, 'fields' => ['is' => $seen], 'text' => $say('yes'), 'class' => 'btn main'])
        @elseif ($isWho)
            @include('madad.check.press', ['do' => 'who', 'id' => $id, 'fields' => ['ask' => $ask, 'who' => 'me', 'is' => $seen], 'text' => $say('me')])
            @include('madad.check.press', ['do' => 'who', 'id' => $id, 'fields' => ['ask' => $ask, 'who' => 'them', 'is' => $seen], 'text' => $them])
        @elseif ($isBroken)
            <a class="btn" data-stay href="{{ $here('.check', ['edit' => $id]) }}#line-{{ $id }}">{{ $say('change') }}</a>
        @elseif ($isPick)
            @foreach ($picks as $n => $value)
                @include('madad.check.press', ['do' => 'pick', 'id' => $id, 'fields' => ['ask' => $ask, 'n' => $n, 'is' => \App\Services\Madad\Checking\CheckPage::sign($value), 'line' => $seen], 'text' => $sheet->answer($value, $language)])
            @endforeach
        @elseif (\App\Services\Madad\Checking\CheckPage::isYes($ask))
            @include('madad.check.press', ['do' => 'yes', 'id' => $id, 'fields' => ['ask' => $ask, 'is' => $seen], 'text' => $say('yes')])
        @else
            <a class="btn" data-stay href="{{ $here('.check', ['edit' => $id]) }}#line-{{ $id }}">{{ $say('change') }}</a>
            @include('madad.check.press', ['do' => 'yes', 'id' => $id, 'fields' => ['ask' => $ask, 'is' => $seen], 'text' => $say('as_it_is')])
        @endif
        @if ($isDay)
            <details class="more" @if ($error('date')) open @endif>
                <summary class="btn">{{ $say('another_day') }}</summary>
                <form method="post" action="{{ $here('.change') }}" class="row">
                    @csrf
                    <input type="hidden" name="do" value="day"><input type="hidden" name="id" value="{{ $id }}"><input type="hidden" name="ask" value="{{ $ask }}"><input type="hidden" name="is" value="{{ $seen }}">
                    <label><span>{{ $say('date') }}</span><input class="field" type="date" name="date" required @if ($error('date')) aria-invalid="true" @endif></label>
                    <button class="btn">{{ $say('take_day') }}</button>
                    @if ($error('date'))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
                </form>
            </details>
            @include('madad.check.press', ['do' => 'no_day', 'id' => $id, 'fields' => ['ask' => $ask, 'is' => $seen], 'text' => $say('no_day_button')])
        @endif
    </div>
    <div class="acts quiet">
        @if ($isWhole || $isPick && ! $isDay || \App\Services\Madad\Checking\CheckPage::isYes($ask))<a class="link" data-stay href="{{ $here('.check', ['edit' => $id]) }}#line-{{ $id }}">{{ $say($isPick ? 'another' : 'change') }}</a>@endif
        @include('madad.check.press', ['do' => 'out', 'id' => $id, 'text' => $say('leave_out'), 'class' => 'link'])
    </div>
</section>
