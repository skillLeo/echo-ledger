{{--
    Two levels (UX-11, DES-05): one page of a settings group as a section of the group's page, at its own anchor
    (#settings-part-{page}). With several pages each is titled by its page as a level-2 heading, text only and never a
    link, and its own section titles are a level under it. A group of one page isn't titled twice.
--}}
<section class="el-set-part" id="settings-part-{{ $page }}" data-settings-part="{{ $page }}" @if ($titled) aria-labelledby="settings-part-{{ $page }}-title" @endif>
    @if ($titled)
        <h2 class="el-set-part-head" id="settings-part-{{ $page }}-title" tabindex="-1">{{ $title }}</h2>
    @endif
    {!! \App\Filament\Support\SettingsHeadings::within($titled ? 3 : 2, fn () => $getChildSchema()) !!}
</section>
