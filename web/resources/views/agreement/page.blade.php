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
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="format-detection" content="telephone=no, date=no, address=no">
    <meta name="color-scheme" content="light dark">
    <title>{{ $say('title') }}</title>
    <meta name="description" content="{{ $say('preview') }}">
    <meta property="og:title" content="{{ $say('title') }}">
    <meta property="og:description" content="{{ $say('preview') }}">
    <link rel="icon" href="data:,">
    <style>
        @if ($language === 'ur')
        @font-face { font-family: "Noto Nastaliq Urdu"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFC; }
        @endif
        :root { --page: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --ok: #14693A; --okb: #E9F6EE; --warn: #8A4B08; --warnb: #FFF5E1; }
        @media (prefers-color-scheme: dark) {
            :root { --page: #111113; --card: #18181B; --raised: #222226; --line: #FFFFFF14; --line2: #FFFFFF70; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --on: #0B1F1E; --ok: #4ADE80; --okb: #0A2117; --warn: #FDB022; --warnb: #231808; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--page); color: var(--text); font: 15px/23px system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; -webkit-text-size-adjust: 100%; }
        [lang="ur"] body { font-family: "Noto Nastaliq Urdu", system-ui, sans-serif; line-height: 2.1; }
        .p { display: flex; flex-direction: column; min-height: 100vh; min-height: 100svh; max-width: 480px; margin: 0 auto; padding: 16px; }
        header { display: flex; flex-wrap: wrap; align-items: center; row-gap: 8px; margin-bottom: 20px; }
        .mark { flex: none; width: 30px; height: 30px; margin-inline-end: 10px; border-radius: 9px; background: var(--acc); color: var(--on); }
        .who { flex: 1 1 90px; min-width: 0; font-weight: 600; overflow-wrap: anywhere; }
        .langs { display: flex; padding: 3px; border-radius: 11px; background: var(--raised); }
        .langs a { display: block; min-height: 44px; padding: 10px 12px; border-radius: 8px; color: var(--t2); font-size: 14px; text-decoration: none; }
        .langs a[aria-current] { background: var(--card); color: var(--text); font-weight: 600; }
        h1 { margin: 0; font-size: 26px; line-height: 1.4; font-weight: 600; }
        [lang="ur"] h1 { line-height: 2; }
        main, form { flex: 1; display: flex; flex-direction: column; }
        fieldset { margin: 0; padding: 0; border: 0; min-width: 0; }
        .hear { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
        .t2 { margin: 4px 0 0; color: var(--t2); overflow-wrap: anywhere; }
        .note { margin: 0 0 16px; padding: 12px 14px; border-radius: 13px; background: var(--warnb); color: var(--warn); font-weight: 600; }
        .points { margin: 16px 0; padding: 0; list-style: none; border: 1px solid var(--line); border-radius: 18px; background: var(--card); overflow: hidden; }
        .points li + li { border-top: 1px solid var(--line); }
        .row { position: relative; display: flex; align-items: center; min-height: 66px; padding: 8px 16px; }
        label.row { cursor: pointer; }
        .row .in { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .k { display: block; font-size: 13px; color: var(--t2); }
        .v { display: block; font-size: 17px; line-height: 1.55; font-weight: 600; }
        [lang="ur"] .v { line-height: 2.1; }
        svg { width: 20px; height: 20px; flex: none; fill: none; stroke: currentColor; stroke-width: 1.75; stroke-linecap: round; stroke-linejoin: round; }
        .mark svg { width: 30px; height: 30px; stroke-width: 2.4; }
        .row > svg { margin-inline-start: 10px; color: var(--ok); }
        .row input { flex: none; width: 22px; height: 22px; margin: 0; margin-inline-end: 12px; accent-color: var(--warn); }
        .row .tag { display: none; margin-inline-start: 10px; font-size: 13px; font-weight: 600; color: var(--warn); }
        .row input:checked ~ .tag { display: block; }
        .row input:focus-visible { outline: 2px solid var(--acc); outline-offset: 2px; }
        .ask { display: block; font-weight: 600; }
        textarea { display: block; width: 100%; min-height: 76px; margin: 6px 0 16px; padding: 12px 14px; border: 1px solid var(--line2); border-radius: 13px; background: var(--card); color: var(--text); font: inherit; font-size: 16px; resize: vertical; }
        .foot { margin-top: auto; padding-top: 8px; }
        .btn { display: flex; align-items: center; justify-content: center; width: 100%; min-height: 50px; margin: 0 0 10px; padding: 8px 16px; border: 1px solid var(--line2); border-radius: 15px; background: none; color: var(--text); font: inherit; font-weight: 500; text-align: center; text-decoration: none; cursor: pointer; }
        .btn.main { min-height: 56px; border: 0; border-radius: 16px; background: var(--acc); color: var(--on); font-size: 17px; font-weight: 600; }
        .btn svg { margin-inline-end: 9px; }
        .btn.link { border: 0; min-height: 44px; color: var(--acc); font-weight: 600; }
        .small { margin: 0 0 8px; font-size: 13px; line-height: 1.6; color: var(--t2); text-align: center; }
        [lang="ur"] .small { line-height: 2.1; }
        .end { justify-content: center; text-align: center; }
        .big { width: 84px; height: 84px; margin: 0 auto 14px; padding: 20px; border: 1px solid var(--ok); border-radius: 50%; background: var(--okb); color: var(--ok); }
        .big svg { width: 42px; height: 42px; }
        .end .t2 { margin: 8px 0 20px; font-size: 16px; line-height: 1.65; }
        [lang="ur"] .end .t2 { line-height: 2.1; }
        /* An empty field takes no direction from its text yet: its hint stands where the page's language begins. */
        [dir="rtl"] textarea:placeholder-shown { direction: rtl; }
        a:focus-visible, button:focus-visible, textarea:focus-visible { outline: 2px solid var(--acc); outline-offset: 2px; }
    </style>
</head>
<body>
<div class="p">
    <header>
        <span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M15.5 9.2a3.4 3.4 0 1 0-3.2 4.9c2.2 0 3.5-1.7 3.5-4M12.3 14.1H8.7c-1.5 0-2.2 1-2.2 2.6V19"/></svg></span>
        <span class="who">{{ $say('from') }}</span>
        @if (count($languages) > 1)
            <nav class="langs" aria-label="{{ $say('choose') }}">
                @foreach ($languages as $one => $name)
                    <a href="{{ $here(['lang' => $one] + ($step === 'ask' ? [] : ['step' => $step])) }}" lang="{{ $one }}" hreflang="{{ $one }}" @if ($one === $language) aria-current="true" @endif>{{ $name }}</a>
                @endforeach
            </nav>
        @endif
    </header>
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
                    <p class="small">{{ $say('foot') }} {{ $say('record') }}</p>
                </div>
            </form>
        </main>
    @endif
</div>
</body>
</html>
