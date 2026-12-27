{{-- How old calls (over the recordings) and papers with a price (over the files) look: one card of a project's page. --}}
<style>
    @font-face { font-family: "Noto Naskh Arabic"; src: url("{{ asset('fonts/noto-naskh-arabic-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
    .el-old { display: flex; flex-direction: column; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); }
    .el-old p, .el-old h3, .el-old h4 { margin: 0; }
    .el-old > section { display: flex; flex-direction: column; gap: var(--space-3); padding: var(--space-4) var(--space-5); }
    .el-old > section + section { border-top: 1px solid var(--border); }
    .el-old .el-old-title { font-size: 1rem; line-height: 1.5rem; font-weight: 600; color: var(--text); }
    .el-old .el-old-muted { font-size: .875rem; line-height: 1.375rem; color: var(--text-muted); }
    .el-old .el-old-title:lang(ur) { line-height: 2.1; }
    .el-old .el-old-muted:lang(ur), .el-old .el-old-told:lang(ur) { line-height: 2; }
    .el-old .el-old-who { display: flex; flex-direction: column; gap: var(--space-1); }
    .el-old .el-old-line { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3) var(--space-5); }
    .el-old .el-old-line > div:first-child { flex: 1 1 18rem; min-width: 0; display: flex; flex-direction: column; gap: var(--space-1); }
    .el-old .el-old-sum { font-variant-numeric: tabular-nums; color: var(--text); }
    .el-old .el-old-told { display: flex; gap: var(--space-2); align-items: flex-start; font-size: .875rem; line-height: 1.375rem; color: var(--warning); }
    .el-old .el-old-told svg { width: 1.125rem; height: 1.125rem; flex: none; margin-top: .125rem; }
    .el-old .el-old-list { display: flex; flex-direction: column; margin: 0; padding: 0; list-style: none; }
    .el-old .el-old-list > li { padding-block: var(--space-3); border-top: 1px solid var(--border); }
    .el-old .el-old-list > li:last-child { padding-bottom: 0; }
    .el-old .el-old-name { font-size: .9375rem; line-height: 1.5; font-weight: 500; color: var(--text); overflow-wrap: anywhere; }
    .el-old .el-old-bar { height: 4px; border-radius: 2px; background: var(--surface-2); overflow: hidden; }
    .el-old .el-old-bar > span { display: block; height: 100%; background: var(--accent); }
    .el-old .el-old-voices { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--space-3); }
    .el-old .el-old-voice { display: flex; flex-direction: column; gap: var(--space-2); min-height: 2.75rem; padding: var(--space-4); text-align: start; border: 1px solid var(--border-strong); border-radius: var(--radius-md); background: transparent; color: var(--text); cursor: pointer; }
    .el-old .el-old-voice:hover { background: var(--surface-2); }
    .el-old .el-old-voice:focus-visible { outline: 2px solid var(--focus, var(--accent)); outline-offset: 2px; }
    .el-old .el-old-voice[disabled] { opacity: .6; cursor: default; }
    .el-old .el-old-said { display: block; width: 100%; font-size: .9375rem; line-height: 1.6; overflow-wrap: anywhere; text-align: start; }
    .el-old .el-old-said:lang(ar) { font-family: "Noto Naskh Arabic", var(--font-sans-stack); font-size: 1.0625rem; line-height: 1.8; }
    .el-old .el-old-said:lang(ur) { font-family: "EL Nastaliq", var(--font-sans-stack); line-height: 2.2; }
    .el-old .el-old-me { font-size: .8125rem; font-weight: 600; color: var(--accent-text); }
    @media (max-width: 560px) {
        .el-old > section { padding: var(--space-4); }
        .el-old .el-old-voices { grid-template-columns: minmax(0, 1fr); }
        .el-old .el-old-line > .fi-btn { width: 100%; }
    }
</style>
