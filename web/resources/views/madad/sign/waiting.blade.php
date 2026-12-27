{{-- Signed by its owner: it is to be sent, it is with the other person, or that person asked for something else or said no. --}}
<div class="two">
    <main class="main">
        <h1>{{ $say(match (true) { $saidNo => 'said_no', $hasAnswer => 'asked_change', $isOut => 'waiting', default => 'you_signed' }, ['person' => $other]) }}</h1>
        <p class="t2">{{ $say('waiting_text') }}</p>
        @if ($hasAnswer && $answer !== null)
            <p class="to-answer"><a class="btn main" href="{{ $answer }}">{{ $say('step_check') }}</a></p>
        @endif
        @include('madad.sign.paper')
    </main>
    <aside class="aside"><div class="stay">
        <h2>{{ $say('code_to', ['address' => $codeTo]) }}</h2>
        <p class="t2">{{ $say('mail_hint', ['person' => $other]) }}</p>
        <form class="now" method="post" action="{{ $here }}">
            @csrf
            <label class="ask"><span>{{ $say('code_new') }}</span><input class="field" name="mail" type="email" dir="ltr" maxlength="254" autocomplete="off" required @if ($no?->field === 'mail') aria-invalid="true" aria-describedby="note" @endif></label>
            <button class="btn small now" name="do" value="mail">{{ $say('save') }}</button>
        </form>
        <div class="acts gap">
            @if (! $hasAnswer && $send !== null)
                <a class="btn main" href="{{ $send }}">@include('madad.sign.icon', ['icon' => 'send'])<span>{{ $say('go_send') }}</span></a>
            @endif
            @if ($isOut && ! $hasAnswer && $answer !== null)
                <a class="btn" href="{{ $answer }}">{{ $say('go_change') }}</a>
            @endif
            <a class="btn" href="{{ $back }}">{{ $say('done') }}</a>
        </div>
        @include('madad.sign.ways-back')
        @include('madad.sign.happened')
    </div></aside>
</div>
