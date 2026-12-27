{{--
    "Say it" (App\Http\Controllers\AgreementPageVoiceController): the recorder, and then what Madad understood, with one question at a time
    where that is not sure. Every button that sends goes to the page itself, which takes the list from here. Without a script, or without a
    microphone, there is "Write" and the way to their own browser. Pictures 45 and 46 of the design. All words are printed escaped.
--}}
@php
    $here = fn (array $query): string => $address.'/voice?'.http_build_query($query);
    $toPage = $address.'?'.http_build_query(['lang' => $language]);
    $isHeard = $step === 'heard';
    $ask = $asks[0] ?? null;
    $counted = function (string $key, int $count) use ($say): string {
        return str_replace(':count', (string) $count, $say($key.'_'.match (true) { $count === 1 => '1', $count === 2 => '2', $count <= 10 => 'few', default => 'many' }));
    };
    $count = count($list->changes);
    $isNew = $before->changes === [] && $before->picks === [];
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.after.head')
<body>
<style>
    .voice > .btn, .voice .rec > .btn, .voice > .card > .btn { margin-top: 10px; }
    .voice h1 + .t2 { margin-top: 4px; }
    .page > .voice > h1 { padding: 0; }
    .voice > .warn { margin-top: 14px; }
    .rec { margin: 18px 0 14px; padding: 22px 16px 18px; border: 1px solid var(--line); border-radius: 18px; background: var(--card); text-align: center; }
    .mic { display: flex; align-items: center; justify-content: center; width: 88px; height: 88px; margin: 0 auto; padding: 0; border: 0; border-radius: 50%; background: var(--acc); color: var(--on); cursor: pointer; -webkit-appearance: none; appearance: none; }
    .mic svg { width: 38px; height: 38px; }
    .mic.on { background: var(--bad); color: var(--card); }
    .mic[disabled] { opacity: .55; }
    .mic + b { display: block; margin-top: 8px; }
    .line { display: flex; align-items: center; margin-top: 14px; }
    .line .small-mic { flex: none; width: 52px; height: 52px; margin: 0; margin-inline-end: 12px; }
    .line .small-mic svg { width: 24px; height: 24px; }
    .bars { flex: 1; display: flex; align-items: center; justify-content: space-between; min-width: 0; height: 44px; direction: ltr; }
    .bars i { width: 4px; height: 100%; border-radius: 2px; background: var(--acc); opacity: .5; transform: scaleY(.08); }
    .bars i.past { opacity: 1; }
    .time { flex: none; min-width: 3rem; margin-inline-start: 12px; color: var(--t2); font-variant-numeric: tabular-nums; }
    .rec .tell { min-height: 1.5em; margin-top: 10px; }
    .link { display: inline-flex; align-items: center; }
    .link svg { margin-inline-end: 8px; }
    .voice .words { margin: 12px 0 0; }
    .voice .words q { display: block; }
    .voice h2 { margin-top: 18px; font-size: 1.125rem; }
    .voice .card h2 { margin-top: 0; }
    .question { margin-top: 14px; border: 1.5px solid var(--acc); }
    .question .k { margin-bottom: 4px; }
    .question .said { margin-top: 4px; }
    .question form { margin-top: 10px; }
    .question .only, .question .only .btn { margin-top: 10px; }
    .question .only .ask { margin-top: 12px; }
    .left { margin-top: 14px; background: var(--raised); }
    .left li { margin-top: 6px; }
    .left .t2 { margin-top: 8px; }
    [lang="ur"] .voice h2 { line-height: 2; }
