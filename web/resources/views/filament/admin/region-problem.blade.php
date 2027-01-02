{{--
    Since 2.4.1, on every page of the admin panel while the privacy page says that AssemblyAI hears our sound in Europe and the
    setting sends it elsewhere (App\Support\SoundInEurope). For super admins. It has no × and goes with the setting. The same
    look as the line about the mail (mail-problem), and as there plain PHP asks, so a page has no trace of it while all is well.
--}}
@php($viewer = auth()->user())
<?php if ($viewer instanceof \App\Models\User && $viewer->is_super_admin && ! \App\Support\SoundInEurope::isTrue()): ?>
    <div data-region-problem role="alert" style="margin-bottom:1rem">
        <x-filament::callout color="danger" icon="heroicon-o-globe-europe-africa" heading="Our privacy page is wrong right now."
            description="It says that AssemblyAI hears our sound in Europe. The data region is set to the United States.">
            <x-slot name="footer">
                <x-filament::link color="danger" :href="\App\Filament\Admin\Pages\Settings::getUrl(['tab' => 'recording'], panel: 'admin')">Open the data region</x-filament::link>
            </x-slot>
        </x-filament::callout>
    </div>
<?php endif; ?>
