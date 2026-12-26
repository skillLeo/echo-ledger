{{-- "What now?" after a call: what the call is best for, and the other ways. While the page is made it shows what was heard so far. --}}
@php
    [$which, $why] = $now;
    $reasons = ['private call' => 'why_private_call', 'private subject' => 'why_private_subject', 'no price, date or task' => 'why_nothing', 'only one side was recorded' => 'why_one_side', 'needs an official office to sign' => 'why_office',
        'you talked about signing' => 'why_signing', 'big amount' => 'why_big', 'price or date' => 'why_price', 'a task' => 'why_task'];
    $because = isset($reasons[$why]) ? $say($reasons[$why]) : '';
    $isReady = $state === 'ready' || ($state === 'failed' && $check->hasLines());
    $fail = ['key' => 'fail_key', 'words' => 'fail_words', 'money' => 'fail_money'][$reason] ?? 'fail_wait';
@endphp
@extends('madad.check.frame', ['at' => 0, 'polls' => $state === 'waiting', 'sound' => null])
@section('page')
<main class="now">
    @if ($no !== null)
        <p class="note" role="alert">{{ $say($no->word) }}</p>
    @endif
    @if ($state === 'none')
        <h1>{{ $say('now') }}</h1>
        <p class="t2 lead">{{ $say('start_text') }}</p>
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
                        <p dir="auto">“{{ $line['words'] }}” <span class="t2">{{ $clock($line['at_ms']) }}</span></p>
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
            <ul class="heard" aria-live="polite">
                @foreach ($heard['lines'] as $line)
                    <li><span class="t2 at">{{ $clock($line['at_ms']) }}</span><span dir="auto">@if ($line['by'] !== null)<b><bdi>{{ $line['by'] === 'me' ? $say('by_me') : $them }}</bdi></b> · @endif{{ $line['words'] }}</span></li>
                @endforeach
            </ul>
        @endif
    @else
        <h1>{{ $isReady ? $say('now') : $say('not_made') }}</h1>
        <p class="t2 lead">{{ $say($state === 'failed' ? $fail : 'now_text') }}@if ($state === 'failed' && $isReady) {{ $say('fail_part') }}@endif</p>
        @if ($state === 'failed' && $canPress)
            <form method="post" action="{{ $here('.want') }}">@csrf<button class="btn">{{ $say('again') }}</button></form>
        @endif
        @if ($isReady)
            @if ($because !== '' && in_array($which, ['none', 'look', 'agreement'], true))
                <p class="note">{{ $because }}</p>
            @endif
            <div class="opts">
                <a @class(['opt', 'on' => $which === 'confirm']) href="{{ $here('.check', ['how' => null]) }}">
                    <span class="pic" aria-hidden="true">@include('madad.check.icon', ['icon' => 'checks'])</span>
                    <span class="in">
                        @if ($which === 'confirm')<em>{{ $say('best') }}</em>@endif
                        <b>{{ $say('confirm') }}</b><span class="t2">{{ $say('confirm_text', ['person' => $them]) }}</span>
                        @if ($which === 'confirm' && $because !== '')<span class="because">{{ $because }}</span>@endif
                    </span>
                </a>
                <div class="opt off" aria-disabled="true">
                    <span class="pic" aria-hidden="true">@include('madad.check.icon', ['icon' => 'sign'])</span>
                    <span class="in"><b>{{ $say('sign') }}</b><span>{{ $say('sign_text') }}</span><span class="because">{{ $say('soon') }}</span></span>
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
@endsection
