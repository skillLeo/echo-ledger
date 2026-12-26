{{-- It is with the other side. What was sent, what happened, and the two things the owner can still do. Picture 39. --}}
@php($waits = array_values(array_filter(array_keys($people), fn (string $person): bool => ($page->answerOf($person)['what'] ?? null) !== 'yes')))
<div class="two">
    <main class="main">
        <h1>{{ count($waits) === 1 ? $say('wait', ['person' => $people[$waits[0]]]) : $say('wait_all') }}</h1>
        <p class="t2">{{ $say($answer->isLate() ? 'wait_late' : 'wait_text') }}</p>
        @unless ($isAlone)
            <ul class="who-said">
                @foreach ($people as $person => $name)
                    @php($hasYes = ! in_array($person, $waits, true))
                    <li @class(['good' => $hasYes])>@include('madad.answer.icon', ['icon' => $hasYes ? 'check' : 'clock'])<b>{{ $name }}</b> <span>{{ $say($hasYes ? 'is_yes' : 'is_waiting') }}</span></li>
                @endforeach
            </ul>
        @endunless
        @include('madad.answer.paper', ['since' => $answer->sinceFirst()])
    </main>
    <aside class="aside"><div class="stay">
        @if ($send !== null && $page->version() > 1)
            <p>{{ $say('tell_text') }}</p>
            <a class="btn main" href="{{ $send }}">@include('madad.answer.icon', ['icon' => 'send'])<span>{{ $say('tell') }}</span></a>
        @endif
        <h2 @class(['gap' => $send !== null && $page->version() > 1])>{{ $say('happened') }}</h2>
        @include('madad.answer.happened')
        <a class="btn" href="{{ $here(['show' => 'change']) }}">@include('madad.answer.icon', ['icon' => 'pen'])<span>{{ $say('way_change_do') }}</span></a>
        <details class="back"><summary>{{ $say('take_back') }}</summary>
            <form method="post" action="{{ $here() }}">@csrf<input type="hidden" name="seen" value="{{ $seen }}"><p>{{ $say('take_back_text') }}</p>
                <button class="btn" name="do" value="take_back">{{ $say('take_back_do') }}</button></form>
        </details>
    </div></aside>
</div>
