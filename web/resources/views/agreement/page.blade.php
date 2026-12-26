{{--
    The client's page (App\Http\Controllers\AgreementPageController): is this what we agreed? It works without an account
    and without JavaScript: every step is an address or a form. The points and the name are the agreement's own words, all
    printed escaped. They stand only inside the page: the title and the preview are the same for every link.
--}}
@php
    $fixing = $step === 'different';
    $done = $step === 'done';
    $here = fn (array $query): string => $address.'?'.http_build_query($query);
    $check = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
    $checks = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12.5 7 17l8.5-8.5M12.5 16l1 1L22 8.5"/></svg>';
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.head')
<body>
<div class="p">
    @include('agreement.top')
    @if ($done)
        <main class="end">
            <div class="big" aria-hidden="true">{!! $checks !!}</div>
            <h1>{{ $say($last->answer === 'yes' ? 'done' : 'sent') }}</h1>
            <p class="t2">{{ $say($last->answer === 'yes' ? 'done_text' : 'sent_text') }}</p>
            <a class="btn" href="{{ $address.'/copy' }}" download>{{ $say('copy') }}</a>
            <a class="btn link" href="{{ $here(['lang' => $language]) }}">{{ $say('open') }}</a>
        </main>
    @else
        <main>
            @if ($note !== null)
                <p class="note" role="alert">{{ $say($note) }}</p>
            @endif
            <h1>{{ $say('title') }}</h1>
            <p class="t2">{{ $say('when') }}</p>
            <form method="post" action="{{ $here(['lang' => $language]) }}">
                <input type="hidden" name="fingerprint" value="{{ $page->fingerprint }}">
                <input type="hidden" name="code" value="{{ $code }}">
                <fieldset>
                <legend class="hear">{{ $say($fixing ? 'no' : 'title') }}</legend>
                <ul class="points">
                    @foreach ($shown['points'] as $i => [$topic, $value])
                        <li>
                            @if ($fixing)
                                <label class="row">
                                    <input type="radio" name="line" value="{{ $i }}" @checked($tapped === (string) $i)>
                                    <span class="in"><span class="k">{{ $line($topic) }}</span><span class="v">{{ $line($value) }}</span></span>
                                    <span class="tag" aria-hidden="true">{{ $say('wrong') }}</span>
                                </label>
                            @else
                                <div class="row"><span class="in"><span class="k">{{ $line($topic) }}</span><span class="v">{{ $line($value) }}</span></span>{!! $check !!}</div>
                            @endif
                        </li>
                    @endforeach
                </ul>
                </fieldset>
                @if ($fixing)
                    <label class="ask" for="words">{{ $say('fix') }}</label>
                    <textarea id="words" name="words" dir="auto" maxlength="{{ $letters }}" placeholder="{{ $say('fix_hint') }}">{{ $wrote }}</textarea>
                @endif
                <div class="foot">
                    <button class="btn main" name="answer" value="{{ $fixing ? 'different' : 'yes' }}">@unless ($fixing){!! $checks !!}@endunless<span>{{ $say($fixing ? 'send' : 'yes') }}</span></button>
                    <a class="btn" href="{{ $here(['lang' => $language] + ($fixing ? [] : ['step' => 'different'])) }}">{{ $say($fixing ? 'keep' : 'no') }}</a>
                    @if ($last !== null)
                        <p class="small">{{ $say($last->answer === 'yes' ? 'was_yes' : 'was_different') }}</p>
                    @endif
                    <p class="small">{{ $say('foot') }}</p>
                </div>
            </form>
        </main>
    @endif
</div>
</body>
</html>
