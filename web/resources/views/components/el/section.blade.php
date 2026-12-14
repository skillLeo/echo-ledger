{{--
    One Settings section (since v1.7): a sentence-case header, one container, footer lines under it. The header is a
    level-2 heading, or level 3 inside a titled section of a settings group's page (SettingsHeadings).
--}}
@props(['title' => null, 'footer' => null, 'setting' => null])
<section {{ $attributes->class(['el-set-section']) }} @if ($setting) id="setting-{{ $setting }}" tabindex="-1" data-setting="{{ $setting }}" @endif>
    @if (filled($title))
        <h{{ \App\Filament\Support\SettingsHeadings::level() }} class="el-set-head">{{ $title }}</h{{ \App\Filament\Support\SettingsHeadings::level() }}>
    @endif
    <div class="el-set-box">
        {{ $slot }}
    </div>
    @foreach (array_filter((array) $footer) as $line)
        <p class="el-set-foot">{{ $line }}</p>
    @endforeach
    {{ $after ?? '' }}
</section>
