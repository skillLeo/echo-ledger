{{--
    What two engines heard differently (PeopleView's `two_ways`). It is no fact, so it has a row of its own at its thing: the question,
    both readings with their exact words, and "Neither". One press answers it, and the minute of the call opens beside it.
--}}
@php($ask = 'two-'.$two['id'])
<li class="pp-row pp-two" wire:key="{{ $ask }}" data-two-ways="{{ $two['id'] }}">
    <div class="pp-two-head">
        <div class="pp-what">
            <p class="pp-quiet pp-said" lang="{{ $two['topic']['lang'] }}" dir="{{ $two['topic']['dir'] }}">{{ $two['topic']['text'] }}</p>
            <b id="{{ $ask }}">{{ $two['asks'] }}</b>
        </div>
        <span class="pp-state" data-state="unsure">@svg('heroicon-o-question-mark-circle', ['aria-hidden' => 'true']){{ $words->w('line.notHeard') }}</span>
        @if (isset($two['opens']['recording']))
            @php($hear = $two['opens']['hear'])
            <a class="pp-small pp-soft" href="{{ $recording($two['opens']['recording'], $two['opens']['ms']) }}" aria-label="{{ $words->w($hear ? 'hearOf' : 'openOf', ['what' => $two['topic']['text']]) }}">@svg($hear ? 'heroicon-o-play' : 'heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w($hear ? 'hear' : 'open') }}</a>
        @endif
    </div>
    <div class="pp-two-choices" role="group" aria-labelledby="{{ $ask }}">
        @foreach ($two['choices'] as $which => $choice)
            <button type="button" class="pp-choice" wire:click="heard('{{ $two['id'] }}', '{{ $which }}')" wire:loading.attr="disabled">
                @if ($choice['label'] !== null)<b>{{ $choice['label'] }}</b>@endif
                <span class="pp-said @if ($choice['label'] !== null) pp-quiet @endif" lang="{{ $choice['words']['lang'] }}" dir="{{ $choice['words']['dir'] }}">{{ $choice['words']['text'] }}</span>
            </button>
        @endforeach
        <button type="button" class="pp-choice pp-neither" wire:click="heard('{{ $two['id'] }}', 'neither')" wire:loading.attr="disabled">{{ $words->w('neither') }}</button>
    </div>
    <p class="pp-quiet pp-two-proof">@if ($two['yes'] !== null)<span class="pp-said" lang="{{ $two['yes']['lang'] }}" dir="{{ $two['yes']['dir'] }}">{{ $two['yes']['text'] }}</span> @endif<span>{{ $two['proof'] }}</span></p>
</li>
