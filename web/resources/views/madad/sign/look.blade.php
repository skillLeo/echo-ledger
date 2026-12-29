{{-- What an agreement to sign has beside the look of the owner's answer. --}}
<style>
    .who2 { margin-top: 18px; padding: 16px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
    .who2 legend { float: left; width: 100%; font-size: 1.0625rem; }
    [dir="rtl"] .who2 legend { float: right; }
    .who2 legend + * { clear: both; }
    .who2 > .ask:first-of-type { margin-top: 0; padding-top: 10px; }
    .pair { display: grid; grid-template-columns: minmax(0, 1fr); gap: 0 14px; }
    .sw { display: flex; align-items: center; gap: 14px; min-height: 60px; padding: 10px 14px; border: 1px solid var(--line); border-radius: 14px; background: var(--card); cursor: pointer; }
    .sw + .sw { margin-top: 8px; }
    .sw span { flex: 1; }
    .sw input { flex: none; position: relative; width: 46px; height: 28px; margin: 0; border: 1px solid var(--line2); border-radius: 14px; background: var(--raised); -webkit-appearance: none; appearance: none; cursor: pointer; }
    .sw input::after { content: ""; position: absolute; top: 3px; inset-inline-start: 3px; width: 20px; height: 20px; border-radius: 50%; background: var(--t2); }
    .sw input:checked { border-color: var(--acc); background: var(--acc); }
    .sw input:checked::after { inset-inline-start: 21px; background: var(--on); }
    .sw input:focus-visible { outline: 3px solid var(--acc); outline-offset: 2px; }
    .law { display: flex; gap: 10px; padding: 12px 14px; border: 1px solid var(--warnl); border-radius: 14px; background: var(--warnb); color: var(--warn); font-weight: 600; }
    .left { padding: 12px 14px; border: 1px solid var(--line); border-radius: 14px; background: var(--raised); }
    .paper li { flex-wrap: wrap; }
    .paper li .in { flex: 1 1 14rem; min-width: 0; }
    .tags { display: flex; flex-wrap: wrap; gap: 4px; }
    .tags .tag { border-color: #1A1A1C40; color: #5B5B62; font-weight: 500; }
    .tags .tag_std { border-color: #0C6B6380; color: #0C6B63; }
    .tags .tag_new { border-color: #8A4B0880; color: #8A4B08; }
    .hands { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; margin-top: 8px; padding-top: 14px; border-top: 1px solid #1A1A1C1C; }
    .paper .hands li { display: block; padding: 0; border: 0; }
    .hands .pic { display: flex; align-items: flex-end; min-height: 72px; padding-bottom: 6px; border-bottom: 1.5px solid #19191B; }
    .hands .pic svg { width: auto; max-width: 100%; height: 64px; stroke-width: 7; vertical-align: 0; }
    .hands .pic em { color: #2B4C8C; font: italic 1.75rem/1.5 "Snell Roundhand", "Segoe Script", "Brush Script MT", Georgia, serif; }
    .hands .pic em:lang(ar) { font-style: normal; }
    .now { margin-top: 10px; }
    .now .field { flex: 1 1 14rem; }
    .office { margin: 22px 0 0; padding: 16px; border: 1px solid var(--line); border-radius: 16px; background: var(--card); }
    .office legend { float: left; width: 100%; font-size: 1.0625rem; font-weight: 600; }
    [dir="rtl"] .office legend { float: right; }
    .office legend + * { clear: both; padding-top: 4px; }
    .office .seen { display: flex; gap: 10px; margin-top: 10px; padding: 10px 12px; border-radius: 12px; background: var(--warnb); color: var(--warn); }
    .two-ways { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; margin-top: 12px; }
    .two-ways label { display: flex; align-items: center; gap: 10px; min-height: 48px; padding: 8px 14px; border: 1px solid var(--line2); border-radius: 12px; font-weight: 600; cursor: pointer; }
    .two-ways input { flex: none; width: 1.375rem; height: 1.375rem; margin: 0; accent-color: var(--acc); }
    .two-ways label:has(input:checked) { border-color: var(--acc); }
    .to-answer { margin: 12px 0 16px; }
    .ways-back { margin-top: 16px; }
    .ways-back summary { min-height: 44px; padding: 10px 0; color: var(--acc); font-weight: 600; cursor: pointer; }
    .ways-back details > * + * { margin-top: 10px; }
    .stopped { max-width: 40rem; margin: 24px auto; }
    @media (min-width: 640px) { .pair { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } .hands { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
</style>
