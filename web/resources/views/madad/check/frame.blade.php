{{--
    A step of a page after a call for its owner: whose file it is, that nobody else sees it, and how far it is. The same frame as "Send".
    $at is the step it stands at: 0 before all of them, 1 Check. Everything that changes stands in #all, which the script swaps.
--}}
@php($hasUrdu = $language === 'ur' || in_array('ur', $check->languages(), true))
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="format-detection" content="telephone=no, date=no, address=no">
    <meta name="color-scheme" content="light dark">
    <title>{{ $say('title') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    @include('madad.check.look')
</head>
<body>
<div id="all" @class(['all', 'two' => $at === 1 || ($sides ?? false)]) @if ($polls ?? false) data-again="4000" @endif>
    <header class="top">
        <span class="mark" aria-hidden="true">@include('madad.check.icon', ['icon' => 'folder'])</span>
        <div class="who"><b><bdi>{{ $project }}</bdi></b><span>{{ $say('only') }}</span></div>
        <div class="only">@include('madad.check.icon', ['icon' => 'lock'])<span>{{ $say('only') }}</span></div>
        <a class="x" href="{{ $recording }}" aria-label="{{ $say('close') }}">@include('madad.check.icon', ['icon' => 'close'])</a>
    </header>
    @if ($at > 0)
        <nav class="steps">
            <ol>
                @foreach ([$say('step_check'), $say('step_send'), $say('step_answer', ['person' => $them]), $say('step_agreed')] as $n => $name)
                    <li @class(['is' => $n + 1 === $at]) @if ($n + 1 === $at) aria-current="step" @endif><i aria-hidden="true">{{ $n + 1 }}</i><span>{{ $name }}</span></li>
                @endforeach
            </ol>
            <span class="chip">@include('madad.check.icon', ['icon' => 'checks']){{ $say('kind') }}</span>
        </nav>
    @endif
    @yield('page')
</div>
<p id="failed" class="note over" role="alert" hidden>{{ $say('not_saved') }}</p>
<p id="signed-out" class="note over" role="alert" hidden>{{ $say('signed_out') }} <a href="">{{ $say('open_again') }}</a></p>
@if (($sound ?? null) !== null)
    <audio id="sound" preload="none" src="{{ $sound }}"></audio>
@endif
@include('madad.check.script')
</body>
</html>
