{{-- Everybody said yes to the same page. Only the state of the page itself brings anybody here. Picture 42. --}}
<div class="two">
    <main class="main">
        <p class="ring" aria-hidden="true">@include('madad.answer.icon', ['icon' => 'checks'])</p>
        <h1 class="good">{{ $say($isAlone ? 'both_yes' : 'all_yes') }}</h1>
        <p class="t2">{{ $say('agreed_at', ['version' => (string) $page->version(), 'when' => $when($answer->lastAt())]) }}</p>
        @include('madad.answer.paper', ['since' => $page->version() > 1 ? $answer->sinceFirst() : []])
        <p class="t2">@include('madad.answer.icon', ['icon' => 'lock']) {{ $say('locked') }}</p>
    </main>
    <aside class="aside"><div class="stay">
        @if (($steps = $look->steps()) !== [])
            <h2>{{ $say('you_do') }}</h2>
            <ul class="todo">@foreach ($steps as $step)<li><b>{{ $step['says'] }}</b>@if ($step['day'] !== '')<small>{{ $step['day'] }}</small>@endif</li>@endforeach</ul>
        @endif
        @if ($sign !== null)
            <h2 @class(['gap' => $steps !== []])>{{ $say('sign') }}</h2>
            <p>{{ $say('sign_text') }}</p>
            <div class="acts to-sign"><a class="btn" href="{{ $sign['to'] }}">@include('madad.answer.icon', ['icon' => 'pen'])<span>{{ $say($sign['isMade'] ? 'sign_open' : 'sign_make') }}</span></a></div>
        @endif
        <h2 @class(['gap' => $steps !== [] || $sign !== null])>{{ $say('next_call') }}</h2>
        <p>{{ $say('next_call_text') }}</p>
        <h2 class="gap">{{ $say('happened') }}</h2>
        @include('madad.answer.happened')
        <div class="acts">
            @foreach (['pdf' => 'PDF', 'word' => 'Word'] as $type => $name)
                @if ($paper($type) !== null)<a class="btn" href="{{ $paper($type) }}" download>@include('madad.answer.icon', ['icon' => 'file'])<span>{{ $name }}</span></a>@endif
            @endforeach
            <a class="btn main" href="{{ $back }}">{{ $say('done') }}</a>
        </div>
    </div></aside>
</div>
