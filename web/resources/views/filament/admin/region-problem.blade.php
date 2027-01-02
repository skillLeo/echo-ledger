{{--
    Since 2.4.1, on every page of the admin panel while the privacy page says that AssemblyAI hears our sound in Europe and the
    setting sends it elsewhere (App\Support\SoundInEurope). For super admins. It goes with the setting. Plain PHP asks for it, so
    a page has no trace of it while all is well (Livewire marks every @if).
--}}
@php($viewer = auth()->user())
<?php if ($viewer instanceof \App\Models\User && $viewer->is_super_admin && ! \App\Support\SoundInEurope::isTrue()): ?>
    <div data-region-problem>
        @include('filament.admin.problem-line', [
            'icon' => 'heroicon-o-globe-europe-africa',
            'text' => 'Our privacy page is wrong right now.',
            'more' => 'It says that AssemblyAI hears our sound in Europe. The data region is set to the United States.',
            'button' => 'Open the data region',
            'url' => \App\Filament\Admin\Pages\Settings::getUrl(['tab' => 'recording'], panel: 'admin'),
        ])
    </div>
<?php endif; ?>
