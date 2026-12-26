{{--
    A page after a call (App\Http\Controllers\AgreementPageController): its lines, one answer, and what was answered before. It is
    whole and can be answered without JavaScript; the few lines of script only say that it was really on a screen. Its own
    design comes with AG-07. All words of the page are printed escaped.
--}}
@php
    $here = fn (array $query): string => $address.'?'.http_build_query($query);
    $checks = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12.5 7 17l8.5-8.5M12.5 16l1 1L22 8.5"/></svg>';
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.head')
<body>
<div class="p">
    @include('agreement.top')
    @if ($step === 'done')
        <main class="end">
            <div class="big" aria-hidden="true">{!! $checks !!}</div>
            <h1>{{ $say('done') }}</h1>
            <p class="t2">{{ $isAgreed ? $say('all_yes') : ($answered === 'yes' ? $said : $say('sent_no')) }}</p>
            <a class="btn" href="{{ $address.'/copy' }}" download>{{ $say('copy') }}</a>
            <a class="btn link" href="{{ $here(['lang' => $language]) }}">{{ $say('open') }}</a>
        </main>
    @else
        <main>
            @if ($note !== null)
                <p class="note" role="alert">{{ $say($note) }}</p>
            @endif
            <h1>{{ $say($step === 'no' ? 'why' : 'title') }}</h1>
            <p class="t2">{{ $for }}</p>
            <p class="t2">{{ $say('when') }}</p>
            <form method="post" action="{{ $here(['lang' => $language]) }}" id="page">
                <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
                <input type="hidden" name="code" value="{{ $code }}">
                <ul class="points">
                    @if ($step === 'no')
                        @foreach ($reasons as $n => $reason)
                            <li><label class="row"><input type="radio" name="reason" value="{{ $reason }}" @checked(($wrote['reason'] ?? null) === $reason)><span class="in">{{ $say('reason_'.$n) }}</span></label></li>
                        @endforeach
                    @else
                        @foreach ($shown['points'] as [$topic, $value])
                            <li><div class="row"><span class="in"><span class="k">{{ $line($topic) }}</span><span class="v">{{ $line($value) }}</span></span></div></li>
                        @endforeach
                    @endif
                </ul>
                @if ($answers && $step === 'no')
                    <label class="ask" for="words">{{ $say('few') }}</label>
                    <textarea id="words" name="words" dir="auto" maxlength="{{ $letters }}">{{ $wrote['words'] ?? '' }}</textarea>
                @elseif ($answers)
                    <label class="ask" for="name">{{ $say('name') }}</label>
                    <input class="field" id="name" name="name" type="text" dir="auto" maxlength="120" autocomplete="name" value="{{ $wrote['name'] ?? '' }}">
                @endif
                <div class="foot">
                    @if ($answers)
                        <button class="btn main" name="answer" value="{{ $step === 'no' ? 'no' : 'yes' }}"><span>{{ $say($step === 'no' ? 'send_answer' : 'yes') }}</span></button>
                        <a class="btn" href="{{ $here(['lang' => $language] + ($step === 'no' ? [] : ['step' => 'no'])) }}">{{ $say($step === 'no' ? 'keep' : 'no_plain') }}</a>
                        @if (in_array($answered, ['no', 'changes'], true))
                            <input type="hidden" name="last" value="{{ $last }}">
                            <button class="btn link" name="answer" value="back">{{ $say('take_back') }}</button>
                        @endif
                    @endif
                    @if ($said !== null)
                        <p class="small">{{ $said }}</p>
                    @endif
                    <p class="small">{{ $say('foot') }}</p>
                </div>
            </form>
        </main>
        {{-- "Opened": three seconds on a screen and one touch, scroll or key. A robot that only loads the page is nobody. --}}
        <script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
            (function () {
                var form = document.getElementById('page'), seen = 0, touched = false, told = false;
                function tell() {
                    if (told || !touched || seen < 3) { return; }
                    told = true;
                    var send = new XMLHttpRequest();
                    send.open('POST', form.action);
                    send.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                    send.send('answer=opened&code=' + encodeURIComponent(form.elements.code.value));
                }
                ['pointerdown', 'touchstart', 'scroll', 'keydown'].forEach(function (what) {
                    addEventListener(what, function (event) { touched = touched || event.isTrusted; tell(); }, { passive: true });
                });
                setInterval(function () { seen += document.visibilityState === 'visible' ? 1 : 0; tell(); }, 1000);
            })();
        </script>
    @endif
</div>
</body>
</html>
