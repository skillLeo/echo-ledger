{{-- The company pages' shared look (Refund, Contact, About; since v2.1), in the classic site's values. --}}
@push('head')
    <style>
        .page { max-width: 760px; }
        .page h1 { margin-bottom: 8px; }
        .page .lead { margin: 0 0 28px; color: var(--muted); font-size: 18px; }
        html[lang='ur'] .page .lead { line-height: 1.9; }
        .page h2 { margin: 36px 0 10px; font-size: 20px; }
        .page p { margin: 0 0 12px; }
        .page ul, .page ol { margin: 0 0 12px; padding-inline-start: 22px; }
        .page li { margin: 6px 0; }
        .page .note { color: var(--muted); font-size: 15px; }
        .facts { display: grid; grid-template-columns: minmax(150px, 220px) 1fr; margin: 0; border: 1px solid var(--line); border-radius: 14px; background: var(--card); overflow: hidden; }
        .facts dt, .facts dd { margin: 0; padding: 12px 16px; border-bottom: 1px solid var(--line); }
        .facts dt { color: var(--muted); font-size: 15px; }
        .facts dd { font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .facts dt:last-of-type, .facts dd:last-of-type { border-bottom: 0; }
        @media (max-width: 560px) { .facts { grid-template-columns: 1fr; } .facts dt { padding-bottom: 0; border-bottom: 0; } }
        .ways { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); margin: 0 0 8px; }
        .way { display: flex; flex-direction: column; gap: 6px; padding: 18px; border: 1px solid var(--line); border-radius: 14px; background: var(--card); }
        .way h2 { margin: 0; font-size: 16px; color: var(--muted); font-weight: 600; }
        .way .value { margin: 0; font-size: 18px; font-weight: 600; overflow-wrap: anywhere; }
        .way .value a { color: var(--text); text-decoration: none; }
        .way .value a:hover, .way .value a:focus-visible { color: var(--accent); text-decoration: underline; }
        .way p { margin: 0; color: var(--muted); font-size: 15px; }
        .way address, address.way { font-style: normal; line-height: 1.55; }
        .address-card { max-width: 420px; }
        .steps { counter-reset: step; list-style: none; padding: 0 !important; }
        .steps li { position: relative; padding-inline-start: 40px; margin: 12px 0; }
        .steps li::before { counter-increment: step; content: counter(step); position: absolute; inset-inline-start: 0; top: 1px; width: 26px; height: 26px; border-radius: 999px; background: var(--accent-soft); color: var(--accent); font-size: 14px; font-weight: 600; line-height: 26px; text-align: center; }
        .callout { margin: 0 0 8px; padding: 16px 18px; border-radius: 14px; background: var(--accent-soft); }
        .callout strong { color: var(--accent); }
        html[lang='ur'] .facts dd, html[lang='ur'] .way .value { direction: ltr; text-align: right; unicode-bidi: plaintext; }
    </style>
@endpush
