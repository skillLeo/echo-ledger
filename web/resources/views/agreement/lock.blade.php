{{-- A page after a call behind its lock: from whom it is, and the last four digits of the reader's phone. None of its lines. --}}
@php($here = fn (array $query): string => $address.'?'.http_build_query($query))
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.head')
<body>
<div class="p">
    @include('agreement.top')
    <main class="end">
        <div class="shut" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6.5 11h11v9h-11zM8.5 11V7.5a3.5 3.5 0 0 1 7 0V11"/></svg></div>
        <h1>{{ $say('lock') }}</h1>
        @if ($asks)
            <p class="t2 tight">{{ $say('lock_text') }}</p>
            <form class="four" method="post" action="{{ $here(['lang' => $language]) }}">
                @if ($note !== null)
                    <p class="note" role="alert">{{ $say($note) }}</p>
                @endif
                <span class="digits" dir="ltr">
                    <i></i><i></i><i></i><i></i>
                    <input name="digits" type="text" inputmode="numeric" autocomplete="off" maxlength="4" required aria-label="{{ $say('lock_text') }}">
                </span>
                <button class="btn main" name="answer" value="digits">{{ $say('lock_open') }}</button>
            </form>
            <p class="small">{{ $say('lock_note') }}</p>
        @else
            <p class="t2" role="alert">{{ $say($note) }}</p>
        @endif
    </main>
</div>
</body>
</html>
