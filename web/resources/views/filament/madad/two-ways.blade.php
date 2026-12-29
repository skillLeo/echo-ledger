{{--
    What two engines heard differently (PeopleView's `two_ways`). It is no fact, so it has a row of its own at its thing: "Not heard
    clearly", both readings with their exact words, and the minute of the call. Nothing is pressed here: the words are put right in the call.
--}}
<li class="pp-row pp-two" wire:key="two-{{ $two['id'] }}" data-two-ways="{{ $two['id'] }}">
    <div class="pp-two-head">
        <div class="pp-what">
            <b class="pp-said" lang="{{ $two['topic']['lang'] }}" dir="{{ $two['topic']['dir'] }}">{{ $two['topic']['text'] }}</b>
        </div>
        <span class="pp-state" data-state="unsure">@svg('heroicon-o-question-mark-circle', ['aria-hidden' => 'true']){{ $words->w('line.notHeard') }}</span>
        @if (isset($two['opens']['recording']))
            @php($hear = $two['opens']['hear'])
            <a class="pp-small pp-soft" href="{{ $recording($two['opens']['recording'], $two['opens']['ms']) }}" aria-label="{{ $words->w($hear ? 'hearOf' : 'openOf', ['what' => $two['topic']['text']]) }}">@svg($hear ? 'heroicon-o-play' : 'heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w($hear ? 'hear' : 'open') }}</a>
        @endif
    </div>
    <ul class="pp-two-readings">
        @foreach ($two['readings'] as $reading)
            <li>
                @if ($reading['label'] !== null)<b>{{ $reading['label'] }}</b>@endif
                <span class="pp-said @if ($reading['label'] !== null) pp-quiet @endif" lang="{{ $reading['words']['lang'] }}" dir="{{ $reading['words']['dir'] }}">{{ $reading['words']['text'] }}</span>
            </li>
        @endforeach
    </ul>
    <p class="pp-quiet pp-two-proof">@if ($two['yes'] !== null)<span class="pp-said" lang="{{ $two['yes']['lang'] }}" dir="{{ $two['yes']['dir'] }}">{{ $two['yes']['text'] }}</span> @endif<span>{{ $two['proof'] }}</span></p>
</li>