</style>
<form id="edit" method="post" action="{{ $toPage }}">@include('agreement.after.voice-kept')</form>
<div class="page">
    {{-- The language is a press here too: what they said stands in the page and not in an address. --}}
    @include('agreement.after.top', ['isDrawn' => false, 'step' => 'change'])
    <main class="changes voice">
        @if (! $isHeard)
            @if ($note !== null)
                <p class="note" role="alert">{{ $say($note) }}</p>
            @endif
            <h1>{{ $say($note === 'voice_write' ? 'different' : 'say_title') }}</h1>
            @if ($step === 'later')
                <form method="post" action="{{ $here(['lang' => $language]) }}">
                    @include('agreement.after.voice-kept')
                    <button class="btn main" name="do" value="hear:{{ $voice?->id }}">@include('agreement.after.icon', ['icon' => 'again'])<span>{{ $say('try_again') }}</span></button>
                </form>
            @elseif ($note !== 'voice_write')
                <p class="t2">{{ $say('say_text') }}</p>
                <p class="note" role="alert" id="voice-note" hidden></p>
                <section class="rec" id="can" hidden>
                    <div id="take">
                        <button class="mic" type="button" id="mic" aria-labelledby="mic-says"><span id="mic-start">@include('agreement.after.icon', ['icon' => 'mic'])</span><span id="mic-stop" hidden>@include('agreement.after.icon', ['icon' => 'stop'])</span></button>
                        <b id="mic-says">{{ $say('say_start') }}</b>
                    </div>
                    <div class="line" id="wave" hidden>
                        <button class="mic small-mic" type="button" id="play" aria-label="{{ $say('say_play') }}" hidden><span id="play-start">@include('agreement.after.icon', ['icon' => 'play'])</span><span id="play-stop" hidden>@include('agreement.after.icon', ['icon' => 'stop'])</span></button>
                        <span class="bars" id="bars" aria-hidden="true">@for ($i = 0; $i < 32; $i++)<i></i>@endfor</span>
                        <span class="time" id="time" dir="ltr">0:00</span>
                    </div>
                    <p class="t2 tell" id="tell" role="status"></p>
                    <div id="ready" hidden>
                        <button class="small link" type="button" id="again">@include('agreement.after.icon', ['icon' => 'again'])<span>{{ $say('say_again') }}</span></button>
                        <button class="btn main" type="button" id="use">{{ $say('say_use') }}</button>
                    </div>
                </section>
                <section class="card warn" id="cannot">
                    <h2>{{ $say('cannot') }}</h2>
                    <p>{{ $say('cannot_text') }}</p>
                    <a class="btn" id="out" href="{{ $toPage }}" target="_blank" rel="noopener">@include('agreement.after.icon', ['icon' => 'out'])<span>{{ $say('open_out') }}</span></a>
                    <button class="btn" type="button" id="copy" hidden>{{ $say('copy_link') }}</button>
                </section>
                <form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
                    @include('agreement.after.voice-kept')
                    <input type="hidden" name="do" value="">
                </form>
            @endif
            <button class="btn" form="edit" name="do" value="{{ preg_match('/\A[0-9]{1,3}\z/', $which) === 1 ? 'line:'.$which : 'list' }}">@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ $say('say_write') }}</span></button>
            <p class="t2 end">{{ $say('say_kept') }}</p>
        @else
            <form id="voice" method="post" action="{{ $here(['lang' => $language]) }}">@include('agreement.after.voice-kept')</form>
            <h1>{{ $say($ask === null ? 'heard_title' : 'heard_open') }}</h1>
            <section class="card words">
                <h2 class="hear">{{ $say('your_words') }}</h2>
                <q dir="auto">{{ $heard }}</q>
                <button class="small link" form="voice" name="do" value="again">@include('agreement.after.icon', ['icon' => 'again'])<span>{{ $say('say_again') }}</span></button>
            </section>
            @if ($ask !== null)
                <section class="card question" id="question">
                    @if ($ask['about'] !== '' || $ask['now'] !== '')
                        <p class="k">{{ implode(': ', array_filter([$ask['about'], $ask['now']])) }}</p>
                    @endif
                    <h2>{{ $ask['asks'] }}</h2>
                    <p class="t2 said"><q dir="auto">{{ $ask['said'] }}</q></p>
                    @foreach ($ask['needs'] as $need)
                        <p class="need">@include('agreement.after.icon', ['icon' => 'link'])<span>{{ str_replace(':what', "\u{2068}".$need."\u{2069}", $say('only_if')) }}</span></p>
                    @endforeach
                    @if ($ask['choices'] !== [])
                        <form method="post" action="{{ $here(['lang' => $language]) }}">
                            @include('agreement.after.voice-kept')
                            @foreach ($ask['choices'] as $key => $says)
                                <button class="btn" name="do" value="pick:{{ $ask['id'] }}:{{ $key }}"><span dir="auto">{{ $says }}</span></button>
                            @endforeach
                        </form>
                    @endif
                    @if ($ask['fields'] !== [])
                        <details class="only" @if ($ask['choices'] === [] || $ask['note'] !== null) open @endif>
                            <summary>@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ $say('i_write') }}</span></summary>
                            <form method="post" action="{{ $here(['lang' => $language]) }}">
                                @include('agreement.after.voice-kept')
                                @if ($ask['note'] !== null)
                                    <p class="note" role="alert">{{ $say($ask['note']) }}</p>
                                @endif
                                @foreach ($ask['fields'] as $part => $value)
                                    @if ($part === 'group' || ($part === 'unit' && isset($ask['units'][$value]) && count($ask['units']) === 1))
                                        <input type="hidden" name="f[{{ $part }}]" value="{{ $value }}">
                                    @elseif ($part === 'text')
                                        <label class="ask" for="v-text">{{ $say('few_words') }}</label>
                                        <textarea class="field" id="v-text" name="f[text]" rows="2" dir="auto" maxlength="{{ $letters }}">{{ $value }}</textarea>
                                    @elseif ($part === 'who' || $part === 'unit')
                                        <label class="ask" for="v-{{ $part }}">{{ $say($part === 'who' ? 'who_does' : 'f_unit') }}</label>
                                        <select class="field" id="v-{{ $part }}" name="f[{{ $part }}]">
                                            <option value="">{{ $say('choose_who') }}</option>
                                            @foreach ($part === 'who' ? $ask['people'] : $ask['units'] as $id => $name)
                                                <option value="{{ $id }}" @selected($value === (string) $id)>{{ $name }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <label class="ask" for="v-{{ $part }}">{{ $say('f_'.$part) }}</label>
                                        @if ($part === 'money' || $part === 'percent')
                                            <span class="with" dir="ltr"><input class="field" id="v-{{ $part }}" name="f[{{ $part }}]" type="text" inputmode="decimal" autocomplete="off" maxlength="24" value="{{ $value }}">@if ($part === 'percent' || $ask['unit'] !== '')<b>{{ $part === 'percent' ? '%' : ($ask['units'][$ask['unit']] ?? $ask['unit']) }}</b>@endif</span>
                                        @else
                                            <input class="field" id="v-{{ $part }}" name="f[{{ $part }}]" type="{{ $part }}" value="{{ $value }}">
                                        @endif
                                    @endif
                                @endforeach
                                <button class="btn main" name="do" value="own:{{ $ask['id'] }}">{{ $say('use_this') }}</button>
                            </form>
                        </details>
                    @endif
                    <button class="btn" form="voice" name="do" value="stay:{{ $ask['id'] }}">{{ $say('stays') }}</button>
                </section>
            @endif
            @if ($said->question !== '')
                <section class="card left">
                    <h2>{{ $say('only_asks') }}</h2>
                    <p><q dir="auto">{{ $said->question }}</q></p>
                    <p class="t2">{{ $say('question_text') }}</p>
                    <form method="post" action="{{ $toPage }}">
                        @include('agreement.after.voice-kept')
                        <input type="hidden" name="f[text]" value="{{ $said->question }}">
                        <button class="btn" name="do" value="question">{{ $say('ask_it') }}</button>
                    </form>
                </section>
            @endif
            @if ($count > 0)
                <h2>{{ $isNew ? $counted('understood', $count) : $say('your_changes') }}</h2>
                @include('agreement.after.marks', ['canEdit' => $ask === null])
            @elseif ($ask === null && $said->question === '')
                <h2>{{ $say('none') }}</h2>
                <p class="t2">{{ $say('none_text') }}</p>
            @endif
            @if ($said->left !== [])
                <section class="card left">
                    <h2>{{ $say('left_out') }}</h2>
                    <ul>@foreach ($said->left as $piece)<li><q dir="auto">{{ $piece }}</q></li>@endforeach</ul>
                    <p class="t2">{{ $say('left_text') }}</p>
                </section>
            @endif
            @if ($ask === null && $count > 0)
                <button class="btn" form="edit" name="do" value="list">{{ $say('to_list') }}</button>
                <form id="page" class="send" method="post" action="{{ $toPage }}">
                    @include('agreement.after.voice-kept')
                    <label class="ask" for="name">{{ $say('name') }}</label>
                    <input class="field" id="name" name="name" type="text" dir="auto" maxlength="120" autocomplete="name" enterkeyhint="send" required value="{{ $named }}">
                    <button class="btn main" name="answer" value="changes">@include('agreement.after.icon', ['icon' => 'send'])<span>{{ $counted('send', $count) }}</span></button>
                    <p class="t2">{{ $isForTwo ? $counted('if_all', $count) : $say('if_all_more') }}</p>
                </form>
            @else
                <button class="btn" form="edit" name="do" value="list">@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ $say('say_write') }}</span></button>
            @endif
        @endif
    </main>
</div>
@includeWhen($step === 'say' && $note !== 'voice_write', 'agreement.after.voice-script')
@includeWhen($isHeard && $ask === null && $count > 0, 'agreement.after.script')
</body>
</html>
