{{-- A page after a call behind its lock: from whom it is, and the last four digits of the reader's phone. None of its lines. --}}
@php($turn = fn (string $to): string => $address.'?'.http_build_query(['lang' => $to]))
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.after.head')
<body>
<div class="page">
    @include('agreement.after.top', ['isDrawn' => false])
    <main class="shut">
        <div class="key" aria-hidden="true">@include('agreement.after.icon', ['icon' => 'lock'])</div>
        <h1>{{ $say('lock') }}</h1>
        @if ($asks)
            <p class="t2" id="digits-text">{{ $say('lock_text') }}</p>
            <form method="post" action="{{ $turn($language) }}">
                @if ($note !== null)
                    <p class="note" role="alert" id="note">{{ $say($note) }}</p>
                @endif
                <span class="digits" dir="ltr">
                    <i></i><i></i><i></i><i></i>
                    <input name="digits" type="text" inputmode="numeric" autocomplete="off" maxlength="4" required aria-label="{{ $say('lock_text') }}" @if ($note !== null) aria-invalid="true" aria-describedby="note" @endif>
                </span>
                <button class="btn main" name="answer" value="digits">{{ $say('lock_open') }}</button>
            </form>
            <p class="t2">{{ $say('lock_note') }}</p>
        @else
            <p class="t2" role="alert">{{ $say($note) }}</p>
        @endif
    </main>
</div>
</body>
</html>
