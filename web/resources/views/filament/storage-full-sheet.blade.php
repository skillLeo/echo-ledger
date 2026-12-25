{{--
    The "Storage full" sheet (as the apps' StorageFullSheet): once a day while the person's storage is full, over
    whatever page is open. It says what happens to new recordings and offers Not now, Get more storage (Upgrade when the
    plan takes no add-ons) and Free up space. The day each person answered it is kept in this browser, so on a shared
    computer one person's answer is not another's.
--}}
@php
    $banner = app(\App\Services\Storage\StorageBanners::class)->of(auth()->user());
@endphp
@if ($banner && $banner['level'] === 'full')
    <div x-data="{
            key: 'el-storage-full-sheet-{{ auth()->id() }}',
            today: new Date().toLocaleDateString('en-CA'),
            init() {
                let seen = null;
                try { seen = window.localStorage.getItem(this.key) } catch (e) {}
                if (seen !== this.today) this.$nextTick(() => this.$dispatch('open-modal', { id: 'storage-full' }));
            },
            answered() {
                try { window.localStorage.setItem(this.key, this.today) } catch (e) {}
            },
        }"
        x-on:close-modal.window="if ($event.detail?.id === 'storage-full') answered()"
        x-on:modal-closed.window="if ($event.detail?.id === 'storage-full') answered()"
        data-storage-full-sheet>
        <x-filament::modal id="storage-full" :heading="__('Storage full')" :description="$banner['sheet']" width="md" footer-actions-alignment="end">
            <x-slot name="footerActions">
                <x-filament::button color="gray" x-on:click="answered(); $dispatch('close-modal', { id: 'storage-full' })">{{ __('Not now') }}</x-filament::button>
                <x-filament::button color="gray" tag="a" :href="$banner['get_more_url']" x-on:click="answered()">{{ $banner['get_more_label'] }}</x-filament::button>
                <x-filament::button tag="a" :href="$banner['free_up_url']" x-on:click="answered()">{{ __('Free up space') }}</x-filament::button>
            </x-slot>
        </x-filament::modal>
    </div>
@endif
