{{-- "What now?" after a call: what the call is best for, and the other ways. While the page is made it shows what was heard so far. --}}
@php
    [$which, $why] = $now;
    $reasons = ['private call' => 'why_private_call', 'private subject' => 'why_private_subject', 'no price, date or task' => 'why_nothing', 'only one side was recorded' => 'why_one_side', 'needs an official office to sign' => 'why_office',
        'you talked about signing' => 'why_signing', 'big amount' => 'why_big', 'price or date' => 'why_price', 'a task' => 'why_task'];
    $because = isset($reasons[$why]) ? $say($reasons[$why]) : '';
    $isReady = $state === 'ready' || ($state === 'failed' && $check->hasLines());
    // The first price that nothing is asked about, for the small picture of what the other person gets.
    $yes = (require resource_path('views/agreement/words.php'))[$language]['yes'];
    $price = $sheet === null ? null : array_find($check->lines(), static fn (array $line): bool => \App\Services\Madad\Checking\CheckPage::isReady($line) && isset($line['value']['money']));
    $quote = $language === 'ar' ? ['«', '»'] : ['“', '”'];
    // How many pages of the month are used: said here, before the owner checks the page, and nowhere after it.
    $used = $month['limit'] === null ? '' : $say('month_used', ['n' => $month['used'], 'of' => $month['limit']]);
    $fail = ['key' => 'fail_key', 'words' => 'fail_words', 'money' => 'fail_money', 'language' => 'fail_language', 'month' => $month['is_full'] ? 'month_full' : 'fail_wait'][$reason] ?? 'fail_wait';
@endphp
@extends('madad.check.frame', ['at' => 0, 'polls' => $state === 'waiting', 'sides' => $sheet !== null && $isReady])
@section('page')
<div class="body">
<main @class(['now', 'mid' => $sheet === null || ! $isReady])>
    @if ($no !== null)
        <p class="note" role="alert">{{ $say($no->word) }}</p>
    @endif
    @if ($notes !== null)
        @include('madad.check.month')
    @elseif ($state === 'none')
        <h1>{{ $say('now') }}</h1>
        <p class="t2 lead">{{ $say('start_text') }}</p>
        @if ($used !== '')
            <p class="t2 lead">{{ $used }}@if (! $month['is_counted']) {{ $say('month_takes') }}@endif</p>
        @endif
        @if ($canPress)
            <form method="post" action="{{ $here('.want') }}">@csrf<button class="btn main wide">{{ $say('start') }}</button></form>
        @endif
    @elseif ($state === 'who')
        <h1>{{ $say('whose') }}</h1>
        <p class="t2 lead">{{ $say('whose_text') }}</p>
        <div class="voices">
            @foreach ($voices as $voice)
                <form method="post" action="{{ $here('.want') }}" class="voice">
                    @csrf
                    <input type="hidden" name="voice" value="{{ $voice['voice'] }}">
                    @foreach ($voice['lines'] as $line)
                        <p dir="auto">{{ $quote[0] }}{{ $line['words'] }}{{ $quote[1] }} <span class="t2">{{ $clock($line['at_ms']) }}</span></p>
                    @endforeach
                    @if ($canPress)
                        <button class="btn">{{ $say('my_voice') }}</button>
                    @endif
                </form>
            @endforeach
        </div>
    @elseif ($state === 'waiting')
        <h1>{{ $say('making') }}</h1>
        <p class="t2 lead">{{ $say('leave') }}</p>
        @if ($used !== '')
            <p class="t2 lead">{{ $used }}</p>
        @endif
        @if ($reason === 'asked' || $reason === 'longer')
            <p class="note">{{ $say($reason === 'asked' ? 'asked_reason' : 'longer') }}</p>
        @endif
        <ol class="making">
            @foreach ([1, 2, 3] as $n)
                <li @class(['was' => $n < $heard['step'], 'is' => $n === $heard['step']])><i aria-hidden="true">@if ($n < $heard['step'])@include('madad.check.icon', ['icon' => 'check'])@else{{ $n }}@endif</i>{{ $say('making_'.$n) }}</li>
            @endforeach
        </ol>
        @if ($heard['lines'] !== [])
            <h2 class="small">{{ $say('heard') }}</h2>
            @if (! $heard['is_checked'])
                <p class="t2">{{ $say('heard_unchecked') }}</p>
            @endif
            <ul class="heard" aria-live="polite">
                @foreach ($heard['lines'] as $line)
                    <li><span class="t2 at">{{ $clock($line['at_ms']) }}</span><span dir="auto">@if ($line['by'] !== null)<b><bdi>{{ $line['by'] === 'me' ? $say('by_me') : $them }}</bdi></b> · @endif{{ $line['words'] }}</span></li>
                @endforeach
            </ul>
        @endif
    @else
        <h1>{{ $isReady ? $say('now') : $say('not_made') }}</h1>
        <p class="t2 lead">{{ $say($state === 'failed' ? $fail : 'now_text') }}@if ($state === 'failed' && $isReady) {{ $say('fail_part') }}@endif</p>
        @if ($used !== '')
            <p class="t2 lead">{{ $used }}</p>
        @endif
        @if ($state === 'failed' && $month['is_full'])
            <p class="note">{{ $month['limit'] === 0 ? $say('month_none') : $say('month_full_text', ['of' => $month['limit'], 'day' => $day($month['next']->copy()->addHours(12))]) }}</p>
        @elseif ($state === 'failed' && $canPress)
            <form method="post" action="{{ $here('.want') }}">@csrf<button class="btn">{{ $say('again') }}</button></form>
        @endif
        @if ($isReady)
            @if ($because !== '' && in_array($which, ['none', 'look', 'agreement'], true))
                <p class="note">{{ $because }}</p>
            @endif
            <div class="opts">
                <a @class(['opt', 'big', 'on' => $which === 'confirm']) href="{{ $here('.check', ['how' => null]) }}">
                    <span class="row1"><span class="pic" aria-hidden="true">@include('madad.check.icon', ['icon' => 'checks'])</span>@if ($which === 'confirm')<em>{{ $say('best') }}</em>@endif</span>
                    <span class="in"><b>{{ $say('confirm') }}</b><span class="t2">{{ $say('confirm_text', ['person' => $them]) }}</span></span>
                    <span class="sample" aria-hidden="true"><span>{{ $price === null ? '' : $sheet->answer(array_intersect_key($price['value'], ['money' => 0, 'unit' => 0]), $language) }}</span><span class="yes">@include('madad.check.icon', ['icon' => 'checks']){{ $yes }}</span></span>
                    @if ($which === 'confirm' && $because !== '')<span class="because">@include('madad.check.icon', ['icon' => 'ear']){{ $because }}</span>@endif
                </a>
                <div class="opt big off" aria-disabled="true">
                    <span class="row1"><span class="pic" aria-hidden="true">@include('madad.check.icon', ['icon' => 'sign'])</span></span>
                    <span class="in"><b>{{ $say('sign') }}</b><span>{{ $say('sign_text') }}</span></span>
                    <span class="sample" dir="ltr" aria-hidden="true"><svg class="pen" viewBox="0 0 150 40"><path d="M6 28c10-2 15-22 20-21 4 1-6 24-1 24 5-1 7-14 12-14 4 0-1 12 4 12s7-11 11-11c4 1 0 10 4 10 6 0 6-16 11-17 4 0-4 18 1 18 6 0 9-11 14-11 3 0 1 9 5 9 7 0 12-6 26-7 10-1 18 1 28-1"/></svg></span>
                    <span class="because">@include('madad.check.icon', ['icon' => 'clock']){{ $say('soon') }}</span>
                </div>
            </div>
            <div class="opts small">
                <a class="opt" href="{{ $here('.check', ['how' => 'pdf']) }}"><span class="pic" aria-hidden="true">@include('madad.check.icon', ['icon' => 'copy'])</span><span class="in"><b>{{ $say('copy') }}</b><span class="t2">{{ $say('copy_text') }}</span></span></a>
                <a @class(['opt', 'on' => $which === 'keep']) href="{{ $recording }}"><span class="pic" aria-hidden="true">@include('madad.check.icon', ['icon' => 'lock'])</span><span class="in">
                    @if ($which === 'keep')<em>{{ $say('best') }}</em>@endif
                    <b>{{ $say('keep') }}</b><span class="t2">{{ $which === 'keep' && $because !== '' ? $because : $say('keep_text') }}</span></span></a>
            </div>
        @endif
    @endif
