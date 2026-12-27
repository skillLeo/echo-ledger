{{--
    One line and what it should say: a field for each part of its value, or words when it has none. Or a new line. "Add this change"
    is the first button of its form, so Enter means it. "Say it" above it belongs to the other one. Picture 45 of the design.
--}}
@php
    $typed = $sheet['typed'];
    $is = fn (string $name): string => $typed[$name] ?? '';
    $asksFor = array_keys($sheet['fields']);
    // Beside offered answers the rest is for "Something else" only. It stays in view when something is missing in it.
    $other = $sheet['offered'] !== [] && $note === null ? ' other' : '';
    $isBad = fn (string ...$notes): string => in_array($note, $notes, true) ? ' aria-invalid="true" aria-describedby="note"' : '';
@endphp
<form id="edit" class="shut-it" method="post" action="{{ $here(['lang' => $language]) }}">
    @include('agreement.after.kept')
    <button class="pen" name="do" value="list" aria-label="{{ $say('close') }}">@include('agreement.after.icon', ['icon' => 'close'])</button>
</form>
<h1>{{ $say($sheet['isNew'] ? 'new_line' : 'different') }}</h1>
@unless ($sheet['isNew'])
    <p class="t2 now">{{ $sheet['about'] === '' ? '' : $sheet['about'].': ' }}<b>{{ $sheet['says'] }}</b></p>
