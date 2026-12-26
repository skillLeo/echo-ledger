{{--
    The answer to a page after a call, for its owner (App\Http\Controllers\Madad\AnswerPageController). One screen for each state of
    the page: what the other side wants to change, a no, waiting, agreed, ended, and the owner's own changes. Whole without a
    script; the script writes the fair answer while they choose, and copies. Pictures 39 to 43 of the design. Every word of a page
    and of the other side is printed escaped.
--}}
@php
    $isAlone = count($people) === 1;
    $their = $isAlone ? array_values($people)[0] : '';
    $at = $screen === 'agreed' ? 4 : 3;
    $hasBar = in_array($screen, ['changes', 'change', 'line'], true);
@endphp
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
</head>
<body>
<div class="all">
    <header class="top">
        <span class="mark" aria-hidden="true">@include('madad.answer.icon', ['icon' => 'folder'])</span>
        <div class="who"><b><bdi>{{ $project }}</bdi></b></div>
        <div class="only">@include('madad.answer.icon', ['icon' => 'lock'])<span>{{ $say('only') }}</span></div>
        <a class="x" href="{{ $back }}" aria-label="{{ $say('shut') }}">@include('madad.answer.icon', ['icon' => 'close'])</a>
    </header>
    <nav class="steps" aria-label="{{ $say('steps') }}">
        <ol>
            @foreach ([$say('step_check'), $say('step_send'), $isAlone ? $say('step_answer', ['person' => $their]) : $say('step_answers'), $say($isAlone ? 'step_agreed' : 'step_agreed_all')] as $n => $name)
                <li @class(['was' => $n + 1 < $at || $screen === 'agreed', 'is' => $n + 1 === $at]) @if ($n + 1 === $at) aria-current="step" @endif><i aria-hidden="true">@if ($n + 1 < $at || $screen === 'agreed')@include('madad.answer.icon', ['icon' => 'check'])@else{{ $n + 1 }}@endif</i><span>{{ $name }}</span></li>
            @endforeach
        </ol>
    </nav>
    @if ($flash !== null)
        <p class="flash" role="status">@include('madad.answer.icon', ['icon' => 'check'])<span>{{ $say($flash, ['version' => (string) $page->version()]) }}</span></p>
    @endif
    @if ($no !== null && ($no->change === '' || $no->change === 'note' || $screen !== 'changes'))
        <p class="flash bad" role="alert" id="problem">@include('madad.answer.icon', ['icon' => 'warn'])<span>{{ $say($no->word, $no->with) }}</span></p>
    @endif
    @include('madad.answer.'.$screen)
</div>
@includeWhen(in_array($screen, ['changes', 'no'], true), 'madad.answer.script')
</body>
</html>
