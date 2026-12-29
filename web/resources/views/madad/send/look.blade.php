{{-- The look of a step of a page after a call for its owner: the colours, the frame and its parts. Light and dark come from the computer or phone. --}}
<style>
    @if ($language === 'ur' || $hasUrdu)
    @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFC; }
    @endif
    :root { --back: #E9E7E1; --page: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --ok: #14693A; --okl: #14693A80; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; }
    @media (prefers-color-scheme: dark) {
        :root { --back: #0A0A0B; --page: #111113; --card: #18181B; --raised: #222226; --line: #FFFFFF14; --line2: #FFFFFF70; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --on: #0B1F1E; --tint: #1D2C2D; --ok: #4ADE80; --okl: #4ADE8070; --warn: #FDB022; --warnb: #231808; --warnl: #FDB02261; }
    }
    * { box-sizing: border-box; }
    [hidden] { display: none !important; }
    body { margin: 0; background: var(--page); color: var(--text); font: 1rem/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; -webkit-text-size-adjust: 100%; overflow-wrap: anywhere; }
    [lang="en"] { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5; }
    [lang="ar"], [lang="ar"] body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; line-height: 1.65; }
    [lang="ur"], [lang="ur"] body { font-family: "EL Nastaliq", system-ui, sans-serif; line-height: 2.1; }
    h1, h2, p, ol, ul, fieldset, legend { margin: 0; padding: 0; border: 0; min-width: 0; }
    ol, ul { list-style: none; }
    h1 { font-size: 1.625rem; line-height: 1.3; font-weight: 600; }
    [lang="ar"] h1 { line-height: 1.5; }
    [lang="ur"] h1 { font-size: 1.5rem; line-height: 2; }
    h2, legend, .h2 { display: block; font-size: 1rem; font-weight: 600; }
    .t2 { color: var(--t2); }
    .hear { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    svg { width: 1.25rem; height: 1.25rem; flex: none; fill: none; stroke: currentColor; stroke-width: 1.75; stroke-linecap: round; stroke-linejoin: round; }
    [dir="rtl"] .turns svg { transform: scaleX(-1); }
    a { color: var(--acc); }
    a:focus-visible, button:focus-visible, .field:focus-visible, .tab:focus-within, .person:focus-within, .switch input:focus-visible + i { outline: 3px solid var(--acc); outline-offset: 2px; }

    .all { display: flex; flex-direction: column; min-height: 100vh; min-height: 100dvh; }
    .top { display: flex; align-items: center; gap: 10px; padding: 10px 16px; background: var(--card); border-bottom: 1px solid var(--line); }
    .mark { flex: none; display: grid; place-content: center; width: 36px; height: 36px; border-radius: 10px; background: var(--tint); color: var(--acc); }
    .who { flex: 1; min-width: 0; line-height: 1.35; }
    .who b { display: block; font-weight: 600; }
    .who span { display: block; color: var(--ok); font-size: .875rem; }
    [lang="ur"] .who span { line-height: 2.1; }
    .only { display: none; align-items: center; gap: 6px; padding: 4px 10px; border: 1px dashed var(--okl); border-radius: 10px; color: var(--ok); font-size: .875rem; }
    .only svg { width: 1rem; height: 1rem; }
    .x { display: grid; place-content: center; width: 44px; height: 44px; border-radius: 12px; color: var(--t2); }
    .steps { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 8px 16px; background: var(--card); border-bottom: 1px solid var(--line); }
    .steps ol { display: flex; align-items: center; min-width: 0; }
    .steps li { display: flex; align-items: center; gap: 9px; color: var(--t2); }
    .steps li + li::before { content: ""; flex: 0 1 auto; width: 14px; height: 1px; margin-inline-start: 9px; background: var(--line2); }
    .steps li span { display: none; overflow-wrap: normal; }
    .steps i { flex: none; display: grid; place-content: center; width: 28px; height: 28px; border: 1px solid var(--line2); border-radius: 50%; font-style: normal; font-weight: 600; font-size: .875rem; }
    .steps .was i { border-color: transparent; background: var(--tint); color: var(--acc); }
    .steps .is i { border-color: var(--acc); background: var(--acc); color: var(--on); }
    .steps .is span { display: inline; color: var(--text); font-weight: 600; }
    .chip { display: none; align-items: center; gap: 7px; padding: 4px 12px; border-radius: 10px; background: var(--raised); font-size: .875rem; font-weight: 600; }
    .chip svg { width: 1rem; height: 1rem; }

    .body { flex: 1; }
    .form { width: 100%; max-width: 600px; margin: 0 auto; padding: 20px 16px 24px; }
    .part { margin-top: 20px; }
    .part > * + * { margin-top: 8px; }
    .person { position: relative; display: flex; align-items: center; gap: 12px; min-height: 54px; padding: 8px 14px; border: 1px solid var(--line2); border-radius: 14px; background: var(--card); }
    .person.pick { cursor: pointer; }
    .person.on { border-color: var(--acc); background: var(--tint); }
    .face { flex: none; display: grid; place-content: center; width: 32px; height: 32px; border-radius: 50%; background: var(--raised); color: var(--acc); font-weight: 600; line-height: 1; }
    .person b { flex: 1; min-width: 0; font-weight: 600; }
    .person em { display: flex; align-items: center; gap: 7px; font-style: normal; color: var(--t2); }
    .person em svg { visibility: hidden; }
    .person.on em { color: var(--acc); }
    .person.on em svg { visibility: visible; }
    .person .yes, .person:not(.on) .no { display: inline; }
    .person .no, .person:not(.on) .yes { display: none; }
    .person input, .tab input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .tabs { display: flex; flex-wrap: wrap; gap: 8px; }
    .tab { position: relative; display: flex; align-items: center; gap: 9px; min-height: 44px; padding: 6px 14px; border: 1px solid var(--line2); border-radius: 12px; background: var(--card); font-weight: 600; cursor: pointer; }
    .tab.on { border-color: var(--acc); background: var(--tint); color: var(--acc); }
    .label { display: block; font-weight: 600; }
    .field { display: block; width: 100%; min-height: 50px; margin: 6px 0 0; padding: 11px 14px; border: 1px solid var(--line2); border-radius: 13px; background: var(--card); color: var(--text); font: inherit; -webkit-appearance: none; appearance: none; }
    textarea.field { min-height: 7em; resize: vertical; }
    .field[lang="en"] { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5; }
    .field[lang="ar"] { font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; line-height: 1.65; }
    .field[lang="ur"] { font-family: "EL Nastaliq", system-ui, sans-serif; line-height: 2.1; }
    .field.short { width: 9em; }
    .field[aria-invalid="true"] { border: 2px solid var(--warn); }
    .hint { margin-top: 5px; color: var(--t2); font-size: .9375rem; }
    .note { margin-top: 14px; padding: 10px 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); color: var(--warn); font-weight: 600; }
    .lock { display: flex; align-items: flex-start; gap: 12px; cursor: pointer; }
    .lock > svg { margin-top: .15em; color: var(--t2); }
    .lock .says { flex: 1; min-width: 0; color: var(--t2); }
    .lock b { color: var(--text); font-weight: 600; }
    .switch { flex: none; position: relative; margin-top: .1em; }
    .switch input { position: absolute; opacity: 0; width: 100%; height: 100%; margin: 0; cursor: pointer; }
    .switch i { display: block; width: 44px; height: 26px; padding: 3px; border-radius: 13px; background: var(--line2); }
    .switch i::after { content: ""; display: block; width: 20px; height: 20px; border-radius: 50%; background: #FFFFFF; }
    .switch input:checked + i { background: var(--acc); }
    .switch input:checked + i::after { margin-inline-start: 18px; }

    .bar { position: -webkit-sticky; position: sticky; bottom: 0; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 8px 10px; padding: 10px 16px 14px; border-top: 1px solid var(--line); background: var(--card); }
    .bar .says { grid-column: 1 / -1; color: var(--t2); font-size: .9375rem; text-align: center; }
    .bar .go { display: flex; flex-direction: column; gap: 8px; }
    .bar > .btn { align-self: end; }
    .btn { display: flex; align-items: center; justify-content: center; gap: 9px; min-height: 48px; margin: 0; padding: 8px 18px; border: 1px solid var(--line2); border-radius: 13px; background: var(--card); color: var(--text); font: inherit; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; -webkit-appearance: none; appearance: none; }
    .btn.main { border-color: var(--acc); background: var(--acc); color: var(--on); }
    .btn:disabled { opacity: .55; cursor: default; }

    /* What the other person sees. A chat and a mail stay light: that is how most of them look there. */
    .aside { padding: 20px 16px 24px; border-top: 1px solid var(--line); background: var(--back); }
    .aside h2 { text-align: center; }
    .shows { max-width: 388px; margin: 14px auto 0; border: 1px solid var(--line); border-radius: 20px; background: #FFFFFF; color: #19191B; overflow: hidden; }
    .shows .t2, .shows small { color: #5B5B62; }
    .shows small { display: block; font-size: .875rem; }
    .chat .from { display: flex; align-items: center; gap: 10px; padding: 12px 16px; line-height: 1.35; }
    .chat .face { background: #DDE7E5; color: #0C6B63; }
    .chat .paper { padding: 18px 14px; background: #ECE9E2; }
    .bubble { padding: 5px; border-radius: 4px 16px 16px 16px; background: #FFFFFF; box-shadow: 0 1px 1px #1A1A1C26; }
    [data-see][dir="rtl"] .bubble { border-radius: 16px 4px 16px 16px; }
    .card { border-radius: 12px; background: #F0F2F1; overflow: hidden; }
    .card img { display: block; width: 100%; height: auto; }
    .card div { padding: 9px 12px; line-height: 1.45; }
    [data-see][lang="ur"] .card div { line-height: 1.95; }
    .card b { display: block; }
    .said { padding: 9px 9px 7px; white-space: pre-line; }
    .url { display: block; padding: 0 9px 9px; color: #0B6B8A; direction: ltr; text-align: start; }
    [data-see][dir="rtl"] .url { text-align: end; }
    .mail .subject { padding: 14px 18px; border-bottom: 1px solid #1A1A1C1C; }
    .mail .subject b { display: block; font-size: 1.0625rem; }
    .mail .in { padding: 16px 18px 18px; }
    .mail .in .said { padding: 0; }
    .mail .box { margin-top: 14px; padding: 12px 16px; border: 1px solid #1A1A1C26; border-radius: 13px; }
    .mail .box b { display: block; }
    .mail .open { display: block; margin-top: 14px; padding: 12px; border-radius: 12px; background: #0C6B63; color: #FFFFFF; font-weight: 600; text-align: center; }
    .mail .in > small { margin-top: 14px; }

    /* Which way is chosen decides what is shown; without a script it is what the server wrote. */
    form[data-how="whatsapp"] [data-of]:not([data-of~="whatsapp"]), form[data-how="email"] [data-of]:not([data-of~="email"]), form[data-how="link"] [data-of]:not([data-of~="link"]),
    form[data-how="pdf"] [data-of]:not([data-of~="pdf"]), form[data-how="word"] [data-of]:not([data-of~="word"]) { display: none; }
    form[data-lang="en"] [data-see]:not([data-see="en"]), form[data-lang="ar"] [data-see]:not([data-see="ar"]), form[data-lang="ur"] [data-see]:not([data-see="ur"]) { display: none; }

    /* After it went out. */
    .wait { margin-top: 16px; padding: 14px 16px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
    .wait > .name { display: flex; align-items: center; gap: 12px; font-weight: 600; }
    .facts { margin-top: 10px; }
    .facts li { display: flex; align-items: flex-start; gap: 10px; padding: 5px 0; color: var(--t2); }
    .facts li svg { margin-top: .12em; }
    [lang="ur"] .facts li svg, [lang="ur"] .lock > svg { margin-top: .5em; }
    .facts .good { color: var(--ok); }
    .facts .bad { color: var(--warn); font-weight: 600; }
    .asks { margin-top: 12px; padding: 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); }
    .asks b { color: var(--warn); }
    .asks > * + *, .asks form > * + * { margin-top: 8px; }
    .acts { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
    .acts .btn { flex: 1 1 auto; }
    .asks .acts form { display: flex; flex: 1 1 auto; }
    .linked { display: block; margin-top: 10px; padding: 11px 14px; border-radius: 12px; background: var(--raised); direction: ltr; text-align: start; font: .875rem/1.5 ui-monospace, Menlo, Consolas, monospace; -webkit-user-select: all; user-select: all; }

    @media (min-width: 720px) {
        .who span { display: none; }
        .only { display: flex; }
        .steps { padding: 10px 24px; }
        .steps li span { display: inline; }
        .chip { display: flex; }
        .steps li + li::before { width: 36px; }
        .top { padding: 9px 16px; }
    }
    @media (min-width: 1000px) {
        .all.two { height: 100vh; height: 100dvh; }
        .two .body { display: grid; grid-template-columns: minmax(0, 1fr) 440px; min-height: 0; }
        .two .body > * { overflow-y: auto; }
        .two .form { display: grid; align-content: safe center; padding: 24px 16px; }
        .aside { padding: 24px 26px; border-top: 0; border-inline-start: 1px solid var(--line); }
        .bar { position: static; display: flex; align-items: center; padding: 12px 26px; }
        .bar .says { flex: 1; text-align: end; order: 1; }
        .bar .go { order: 2; }
        .bar > .btn { align-self: center; }
        .tabs { gap: 7px; }
        .tab { gap: 7px; padding: 6px 12px; }
        .bar .go { flex-direction: row; }
    }
</style>
