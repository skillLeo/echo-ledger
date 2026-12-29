{{-- The look of "What now?" and "Check": the colours and the frame of "Send", and a white page that stays white in the dark, as paper does. --}}
<style>
    @if ($hasUrdu)
    @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFC; }
    @endif
    :root { --back: #E9E7E1; --page: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --panel: #FFFFFF; --ok: #14693A; --okl: #14693A80; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; }
    @media (prefers-color-scheme: dark) {
        :root { --back: #0A0A0B; --page: #111113; --card: #18181B; --raised: #222226; --line: #FFFFFF14; --line2: #FFFFFF70; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --on: #0B1F1E; --tint: #1D2C2D; --panel: #141416; --ok: #4ADE80; --okl: #4ADE8070; --warn: #FDB022; --warnb: #231808; --warnl: #FDB02261; }
    }
    /* Paper is white for everybody: what is typed on it and asked in it has the light colours. */
    .paper { --page2: #F6F5F2; --card: #FFFFFF; --raised: #EFEDE8; --line: #1A1A1C1C; --line2: #1A1A1C80; --text: #19191B; --t2: #5B5B62; --acc: #0C6B63; --on: #FFFFFF; --tint: #E7F0EF; --ok: #14693A; --okl: #14693A80; --warn: #8A4B08; --warnb: #FFF5E1; --warnl: #B5650866; color-scheme: light; }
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
    [dir="rtl"] .turn > svg { transform: scaleX(-1); }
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
    .steps li + li::before { content: ""; flex: 0 1 auto; width: 14px; height: 1px; margin-inline-start: 9px; background: var(--line2); }
    .steps li span { display: none; overflow-wrap: normal; }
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
    .gift { margin-inline: -4px; }
    .press { display: contents; }
    .acts { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    .note { padding: 10px 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); color: var(--warn); font-weight: 600; }

    .over { position: fixed; bottom: 100px; left: 16px; right: 16px; max-width: 460px; margin: 0 auto; z-index: 2; }
    .open-ask { color: var(--warn); font-size: .9375rem; }
    .told .price_dates p > .open-ask { font-weight: 500; }
    .told-line p > .open-ask { display: block; }

    /* What now? */
    .now { width: 100%; max-width: 820px; margin: 0 auto; padding: 28px 16px 32px; }
    .now.mid { max-width: 620px; }
    .now.mid h1, .now.mid .lead { text-align: center; }
    .now h1 { font-size: 1.875rem; letter-spacing: -.02em; }
    [lang="ar"] .now h1, [lang="ur"] .now h1 { letter-spacing: 0; }
    .now > * + * { margin-top: 18px; }
    .now .lead { margin-top: 4px; }
    .now.mid > form { text-align: center; }
    .opts { display: grid; gap: 14px; }
    .opt { display: flex; align-items: center; gap: 14px; padding: 12px 18px; border: 1px solid var(--line); border-radius: 15px; background: var(--card); color: var(--text); text-decoration: none; }
    .opt.big { flex-direction: column; align-items: stretch; gap: 14px; padding: 20px; border-color: var(--line2); border-radius: 20px; }
    .opt.on { border: 2px solid var(--acc); padding: 11px 17px; background: var(--tint); }
    .opt.big.on { padding: 19px; }
    .opt.off { border-color: var(--line); color: var(--t2); }
    .opt .pic { display: grid; place-content: center; flex: none; color: var(--t2); }
    .opt.big .pic { width: 44px; height: 44px; border-radius: 13px; background: var(--raised); }
    .opt.big.on .pic { background: var(--acc); color: var(--on); }
    .row1 { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    .opt .in { min-width: 0; }
    .opt .in > * { display: block; }
    .opt b { font-weight: 600; }
    .opt.big b { font-size: 1.25rem; line-height: 1.4; }
    [lang="ur"] .opt.big b { line-height: 2; }
    .opt em { padding: 3px 12px; border-radius: 16px; background: var(--acc); color: var(--on); font-style: normal; font-size: .875rem; font-weight: 600; }
    .opt .in em { width: fit-content; margin-bottom: 4px; }
    .because { display: flex; align-items: center; gap: 8px; font-size: .9375rem; font-weight: 500; }
    .opt.on .because { color: var(--acc); }
    .because svg, .with svg, .yes svg { width: 1.1rem; height: 1.1rem; }
    .sample { display: flex; align-items: center; justify-content: space-between; gap: 10px; min-height: 58px; margin-top: auto; padding: 9px 14px; border-radius: 12px; background: #FFFFFF; color: #19191B; font-weight: 600; }
    .yes { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 10px; background: #0C6B63; color: #FFFFFF; font-size: .875rem; }
    .sample .pen { width: 150px; height: 40px; stroke: #2F55B5; stroke-width: 2.2; }
    .off .sample { opacity: .5; }
    .told > * + * { margin-top: 18px; }
    .told-top { display: flex; align-items: center; gap: 12px; }
    .told-top .pic { display: grid; place-content: center; flex: none; width: 36px; height: 36px; border-radius: 10px; background: var(--acc); color: var(--on); }
    .told .price_dates { padding: 12px 16px 4px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
    .told .price_dates h3 { color: var(--acc); font-size: .9375rem; padding-bottom: 6px; }
    .told-line { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 7px 0; }
    .told-line p { flex: 1; min-width: 0; }
    .told .price_dates .told-line { border-top: 1px solid var(--line); }
    .told .price_dates p > * { display: block; font-weight: 600; }
    .told .price_dates p > .t2 { font-size: .9375rem; font-weight: 400; }
    .told .minute { flex: none; border-color: transparent; background: none; padding-inline-end: 0; }
    .told-line { position: relative; }
    .with { display: flex !important; align-items: center; gap: 8px; }
    .making li { display: flex; align-items: center; gap: 12px; padding: 8px 0; color: var(--t2); }
    .making .is { color: var(--text); font-weight: 600; }
    .making .was { color: var(--text); }
    .making .was i { border-color: transparent; background: var(--tint); color: var(--acc); }
    .making svg { width: 1rem; height: 1rem; }
    .heard { border-top: 1px solid var(--line); margin-top: 8px !important; }
    .heard li { display: flex; gap: 14px; padding: 10px 0; border-bottom: 1px solid var(--line); }
    .heard .at { flex: none; min-width: 3em; font-variant-numeric: tabular-nums; }
    .voices { display: grid; gap: 12px; }
    .taken { display: grid; gap: 12px; }
    .taken textarea { resize: vertical; line-height: 1.6; unicode-bidi: normal; field-sizing: content; min-height: 9rem; max-height: 32rem; }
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
    .paper { position: relative; padding: 20px 16px; border-radius: 14px; background: #FFFFFF; color: var(--text); box-shadow: 0 1px 2px #0000001F, 0 10px 30px #00000014; }
    .p2 { margin-top: 4px; color: var(--t2); }
    .paper .by { margin-top: 20px; font-size: .9375rem; }
    /* --in is how far a group's own frame moves its lines in: the minute beside the paper stays in one column. */
    .group { --in: 0px; margin-top: 18px; }
    .head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 12px; }
    .group.price_dates { --in: 17.5px; padding: 10px 16px 4px; border: 1.5px solid var(--acc); border-radius: 14px; }
    .price_dates .head { color: var(--acc); padding-bottom: 4px; }
    .group.not_included, .group.open, .group.terms { --in: 16px; padding: 12px 16px; border-radius: 12px; background: var(--page2); }
    .group.open { background: var(--warnb); }
    .group.open .head { color: var(--warn); }
    .needs { padding: 2px 12px; border-radius: 16px; background: var(--tint); color: var(--acc); font-size: .875rem; font-weight: 600; }
    .line { position: relative; scroll-margin: 90px; }
    .line + .line { border-top: 1px solid var(--line); }
    .line .words { position: relative; display: grid; gap: 0 14px; padding: 9px 0; padding-inline-end: 84px; min-height: 48px; color: inherit; text-decoration: none; align-content: center; }
    .tasks .words { padding-inline-start: 40px; }
    .face { position: absolute; inset-inline-start: 0; top: 11px; width: 26px; height: 26px; border-radius: 50%; background: var(--raised); color: var(--acc); font-size: .875rem; font-weight: 600; line-height: 26px; text-align: center; }
    [lang="ur"] .face { top: 15px; }
    a.words:hover .v { text-decoration: underline; text-decoration-color: var(--line2); text-underline-offset: 4px; }
    .line .k, .line .s { color: var(--t2); }
    .line .s { font-size: .9375rem; }
    .price_dates .v { font-weight: 600; }
    .line.waits > .words .v { color: var(--t2); }
    .line .beside { position: absolute; top: 9px; line-height: 1; }
    /* On the side where the words of the paper make room for it. Its own direction is that of the owner, and can be the other one. */
    .paper[dir="ltr"] .beside { right: 0; }
    .paper[dir="rtl"] .beside { left: 0; }
    .minute { display: inline-flex; align-items: center; gap: 5px; min-height: 32px; padding: 4px 10px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); color: var(--t2); font: inherit; font-size: .875rem; line-height: 1.2; font-variant-numeric: tabular-nums; }
    a.minute { position: relative; text-decoration: none; }
    a.minute::after { content: ""; position: absolute; inset: -8px -4px; }
    button.minute { cursor: pointer; }
    button.minute::after { content: ""; position: absolute; inset: -8px -4px; }
    .minute.on svg { fill: currentColor; }
    .minute.on { border-color: var(--acc); background: var(--tint); color: var(--acc); }
    .minute.mine { max-width: 84px; border: 0; padding: 4px 0; background: none; text-align: end; }
    .minute svg { width: .85rem; height: .85rem; color: var(--acc); }
    .tasks .held { padding-inline-start: 40px; }
    .yours { margin: 0 0 10px; padding: 6px 12px; border: 1px dashed var(--okl); border-radius: 10px; font-size: .9375rem; }
    .tasks .yours { margin-inline-start: 40px; }
    .yours .eyes { display: flex; align-items: center; gap: 6px; color: var(--ok); font-size: .875rem; }
    .yours svg { flex: none; width: 1rem; height: 1rem; }
    .yours p { margin: 0; color: var(--t2); overflow-wrap: anywhere; }
    .held { padding: 0 0 10px; color: var(--warn); font-size: .9375rem; }
    .ask { padding: 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); }
    .line .ask { margin: 2px 0 14px; }
    .ask > * + * { margin-top: 8px; }
    .ask h3, .ask h4, .ask h2 { color: var(--warn); }
    .ask .count { float: inline-end; margin: 0; color: var(--t2); font-size: .875rem; }
    .ask .quiet { gap: 4px 18px; margin-top: 2px; }
    .heard-as { color: var(--t2); font-size: .9375rem; }
    .parts { display: grid; gap: 2px; margin-bottom: 0; }
    .parts dt { color: var(--t2); font-size: .9375rem; }
    .parts dd { margin: 0 0 8px; font-weight: 600; }
    .parts mark { padding: 1px 8px; border-radius: 8px; background: var(--card); color: var(--text); box-decoration-break: clone; -webkit-box-decoration-break: clone; }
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

    .aside { padding: 20px 16px 24px; border-top: 1px solid var(--line); background: var(--panel); }
    .aside .part { margin-top: 14px; }
    .aside .part:not(.ask) { padding-top: 14px; border-top: 1px solid var(--line); }
    .item { padding: 10px 0; }
    .item + .item { border-top: 1px solid var(--line); }
    .item .acts { margin-top: 8px; }
    .item.side { display: flex; align-items: center; gap: 12px; }
    .item.side > div, .item.side > p { flex: 1; min-width: 0; }
    .item.side > svg { color: var(--t2); }
    .item.side > .btn, .item.side > .press > .btn { flex: none; }
    .aside .btn { min-height: 44px; padding: 6px 14px; }

    .bar { position: -webkit-sticky; position: sticky; bottom: 0; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 8px 10px; padding: 10px 16px 14px; border-top: 1px solid var(--line); background: var(--card); z-index: 1; }
    .bar .says { grid-column: 1 / -1; grid-row: 1; color: var(--t2); font-size: .9375rem; text-align: center; }
    .bar .says svg { width: 1.1rem; height: 1.1rem; margin-inline-end: 6px; color: var(--ok); vertical-align: -.2em; }
    .bar .says.warn { color: var(--warn); }
    .bar form, .bar form .btn { width: 100%; }

    @media (min-width: 720px) {
        .who span { display: none; }
        .only, .chip { display: flex; }
        .steps { padding: 10px 24px; }
        .steps li span { display: inline; }
        .steps li + li::before { width: 36px; }
        .top { padding: 9px 16px; }
        .now { padding: 56px 32px 40px; }
        .opts { grid-template-columns: 1fr 1fr; }
        .paper { padding: 24px 32px 26px; }
        .paper .price_dates .words { grid-template-columns: 172px minmax(0, 1fr); }
        .paper .price_dates .words .s { grid-column: 2; }
        .paper .price_dates .words .v:only-child { grid-column: 1 / -1; }
    }
    @media (min-width: 1000px) {
        .all.two { height: 100vh; height: 100dvh; }
        .two .body { display: grid; grid-template-columns: minmax(0, 1fr) 396px; min-height: 0; }
        .two .body > * { overflow-y: auto; }
        .two .now { max-width: none; margin: 0; padding: 40px max(40px, (100% - 820px) / 2); align-content: safe center; }
        .two .now h1 { font-size: 2.25rem; }
        .desk { padding: 24px 100px 32px; }
        .aside { padding: 24px 26px; border-top: 0; border-inline-start: 1px solid var(--line); }
        .bar { position: static; display: flex; align-items: center; min-height: 72px; padding: 11px 26px; }
        .bar .says { flex: 1; text-align: end; }
        .bar form, .bar form .btn { width: auto; }
        /* The minute stands beside the paper: the other person never has it. */
        .line .words { padding-inline-end: 0; }
        .paper .line .beside { left: auto; right: calc(-118px - var(--in)); width: 78px; }
        .beside .minute { color: var(--text); }
    }
    /* Beside the paper it is as dark as the desk. */
    @media (min-width: 1000px) and (prefers-color-scheme: dark) {
        .beside { --card: #18181B; --line: #FFFFFF14; --text: #EDEDED; --t2: #A1A1A6; --acc: #3FB8AF; --tint: #1D2C2D; }
    }
</style>
