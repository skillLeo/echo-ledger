{{-- The look of the field to sign in. The paper under a signature is white in the dark too, as it is in the file. --}}
<style>
    .signs { margin: 12px 0 0; padding: 0; border: 0; min-width: 0; }
    .ways2 { display: flex; gap: 4px; margin-bottom: 10px; padding: 4px; border-radius: 13px; background: var(--raised); }
    .ways2 label { position: relative; flex: 1; }
    .ways2 input { position: absolute; opacity: 0; width: 100%; height: 100%; margin: 0; cursor: pointer; }
    .ways2 span { display: flex; align-items: center; justify-content: center; min-height: 44px; border-radius: 10px; color: var(--t2); font-weight: 600; }
    .ways2 input:checked + span { background: var(--card); color: var(--text); box-shadow: 0 1px 2px #1A1A1C33; }
    .ways2 input:focus-visible + span { outline: 3px solid var(--acc); outline-offset: 1px; }
    .ink { position: relative; }
    .ink canvas { display: block; width: 100%; height: auto; border: 1.5px dashed #1A1A1C80; border-radius: 14px; background: #FFFFFF; cursor: crosshair; touch-action: none; }
    .wipe { position: absolute; top: 4px; right: 4px; min-width: 44px; min-height: 44px; padding: 0 12px; border: 0; background: none; color: #0C6B63; font: inherit; font-weight: 600; cursor: pointer; }
    [dir="rtl"] .wipe { right: auto; left: 4px; }
    .wipe:focus-visible { outline: 3px solid #0C6B63; outline-offset: -3px; border-radius: 12px; }
    .lab { display: block; font-weight: 600; margin-bottom: 4px; }
    .hand { min-height: 0; margin-top: 8px; }
    .hand:not(:empty) { padding: 8px 16px; border: 1px solid #1A1A1C1C; border-radius: 14px; background: #FFFFFF; color: #2B4C8C; font: italic 1.75rem/1.6 "Snell Roundhand", "Segoe Script", "Brush Script MT", Georgia, serif; }
    [lang="ar"] .hand, [lang="ur"] .hand { font-style: normal; }
    .tick { display: flex; align-items: flex-start; gap: 11px; min-height: 48px; padding: 11px 0; font-weight: 500; cursor: pointer; }
    .tick input { flex: none; width: 1.5rem; height: 1.5rem; margin: 0; accent-color: var(--acc); }
    .tick input:focus-visible { outline: 3px solid var(--acc); outline-offset: 2px; }
</style>
