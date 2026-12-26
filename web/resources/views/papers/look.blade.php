{{-- The look of the two small pages around a file: the colours and the letters of the page after a call (views/agreement/after). --}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta name="color-scheme" content="light dark">
<link rel="icon" href="data:,">
<style>
    @if ($language === 'ur')
    @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFC; }
    @endif
    :root { --page: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --ok: #14693A; --okb: #E9F6EE; --okl: #14693A4D; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; --sh: #1A1A1C33; }
    @media (prefers-color-scheme: dark) {
        :root { --page: #111113; --card: #18181B; --raised: #222226; --line: #FFFFFF14; --line2: #FFFFFF70; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --on: #0B1F1E; --tint: #1D2C2D; --ok: #4ADE80; --okb: #0A2117; --okl: #4ADE8052; --warn: #FDB022; --warnb: #231808; --warnl: #FDB02261; --sh: #000000B3; }
    }
    * { box-sizing: border-box; }
    body { display: flex; flex-direction: column; min-height: 100vh; min-height: 100svh; margin: 0; background: var(--page); color: var(--text); font: 1rem/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; -webkit-text-size-adjust: 100%; overflow-wrap: anywhere; }
    [lang="ar"] body { line-height: 1.65; }
    [lang="ur"] body { font-family: "EL Nastaliq", system-ui, sans-serif; line-height: 2.1; }
    .lang[lang="en"], .lang[lang="ar"] { font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; line-height: 1.5; }
    .lang[lang="ur"] { font-family: "Noto Nastaliq Urdu", "EL Nastaliq", system-ui, "Noto Sans Arabic", "Geeza Pro", sans-serif; }
    h1, p { margin: 0; }
    h1 { font-size: 1.625rem; line-height: 1.3; font-weight: 600; }
    [lang="ar"] h1 { line-height: 1.5; }
    [lang="ur"] h1 { font-size: 1.5rem; line-height: 2; }
    svg { width: 1.25rem; height: 1.25rem; flex: none; fill: none; stroke: currentColor; stroke-width: 1.75; stroke-linecap: round; stroke-linejoin: round; }
    a { color: var(--acc); }
    a:focus-visible, button:focus-visible, input:focus-visible + .btn { outline: 3px solid var(--acc); outline-offset: 2px; }
    .top { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; padding: 14px 16px 6px; }
    .mark { width: 30px; height: 30px; margin-inline-end: auto; border-radius: 9px; background: var(--acc); color: var(--on); }
    .mark svg { display: block; width: 30px; height: 30px; stroke-width: 2.4; }
    .langs { display: flex; padding: 3px; border-radius: 12px; background: var(--raised); }
    .lang { display: flex; align-items: center; min-height: 44px; padding: 0 12px; border-radius: 9px; color: var(--t2); text-decoration: none; }
    .lang.on { background: var(--card); color: var(--text); font-weight: 600; box-shadow: 0 1px 2px var(--sh); }
    main { width: 100%; max-width: 560px; margin: auto; padding: 24px 20px 64px; text-align: center; }
    .t2 { margin-top: 6px; color: var(--t2); }
    .ring { display: flex; align-items: center; justify-content: center; width: 82px; height: 82px; margin: 0 auto 16px; border: 1px solid var(--line2); border-radius: 50%; background: var(--card); color: var(--acc); }
    [lang="ur"] .ring { margin-bottom: 26px; }
    .ring svg { width: 40px; height: 40px; }
    .ring.original { border-color: var(--okl); background: var(--okb); color: var(--ok); }
    .ring.changed { border-color: var(--warnl); background: var(--warnb); color: var(--warn); }
    h1.original { color: var(--ok); }
    h1.changed { color: var(--warn); }
    .drop { margin-top: 24px; padding: 28px 20px; border: 1.5px dashed var(--line2); border-radius: 18px; background: var(--card); }
    .drop.over { border-color: var(--acc); background: var(--tint); }
    .drop svg { width: 34px; height: 34px; color: var(--acc); }
    .drop p { margin: 6px 0 14px; font-weight: 600; }
    /* A finger cannot drop a file. */
    @media (hover: none) { .js .drop p { display: none; } .js .drop svg { display: block; margin: 0 auto 14px; } }
    .btn { display: inline-flex; align-items: center; justify-content: center; min-width: 220px; min-height: 52px; padding: 8px 20px; border: 1px solid var(--line2); border-radius: 15px; background: var(--card); color: var(--text); font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; -webkit-appearance: none; appearance: none; }
    .btn.main { border-color: var(--acc); background: var(--acc); color: var(--on); }
    .file { max-width: 100%; margin-bottom: 14px; font: inherit; }
    .js .file { position: absolute; width: 1px; height: 1px; margin: 0; overflow: hidden; clip-path: inset(50%); }
    .js .send, .choose { display: none; }
    .js .choose { display: inline-flex; }
    .note { margin-top: 16px; padding: 10px 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); color: var(--warn); font-weight: 600; }
    .act { margin-top: 24px; }
    .act + .act { margin-top: 12px; }
    @media (min-width: 1000px) {
        .top { padding: 18px 28px; }
        main { max-width: 640px; padding: 40px 44px 48px; margin: auto; border: 1px solid var(--line); border-radius: 18px; background: var(--card); box-shadow: 0 14px 40px var(--sh); }
        .drop { background: var(--page); padding: 40px 24px; }
        body::after { content: ""; height: 72px; }
    }
</style>
