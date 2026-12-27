{{-- One line and what the owner wants it to say: a field for each part of its value, or words when it has none. Or a new line. --}}
@php
    $was = fn (string $name): string => (string) ($sheet['typed'][$name] ?? '');
    $fields = array_keys($sheet['fields']);
    $isAsked = $sheet['offered'] !== [] || ($fields === [] && ! $sheet['isNew']);
@endphp
<form class="two" id="edit" method="post" action="{{ $here() }}">@csrf
    <input type="hidden" name="seen" value="{{ $seen }}">
    <input type="hidden" name="version" value="{{ $page->version() }}">
    <input type="hidden" name="list" value="{{ $list->json() }}">
    <main class="main">
        <h1>{{ $say($sheet['isNew'] ? 'add_line' : 'should_say') }}</h1>
        @unless ($sheet['isNew'])<p class="t2">{{ $say('says_now') }} <b>{{ implode(': ', array_filter([$sheet['about'], $sheet['says']])) }}</b></p>@endunless
        @if ($sheet['isNew'])
            <fieldset class="ways"><legend>{{ $say('what_is_it') }}</legend>
                @foreach (App\Services\Madad\Agreed\PageFields::GROUPS as $group)
                    <label class="way"><input type="radio" name="f[group]" value="{{ $group }}" required @checked($was('group') === $group)><span>{{ $say('is_'.$group) }}</span></label>
                @endforeach
            </fieldset>
            <label class="ask"><span>{{ $say('few_words') }}</span><textarea class="field" name="f[text]" rows="2" dir="auto" maxlength="{{ App\Services\Madad\Answering\AnswerPage::LETTERS }}" required>{{ $was('text') }}</textarea></label>
            <label class="ask"><span>{{ $say('who_does') }}</span><select class="field" name="f[who]"><option value="">{{ $say('nobody') }}</option>@foreach ($sheet['people'] as $id => $name)<option value="{{ $id }}" @selected($was('who') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
            <div class="cells">
                <label><span>{{ $say('f_money') }}</span><input class="field" name="f[money]" type="text" inputmode="decimal" dir="ltr" maxlength="24" autocomplete="off" value="{{ $was('money') }}"></label>
                <label><span>{{ $say('f_unit') }}</span><select class="field" name="f[unit]">@foreach ($sheet['units'] as $unit => $name)<option value="{{ $unit }}" @selected($was('unit') === $unit)>{{ $name }}</option>@endforeach</select></label>
                <label><span>{{ $say('f_date') }}</span><input class="field" name="f[date]" type="date" value="{{ $was('date') }}"></label>
                <label><span>{{ $say('f_time') }}</span><input class="field" name="f[time]" type="time" value="{{ $was('time') }}"></label>
            </div>
        @elseif ($isAsked)
            <p>{{ $say('open_question') }}</p>
        @elseif ($fields === ['text'])
            <label class="ask"><span>{{ $say('after') }}</span><textarea class="field" name="f[text]" rows="3" dir="auto" maxlength="{{ App\Services\Madad\Answering\AnswerPage::LETTERS }}" required>{{ $was('text') }}</textarea></label>
        @else
            @if (count(array_intersect($fields, ['money', 'percent'])) === 2)<p class="t2">{{ $say('one_is_enough') }}</p>@endif
            <div class="cells">
                @foreach ($fields as $part)
                    <label><span>{{ $say('f_'.$part) }}@if ($part === 'money') · <bdi>{{ $sheet['units'][$sheet['unit']] ?? $sheet['unit'] }}</bdi>@endif</span>
                        <input class="field" name="f[{{ $part }}]" value="{{ $was($part) }}" @if ($part === 'money') type="text" inputmode="decimal" dir="ltr" maxlength="24" @elseif ($part === 'percent') type="text" inputmode="numeric" dir="ltr" maxlength="6" @else type="{{ $part }}" @endif autocomplete="off"></label>
                @endforeach
            </div>
        @endif
    </main>
    <div class="bar">
        <button class="btn" name="do" value="change" formnovalidate>{{ $say('go_back') }}</button>
        @if ($sheet['canGo'])<button class="btn" name="do" value="out:{{ $sheet['which'] }}" formnovalidate>{{ $say('take_out') }}</button>@endif
        @unless ($isAsked)<button class="btn main" name="do" value="put:{{ $sheet['which'] }}">{{ $say('take_line') }}</button>@endunless
    </div>
</form>
