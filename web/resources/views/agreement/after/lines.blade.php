{{-- The page to read: what it says about their answer, then its lines in their groups. Drawn behind a sheet it is only a picture. --}}
@php($h = $isDrawn ? 'p' : 'h2')
@if ($note !== null && ! $isDrawn)
    <p class="note" role="alert">{{ $say($note) }}</p>
@endif
@if ($info !== null && $info !== $note && ! $isDrawn)
    <div class="card{{ $isAgreed ? ' good' : (in_array($info, ['late', 'not_whole'], true) ? ' warn' : '') }}">
        <p>{{ $say($info) }}</p>
        @if ($isAgreed)
            <a class="btn" href="{{ $here(['lang' => $language, 'step' => 'done']) }}">{{ $say('show_next') }}</a>
        @endif
    </div>
@endif
@if ($isDrawn)
    <p class="h1">{{ $title }}</p>
@else
    {{-- What the page is answered with. It stands once on every page to read, also where nothing can be pressed. --}}
    <form id="page" method="post" action="{{ $here(['lang' => $language]) }}" @class(['card' => $standing !== [] && ! $isAgreed])>
        <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
        <input type="hidden" name="code" value="{{ $code }}">
        @if ($standing !== [] && ! $isAgreed)
            @foreach ($standing as $sentence)
                <p @class(['t2' => ! $loop->first])>{{ $sentence }}</p>
            @endforeach
            @if ($answered === 'yes')
                <p>{{ $say('waits') }}</p>
            @elseif ($answers)
                <input type="hidden" name="last" value="{{ $last }}">
                <button class="btn" name="answer" value="back">{{ $say($answered === 'changes' ? 'take_changes' : 'take_back') }}</button>
            @endif
        @endif
    </form>
    @if ($answers)
        <input type="hidden" form="go" name="lang" value="{{ $language }}">
        <input type="hidden" form="go" name="seen" value="{{ $seen }}">
        {{-- Enter on an offered day means the first button of its form. This one, and not the pencil of the first line. --}}
        <button form="go" name="step" value="{{ $mayYes ? 'yes' : 'change' }}" hidden></button>
    @endif
    <h1>{{ $isAgreed ? $say($toSign ? 'signed' : 'agreed') : ($news === null ? $title : $say($news->isAnswer ? 'news_answered' : 'news_changed')) }}</h1>
@endif
@if ($news !== null && ! $isDrawn)
    @include('agreement.after.news')
    <details class="only" @if ($note !== null || $pick !== []) open @endif><summary>{{ $say('news_whole') }}</summary>
@endif
@if ($look->title() !== '')
    <p class="about narrow">{{ $look->title() }}</p>
@endif
<p class="t2 call">{{ $when }}</p>
@php($groups = collect(App\Services\Madad\Signing\Between::first($look->groups()))->groupBy(fn (array $group): string => match ($group['group']) {
    'open', 'not_included' => 'beside',
    'terms' => 'last',
    default => 'first',
}))
@foreach ($groups->get('first', []) as $group)
    @include('agreement.after.group')
@endforeach
@if ($groups->has('beside'))
    <div class="beside">
        @foreach ($groups['beside'] as $group)
            @include('agreement.after.group')
        @endforeach
    </div>
@endif
@foreach ($groups->get('last', []) as $group)
    @include('agreement.after.group')
@endforeach
@if ($news !== null && ! $isDrawn)
    </details>
@endif
<p class="t2 by">{{ $say('by') }} {{ $say('free') }}</p>
