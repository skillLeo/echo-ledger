{{--
    The storage banner over every console page (as the apps' StorageBanner, App\Services\Storage\StorageAccount::banner):
    amber at the warning level, closed for a day by × (back sooner if the level rises); red at urgent and full, closed
    by × until the next visit (docs/DESIGN_SYSTEM.md "Notices": something still true keeps × and swipe). Free up space
    and Get more storage (Upgrade when the plan takes no add-ons). Nothing below the warning level or with unlimited
    storage.
--}}
@php
    $banner = app(\App\Services\Storage\StorageAccount::class)->banner(auth()->user());
@endphp
@if ($banner)
    @php
        $danger = $banner['level'] !== 'warning';
        $tone = $danger ? 'danger' : 'warning';
    @endphp
    <x-notice id="storage" :state="$banner['level']" :remember="$danger ? 'visit' : 'day'" :role="$danger ? 'alert' : 'status'"
        class="el-notice-box" data-storage-banner="{{ $banner['level'] }}"
        style="flex-wrap:wrap;background:var(--{{ $tone }}-50);color:var(--{{ $tone }}-800);border:1px solid var(--{{ $tone }}-300)">
        <span class="el-notice-text" dir="auto" style="min-width:min(100%, 16rem)">{{ $banner['text'] }}</span>
        <span style="display:inline-flex;flex-wrap:wrap;gap:.5rem">
            <x-filament::button size="xs" color="gray" tag="a" :href="$banner['free_up_url']">{{ __('Free up space') }}</x-filament::button>
            <x-filament::button size="xs" color="gray" tag="a" :href="$banner['get_more_url']">{{ $banner['get_more_label'] }}</x-filament::button>
        </span>
    </x-notice>
@endif
