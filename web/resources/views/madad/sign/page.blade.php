{{--
    An agreement to sign, for its owner (App\Http\Controllers\Madad\SignPageController): the names and the sentences, the whole paper
    with where each line comes from, the field to sign in, and later who signed. Whole without a script. Pictures 58 and 61 of the
    design. Every word that somebody typed is printed escaped; a drawing is drawn again by us from its points.
--}}
@php($at = match ($screen) { 'signed' => 4, 'waiting' => $isOut ? 3 : 2, default => 1 })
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
    <link rel="icon" href="data:,">
    @include('madad.answer.look')
    @include('madad.sign.look')
    @include('madad.sign.field-style')
</head>
<body>
<div class="all">
    <header class="top">
        <span class="mark" aria-hidden="true">@include('madad.sign.icon', ['icon' => 'folder'])</span>
        <div class="who"><b><bdi>{{ $project }}</bdi></b></div>
        <div class="only">@include('madad.sign.icon', ['icon' => 'lock'])<span>{{ $say('only') }}</span></div>
        <a class="x" href="{{ $back }}" aria-label="{{ $say('shut') }}">@include('madad.sign.icon', ['icon' => 'close'])</a>
    </header>
    @unless (in_array($screen, ['stop', 'ended', 'broken'], true))
        <nav class="steps" aria-label="{{ $say('steps') }}">
            <ol>
                @foreach ([$say('step_check'), $say('step_send'), $say('step_sign', ['person' => $other]), $say('step_signed')] as $n => $name)
                    <li @class(['was' => $n + 1 < $at || $screen === 'signed', 'is' => $n + 1 === $at]) @if ($n + 1 === $at) aria-current="step" @endif><i aria-hidden="true">@if ($n + 1 < $at || $screen === 'signed')@include('madad.sign.icon', ['icon' => 'check'])@else{{ $n + 1 }}@endif</i><span>{{ $name }}</span></li>
                @endforeach
            </ol>
        </nav>
    @endunless
    @if ($flash !== null)
        <p class="flash" role="status">@include('madad.sign.icon', ['icon' => 'check'])<span>{{ $say($flash) }}</span></p>
    @endif
    @if ($no !== null)
        <p class="flash bad" role="alert" id="note">@include('madad.sign.icon', ['icon' => 'warn'])<span>{{ $say($no->word, ['person' => $other]) }}</span></p>
    @endif
    @include('madad.sign.'.$screen)
    @if ($standing !== null)
        <form id="take-back" method="post" action="{{ $here }}">@csrf<input type="hidden" name="seen" value="{{ $standing }}"></form>
    @endif
</div>
@includeWhen($screen === 'read', 'madad.sign.field-script')
</body>
</html>
