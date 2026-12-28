{{-- People & projects (design pictures 22, 23 and 25): the styles of both pages and of the rules, with the console's own values. --}}
<style>
    @font-face { font-family: "Noto Naskh Arabic"; src: url("{{ asset('fonts/noto-naskh-arabic-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
    .el-pp { --pp-line: 1.5; container: el-pp / inline-size; display: flex; flex-direction: column; gap: var(--space-5); color: var(--text); font-size: .875rem; line-height: var(--pp-line); }
    .el-pp:lang(ur) { --pp-line: 2.1; }
    .el-pp:lang(ar), .el-pp [lang="ar"] { font-family: "Noto Naskh Arabic", var(--font-sans-stack); }
    .el-pp:lang(ar) { --pp-line: 1.7; }
    .el-pp:lang(ur), .el-pp [lang="ur"] { font-family: "EL Nastaliq", var(--font-sans-stack); }
    .el-pp [lang="en"] { font-family: var(--font-sans-stack); line-height: 1.5; }
    .el-pp :is(h1, h2, p, ul, ol, dl, dd) { margin: 0; padding: 0; }
    .el-pp :is(h1, h2) { font-family: inherit; }
    .el-pp :is(ul, ol) { list-style: none; }
    /* The console lets a paragraph's own words decide its direction. Lines of values in isolates have none, so theirs is the page's. */
    .fi-body .el-pp[dir='rtl'] :is(p, dd, dt, li, h1, h2, label):not([dir]) { unicode-bidi: isolate; }
    .el-pp .pp-quiet { color: var(--text-muted); font-size: .8125rem; }
    .el-pp .pp-said { overflow-wrap: anywhere; text-align: start; }
    /* Words of the other direction stand on the page's side. */
    .el-pp[dir="ltr"] .pp-said[dir="rtl"], .el-pp[dir="rtl"] .pp-said[dir="ltr"] { text-align: end; }
    .el-pp svg { flex: none; width: 1.125rem; height: 1.125rem; }
    .el-pp a:not(.fi-btn) { color: inherit; text-decoration: none; }
    .el-pp .fi-btn { font-family: inherit; }

    .el-pp .pp-head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3) var(--space-4); }
    .el-pp .pp-titles { flex: 1 1 20rem; min-width: 0; }
    .el-pp h1 { font-size: 1.75rem; line-height: 1.3; font-weight: 600; overflow-wrap: anywhere; }
    .el-pp:lang(ur) h1 { line-height: 2; }
    .el-pp:lang(ar) h1 { line-height: 1.6; }
    .el-pp .pp-name { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-1) var(--space-3); }
    .el-pp .pp-titles > p { color: var(--text-muted); }
    .el-pp .pp-does { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
    .el-pp a.pp-link { color: var(--accent-text); font-weight: 500; font-size: .875rem; min-height: 2.25rem; display: inline-flex; align-items: center; }
    .el-pp .pp-link:hover { text-decoration: underline; }
    .el-pp .pp-crumbs { display: flex; flex-wrap: wrap; gap: var(--space-2); font-size: .8125rem; color: var(--text-muted); }
    .el-pp .pp-crumbs a:hover { color: var(--text); text-decoration: underline; }
    .el-pp .pp-square { flex: none; display: inline-grid; place-items: center; width: 2.75rem; height: 2.75rem; border-radius: var(--radius-lg); background: var(--surface-3); color: var(--text-muted); font: 600 1.125rem/1 var(--font-sans-stack); }
    .el-pp .pp-square.pp-on { background: var(--accent-soft); color: var(--accent-text); }

    .el-pp .pp-tools { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
    .el-pp .pp-labels { flex: 0 1 auto; display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .el-pp .pp-chip { display: inline-flex; align-items: center; min-height: 2.25rem; padding: 0 var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-full); color: var(--text-muted); font: inherit; font-size: .875rem; background: transparent; cursor: pointer; }
    .el-pp .pp-chip:hover { border-color: var(--border-strong); color: var(--text); }
    .el-pp .pp-chip[aria-pressed="true"] { background: var(--surface-3); border-color: transparent; color: var(--text); font-weight: 600; }
    .el-pp :is(.pp-field, .pp-pick) { width: 100%; min-height: 2.5rem; padding: var(--space-2) var(--space-3); border: 1px solid var(--border-strong); border-radius: var(--radius-field); background: var(--surface); color: var(--text); font: inherit; font-size: .875rem; }
    .el-pp .pp-field::placeholder { color: var(--text-muted); opacity: 1; }
    .el-pp .pp-search { flex: 1 1 14rem; max-width: 20rem; margin-inline-start: auto; }
    .el-pp :is(button, a, input, textarea, select):focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

    .el-pp .pp-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 19rem), 1fr)); gap: var(--space-4); }
    .el-pp .pp-card { position: relative; min-width: 0; display: flex; flex-direction: column; gap: var(--space-3); padding: var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); content-visibility: auto; contain-intrinsic-size: auto 16rem; }
    .el-pp .pp-card:hover { border-color: var(--border-strong); }
    .el-pp .pp-card.pp-soon { border-color: var(--accent); }
    .el-pp .pp-card[hidden] { display: none; }
    .el-pp .pp-card-head { display: flex; align-items: center; gap: var(--space-3); min-width: 0; }
    .el-pp .pp-card-head > div { flex: 1; min-width: 0; }
    .el-pp .pp-card h2 { font-size: 1rem; line-height: 1.5; font-weight: 600; }
    .el-pp .pp-card h2 a { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .el-pp .pp-card h2 a[lang="ur"] { line-height: 2.2; }
    .el-pp .pp-card h2 a::after { content: ""; position: absolute; inset: 0; border-radius: inherit; }
    .el-pp .pp-card h2 a:focus-visible { outline: none; }
    .el-pp .pp-card:has(h2 a:focus-visible) { outline: 2px solid var(--accent); outline-offset: 2px; }
    .el-pp .pp-when { display: flex; align-items: center; gap: var(--space-2); font-weight: 500; }
    .el-pp .pp-soon .pp-when { color: var(--accent-text); }
    .el-pp .pp-card dl { display: flex; flex-direction: column; gap: var(--space-1); font-size: .875rem; }
    .el-pp .pp-card dl > div { display: flex; gap: var(--space-3); }
    .el-pp .pp-card dt { flex: none; width: 5.5rem; color: var(--text-muted); }
    .el-pp .pp-card dd { flex: 1; min-width: 0; overflow-wrap: anywhere; }
    .el-pp .pp-foot { margin-top: auto; display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-2); padding-top: var(--space-3); border-top: 1px solid var(--border); font-size: .875rem; }
    .el-pp .pp-foot > span, .el-pp .pp-state { display: inline-flex; align-items: center; gap: var(--space-2); }
    .el-pp .pp-good { color: var(--success); }
    .el-pp .pp-open { color: var(--warning); }
    .el-pp .pp-calm { color: var(--text-muted); }

    .el-pp .pp-loose { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3) var(--space-4); padding: var(--space-4) var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--accent-soft); }
    .el-pp .pp-loose .pp-square { background: var(--accent); color: var(--surface); }
    .el-pp .pp-loose > div:nth-of-type(1) { flex: 1 1 20rem; min-width: 0; }
    .el-pp .pp-loose h2 { font-size: 1rem; font-weight: 600; }
    .el-pp .pp-empty { display: flex; flex-direction: column; align-items: flex-start; gap: var(--space-2); padding: var(--space-6) 0; }
    .el-pp .pp-empty h2 { font-size: 1rem; font-weight: 600; }

    .el-pp .pp-first { align-self: center; width: 100%; max-width: 27rem; display: flex; flex-direction: column; gap: var(--space-5); padding: var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
    .el-pp .pp-drawn { display: flex; flex-direction: column; align-items: center; padding: var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); }
    .el-pp .pp-drawn > ul { width: 100%; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--space-2); }
    .el-pp .pp-drawn > ul > li { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: var(--space-1); padding: var(--space-3) var(--space-1); border-radius: var(--radius-md); background: var(--surface-3); color: var(--text-muted); font-size: .8125rem; text-align: center; }
    .el-pp .pp-stem { width: 2px; height: 1.25rem; background: var(--border-strong); }
    .el-pp .pp-drawn .pp-square { border: 1px solid var(--accent); }
    .el-pp .pp-drawn .pp-square svg { width: 1.5rem; height: 1.5rem; }
    .el-pp .pp-agreed { width: 100%; display: flex; align-items: center; gap: var(--space-3); padding: var(--space-3) var(--space-4); border: 1px solid var(--success); border-radius: var(--radius-md); background: color-mix(in srgb, var(--success) 10%, transparent); }
    .el-pp .pp-agreed b { display: block; font-weight: 600; }
    .el-pp .pp-kinds { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .el-pp .pp-kinds li { padding: var(--space-1) var(--space-3); border: 1px solid var(--border); border-radius: var(--radius-full); color: var(--text-muted); font-size: .8125rem; }
    .el-pp .pp-steps { display: flex; flex-direction: column; gap: var(--space-3); }
    .el-pp .pp-steps li { display: flex; align-items: center; gap: var(--space-3); }
    .el-pp .pp-number { flex: none; display: inline-grid; place-items: center; width: 1.75rem; height: 1.75rem; border-radius: var(--radius-full); background: var(--accent-soft); color: var(--accent-text); font: 600 .8125rem/1 var(--font-sans-stack); }
    .el-pp .pp-number.pp-on { background: var(--accent); color: var(--surface); }

    .el-pp .pp-where { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); padding-top: var(--space-1); font-size: .875rem; }
    .el-pp .pp-where > svg { color: var(--text-muted); }
    .el-pp .pp-small { display: inline-flex; align-items: center; justify-content: center; gap: var(--space-2); min-height: 2.25rem; padding: 0 var(--space-3); border: 1px solid var(--border-strong); border-radius: var(--radius-md); background: transparent; color: var(--text); font: inherit; font-size: .875rem; font-weight: 500; white-space: nowrap; cursor: pointer; }
    .el-pp .pp-small:hover { background: var(--surface-3); }
    .el-pp .pp-small.pp-round { border-radius: var(--radius-full); min-height: 1.875rem; font-size: .8125rem; color: var(--text-muted); }
    .el-pp .pp-small.pp-plain { border-color: transparent; }
    .el-pp .pp-small.pp-soft, .el-pp a.pp-small.pp-soft { border-color: transparent; background: var(--accent-soft); color: var(--accent-text); }
    .el-pp .pp-small.pp-soft:hover { border-color: var(--accent); }
    .el-pp .pp-small.pp-main { border-color: transparent; background: var(--accent); color: var(--surface); font-weight: 600; }
    .el-pp .pp-small.pp-bad { color: var(--danger); }
    .el-pp .pp-small svg { width: 1rem; height: 1rem; }
    .el-pp .pp-small[disabled] { opacity: .6; cursor: default; }

    .el-pp .pp-order { display: flex; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
    .el-pp .pp-order > p { flex: none; width: 10rem; display: flex; align-items: center; padding: var(--space-3) var(--space-4); font-weight: 600; font-size: .875rem; }
    .el-pp .pp-order > ol { flex: 1; min-width: 0; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .el-pp .pp-order li { min-width: 0; display: flex; align-items: center; gap: var(--space-3); padding: var(--space-3) var(--space-4); border-inline-start: 1px solid var(--border); font-size: .875rem; }
    .el-pp .pp-order li b { display: block; font-weight: 600; }
    .el-pp .pp-order .pp-number:not(.pp-on) { background: var(--surface-3); color: var(--text-muted); }
    .el-pp .pp-tabs { display: flex; gap: var(--space-1); overflow-x: auto; border-bottom: 1px solid var(--border); scrollbar-width: thin; }
    .el-pp .pp-tabs button { flex: none; display: inline-flex; align-items: center; gap: var(--space-2); min-height: 2.75rem; padding: 0 var(--space-4); border: 0; border-bottom: 2px solid transparent; background: none; color: var(--text-muted); font: inherit; font-size: .875rem; cursor: pointer; }
    .el-pp .pp-tabs button:hover { color: var(--text); }
    .el-pp .pp-tabs button:focus-visible { outline-offset: -2px; }
    .el-pp .pp-tabs button[aria-selected="true"] { border-color: var(--accent); color: var(--text); font-weight: 600; }
    .el-pp .pp-tabs span { font: 500 .8125rem/1 var(--font-sans-stack); color: var(--text-muted); font-variant-numeric: tabular-nums; }

    .el-pp .pp-rows { display: flex; flex-direction: column; gap: var(--space-2); }
    .el-pp .pp-row { display: flex; align-items: center; gap: var(--space-2) var(--space-4); padding: var(--space-4) var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
    .el-pp .pp-what { flex: 1; min-width: 0; }
    .el-pp .pp-proof { min-width: 0; }
    /* What is known, its proof, how sure it is and the button stand under each other from row to row. */
    .el-pp .pp-facts { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 7fr) auto auto; }
    .el-pp .pp-fact { display: grid; grid-column: 1 / -1; grid-template-columns: subgrid; }
    .el-pp .pp-fact .pp-end { display: contents; }
    .el-pp .pp-fact .pp-small { grid-column: 4; }
    .el-pp .pp-what b { display: block; font-size: 1rem; font-weight: 600; overflow-wrap: anywhere; }
    .el-pp .pp-row .pp-end { flex: none; margin-inline-start: auto; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: var(--space-2) var(--space-4); }
    .el-pp .pp-state { font-size: .8125rem; font-weight: 500; }
    .el-pp .pp-state[data-state="agreed"], .el-pp .pp-state[data-state="changed"] { color: var(--accent-text); }
    .el-pp .pp-state:is([data-state="open"], [data-state="unsure"]) { color: var(--warning); }
    .el-pp .pp-state:is([data-state="document"], [data-state="said"], [data-state="noted"], [data-state="cancelled"]) { color: var(--text-muted); }

    /* Nobody has looked at it yet: quiet words with a sign, under the value they speak of. */
    .el-pp .pp-mark { display: inline-flex; align-items: center; gap: var(--space-1); min-height: 1.75rem; padding: 0; border: 0; background: none; color: var(--text-muted); font: inherit; font-size: .8125rem; font-weight: 400; text-align: start; cursor: pointer; }
    .el-pp .pp-mark span { text-decoration: underline dotted; text-underline-offset: .3em; }
    .el-pp .pp-mark:hover { color: var(--text); }
    .el-pp .pp-mark svg { width: 1rem; height: 1rem; }
    .el-pp .pp-look { display: flex; scroll-margin: 8rem; }
    .el-pp .pp-fact[data-unchecked] .pp-state { color: var(--text-muted); }
    .el-pp .pp-point { display: block; }
    /* The whole card leads to the person; the mark leads to its own fact there. */
    .el-pp .pp-point .pp-mark { position: relative; display: flex; width: fit-content; }

    /* The tab Agreed (picture 63). */
    .el-pp .pp-deal { display: grid; grid-template-columns: minmax(0, 1fr) 18rem; align-items: start; gap: var(--space-6); }
    .el-pp .pp-deal-main { display: flex; flex-direction: column; gap: var(--space-6); min-width: 0; }
    .el-pp .pp-deal h2 { margin-bottom: var(--space-3); font-size: 1rem; font-weight: 600; }
    .el-pp .pp-deal-main h2 + p { margin-bottom: var(--space-3); }
    .el-pp .pp-deal-icon svg { width: 1.25rem; height: 1.25rem; }
    .el-pp .pp-row[data-signed] { border-color: var(--success); }
    .el-pp .pp-deal-things { display: flex; flex-direction: column; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
    .el-pp .pp-deal-things > li { display: grid; grid-template-columns: 9rem minmax(0, 1fr); align-items: center; gap: var(--space-3) var(--space-4); padding: var(--space-4) var(--space-5); }
    .el-pp .pp-deal-things > li + li { border-top: 1px solid var(--border); }
    .el-pp .pp-deal-things b { font-weight: 600; overflow-wrap: anywhere; }
    .el-pp .pp-deal-things ol { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    /* The arrow belongs to its step, so on a new line it stands in front of it there. */
    .el-pp .pp-deal-things ol > li { display: flex; align-items: center; gap: var(--space-2); max-width: 100%; }
    .el-pp .pp-deal-things [data-step] { display: flex; flex-direction: column; min-width: 0; padding: var(--space-2) var(--space-3); border: 1px solid var(--border); border-radius: var(--radius-md); }
    .el-pp .pp-deal-things ol > li + li::before { content: "→"; flex: none; color: var(--text-muted); font-family: var(--font-sans-stack); line-height: 1; }
    .el-pp[dir="rtl"] .pp-deal-things ol > li + li::before { content: "←"; }
    .el-pp .pp-deal-things small { color: var(--text-muted); font-size: .8125rem; }
    .el-pp .pp-deal-things [data-step="was"] { border-color: color-mix(in srgb, var(--danger) 45%, transparent); background: color-mix(in srgb, var(--danger) 8%, transparent); }
    .el-pp .pp-deal-things [data-step="was"] s { color: var(--danger); text-decoration-thickness: 1px; }
    .el-pp .pp-deal-things [data-step="stands"] { border-color: var(--success); background: color-mix(in srgb, var(--success) 10%, transparent); }
    .el-pp .pp-deal-things [data-step="stands"] span { color: var(--success); font-weight: 600; }
    .el-pp .pp-deal-things [data-step="asked"] { border-style: dashed; border-color: var(--border-strong); color: var(--text-muted); }
    .el-pp .pp-deal-side { display: flex; flex-direction: column; gap: var(--space-4); padding: var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
    .el-pp .pp-deal-side h2 { margin: 0; }
    .el-pp .pp-deal-side ol { display: flex; flex-direction: column; gap: var(--space-2); }
    .el-pp .pp-deal-side li { display: flex; align-items: center; gap: var(--space-3); padding: var(--space-3); border: 1px solid var(--border); border-radius: var(--radius-md); }
    .el-pp .pp-deal-side li b { display: block; font-weight: 600; }
    .el-pp .pp-deal-side [data-best] { border-color: var(--success); background: color-mix(in srgb, var(--success) 10%, transparent); }
    .el-pp .pp-deal-side [data-best] b { color: var(--success); }
    .el-pp .pp-deal-bars { flex: none; display: inline-flex; align-items: flex-end; gap: 2px; height: 1.125rem; }
    .el-pp .pp-deal-bars i { width: 4px; height: 40%; border-radius: 1px; background: var(--border); }
    .el-pp .pp-deal-bars i:nth-child(2) { height: 60%; }
    .el-pp .pp-deal-bars i:nth-child(3) { height: 80%; }
    .el-pp .pp-deal-bars i:nth-child(4) { height: 100%; }
    .el-pp .pp-deal-bars i[data-on] { background: var(--success); }
    .el-pp .pp-deal-side [data-best] i[data-on] { background: var(--success); }
    .el-pp .pp-deal-note { padding-top: var(--space-3); border-top: 1px solid var(--border); font-size: .8125rem; }

    .el-pp .pp-rules { display: flex; flex-direction: column; gap: var(--space-4); max-width: 60rem; }
    .el-pp .pp-add { display: flex; gap: var(--space-3); }
    .el-pp .pp-add .pp-field { flex: 1; min-width: 0; }
    .el-pp .pp-told { display: flex; flex-direction: column; gap: var(--space-3); padding: var(--space-4) var(--space-5); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-2); }
    .el-pp .pp-told label { display: flex; flex-direction: column; gap: var(--space-1); font-size: .875rem; }
    .el-pp .pp-wrong { color: var(--danger); font-size: .875rem; }
    /* Paper is white, in the dark too. */
    .el-pp .pp-paper { display: block; box-sizing: border-box; width: 100%; height: auto; border: 1px solid var(--border); border-radius: var(--radius-md); }
    .el-pp .pp-hide { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    .el-pp [x-cloak] { display: none !important; }

    @container el-pp (max-width: 56rem) {
        .el-pp .pp-order { flex-direction: column; }
        .el-pp .pp-order > p { width: auto; }
        .el-pp .pp-order > ol { grid-template-columns: 1fr 1fr; }
        .el-pp .pp-order li { border-inline-start: 0; border-top: 1px solid var(--border); }
        .el-pp .pp-deal { grid-template-columns: minmax(0, 1fr); }
        .el-pp .pp-facts { display: flex; }
        .el-pp .pp-fact { display: flex; flex-wrap: wrap; }
        .el-pp .pp-fact :is(.pp-what, .pp-proof) { flex: 1 1 100%; }
        .el-pp .pp-fact .pp-end { display: flex; width: 100%; margin: 0; justify-content: space-between; }
    }
    @container el-pp (max-width: 34rem) {
        .el-pp .pp-titles { flex-basis: 12rem; }
        .el-pp .pp-head { align-items: flex-start; }
        .el-pp .pp-search { flex: 1 1 100%; max-width: none; }
        .el-pp .pp-labels { flex-wrap: nowrap; overflow-x: auto; flex-basis: 100%; scrollbar-width: none; }
        .el-pp .pp-chip { flex: none; min-height: 2.75rem; }
        .el-pp .pp-small { min-height: 2.75rem; }
        .el-pp .pp-mark { min-height: 2.75rem; }
        .el-pp .pp-where { gap: 0 var(--space-2); }
        .el-pp .pp-where .pp-plain { padding: 0 var(--space-1); }
        .el-pp .pp-row { flex-wrap: wrap; padding: var(--space-4); }
        .el-pp .pp-deal-things > li { grid-template-columns: minmax(0, 1fr); padding: var(--space-4); }
        .el-pp .pp-deal .pp-row > .pp-what { flex-basis: 60%; }
        .el-pp .pp-row .pp-end { width: 100%; }
        .el-pp .pp-add { flex-direction: column; }
        .el-pp .pp-does { width: 100%; }
        .el-pp .pp-does > * { flex: 1 1 auto; }
        .el-pp .pp-loose .pp-does { flex-direction: column; align-items: stretch; }
        .el-pp .pp-tabs button { padding: 0 var(--space-3); }
    }
</style>
