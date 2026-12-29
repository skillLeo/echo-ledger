{{-- The look of the owner's answer: the colours of the page after a call, light and dark as the computer or phone is set. --}}
<style>
    @if ($language === 'ur')
    @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFC; }
    @endif
    :root { --page: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --ok: #14693A; --okb: #E9F6EE; --okl: #14693A80; --bad: #A92B1F; --badb: #FDEEEC; --badl: #A92B1F66; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; }
    @media (prefers-color-scheme: dark) {
        :root { --page: #111113; --card: #18181B; --raised: #222226; --line: #FFFFFF14; --line2: #FFFFFF70; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --on: #0B1F1E; --tint: #1D2C2D; --ok: #4ADE80; --okb: #0A2117; --okl: #4ADE8070; --bad: #FF8A80; --badb: #2C1412; --badl: #FF8A8066; --warn: #FDB022; --warnb: #231808; --warnl: #FDB02261; }
    }
    * { box-sizing: border-box; }
    [hidden] { display: none !important; }
    body { margin: 0; background: var(--page); color: var(--text); font: 1rem/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; -webkit-text-size-adjust: 100%; overflow-wrap: anywhere; }
    [lang="ar"] body, blockquote[lang="ar"], textarea[lang="ar"] { line-height: 1.65; }
    [lang="ur"] body { font-family: "EL Nastaliq", system-ui, sans-serif; line-height: 2.1; }
    [lang="en"] { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5; }
    h1, h2, h3, p, ul, ol, fieldset, legend, blockquote { margin: 0; padding: 0; border: 0; min-width: 0; }
    ul, ol { list-style: none; }
    h1 { font-size: 1.625rem; line-height: 1.3; font-weight: 600; }
    [lang="ar"] h1 { line-height: 1.5; }
    [lang="ur"] h1 { font-size: 1.5rem; line-height: 2; }
    h2, h3, legend, b { font-size: 1rem; font-weight: 600; }
    small { display: block; font-size: .875rem; color: var(--t2); }
    .t2 { color: var(--t2); }
    .good { color: var(--ok); }
    .gap { margin-top: 24px; }
    .hear { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    svg { width: 1.25rem; height: 1.25rem; flex: none; fill: none; stroke: currentColor; stroke-width: 1.75; stroke-linecap: round; stroke-linejoin: round; vertical-align: -.25em; }
    a { color: var(--acc); }
    a:focus-visible, button:focus-visible, summary:focus-visible, .field:focus-visible, .way:focus-within, .sure:focus-within { outline: 3px solid var(--acc); outline-offset: 2px; }

    .all { display: flex; flex-direction: column; min-height: 100vh; min-height: 100dvh; }
    .top { display: flex; align-items: center; gap: 10px; padding: 10px 16px; background: var(--card); border-bottom: 1px solid var(--line); }
    .mark { flex: none; display: grid; place-content: center; width: 36px; height: 36px; border-radius: 10px; background: var(--tint); color: var(--acc); }
    .who { flex: 1; min-width: 0; }
    .only { display: flex; align-items: center; gap: 6px; padding: 4px 10px; border: 1px dashed var(--okl); border-radius: 10px; color: var(--ok); font-size: .875rem; }
    .x { display: grid; place-content: center; width: 44px; height: 44px; border-radius: 12px; color: var(--t2); }
    .steps { padding: 8px 16px; background: var(--card); border-bottom: 1px solid var(--line); }
    .steps ol { display: flex; align-items: center; min-width: 0; }
    .steps li { display: flex; align-items: center; gap: 9px; color: var(--t2); }
    .steps li + li::before { content: ""; width: 14px; height: 1px; margin-inline-start: 9px; background: var(--line2); }
    .steps li span { display: none; }
    .steps i { flex: none; display: grid; place-content: center; width: 28px; height: 28px; border: 1px solid var(--line2); border-radius: 50%; font-style: normal; font-weight: 600; font-size: .875rem; }
    .steps .was i { border-color: transparent; background: var(--tint); color: var(--acc); }
    .steps .is i { border-color: var(--acc); background: var(--acc); color: var(--on); }
    .steps .is span { display: inline; color: var(--text); font-weight: 600; }
    .flash { display: flex; gap: 10px; margin: 12px 16px 0; padding: 12px 14px; border: 1px solid var(--okl); border-radius: 14px; background: var(--okb); color: var(--ok); font-weight: 600; }
    .flash.bad, .note { border: 1px solid var(--warnl); background: var(--warnb); color: var(--warn); }
    .note { margin-top: 12px; padding: 10px 14px; border-radius: 12px; font-weight: 600; }

    .two { flex: 1; display: flex; flex-direction: column; }
    .main { width: 100%; max-width: 760px; margin: 0 auto; padding: 20px 16px 24px; }
    .aside { width: 100%; max-width: 760px; margin: 0 auto; padding: 20px 16px 24px; border-top: 1px solid var(--line); }
    .stay > * + * { margin-top: 10px; }
    .stay > .gap { margin-top: 26px; }
    .part { margin-top: 20px; }
    .part > * + * { margin-top: 8px; }

    .frame { margin-top: 16px; padding: 14px 12px 12px; border: 2px dashed var(--line2); border-radius: 20px; }
    .tie { display: flex; align-items: center; gap: 8px; color: var(--acc); }
    .one { margin-top: 16px; padding: 14px 16px 16px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
    .one.bad { border: 2px solid var(--warn); }
    .one > legend { float: inline-start; float: left; width: 100%; font-size: 1.125rem; }
    [dir="rtl"] .one > legend { float: right; }
    .one > legend + * { clear: both; }
    .both { display: grid; grid-template-columns: minmax(0, 1fr); gap: 8px; margin-top: 10px; }
    .both.small { display: flex; flex-wrap: wrap; gap: 4px 14px; }
    .old, .new { padding: 8px 12px; border: 1px solid var(--badl); border-radius: 12px; background: var(--badb); }
    .new { border-color: var(--okl); background: var(--okb); }
    del { color: var(--bad); text-decoration: line-through; text-decoration-thickness: 2px; }
    ins { color: var(--ok); font-weight: 600; text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: 3px; }
    [lang="ur"] ins { text-underline-offset: 9px; }
    del i, ins i { font-style: normal; font-weight: 700; display: inline-block; }
    .does { margin-top: 8px; font-weight: 600; }
    .secret { margin-top: 12px; padding: 10px 12px; border: 1px dashed var(--okl); border-radius: 12px; }
    .secret > * + * { margin-top: 6px; }
    .hush { display: flex; align-items: center; gap: 6px; color: var(--ok); font-size: .875rem; }
    .hush b { font-size: inherit; }
    blockquote { padding-inline-start: 12px; border-inline-start: 3px solid var(--line2); color: var(--t2); }
    .words { margin-top: 10px; padding: 12px 14px; border: 0; border-radius: 14px; background: var(--raised); color: var(--text); }
    .care { color: var(--warn); font-weight: 600; }
    .rule { display: flex; gap: 8px; }
    .rule b, .rule bdi, .pick-says b { display: block; }
    .ways { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
    .ways legend { margin-bottom: 8px; }
    .way { display: flex; align-items: center; gap: 9px; min-height: 48px; padding: 8px 14px; border: 1px solid var(--line2); border-radius: 12px; font-weight: 600; cursor: pointer; }
    .way input, .sure input { flex: none; width: 1.25rem; height: 1.25rem; margin: 0; accent-color: var(--acc); }
    .way:has(input:checked) { border-color: var(--acc); background: var(--tint); }
    .offer { flex: 1 1 100%; padding: 12px; border-radius: 12px; background: var(--raised); }
    @supports selector(:has(*)) { .ways:not(:has(.other input:checked)) .offer { display: none; } }
    .cells { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-top: 8px; }
    .cells span, .ask span { display: block; margin-bottom: 4px; font-weight: 600; }
    .ask { display: block; margin-top: 16px; }
    .field { display: block; width: 100%; min-height: 48px; padding: 10px 12px; border: 1px solid var(--line2); border-radius: 12px; background: var(--card); color: var(--text); font: inherit; -webkit-appearance: none; appearance: none; }
    textarea.field { resize: vertical; }
    .field[aria-invalid="true"] { border: 2px solid var(--warn); }
    .pick-says { padding: 10px 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--card); }

    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 9px; min-height: 48px; margin: 0; padding: 8px 18px; border: 1px solid var(--line2); border-radius: 13px; background: var(--card); color: var(--text); font: inherit; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; -webkit-appearance: none; appearance: none; }
    .btn.main { width: auto; max-width: none; margin: 0; border-color: var(--acc); background: var(--acc); color: var(--on); }
    .btn.main.gap { margin-top: 24px; }
    .btn.small { min-height: 44px; }
    .btn:disabled { opacity: .55; cursor: default; }
    .bar { position: -webkit-sticky; position: sticky; bottom: 0; display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 8px 12px; padding: 10px 16px 14px; border-top: 1px solid var(--line); background: var(--card); }
    .bar .says { flex: 1 1 100%; order: -1; color: var(--t2); font-size: .9375rem; text-align: center; }
    .bar .main { flex: 1 1 auto; padding: 8px 18px; }
    .asks { flex: 1 1 100%; max-height: 32vh; overflow-y: auto; }
    .asks .rule { justify-content: center; margin-bottom: 4px; }
    .asks .sure { justify-content: center; }
    .sure { display: flex; align-items: center; gap: 9px; min-height: 44px; color: var(--warn); font-weight: 600; }

    .happened li { position: relative; display: flex; gap: 12px; padding-bottom: 12px; }
    .happened li i { flex: none; width: 10px; height: 10px; margin-top: .5em; border: 2px solid var(--line2); border-radius: 50%; }
    .happened .good i { border-color: var(--ok); background: var(--ok); }
    .paper { margin-top: 16px; padding: 18px; border: 1px solid var(--line); border-radius: 16px; background: #FFFFFF; color: #19191B; }
    .paper .t2, .paper small { color: #5B5B62; }
    .paper .h2 { font-weight: 600; }
    .paper h3 { margin-top: 16px; color: #0C6B63; }
    .paper li { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 8px 0; border-top: 1px solid #1A1A1C1C; }
    .tag { flex: none; padding: 1px 10px; border: 1px solid #14693A80; border-radius: 10px; color: #14693A; font-size: .875rem; font-weight: 600; }
    .ring { display: grid; place-content: center; width: 52px; height: 52px; margin-bottom: 10px; border: 2px solid var(--ok); border-radius: 50%; background: var(--okb); color: var(--ok); }
    .todo li { padding: 8px 0; border-top: 1px solid var(--line); }
    .who-said { margin-top: 12px; }
    .who-said li { padding: 4px 0; }
    .go { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 16px; margin-top: 12px; padding: 14px 16px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
    .go div { flex: 1 1 16rem; min-width: 0; }
    .acts { display: flex; flex-wrap: wrap; gap: 8px; }
    .to-sign { margin-top: 12px; }
    .back summary { min-height: 44px; padding: 10px 0; color: var(--acc); font-weight: 600; cursor: pointer; }
    .back form > * + * { margin-top: 10px; }
    .lines h3 { margin: 18px 0 6px; }
    .lines > p.row { margin-top: 14px; }
    .row { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: 100%; min-height: 48px; margin: 0 0 6px; padding: 10px 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--card); color: var(--text); font: inherit; text-align: start; cursor: pointer; }
    .row.on { border-color: var(--okl); background: var(--okb); }
    .row svg { color: var(--t2); }

    @media (max-width: 519px) { .only span { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); } }
    @media (min-width: 640px) { .both:not(.small):not(.alone) { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
    @media (min-width: 720px) { .steps { padding: 10px 24px; } .steps li span { display: inline; } .steps li + li::before { width: 36px; } }
    @media (min-width: 1000px) {
        .two { display: grid; grid-template-columns: minmax(0, 1fr) 400px; grid-template-rows: 1fr; }
        main.main { padding: 26px 26px 32px; }
        .two > .aside { margin: 0; padding: 26px; border-top: 0; border-inline-start: 1px solid var(--line); }
        .stay { position: -webkit-sticky; position: sticky; top: 26px; }
        .bar { grid-column: 1 / -1; justify-content: flex-end; padding: 12px 26px; }
        .asks { flex: 0 1 auto; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 4px 20px; }
        .asks .rule { margin: 0; }
        .bar .says { flex: 1 1 0; order: 0; text-align: start; }
        .bar .main { flex: none; }
    }
</style>