@endunless
<form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
    @include('agreement.after.kept')
    @if ($note !== null)
        <p class="note" role="alert" id="note">{{ $say($note) }}</p>
    @endif
    @if ($sheet['isNew'])
        <fieldset class="why">
            <legend class="ask">{{ $say('what_is_it') }}</legend>
            @foreach (App\Services\Madad\Agreed\PageFields::GROUPS as $group)
                <label class="pick"><input type="radio" name="f[group]" value="{{ $group }}" required @checked($is('group') === $group)><span>{{ $say('is_'.$group) }}</span></label>
            @endforeach
        </fieldset>
        <label class="ask" for="f-text">{{ $say('few_words') }}</label>
        <textarea class="field" id="f-text" name="f[text]" rows="2" dir="auto" maxlength="{{ $letters }}" required aria-describedby="f-text-says"{!! $isBad('no_words', 'long', 'only_words', 'is_question') !!}>{{ $is('text') }}</textarea>
        <p class="t2" id="f-text-says">{{ $say('few_words_text') }}</p>
        <label class="ask" for="f-who">{{ $say('who_does') }}</label>
        <select class="field" id="f-who" name="f[who]"{!! $isBad('no_who') !!}>
            <option value="">{{ $say('nobody') }}</option>
            @foreach ($sheet['people'] as $id => $name)
                <option value="{{ $id }}" @selected($is('who') === (string) $id)>{{ $name }}</option>
            @endforeach
        </select>
        <div class="cells">
            <div><label class="ask" for="f-money">{{ $say('f_money') }}</label><input class="field" id="f-money" name="f[money]" type="text" inputmode="decimal" dir="ltr" autocomplete="off" maxlength="24" value="{{ $is('money') }}"{!! $isBad('bad_amount', 'no_value') !!}></div>
            <div><label class="ask" for="f-unit">{{ $say('f_unit') }}</label><select class="field" id="f-unit" name="f[unit]">
                @foreach ($sheet['units'] as $unit => $name)
                    <option value="{{ $unit }}" @selected($is('unit') === $unit)>{{ $name }}</option>
                @endforeach
            </select></div>
            <div><label class="ask" for="f-date">{{ $say('f_date') }}</label><input class="field" id="f-date" name="f[date]" type="date" value="{{ $is('date') }}"{!! $isBad('bad_day', 'no_value') !!}></div>
            <div><label class="ask" for="f-time">{{ $say('f_time') }}</label><input class="field" id="f-time" name="f[time]" type="time" value="{{ $is('time') }}"{!! $isBad('bad_time') !!}></div>
        </div>
    @elseif ($asksFor === [])
        <p>{{ $say('words_stay') }}</p>
    @endif
    @if ($sheet['offered'] !== [])
        <fieldset class="why">
            <legend class="ask">{{ $say($sheet['days'] ? 'pick_day' : 'pick_one') }}</legend>
            @foreach ($sheet['offered'] as $number => $one)
                <label class="pick"><input type="radio" name="f[offer]" value="{{ $number }}" required @checked($is('offer') === (string) $number)><span>{{ $one }}</span></label>
            @endforeach
            <label class="pick"><input type="radio" name="f[offer]" value="open" @checked($is('offer') === 'open')><span>{{ $say('leave_open') }}</span></label>
            <label class="pick"><input type="radio" name="f[offer]" value="other" @checked($is('offer') === 'other')><span>{{ $say('another_answer') }}</span></label>
        </fieldset>
    @endif
    <fieldset class="why{{ $other }}">
        <legend class="hear">{{ $say('no_kind') }}</legend>
        @foreach (['said', 'want'] as $why)
            <label class="pick"><input type="radio" name="f[why]" value="{{ $why }}" @required($sheet['offered'] === []) @checked($is('why') === $why)><span>{{ $say('kind_'.$why) }}</span></label>
        @endforeach
    </fieldset>
    @if ($asksFor !== [])
        <fieldset class="fields{{ $other }}">
            <legend class="ask">{{ $say('fix') }}</legend>
            @if (count(array_intersect($asksFor, ['money', 'percent'])) === 2)
                <p class="t2">{{ $say('one_is_enough') }}</p>
            @endif
            @foreach ($asksFor as $part)
                @if ($part === 'text')
                    <textarea class="field new" name="f[text]" rows="2" dir="auto" maxlength="{{ $letters }}" required aria-label="{{ $say('fix') }}"{!! $isBad('no_words', 'long', 'only_words', 'is_question', 'same_line') !!}>{{ $is('text') }}</textarea>
                @else
                    <label @class(['cell', 'alone' => count($asksFor) === 1])>
                        <span @class(['hear' => count($asksFor) === 1])>{{ $say('f_'.$part) }}</span>
                        @if ($part === 'money')
                            <span class="with" dir="ltr"><input class="field new" name="f[money]" type="text" inputmode="decimal" autocomplete="off" maxlength="24" value="{{ $is('money') }}"{!! $isBad('bad_amount', 'one_of_two', 'same_line') !!}><b>{{ $sheet['units'][$sheet['unit']] ?? $sheet['unit'] }}</b></span>
                        @elseif ($part === 'percent')
                            <span class="with" dir="ltr"><input class="field new" name="f[percent]" type="text" inputmode="numeric" autocomplete="off" maxlength="6" value="{{ $is('percent') }}"{!! $isBad('bad_percent', 'one_of_two', 'same_line') !!}><b>%</b></span>
                        @else
                            <input class="field new" name="f[{{ $part }}]" type="{{ $part }}" value="{{ $is($part) }}"{!! $isBad($part === 'date' ? 'bad_day' : 'bad_time', 'same_line') !!}>
                        @endif
                    </label>
                @endif
            @endforeach
        </fieldset>
    @endif
    @if ($sheet['conditions'] !== [] && ($asksFor !== [] || $sheet['isNew']))
        <details class="only{{ $other }}" @if (($typed['only_if'] ?? []) !== []) open @endif>
            <summary>@include('agreement.after.icon', ['icon' => 'link'])<span>{{ $say('only') }}</span></summary>
            @foreach ($sheet['conditions'] as $id => $condition)
                <label class="pick"><input type="checkbox" name="f[only_if][]" value="{{ $id }}" @checked(in_array($id, $typed['only_if'] ?? [], true))><span>{{ $condition }}</span></label>
            @endforeach
        </details>
    @endif
    @include('agreement.after.say-it', ['which' => $sheet['isNew'] ? '' : $sheet['which']])
    <div class="act">
        @if ($asksFor !== [] || $sheet['isNew'])
            <button class="btn main" name="do" value="put:{{ $sheet['which'] }}">@include('agreement.after.icon', ['icon' => 'plus'])<span>{{ $say($sheet['isAsked'] ? 'save_change' : 'add_change') }}</span></button>
        @endif
        @if ($note === 'is_question' || ($asksFor === [] && ! $sheet['isNew']))
            <button class="btn" name="do" value="question" formnovalidate>{{ $say('ask_it') }}</button>
        @endif
    </div>
    @if ($sheet['canGo'])
        <button class="btn" name="do" value="out:{{ $sheet['which'] }}">{{ $say('line_out') }}</button>
    @endif
</form>
