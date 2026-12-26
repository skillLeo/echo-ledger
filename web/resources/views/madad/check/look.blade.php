{{-- The look of "What now?" and "Check": the colours and the frame of "Send", and a white page that stays white in the dark, as paper does. --}}
<style>
    @if ($hasUrdu)
    @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFC; }
    @endif
    :root { --back: #E9E7E1; --page: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --ok: #14693A; --okl: #14693A80; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; }
    @media (prefers-color-scheme: dark) {
        :root { --back: #0A0A0B; --page: #111113; --card: #18181B; --raised: #222226; --line: #FFFFFF14; --line2: #FFFFFF70; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --on: #0B1F1E; --tint: #1D2C2D; --ok: #4ADE80; --okl: #4ADE8070; --warn: #FDB022; --warnb: #231808; --warnl: #FDB02261; }
    }
    /* Paper is white for everybody: what is typed on it and asked in it has the light colours. */
    .paper { --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; color-scheme: light; }
    * { box-sizing: border-box; }
    [hidden] { display: none !important; }
    body { margin: 0; background: var(--page); color: var(--text); font: 1rem/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; -webkit-text-size-adjust: 100%; overflow-wrap: anywhere; }
    [lang="en"] { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5; }
    [lang="ar"], [lang="ar"] body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Arabic", "Geeza Pro", sans-serif; line-height: 1.65; }
    [lang="ur"], [lang="ur"] body { font-family: "EL Nastaliq", system-ui, sans-serif; line-height: 2.1; }
    h1, h2, h3, h4, p, ol, ul, fieldset, legend { margin: 0; padding: 0; border: 0; min-width: 0; }
    ol, ul { list-style: none; }
    h1, .h1 { font-size: 1.625rem; line-height: 1.3; font-weight: 600; }
    [lang="ar"] h1, [lang="ar"].paper .h1 { line-height: 1.5; }
    [lang="ur"] h1, [lang="ur"].paper .h1 { font-size: 1.5rem; line-height: 2; }
    h2, h3, h4, legend { display: block; font-size: 1rem; font-weight: 600; }
    .t2 { color: var(--t2); }
    svg { width: 1.25rem; height: 1.25rem; flex: none; fill: none; stroke: currentColor; stroke-width: 1.75; stroke-linecap: round; stroke-linejoin: round; }
    a { color: var(--acc); }
    a:focus-visible, button:focus-visible, summary:focus-visible, .field:focus-visible, .pick:focus-within { outline: 3px solid var(--acc); outline-offset: 2px; }

    .all { display: flex; flex-direction: column; min-height: 100vh; min-height: 100dvh; }
    .top { display: flex; align-items: center; gap: 10px; padding: 10px 16px; background: var(--card); border-bottom: 1px solid var(--line); }
    .mark { flex: none; display: grid; place-content: center; width: 36px; height: 36px; border-radius: 10px; background: var(--tint); color: var(--acc); }
    .who { flex: 1; min-width: 0; line-height: 1.35; }
    .who b { display: block; font-weight: 600; }
    .who span { display: block; color: var(--ok); font-size: .875rem; }
    [lang="ur"] .who span { line-height: 2.1; }
    .only { display: none; align-items: center; gap: 6px; padding: 4px 10px; border: 1px dashed var(--okl); border-radius: 10px; color: var(--ok); font-size: .875rem; }
    .only svg, .chip svg { width: 1rem; height: 1rem; }
    .x { display: grid; place-content: center; width: 44px; height: 44px; border-radius: 12px; color: var(--t2); }
    .steps { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 8px 16px; background: var(--card); border-bottom: 1px solid var(--line); }
    .steps ol { display: flex; align-items: center; min-width: 0; }
    .steps li { display: flex; align-items: center; gap: 9px; color: var(--t2); }
    .steps li + li::before { content: ""; width: 14px; height: 1px; margin-inline-start: 9px; background: var(--line2); }
    .steps li span { display: none; }
    .steps i, .making i { display: grid; place-content: center; flex: none; width: 28px; height: 28px; border: 1px solid var(--line2); border-radius: 50%; font-style: normal; font-weight: 600; font-size: .875rem; line-height: 1; }
    .steps .is i, .making .is i { border-color: var(--acc); background: var(--acc); color: var(--on); }
    .steps .is span { display: inline; color: var(--text); font-weight: 600; }
    .chip { display: none; align-items: center; gap: 7px; padding: 4px 12px; border-radius: 10px; background: var(--raised); font-size: .875rem; font-weight: 600; }

    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 9px; min-height: 48px; margin: 0; padding: 8px 18px; border: 1px solid var(--line2); border-radius: 13px; background: var(--card); color: var(--text); font: inherit; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; -webkit-appearance: none; appearance: none; }
    .btn.main { border-color: var(--acc); background: var(--acc); color: var(--on); }
    .btn.wide { width: 100%; }
    .btn.plain { border-color: transparent; background: none; color: var(--acc); }
    .btn:disabled { opacity: .55; cursor: default; }
    .link { min-height: 44px; padding: 8px 4px; border: 0; background: none; color: var(--t2); font: inherit; text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }
    a.link { display: inline-flex; align-items: center; }
    .press { display: contents; }
    .acts { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    .note { padding: 10px 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); color: var(--warn); font-weight: 600; }

    /* What now? */
    .now { flex: 1; width: 100%; max-width: 760px; margin: 0 auto; padding: 28px 16px 32px; }
    .now > * + * { margin-top: 18px; }
    .now h1, .now .lead { text-align: center; }
    .now .lead { margin-top: 6px; }
    .now > form { text-align: center; }
    .opts { display: grid; gap: 12px; }
    .opt { display: flex; align-items: flex-start; gap: 14px; padding: 20px; border: 1px solid var(--line2); border-radius: 20px; background: var(--card); color: var(--text); text-decoration: none; }
    .opt.on { border: 2px solid var(--acc); padding: 19px; }
    .opt.off { border-color: var(--line); background: none; color: var(--t2); }
    .opt .pic { display: grid; place-content: center; flex: none; width: 44px; height: 44px; border-radius: 12px; background: var(--raised); color: var(--t2); }
    .opt.on .pic { background: var(--tint); color: var(--acc); }
    .opt .in { min-width: 0; }
    .opt .in > * { display: block; }
    .opt b { font-size: 1.125rem; font-weight: 600; }
    .opt em { width: fit-content; margin-bottom: 6px; padding: 2px 10px; border-radius: 8px; background: var(--tint); color: var(--acc); font-style: normal; font-size: .875rem; font-weight: 600; }
    .opt .because { margin-top: 8px; font-size: .9375rem; }
    .opts.small .opt { padding: 14px 18px; border-color: var(--line); }
    .opts.small .opt.on { border-color: var(--acc); }
    .opts.small b { font-size: 1rem; }
    .making li { display: flex; align-items: center; gap: 12px; padding: 8px 0; color: var(--t2); }
    .making .is { color: var(--text); font-weight: 600; }
    .making .was { color: var(--text); }
    .making .was i { border-color: transparent; background: var(--tint); color: var(--acc); }
    .making svg { width: 1rem; height: 1rem; }
    .heard { border-top: 1px solid var(--line); margin-top: 8px !important; }
    .heard li { display: flex; gap: 14px; padding: 10px 0; border-bottom: 1px solid var(--line); }
    .heard .at { flex: none; min-width: 3em; font-variant-numeric: tabular-nums; }
    .voices { display: grid; gap: 12px; }
    .voice { display: grid; gap: 10px; padding: 18px; border: 1px solid var(--line2); border-radius: 20px; background: var(--card); }

    /* Check */
    .body { flex: 1; }
    .desk { padding: 20px 16px 24px; background: var(--back); }
    .desk > * { max-width: 660px; margin-inline: auto; }
    .desk > * + * { margin-top: 16px; }
    .intro { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px; }
    .tabs { display: flex; padding: 3px; border-radius: 13px; background: var(--raised); }
    .tab { display: flex; align-items: center; gap: 5px; min-height: 44px; padding: 4px 14px; border-radius: 10px; color: var(--t2); font-size: .9375rem; text-decoration: none; }
    .tab.on { background: var(--card); color: var(--text); font-weight: 600; }
    .paper { position: relative; padding: 20px 16px; border-radius: 4px; background: #FFFFFF; color: var(--text); box-shadow: 0 1px 2px #0000001F, 0 10px 30px #00000014; }
    .p2 { margin-top: 4px; color: var(--t2); }
    .paper .by { margin-top: 20px; font-size: .9375rem; }
    .group { margin-top: 20px; }
    .head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 12px; padding-bottom: 6px; border-bottom: 1px solid var(--line2); }
    .needs { color: var(--acc); font-size: .875rem; font-weight: 600; }
    .line { position: relative; border-bottom: 1px solid var(--line); scroll-margin: 90px; }
    .line .words { display: grid; gap: 0 14px; padding: 10px 0; padding-inline-end: 84px; min-height: 48px; color: inherit; text-decoration: none; align-content: center; }
    a.words:hover .v { text-decoration: underline; text-decoration-color: var(--line2); text-underline-offset: 4px; }
    .line .k, .line .s { color: var(--t2); }
    .line .s { font-size: .9375rem; }
    .price_dates .v { font-weight: 600; }
    .line.waits > .words .v { color: var(--t2); }
    .line .beside { position: absolute; top: 9px; inset-inline-end: 0; line-height: 1; }
    .minute { display: inline-flex; align-items: center; gap: 5px; min-height: 32px; padding: 4px 10px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); color: var(--t2); font: inherit; font-size: .875rem; line-height: 1.2; font-variant-numeric: tabular-nums; }
    button.minute { cursor: pointer; }
    button.minute::after { content: ""; position: absolute; inset: -8px -4px; }
    .minute.on { border-color: var(--acc); background: var(--tint); color: var(--acc); }
    .minute.mine { max-width: 84px; border: 0; padding: 4px 0; background: none; text-align: end; }
    .minute svg { width: .8rem; height: .8rem; fill: currentColor; }
    .held { padding: 0 0 10px; color: var(--warn); font-size: .9375rem; }
    .ask { padding: 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); }
    .line .ask { margin: 2px 0 14px; }
    .ask > * + * { margin-top: 8px; }
    .ask h3, .ask h4, .ask h2 { color: var(--warn); }
    .ask .count { float: inline-end; margin: 0; color: var(--t2); font-size: .875rem; }
    .ask .quiet { gap: 4px 18px; margin-top: 2px; }
    .heard-as { color: var(--t2); font-size: .9375rem; }
    .more[open] { flex-basis: 100%; }
    .more summary { list-style: none; }
    .more summary::-webkit-details-marker { display: none; }
    .more form { margin-top: 10px; }
    .row { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; }
    .row label { flex: 1 1 150px; min-width: 0; }
    .edit { display: grid; gap: 12px; padding: 14px 0 16px; }
    .edit.own { padding: 18px; border-radius: 16px; background: var(--card); }
    .edit label > span, .row label > span { display: block; font-size: .9375rem; font-weight: 600; }
    .field { display: block; width: 100%; min-height: 48px; margin-top: 5px; padding: 9px 12px; border: 1px solid var(--line2); border-radius: 12px; background: var(--card); color: var(--text); font: inherit; }
    .field[aria-invalid="true"] { border: 2px solid var(--warn); }
    .hint { color: var(--t2); font-size: .9375rem; }
    .wrong { flex-basis: 100%; color: var(--warn); font-weight: 600; }
    .edit legend { margin-bottom: 6px; font-size: .9375rem; }
    .pick { display: inline-flex; align-items: center; gap: 9px; min-height: 48px; padding: 6px 14px; border: 1px solid var(--line2); border-radius: 12px; background: var(--card); cursor: pointer; }
    .edit .pick > span { font-size: 1rem; font-weight: 400; }
    .pick + .pick { margin-inline-start: 0; }
    .pick small { display: block; color: var(--t2); font-size: .875rem; }
    .pick input { width: 1.15rem; height: 1.15rem; margin: 0; accent-color: var(--acc); flex: none; }
    fieldset > .pick { display: flex; }
    fieldset > .pick + .pick { margin-top: 8px; }

    .aside { padding: 20px 16px 24px; border-top: 1px solid var(--line); background: var(--page); }
    .aside .part { margin-top: 14px; }
    .aside .part:not(.ask) { padding-top: 14px; border-top: 1px solid var(--line); }
    .item { padding: 10px 0; }
    .item + .item { border-top: 1px solid var(--line); }
    .item .acts { margin-top: 8px; }
    .item.side { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    .item.side > .btn, .item.side > .press > .btn { flex: none; }
    .aside .btn { min-height: 44px; padding: 6px 14px; }

    .bar { position: -webkit-sticky; position: sticky; bottom: 0; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 8px 10px; padding: 10px 16px 14px; border-top: 1px solid var(--line); background: var(--card); z-index: 1; }
    .bar .says { grid-column: 1 / -1; grid-row: 1; color: var(--t2); font-size: .9375rem; text-align: center; }
    .bar .says.warn { color: var(--warn); }
    .bar form, .bar form .btn { width: 100%; }

    @media (min-width: 720px) {
        .who span { display: none; }
        .only, .chip { display: flex; }
        .steps { padding: 10px 24px; }
        .steps li span { display: inline; }
        .steps li + li::before { width: 36px; }
        .top { padding: 9px 16px; }
        .now { padding-top: 56px; }
        .opts { grid-template-columns: 1fr 1fr; }
        .paper { padding: 22px 32px; }
        .price_dates .line .words { grid-template-columns: 172px minmax(0, 1fr); }
        .price_dates .line .words .s { grid-column: 2; }
        .price_dates .line .words .v:only-child { grid-column: 1 / -1; }
    }
    @media (min-width: 1000px) {
        .all.two { height: 100vh; height: 100dvh; }
        .two .body { display: grid; grid-template-columns: minmax(0, 1fr) 396px; min-height: 0; }
        .two .body > * { overflow-y: auto; }
        .desk { padding: 24px 100px 32px; }
        .aside { padding: 24px 26px; border-top: 0; border-inline-start: 1px solid var(--line); }
        .bar { position: static; display: flex; align-items: center; min-height: 72px; padding: 11px 26px; }
        .bar .says { flex: 1; text-align: end; }
        .bar form, .bar form .btn { width: auto; }
        /* The minute stands beside the paper: the other person never has it. */
        .line .words { padding-inline-end: 0; }
        .line .beside { inset-inline-end: -118px; width: 78px; }
        .paper .minute { --card: transparent; }
    }
</style>
