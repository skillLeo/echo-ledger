{{--
    Since 2.4.1, on every page of the admin panel while the site cannot send mail (App\Services\Health\MailWatch): since when,
    what it means and the way to the mail settings. For super admins, who can put it right. It has no × and goes by itself. It
    only reads what is known: no page waits for a mail server.
--}}
@php
    $user = auth()->user();
    $since = $user instanceof \App\Models\User && $user->is_super_admin ? app(\App\Services\Health\MailWatch::class)->since() : null;
@endphp
@if ($since)
    @php
        $began = \App\Support\Formats::local($since);
        // "9:32 PM" stays on one line.
        $time = str_replace(' ', "\u{A0}", \App\Support\Formats::time($since));
        $when = $began->isToday() ? $time : \App\Filament\Support\ConsoleDates::day($began).', '.$time;
    @endphp
    <div data-mail-problem role="alert" style="margin-top:var(--space-4)">
        <x-filament::callout color="danger" icon="heroicon-o-envelope" :heading="\App\Support\Brand::name().' cannot send mail since '.$when.'.'"
            description="Sign-up and password mails do not arrive.">
            <x-slot name="footer">
                <x-filament::link color="danger" :href="\App\Filament\Admin\Pages\Settings::getUrl(['tab' => 'email'], panel: 'admin')">Open the mail settings</x-filament::link>
            </x-slot>
        </x-filament::callout>
    </div>
@endif
