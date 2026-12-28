{{--
    The frame of a step of a page after a call for its owner: whose file it is, that nobody else sees it, and how far it is.
    $at is the step it stands at: 1 Check, 2 Send, 3 they answer, 4 all agreed.
--}}
<header class="top">
    <span class="mark" aria-hidden="true">@include('madad.send.icon', ['icon' => 'folder'])</span>
    <div class="who"><b><bdi>{{ $project }}</bdi></b><span>{{ $say('only') }}</span></div>
    <div class="only">@include('madad.send.icon', ['icon' => 'lock'])<span>{{ $say('only') }}</span></div>
    <a class="x" href="{{ $inWindow ? \App\Http\Middleware\OwnWindow::CLOSED : $back }}" aria-label="{{ $say('close') }}">@include('madad.send.icon', ['icon' => 'close'])</a>
</header>
<nav class="steps">
    <ol>
        @foreach ([$say('step_check'), $say('step_send'), count($waiting) === 1 ? $say('step_answer', ['person' => $waiting[0]['first']]) : $say('step_answers'), count($waiting) === 1 ? $say('step_agreed') : $say('step_agreed_all')] as $n => $name)
            <li @class(['was' => $n + 1 < $at, 'is' => $n + 1 === $at]) @if ($n + 1 === $at) aria-current="step" @endif><i aria-hidden="true">@if ($n + 1 < $at)@include('madad.send.icon', ['icon' => 'check'])@else{{ $n + 1 }}@endif</i><span>{{ $name }}</span></li>
        @endforeach
    </ol>
    <span class="chip">@include('madad.send.icon', ['icon' => 'checks']){{ $say('kind') }}</span>
</nav>
