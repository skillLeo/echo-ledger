{{-- The free Pro trial's days left above the new Library (App\Filament\Resources\CaptureSessions\Widgets\TrialLineWidget). --}}
<x-filament-widgets::widget>
    @if ($days !== null)
        <x-notice id="trial-line" :state="'trial:'.$days" :href="$url" class="el-waiting-chip" data-trial-line="{{ $days }}">
            @svg('heroicon-o-sparkles', 'el-waiting-chip-icon', ['aria-hidden' => 'true'])
            <span class="el-waiting-chip-label" dir="auto">{{ $label }}</span>
            <span class="el-waiting-chip-dot" aria-hidden="true">·</span>
            <a href="{{ $url }}" class="el-waiting-chip-action el-stretch">{{ __('See plans') }}</a>
        </x-notice>
    @endif
</x-filament-widgets::widget>