</main>
@if ($sheet !== null && $isReady)
    <aside class="aside told">
        <div class="told-top"><span class="pic" aria-hidden="true">@include('madad.check.icon', ['icon' => 'ear'])</span><div><h2>{{ $say('heard_all') }}</h2><p class="t2">{{ $say('heard_in') }}</p></div></div>
        @foreach ($sheet->groups() as $group)
            <section class="{{ $group['group'] }}">
                <h3>{{ $group['title'] }}</h3>
                @foreach ($group['rows'] as ['line' => $line, 'shown' => $shown, 'isReady' => $isSure])
                    <div class="told-line">
                        <p dir="{{ \App\Services\Madad\Checking\CheckWords::isRightToLeft($sheet->language) ? 'rtl' : 'ltr' }}">@if (! $isSure)<span class="t2">{{ $sheet->name($line, $sheet->language) }}</span><span class="open-ask">{{ $say('has_question') }}</span>@elseif ($group['group'] === 'price_dates')@if ($shown['about'] !== '')<span class="t2">{{ $shown['about'] }}</span>@endif<b>{{ $shown['says'] }}</b>@else @if ($shown['who'] !== '')<b>{{ $shown['who'] }}</b> · @endif{{ $shown['says'] }}@endif</p>
                        @if ($line['start_ms'] !== null)@include('madad.check.minute')@endif
                    </div>
                @endforeach
            </section>
        @endforeach
        @if ($old !== null)
            <section class="ask">
                <h3 class="with">@include('madad.check.icon', ['icon' => 'clock']){{ $say('still_open') }}</h3>
                <p><b>{{ $old['names'][$language] ?? $old['names']['en'] ?? array_values($old['names'])[0] }}</b></p>
                <p dir="auto">{{ $quote[0] }}{{ $old['quote'] }}{{ $quote[1] }}</p>
                @if (! $old['checked'])
                    <p class="t2">{{ $say('old_unchecked') }}</p>
                @endif
                <p class="t2">{{ $day($old['at']) }} <a class="minute" href="{{ $moment($old['call'], $old['start_ms']) }}" target="_blank" rel="noopener" aria-label="{{ $say('hear', ['time' => $clock($old['start_ms'])]) }}">@include('madad.check.icon', ['icon' => 'play'])<bdi>{{ $clock($old['start_ms']) }}</bdi></a></p>
            </section>
        @endif
    </aside>
@endif
</div>
@endsection
