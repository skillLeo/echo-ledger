{{-- The console's brand (since v1.5, docs/design/brand): the mark at 24 px, the name at 0.75 of it, the gap at 0.3. A logo
     never mirrors: the mark stays before the name in Urdu too. --}}
<span dir="ltr" style="display: inline-flex; align-items: center; gap: 7px; height: 24px; color: var(--text);">
    <img src="{{ asset('mark.svg') }}" alt="" width="24" height="24" style="height: 24px; width: 24px;">
    <span class="el-brand-name" style="font-weight: 600; font-size: 18px; line-height: 24px; letter-spacing: -0.4px;">@brand</span>
</span>
