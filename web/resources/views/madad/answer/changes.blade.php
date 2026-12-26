{{-- What the other side wants to change: each change with its own answer, those that belong together in one frame. Picture 40. --}}
@php
    $askers = array_values(array_unique(array_column($asked, 'person')));
    $picked = $answer->picked($language);
@endphp
<form class="two" id="reply" method="post" action="{{ $here() }}">@csrf
    <input type="hidden" name="seen" value="{{ $seen }}">
    <input type="hidden" name="version" value="{{ $page->version() }}">
    <main class="main">
        <h1>{{ count($askers) === 1 ? $count('asks', count($asked), ['person' => $people[$askers[0]]]) : $count('asks_all', count($asked)) }}</h1>
        <p class="t2">@foreach ($askers as $person){{ $say('asks_from', ['person' => $people[$person], 'when' => $when($answer->answeredAt($person))]) }}<br>@endforeach{{ $say('nothing_yet') }}</p>
        @foreach ($frames as $frame)
            @if (count($frame) > 1)
                <section class="frame" aria-label="{{ $count('together', count($frame)) }}">
                    <p class="tie">@include('madad.answer.icon', ['icon' => 'link'])<b>{{ $count('together', count($frame)) }}</b></p>
                    @foreach ($frame as $one)@include('madad.answer.one')@endforeach
                </section>
            @else
                @include('madad.answer.one', ['one' => $frame[0]])
            @endif
        @endforeach
        @if ($picked !== [])
            <section class="part">
                <h2>{{ $say('picked') }}</h2>
                @foreach ($picked as $pick)
                    <p class="pick-says">{{ $isAlone ? '' : $people[$pick['person']].' · ' }}<bdi>{{ $pick['about'] }}</bdi> <b><bdi>{{ $pick['new'] }}</bdi></b></p>
                @endforeach
            </section>
        @endif
        @foreach ($askers as $person)
            @php($files = $answer->filesOf($person))
            @if ($files->isNotEmpty())
                <section class="part">
                    <h2>{{ $say('files') }}</h2>
                    @foreach ($files as $file)
                        <a class="btn" href="{{ route('madad.pages.answer.file', ['page' => $answer->pageId, 'file' => $file->id], false) }}" download>@include('madad.answer.icon', ['icon' => 'file'])<bdi>{{ $file->name }}</bdi></a>
                    @endforeach
                    <p class="t2">{{ $say('files_text') }}</p>
                </section>
            @endif
        @endforeach
    </main>
    <aside class="aside" aria-label="{{ $say('your_answer') }}"><div class="stay">
        <h2>{{ $say($fair['to'] === [] ? 'yours' : 'fair') }}</h2>
        <p class="t2">{{ $say($fair['to'] === [] ? 'yours_text' : 'fair_text') }}</p>
        <textarea class="field" id="note" name="note" rows="6" autocomplete="off" dir="auto" lang="{{ $fair['language'] }}" maxlength="{{ App\Services\Madad\Answering\AnswerPage::LETTERS }}" aria-label="{{ $say($fair['to'] === [] ? 'yours' : 'fair') }}" @if ($no?->change === 'note') aria-invalid="true" aria-describedby="problem" @endif>{{ $note }}</textarea>
        @if ($fair['own'] !== null)<p class="t2 means" id="means" hidden data-says="{{ $say('fair_means') }}"></p>@endif
        <button class="btn small" type="button" id="write" hidden>{{ $say('fair_write') }}</button>
        <p class="t2">{{ $say('fair_leaves', ['person' => implode(', ', array_map(static fn (string $person): string => $people[$person], $answer->whoSaid('changes')))]) }}</p>
        <h2 class="gap">{{ $say('happened') }}</h2>
        @include('madad.answer.happened')
    </div></aside>
    <div class="bar">
        <p class="says">{{ $answer->canAgreeAtOnce() ? $say('at_once') : $say('sees_new') }}</p>
        {{-- About what was chosen when it was refused. Not "required": another choice may break nothing, and the server asks again. --}}
        @if ($broken !== [])
            <div class="asks" data-asks>
                @foreach ($broken as $rule)<p class="rule care">@include('madad.answer.icon', ['icon' => 'warn'])<span><b>{{ $say('rule_breaks') }}</b> <bdi>“{{ $rule }}”</bdi></span></p>@endforeach
                <label class="sure"><input type="checkbox" name="sure" value="{{ $known }}"><span>{{ $say('sure') }}</span></label>
            </div>
        @endif
        <button class="btn main" name="do" value="reply">@include('madad.answer.icon', ['icon' => 'send'])<span>{{ $say('send', ['version' => (string) ($page->version() + 1)]) }}</span></button>
    </div>
</form>
<script type="application/json" id="fair" nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">{!! json_encode($fair, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
