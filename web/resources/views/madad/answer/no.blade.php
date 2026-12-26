{{-- Somebody said no: why, in their own words, and three ways to go on. Nothing here says "refused". Picture 41. --}}
@php($sayNo = $answer->whoSaid('no'))
<div class="two">
    <main class="main">
        @foreach ($sayNo as $person)
            @php($why = $page->answerOf($person))
            @php($reason = (int) array_search($why['data']['reason'], App\Services\Madad\Agreed\Page::REASONS, true))
            <{{ $loop->first ? 'h1' : 'h2' }}>{{ $say('no_'.$reason, ['person' => $people[$person]]) }}</{{ $loop->first ? 'h1' : 'h2' }}>
            <p class="t2">{{ $say('no_at', ['when' => $when($why['at'])]) }}</p>
            @if (($why['data']['words'] ?? '') !== '')<blockquote class="words" dir="auto">“{{ $why['data']['words'] }}”</blockquote>@endif
        @endforeach
        @if ($asked !== [])
            <section class="part"><h2>{{ $say('also_asks') }}</h2>
                @foreach ($asked as $one)<p>{{ $people[$one['person']] }} · {{ $one['about'] }} <span class="both small">@if ($one['old'] !== '')<del><i aria-hidden="true">&minus;</i> {{ $one['old'] }}</del>@endif @if ($one['new'] !== '')<ins><i aria-hidden="true">+</i> {{ $one['new'] }}</ins>@endif</span></p>@endforeach
            </section>
        @endif
        <h2 class="gap">{{ $say('what_now') }}</h2>
        <section class="go"><div><b>{{ $say('way_call') }}</b><p class="t2">{{ $say('way_call_text') }}</p></div>
            <a class="btn" href="{{ $back }}">@include('madad.answer.icon', ['icon' => 'call'])<span>{{ $say('way_call_do') }}</span></a></section>
        @if ($answer->whoSaid('changes') === [])
            <section class="go"><div><b>{{ $say('way_change') }}</b><p class="t2">{{ $say('way_change_text', ['version' => (string) ($page->version() + 1), 'old' => (string) $page->version()]) }}</p></div>
                <a class="btn" href="{{ $here(['show' => 'change']) }}">@include('madad.answer.icon', ['icon' => 'pen'])<span>{{ $say('way_change_do') }}</span></a></section>
        @endif
        <form class="go" method="post" action="{{ $here() }}">@csrf<input type="hidden" name="seen" value="{{ $seen }}">
            <div><b>{{ $say('way_close') }}</b><p class="t2">{{ $say('way_close_text') }}</p></div>
            <button class="btn" name="do" value="close">{{ $say('way_close') }}</button></form>
    </main>
    <aside class="aside"><div class="stay">
        @php($to = $answer->languageOf($sayNo[0]))
        @php($reason = (int) array_search($page->answerOf($sayNo[0])['data']['reason'], App\Services\Madad\Agreed\Page::REASONS, true))
        <h2>{{ $say('fair') }}</h2>
        <blockquote class="words" id="ready" lang="{{ $to }}" dir="auto">{{ App\Services\Madad\Answering\AnswerWords::say($to, 'no_fair_'.$reason) }}</blockquote>
        @if ($to !== $language)<p class="t2">{{ $say('fair_means') }} {{ $say('no_fair_'.$reason) }}</p>@endif
        <button class="btn small" type="button" id="copy" hidden data-done="{{ $say('copied') }}">{{ $say('copy') }}</button>
        <h2 class="gap">{{ $say('happened') }}</h2>
        @include('madad.answer.happened')
    </div></aside>
</div>
