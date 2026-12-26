{{-- The owner took the page back or closed it. --}}
<div class="two">
    <main class="main">
        <h1>{{ $say($page->state() === App\Services\Madad\Agreed\State::Closed ? 'ended_close' : 'ended_back') }}</h1>
        <p class="t2">{{ $say('ended_text') }}</p>
        <a class="btn main gap" href="{{ $back }}">{{ $say('way_call_do') }}</a>
    </main>
    <aside class="aside"><div class="stay"><h2>{{ $say('happened') }}</h2>@include('madad.answer.happened')</div></aside>
</div>
