{{--
    The head and the look of a page after a call. The title says the same for each, the card in a chat names the owner. One file with nothing to fetch:
    only the Urdu face comes from us, and the words can be read before it is there. Letters are 16 px or more and grow with the
    browser's own size. No newer CSS than a phone of 2019 knows without a second way beside it.
--}}
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="format-detection" content="telephone=no, date=no, address=no">
    <meta name="color-scheme" content="light dark">
    <title>{{ $say('title') }}</title>
    <meta name="description" content="{{ $say('preview') }}">
    @include('madad.send.preview')
    <link rel="icon" href="data:,">
    <style>
        @if ($language === 'ur')
        @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFC; }
        @endif
        :root { --page: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --ok: #14693A; --okb: #E9F6EE; --okl: #14693A4D; --bad: #A92B1F; --badb: #FDEEEC; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; --dim: #1A1A1C73; --sh: #1A1A1C33; }
        @media (prefers-color-scheme: dark) {
            :root { --page: #111113; --card: #18181B; --raised: #222226; --line: #FFFFFF14; --line2: #FFFFFF70; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --on: #0B1F1E; --tint: #1D2C2D; --ok: #4ADE80; --okb: #0A2117; --okl: #4ADE8052; --bad: #FF8A80; --badb: #2C1412; --warn: #FDB022; --warnb: #231808; --warnl: #FDB02261; --dim: #000000A6; --sh: #000000B3; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--page); color: var(--text); font: 1rem/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; -webkit-text-size-adjust: 100%; overflow-wrap: anywhere; word-break: break-word; }
        [lang="ar"] body { line-height: 1.65; }
        [lang="ur"] body { font-family: "EL Nastaliq", system-ui, sans-serif; line-height: 2.1; }
        .lang[lang="en"], .lang[lang="ar"] { font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; line-height: 1.5; }
        h1, h2, h3, p, ul, fieldset, legend { margin: 0; padding: 0; border: 0; min-width: 0; }
        ul { list-style: none; }
        b, h2, .h2 { font-size: 1rem; font-weight: 600; }
        h1, .h1 { font-size: 1.625rem; line-height: 1.3; font-weight: 600; }
        [lang="ar"] h1, [lang="ar"] .h1 { line-height: 1.5; }
        [lang="ur"] h1, [lang="ur"] .h1 { font-size: 1.5rem; line-height: 2; }
        .t2, .k, .s { color: var(--t2); }
        .wide { display: none; }
        .hear { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
        svg { width: 1.25rem; height: 1.25rem; flex: none; fill: none; stroke: currentColor; stroke-width: 1.75; stroke-linecap: round; stroke-linejoin: round; }
        a { color: var(--acc); }
        a:focus-visible, button:focus-visible, summary:focus-visible, .field:focus-visible, .pick input:focus-visible { outline: 3px solid var(--acc); outline-offset: 2px; }

        /* A phone: the page scrolls, its three buttons stay. */
        .page { display: flex; flex-direction: column; min-height: 100vh; min-height: 100svh; max-width: 560px; margin: 0 auto; }
        .top { display: flex; flex-wrap: wrap; align-items: center; padding: 14px 16px 6px; }
        .mark { flex: none; width: 30px; height: 30px; margin-inline-end: 10px; border-radius: 9px; background: var(--acc); color: var(--on); }
        .mark svg { display: block; width: 30px; height: 30px; stroke-width: 2.4; }
        .who { flex: 1 1 7rem; min-width: 0; margin-inline-end: 10px; font-weight: 600; }
        .langs { display: flex; margin: 4px 0; padding: 3px; border-radius: 12px; background: var(--raised); }
        .lang { display: flex; align-items: center; min-height: 44px; padding: 0 12px; border-radius: 9px; color: var(--t2); text-decoration: none; }
        button.lang { border: 0; background: none; font: inherit; cursor: pointer; -webkit-appearance: none; appearance: none; }
        .lang.on { background: var(--card); color: var(--text); font-weight: 600; box-shadow: 0 1px 2px var(--sh); }
        main { flex: 1; padding: 6px 16px 20px; }
        .about { margin-top: 4px; font-weight: 600; }
        .call { margin-top: 2px; }
        .card, .note { margin: 0 0 14px; padding: 12px 14px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
        .card.good { border-color: var(--okl); background: var(--okb); }
        .card.warn, .note { border-color: var(--warnl); background: var(--warnb); }
        .note { color: var(--warn); font-weight: 600; }
        .card .btn { margin-top: 10px; }

        .group { margin-top: 16px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); overflow: hidden; }
        .group li { padding: 10px 16px; }
        .group li + li { border-top: 1px solid var(--line); }
        .k, .v, .s { display: block; }
        .v { font-size: 1.1875rem; font-weight: 600; line-height: 1.4; }
        [lang="ar"] .v { line-height: 1.6; }
        [lang="ur"] .v { font-size: 1.125rem; line-height: 2; }
        .price_dates { border: 1.5px solid var(--acc); border-radius: 18px; }
        .price_dates .head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; padding: 8px 16px; background: var(--tint); color: var(--acc); border-bottom: 1px solid var(--line); }
        .chip { margin: 2px 0; padding: 1px 12px; border-radius: 16px; background: var(--card); color: var(--acc); font-weight: 600; }
        .tasks, .next { border: 0; border-radius: 0; background: none; overflow: visible; }
        .tasks ul, .next ul { margin-top: 6px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
        .tasks li { position: relative; min-height: 48px; padding-inline-start: 54px; }
        .face { position: absolute; top: 11px; width: 26px; height: 26px; margin-inline-start: -40px; border-radius: 50%; background: var(--raised); color: var(--acc); font-weight: 600; line-height: 26px; text-align: center; }
        [lang="ur"] .face { top: 15px; }
        .open, .not_included, .terms { padding: 12px 16px; }
        .open li, .not_included li, .terms li { padding: 0; }
        .open li + li, .not_included li + li, .terms li + li { margin-top: 8px; padding-top: 8px; }
        .open { border-color: var(--warnl); background: var(--warnb); }
        .open .h2 { color: var(--warn); }
        .not_included, .terms { border: 0; background: var(--raised); }
        .open legend { margin-top: 10px; font-weight: 600; }
        .pick { display: flex; align-items: center; min-height: 54px; margin-top: 8px; padding: 8px 14px; border: 1px solid var(--line2); border-radius: 14px; background: var(--card); font-weight: 500; cursor: pointer; }
        .pick input { flex: none; width: 22px; height: 22px; margin: 0; margin-inline-end: 12px; accent-color: var(--acc); }
        .by { margin-top: 16px; }

        .btn { display: flex; align-items: center; justify-content: center; width: 100%; min-height: 54px; margin: 0; padding: 8px 14px; border: 1px solid var(--line2); border-radius: 15px; background: var(--card); color: var(--text); font: inherit; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; -webkit-appearance: none; appearance: none; }
        .btn.main { min-height: 56px; border-color: var(--acc); background: var(--acc); color: var(--on); font-size: 1.0625rem; }
        .btn svg { margin-inline-end: 9px; }
        .bar { position: -webkit-sticky; position: sticky; bottom: 0; bottom: var(--keys, 0px); z-index: 1; display: grid; grid-template-columns: minmax(0, 1fr) auto; grid-gap: 10px; padding: 12px 16px 16px; border-top: 1px solid var(--line); background: var(--card); }
        .bar .main { grid-column: 1 / -1; }
        .bar .no { min-width: 76px; }

        /* A step over the page: the page is only drawn behind it, so the step itself scrolls, also over a keyboard. */
        .behind { position: fixed; top: 0; right: 0; bottom: 0; left: 0; overflow: hidden; pointer-events: none; -webkit-user-select: none; user-select: none; }
        .behind::after { content: ""; z-index: 2; position: absolute; top: 0; right: 0; bottom: 0; left: 0; background: var(--dim); }
        .over { position: relative; display: flex; flex-direction: column; justify-content: flex-end; min-height: 100vh; min-height: 100svh; padding-top: 48px; }
        .sheet { flex: none; width: 100%; max-width: 560px; margin: 0 auto; padding: 10px 18px 20px; border-radius: 24px 24px 0 0; background: var(--card); box-shadow: 0 -14px 40px var(--sh); }
        .grab { display: block; width: 40px; height: 5px; margin: 0 auto 12px; border-radius: 3px; background: var(--line2); }
        .sheet h1 { font-size: 1.4375rem; }
        .sheet .group, .sheet .big, .sheet form { margin-top: 13px; }
        .big { border: 1.5px solid var(--acc); border-radius: 16px; overflow: hidden; }
        .big li { display: flex; align-items: center; padding: 9px 14px; }
        .big li + li { border-top: 1px solid var(--line); }
        .big svg { margin-inline-end: 12px; color: var(--acc); }
        .big .in { min-width: 0; }
        .big .v { font-size: 1.0625rem; }
        .rest { margin-top: 8px; }
        .ask { display: block; font-weight: 600; }
        .why + .ask { margin-top: 13px; }
        .field { display: block; width: 100%; min-height: 50px; margin: 5px 0 0; padding: 10px 14px; border: 1px solid var(--line2); border-radius: 13px; background: var(--page); color: var(--text); font: inherit; resize: vertical; -webkit-appearance: none; appearance: none; }
        .field[aria-invalid="true"] { border: 2px solid var(--warn); }
        .act { position: -webkit-sticky; position: sticky; bottom: 0; bottom: var(--keys, 0px); margin: 3px -18px 0; padding: 10px 18px; background: var(--card); }
        .end { margin-top: 12px; text-align: center; }

        /* Changes: a pencil on each line, the list with old and new, and the sheet of one line. */
        .pen { display: flex; align-items: center; justify-content: center; flex: none; width: 44px; height: 44px; margin: 0; padding: 0; border: 0; border-radius: 50%; background: none; color: var(--acc); font: inherit; cursor: pointer; -webkit-appearance: none; appearance: none; }
        .has-pen, .marks li { position: relative; }
        .has-pen { padding-inline-end: 58px !important; }
        .has-pen > .pen { position: absolute; top: 50%; right: 8px; margin-top: -22px; }
        [dir="rtl"] .has-pen > .pen { right: auto; left: 8px; }
        .has-pen > fieldset { margin-inline-end: -44px; }
        .open .has-pen, .not_included .has-pen, .terms .has-pen { padding-inline-end: 44px !important; }
        .open .has-pen > .pen, .not_included .has-pen > .pen, .terms .has-pen > .pen { right: -8px; }
        .page > main:not(.changes) .open .has-pen > .pen, .behind .open .has-pen > .pen { top: 0; margin-top: -8px; }
        [dir="rtl"] .open .has-pen > .pen, [dir="rtl"] .not_included .has-pen > .pen, [dir="rtl"] .terms .has-pen > .pen { right: auto; left: -8px; }
        .changes .has-pen > .pen { background: var(--tint); }
        .both { display: block; }
        del, ins { display: table; margin: 3px 0; padding: 1px 9px; border-radius: 8px; font-weight: 600; text-decoration-thickness: 1.5px; }
        del { background: var(--badb); color: var(--bad); }
        ins { background: var(--okb); color: var(--ok); text-underline-offset: 4px; }
        del i, ins i { display: inline-block; font-style: normal; }
        .counted { color: var(--ok); font-weight: 600; }
        .marks { margin-top: 12px; text-align: start; }
        .marks li { padding: 12px 14px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
        .marks li + li { margin-top: 10px; }
        .marks ins { font-size: 1.125rem; }
        /* What became of each wish: a sign and words, so it is clear without a colour too. */
        .marks .as { border-color: var(--okl); background: var(--okb); }
        .marks .not { border-color: var(--warnl); background: var(--warnb); }
        .tag { display: flex; align-items: center; width: fit-content; float: inline-end; margin-inline-start: 10px; padding: 2px 10px; border-radius: 999px; background: var(--card); color: var(--ok); font-size: .875rem; font-weight: 600; }
        .not .tag { color: var(--warn); }
        .tag svg { width: 1rem; height: 1rem; margin-inline-end: 6px; }
        .marks li::after { content: ""; display: block; clear: both; }
        .marks .as ins, .marks .not ins { padding-inline: 0; background: none; }
        .stays { display: block; font-size: 1.125rem; }
        .said { margin: 12px 0 0; padding: 10px 14px; border-inline-start: 3px solid var(--acc); border-radius: 8px; background: var(--card); }
        .need { display: flex; align-items: center; margin-top: 4px; color: var(--acc); font-weight: 600; }
        .need svg { margin-inline-end: 8px; }
        .marks li.can { padding-inline-end: 54px; }
        .can .pen { position: absolute; top: 4px; right: 6px; }
        [dir="rtl"] .can .pen { right: auto; left: 6px; }
        .can .small { display: block; }
        .small { min-height: 44px; margin: 0; padding: 6px 0; border: 0; background: none; color: var(--acc); font: inherit; font-weight: 600; text-decoration: underline; text-underline-offset: 4px; cursor: pointer; -webkit-appearance: none; appearance: none; }
        [hidden] { display: none !important; }
        .files { margin-top: 14px; text-align: start; }
        .files ul { margin: 6px 0 10px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
        .files li { display: flex; align-items: center; min-height: 48px; padding: 6px 14px; }
        .files li + li { border-top: 1px solid var(--line); }
        .files li > svg { margin-inline-end: 10px; color: var(--acc); }
        .files .in { flex: 1; min-width: 0; }
        .files .in .s { display: inline-block; }
        .files li .small { flex: none; margin-inline-start: 12px; }
        .files .btn { position: relative; border-style: dashed; color: var(--acc); }
        .files .btn input { position: absolute; top: 0; left: 0; width: 100%; height: 100%; opacity: 0; font-size: 1rem; cursor: pointer; }
        .files .btn:focus-within { outline: 3px solid var(--acc); outline-offset: 2px; }
        .files .t2, .files .note { margin: 8px 0 0; }
        .files .btn.rest-now { opacity: .55; }
        .files progress { display: block; width: 100%; height: 10px; margin-top: 10px; border: 0; border-radius: 5px; background: var(--raised); color: var(--acc); overflow: hidden; -webkit-appearance: none; appearance: none; }
        .files progress::-webkit-progress-bar { background: var(--raised); }
        .files progress::-webkit-progress-value { background: var(--acc); }
        .files progress::-moz-progress-bar { background: var(--acc); }
        .changes > .asks > .btn, .changes form > .btn { margin-top: 10px; }
        .send { margin: 14px -16px 0; padding: 12px 16px; border-top: 1px solid var(--line); background: var(--card); }
        .send .t2 { margin-top: 8px; }
        .send + .t2 { margin: 10px 0; }
        @media (min-height: 700px) { .send { position: -webkit-sticky; position: sticky; bottom: 0; bottom: var(--keys, 0px); z-index: 1; } }
        .two > .whole { margin-top: 28px; padding-top: 20px; border-top: 1px solid var(--line2); }
        .whole > .h1 { font-size: 1.25rem; }
        .shut-it .pen { border-radius: 14px; background: var(--raised); color: var(--text); }
        .shut-it { float: right; margin: -4px 0 6px 10px !important; }
        [dir="rtl"] .shut-it { float: left; margin: -4px 10px 6px 0 !important; }
        .shut-it ~ form { clear: both; }
        .now b { color: var(--text); }
        .fields { margin-top: 14px; }
        .new { border: 1.5px solid var(--ok); background: var(--okb); font-weight: 600; }
        @supports selector(:has(*)) { form:not(:has([value="other"]:checked)) > .other { display: none; } }
        .cell { display: block; margin-top: 8px; color: var(--t2); }
        .cell.alone { margin-top: 0; }
        .with { display: flex; align-items: center; color: var(--text); }
        .with .field { flex: 1; min-width: 0; font-size: 1.1875rem; }
        .with b { flex: none; min-width: 3rem; margin: 5px 0 0 12px; }
        .cells { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); grid-gap: 10px 12px; margin-top: 12px; }
        .t2 + .ask, .field + .ask { margin-top: 12px; }
        .speak { margin: 12px 0; }
        .only { margin-top: 14px; }
        .only summary { display: flex; align-items: center; min-height: 48px; padding: 8px 14px; border: 1px dashed var(--line2); border-radius: 14px; color: var(--acc); font-weight: 600; cursor: pointer; list-style: none; }
        .only summary::-webkit-details-marker { display: none; }
        .only summary svg { margin-inline-end: 10px; }
        .act .btn + .btn { margin-top: 10px; }
        .pick:has(input:checked) { border-color: var(--acc); background: var(--tint); }

        .done { display: flex; flex-direction: column; padding: 12px 18px 20px; text-align: center; }
        .ring { flex: none; display: flex; align-items: center; justify-content: center; width: 82px; height: 82px; margin: 0 auto 8px; border: 1px solid var(--line2); border-radius: 50%; background: var(--card); color: var(--acc); }
        [lang="ur"] .ring { margin-bottom: 20px; }
        .ring.good { border-color: var(--okl); background: var(--okb); color: var(--ok); }
        .ring svg { width: 42px; height: 42px; }
        h1.good { font-size: 1.875rem; color: var(--ok); }
        .lead { margin-top: 2px; }
        .next { margin-top: 18px; text-align: start; }
        .next li { position: relative; padding-inline-start: 44px; }
        .dot { position: absolute; top: 1.1rem; width: 10px; height: 10px; margin-inline-start: -26px; border-radius: 50%; background: var(--acc); }
        [lang="ur"] .dot { top: 1.6rem; }
        .more { margin: 8px 0 24px; }
        .more .btn { margin-top: 10px; }
        .grow { margin-top: auto; }
        .grow a { font-weight: 600; }

        /* The lock. Four boxes behind one field: it works without a script, and a screen reader meets one field and not four. */
        .shut { display: flex; flex-direction: column; justify-content: center; padding: 0 24px 90px; text-align: center; }
        .shut .key { display: flex; align-items: center; justify-content: center; width: 72px; height: 72px; margin: 0 auto 18px; border-radius: 22px; background: var(--tint); color: var(--acc); }
        .shut .key svg { width: 32px; height: 32px; }
        .shut form { margin: 18px 0; }
        .digits { position: relative; display: block; width: 270px; height: 66px; margin: 0 auto 18px; overflow: hidden; }
        .digits i { float: left; width: 60px; height: 66px; margin-right: 10px; border: 1px solid var(--line2); border-radius: 15px; background: var(--card); }
        .digits i:last-of-type { margin-right: 0; }
        .digits:focus-within i { border: 2px solid var(--acc); }
        .digits input { position: absolute; top: 0; left: 0; width: 350px; height: 66px; padding: 0 0 0 calc(30px - .5ch); border: 0; outline: 0; background: none; color: var(--text); font: 600 26px/66px ui-monospace, Menlo, Consolas, "Roboto Mono", monospace; letter-spacing: calc(70px - 1ch); text-align: left; }

        /* A low window, such as a phone on its side: the three buttons in one row. */
        @media (max-height: 480px) and (min-width: 560px) {
            .bar { display: flex; padding: 8px 16px; }
            .bar .btn { min-height: 46px; }
            .bar .main { flex: 1; }
            .bar .btn + .btn { width: auto; }
        }

        /* A computer: a sheet of paper, and the buttons at the top beside its name. */
        @media (min-width: 1000px) {
            .wide { display: block; }
            span.wide { display: inline; }
            .narrow { display: none; }
            .page { display: grid; grid-template-columns: minmax(0, 1fr) auto; grid-template-rows: auto 1fr; max-width: none; }
            .top, .bar { position: -webkit-sticky; position: sticky; top: 0; bottom: auto; z-index: 1; min-height: 72px; padding: 10px 24px; border: 0; border-bottom: 1px solid var(--line); background: var(--card); }
            .top { grid-column: 1; }
            .mark, .mark svg { width: 36px; height: 36px; }
            .who b { display: block; }
            .from { font-weight: 400; color: var(--t2); }
            .bar { grid-column: 2; grid-row: 1; display: flex; flex-direction: row-reverse; align-items: center; padding-inline-start: 0; }
            .bar .btn, .bar .main { width: auto; min-height: 44px; padding: 6px 18px; border-radius: 12px; font-size: 1rem; }
            .bar .btn + .btn { margin-inline-end: 14px; }
            main { grid-column: 1 / -1; width: 780px; margin: 16px auto 40px; padding: 26px 44px 28px; border: 1px solid var(--line); border-radius: 6px; background: var(--card); box-shadow: 0 14px 40px var(--sh); }
            h1, .h1 { font-size: 1.875rem; }
            .page > main > .h1, .page > main > h1, .page > main > .call, .page > main > .by { padding: 0 14px; }
            .page > .done > h1 { padding: 0; }
            .beside { display: grid; grid-auto-columns: minmax(0, 1fr); grid-auto-flow: column; grid-gap: 12px; }
            .beside .not_included { order: -1; }
            .price_dates { border: 0; border-radius: 12px 12px 0 0; margin-top: 26px; }
            .price_dates li { display: grid; grid-template-columns: 190px minmax(0, 1fr); grid-gap: 0 12px; align-items: center; padding: 10px 14px; }
            .price_dates .k { grid-column: 1; grid-row: 1 / span 9; }
            .price_dates .v, .price_dates .s { grid-column: 2; }
            .tasks .h2 { padding: 0 14px; }
            .tasks ul { border: 0; border-top: 1px solid var(--line); border-radius: 0; }
            .open, .not_included, .terms { border-radius: 12px; }
            /* The page with its changes on the left, the list with the name and Send beside it. */
            .page > .two { display: grid; grid-template-columns: minmax(0, 1fr) 380px; grid-gap: 28px; align-items: start; width: auto; max-width: 1180px; padding: 0 24px; border: 0; background: none; box-shadow: none; }
            .two > .asks { grid-column: 2; grid-row: 1; }
            .two > .whole { grid-column: 1; grid-row: 1; margin: 0; padding: 26px 32px 28px; border: 1px solid var(--line); border-radius: 6px; background: var(--card); box-shadow: 0 14px 40px var(--sh); }
            .two h1 { font-size: 1.5rem; }
            .price_dates .both { grid-column: 2; }
            .send { margin: 14px 0 0; border: 1px solid var(--line); border-radius: 16px; }
            .over { justify-content: center; padding: 48px 0; }
            .sheet { max-width: 520px; padding: 24px 28px 28px; border: 0; border-radius: 24px; }
            .act { margin: 3px -28px 0; padding: 10px 28px; }
            .grab { display: none; }
            .done, .shut { width: 560px; padding: 36px 44px; }
            .done { min-height: 560px; }
        }
    </style>
</head>
