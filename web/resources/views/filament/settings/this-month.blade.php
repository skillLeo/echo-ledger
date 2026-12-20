{{-- The Overview's "This month": minutes, Call Assistant (PR-C02), storage and devices, then Plan & usage (in the console's language). --}}
@php($meters = array_values(array_filter(\App\Filament\Support\UpgradeFlow::meters($context), fn (array $m): bool => in_array($m['id'], ['plan.usage.minutes', 'plan.usage.live_assist', 'plan.usage.storage', 'plan.usage.devices'], true))))
<x-el.section :title="__('This month')" class="el-set-only-wide">
    @foreach ($meters as $meter)
        @include('filament.settings.meter', ['meter' => $meter, 'withId' => false])
    @endforeach
    <x-el.row :title="\App\Filament\Support\ConsoleV2::any() ? __('Plan & billing') : __('Plan & usage')" :href="\App\Filament\Auth\EditProfile::settingsUrl('plan')" :value="$context->plan()->name" chevron />
</x-el.section>
