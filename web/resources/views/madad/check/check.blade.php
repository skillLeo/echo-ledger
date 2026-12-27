{{--
    "Check": the white page as the other person will read it, in their language, and beside it what only its owner sees: the minute of
    each line, the one open question, what was not said and what was left out. A tap on a line opens it.
--}}
@php
    $isSent = $check->isSent();
    $may = $canPress && ! $isSent;
    $seeDir = \App\Services\Madad\Checking\CheckWords::isRightToLeft($see) ? 'rtl' : 'ltr';
    $w = $sheet->words;
    $waiting = $check->waiting();
    $added = array_any($check->lines(), static fn (array $line): bool => $line['tag']);
    $error = static fn (string $field): bool => $no?->field === $field;
    $out = array_values(array_filter($check->lines(), static fn (array $line): bool => $line['out']));
    $notSaid = $may ? $check->notSaid() : [];
    $leftOut = $isSent ? [] : $check->leftOut();
    $quote = $language === 'ar' ? ['«', '»'] : ['“', '”'];
    $first = \Illuminate\Support\Str::before($them, ' ');
@endphp
@extends('madad.check.frame', ['at' => 1])
@section('page')
<div class="body">
    <main class="desk">
        <div class="intro">
            <div>
                <h1>{{ $say('check') }}</h1>
                <p class="t2">{{ $isSent ? $say('sent_text', ['person' => $first]) : $say('check_text', ['person' => $first]) }}</p>
            </div>
            @if (count($check->languages()) > 1)
                <div class="tabs" role="group" aria-label="{{ $say('see_in') }}">
                    @foreach ($check->languages() as $n => $one)
                        <a @class(['tab', 'on' => $one === $see]) data-stay href="{{ $here('.check', ['see' => $one]) }}" @if ($one === $see) aria-current="true" @endif><span lang="{{ $one }}">{{ ['en' => 'English', 'ar' => 'العربية', 'ur' => 'اردو'][$one] }}</span> · <bdi>{{ $n === 0 ? $say('you') : $first }}</bdi></a>
                    @endforeach
                </div>
            @endif
        </div>
        @if ($no !== null && $no->field === null)
            <p class="note" role="alert">{{ $say($no->word) }}</p>
        @elseif ($check->refused() !== null)
            <p class="note" role="alert">{{ $say(\App\Services\Madad\Checking\CannotCheck::by(new \App\Services\Madad\Agreed\Refused($check->refused()))->word) }}</p>
        @endif
        @if ($question !== null && $question['id'] === '' && $may)
            <section class="ask top-ask" data-question>
                <p class="count">{{ $say('count', ['n' => $question['n'], 'of' => $question['of']]) }}</p>
                <h2>{{ $say('ask_person') }}</h2>
                <p>{{ $say('ask_person_text') }}</p>
                <div class="acts">
                    @foreach ($check->people() as $name)
                        @include('madad.check.press', ['do' => 'person', 'fields' => ['name' => $name], 'text' => $name, 'class' => 'btn'])
                    @endforeach
                </div>
                <form method="post" action="{{ $here('.change') }}" class="row">
                    @csrf
                    <input type="hidden" name="do" value="person">
                    <label><span>{{ $say('name') }}</span><input class="field" name="name" dir="auto" maxlength="80" autocomplete="off" value="{{ is_string($typed['name'] ?? null) ? $typed['name'] : '' }}" @if ($error('name')) aria-invalid="true" @endif></label>
                    <button class="btn">{{ $say('take_name') }}</button>
                </form>
            </section>
        @endif
        <article class="paper" lang="{{ $see }}" dir="{{ $seeDir }}">
            <h2 class="h1">{{ str_replace(':person', $them, $w['is_right']) }}</h2>
            <p class="p2">{{ $sheet->call() }}</p>
            @foreach ($sheet->groups() as $group)
                <section class="group {{ $group['group'] }}">
                    <div class="head"><h3>{{ $group['title'] }}</h3>@if ($group['group'] === 'price_dates')<span class="needs">{{ $w['needs_yes'] }}</span>@endif</div>
                    @foreach ($group['rows'] as $row)
                        @include('madad.check.line', $row + ['group' => $group['group']])
                    @endforeach
                </section>
            @endforeach
            <p class="p2 by">{{ str_replace(':name', (string) auth()->user()->name, $w['by']) }} {{ $w['free'] }}</p>
        </article>
        @if ($add !== '' && $may)
            @include('madad.check.add')
        @elseif ($may)
            <a class="btn plain add" data-stay href="{{ $here('.check', ['add' => 'new']) }}#edit">@include('madad.check.icon', ['icon' => 'plus']){{ $say('add_line') }}</a>
        @endif
    </main>
    <aside class="aside">
        <h2>{{ $say('before') }}</h2>
        @if ($old !== null && $may)
            @php($names = $old['names'])
            <section class="part ask">
                <h3>{{ $say('one_question') }}</h3>
                <p><b>{{ $say('old_open', ['what' => $names[$language] ?? $names['en'] ?? array_values($names)[0]]) }}</b></p>
                <p>{{ $say('old_text', ['person' => $first, 'day' => $day($old['at']), 'quote' => $old['quote']]) }}</p>
                @if (! $old['checked'])
                    <p class="t2">{{ $say('old_unchecked') }}</p>
                @endif
                <p><a class="minute" href="{{ $moment($old['call'], $old['start_ms']) }}" target="_blank" rel="noopener" aria-label="{{ $say('hear', ['time' => $clock($old['start_ms'])]) }}">@include('madad.check.icon', ['icon' => 'play'])<bdi>{{ $clock($old['start_ms']) }}</bdi></a></p>
                <div class="acts">
                    @include('madad.check.press', ['do' => 'ask', 'id' => $old['id'], 'text' => $say('ask_for_day', ['person' => $first]), 'class' => 'btn main'])
                    @include('madad.check.press', ['do' => 'leave', 'id' => $old['id'], 'text' => $say('leave_out')])
                </div>
            </section>
        @endif
        @if ($notSaid !== [])
            <section class="part">
                <h3>{{ $say('not_said') }}</h3>
                <p class="t2">{{ $say('not_said_text') }}</p>
                @foreach ($notSaid as $one)
                    <div class="item">
                        <p>{{ $one[$language] }}</p>
                        <div class="acts">
                            @include('madad.check.press', ['do' => 'ask', 'id' => 'not_said:'.$one['id'], 'text' => $say('ask_them', ['person' => $first])])
                            <a class="btn" data-stay href="{{ $here('.check', ['add' => 'not_said:'.$one['id']]) }}#edit">{{ $say('i_add') }}</a>
                        </div>
                    </div>
                @endforeach
            </section>
        @endif
        @if ($leftOut !== [])
            <section class="part">
                <h3>{{ $say('left_out') }}</h3>
                @foreach ($leftOut as $row)
                    <div class="item side">
                        @include('madad.check.icon', ['icon' => $row['words'] === null ? 'lock' : 'ask'])
                        <div>
                            @if ($row['words'] === null)
                                <p>{{ $say('left_private') }}</p><p class="t2">{{ $say('left_private_text') }}</p>
                            @else
                                <p dir="auto">{{ $quote[0] }}{{ $row['words'] }}{{ $quote[1] }}</p><p class="t2">{{ $clock($row['start_ms']) }} · {{ $asks($row['why'], $language) }}</p>
                            @endif
                        </div>
                        @if ($row['words'] !== null && $may)
                            <a class="btn" data-stay href="{{ $here('.check', ['add' => $row['id']]) }}#edit">{{ $say('put_in') }}</a>
                        @endif
                    </div>
                @endforeach
            </section>
        @endif
        @if ($out !== [])
            <section class="part">
                <h3>{{ $say('you_left') }}</h3>
                @foreach ($out as $line)
                    <div class="item side"><p dir="auto">{{ $sheet->name($line, $language) }}@if ($line['value'] !== []) <span class="t2">{{ $sheet->answer($line['value'], $language) }}</span>@endif</p>
                        @if ($may)@include('madad.check.press', ['do' => 'back', 'id' => $line['id'], 'text' => $say('put_back')])@endif</div>
                @endforeach
            </section>
        @endif
        @if (($old === null || ! $may) && $notSaid === [] && $leftOut === [] && $out === [])
            <p class="t2 part">{{ $isSent ? $say('sent') : $say('nothing_left') }}</p>
        @endif
    </aside>
</div>
<footer class="bar">
    <a class="btn turn" href="{{ $here('', ['see' => null]) }}">@include('madad.check.icon', ['icon' => 'back']){{ $say('back') }}</a>
    @if ($isSent)
        <p class="says">{{ $say('sent') }}</p>
        <a class="btn main" href="{{ $send }}">{{ $say('see_send') }}</a>
    @else
        <p @class(['says', 'warn' => $waiting > 0])>@if ($waiting === 0)@include('madad.check.icon', ['icon' => 'shield'])@endif<span>{{ $waiting === 0 ? $say($added ? 'some_added' : 'all_from_calls') : ($waiting === 1 ? $say('stay_1') : $say('stay_many', ['n' => $waiting])) }}</span></p>
        @if ($canPress)
            <form method="post" action="{{ $here('.next') }}" data-go>
                @csrf
                @if ($seen !== null)<input type="hidden" name="seen" value="{{ $seen }}">@endif
                <button class="btn main turn" @disabled($seen === null || ($question !== null && $question['id'] === ''))>@include('madad.check.icon', ['icon' => 'next']){{ $say('next') }}</button>
            </form>
        @endif
    @endif
</footer>
@endsection
