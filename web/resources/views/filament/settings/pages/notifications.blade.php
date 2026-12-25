{{-- Settings › Notifications: the browser's own notifications while the console is open (since PARITY 95, as the apps' Notifications), then which emails you get. Account & security and Plan & payments emails always come. --}}
@php
    $off = ! $browser['on'];
    $quietOff = $off || ! $browser['quiet'];
    $words = [
        'title' => \App\Support\Brand::name(),
        'body' => __('Notifications from the console look like this.'),
    ];
@endphp
<div x-data="{
        perm: ('Notification' in window) ? Notification.permission : 'unsupported',
        async turnOn() {
            if (this.perm === 'default') this.perm = await Notification.requestPermission();
            if (this.perm === 'granted') await $wire.setBrowserNotify('on', true);
        },
        async allow() { if (this.perm === 'default') this.perm = await Notification.requestPermission(); },
        test() {
            let shown = false;
            if (this.perm === 'granted') {
                try { new Notification(@js($words['title']), { body: @js($words['body']), tag: 'el-test', silent: {{ $browser['sounds'] ? 'false' : 'true' }} }); shown = true; } catch (e) { shown = false; }
            }
            $wire.browserTestShown(shown);
        },
    }" data-browser-notifications>
    <x-el.section :footer="__('No notifications in quiet hours. They still wait in the bell.')">
        <button type="button" class="el-set-row" id="setting-notifications.enabled" data-setting="notifications.enabled" role="switch" aria-checked="{{ $browser['on'] ? 'true' : 'false' }}"
            @if ($browser['on']) wire:click="setBrowserNotify('on', false)" @else x-on:click="turnOn()" x-bind:aria-disabled="perm === 'unsupported' || perm === 'denied' ? 'true' : null" @endif>
            <span class="el-set-text">
                <span class="el-set-title">{{ __('Show notifications') }}</span>
                <span class="el-set-sub">{{ __('In this browser, while the console is open.') }}</span>
                {{-- Browser notifications pass the system's own rules: a locked screen or a shared screen shows them too. --}}
                <span class="el-set-sub">{{ __('They can show the titles of your recordings, device names and who shared with you, also on a locked screen or while you share your screen.') }}</span>
            </span>
            <span class="el-toggle" aria-hidden="true"></span>
        </button>
        {{-- What this browser says, under the switch: it can't, it was told no, or it hasn't been asked yet. --}}
        <p class="el-set-row el-browser-perm" x-show="perm === 'unsupported'" x-cloak>{{ __('This browser can\'t show notifications.') }}</p>
        <p class="el-set-row el-browser-perm" x-show="perm === 'denied'" x-cloak>{{ __('Notifications are blocked for this site. Allow them in your browser\'s site settings, then come back.') }}</p>
        @if ($browser['on'])
            <div class="el-set-row el-browser-perm" x-show="perm === 'default'" x-cloak>
                <span class="el-set-text"><span class="el-set-title">{{ __('This browser hasn\'t been allowed yet.') }}</span></span>
                <button type="button" class="el-btn el-btn-text" x-on:click="allow()">{{ __('Allow') }}</button>
            </div>
        @endif
        <button type="button" class="el-set-row" id="setting-notifications.sounds" data-setting="notifications.sounds" role="switch" aria-checked="{{ $browser['sounds'] ? 'true' : 'false' }}"
            wire:click="setBrowserNotify('sounds', {{ $browser['sounds'] ? 'false' : 'true' }})" @if ($off) aria-disabled="true" @endif>
            <span class="el-set-text"><span class="el-set-title">{{ __('Play sounds') }}</span></span>
            <span class="el-toggle" aria-hidden="true"></span>
        </button>
        <button type="button" class="el-set-row" id="setting-notifications.quiet" data-setting="notifications.quiet" role="switch" aria-checked="{{ $browser['quiet'] ? 'true' : 'false' }}"
            wire:click="setBrowserNotify('quiet', {{ $browser['quiet'] ? 'false' : 'true' }})" @if ($off) aria-disabled="true" @endif>
            <span class="el-set-text"><span class="el-set-title">{{ __('Quiet hours') }}</span></span>
            <span class="el-toggle" aria-hidden="true"></span>
        </button>
        @foreach (['from' => ['notifications.quiet_from', 'settings_context.quiet_from', 'Quiet hours from'], 'to' => ['notifications.quiet_to', 'settings_context.quiet_to', 'Quiet hours to']] as $key => [$setting, $label, $name])
            <div class="el-set-row" id="setting-{{ $setting }}" tabindex="-1" data-setting="{{ $setting }}" @if ($quietOff) aria-disabled="true" @endif x-data="{ saved: false }">
                <label class="el-set-text" for="el-{{ $setting }}"><span class="el-set-title">{{ __($label) }}</span></label>
                <span class="el-set-control" style="align-items:center;gap:8px">
                    <span class="el-set-saved" x-show="saved" x-cloak aria-hidden="true">@svg('heroicon-m-check')</span>
                    <input id="el-{{ $setting }}" type="time" class="el-select el-set-time" dir="ltr" value="{{ $browser[$key] }}" aria-label="{{ __($name) }}" @disabled($quietOff)
                        x-on:change="saved = false; $event.target.value && $wire.setBrowserNotify('{{ $key }}', $event.target.value).then((ok) => { saved = ok; setTimeout(() => saved = false, 2000) })">
                </span>
            </div>
        @endforeach
    </x-el.section>

    <x-el.section :title="__('Notify me about')">
        @foreach ($kinds as $kind => [$title, $description])
            <button type="button" class="el-set-row" id="setting-notifications.kind.{{ $kind }}" data-setting="notifications.kind.{{ $kind }}" role="switch"
                aria-checked="{{ $browser['kinds'][$kind] ? 'true' : 'false' }}" wire:click="toggleNotifyKind('{{ $kind }}')" @if ($off) aria-disabled="true" @endif>
                <span class="el-set-text">
                    <span class="el-set-title">{{ __($title) }}</span>
                    <span class="el-set-sub">{{ __($description) }}</span>
                </span>
                <span class="el-toggle" aria-hidden="true"></span>
            </button>
        @endforeach
    </x-el.section>

    <x-el.section>
        <button type="button" class="el-set-row" id="setting-notifications.test" data-setting="notifications.test" x-on:click="test()" @if ($off) aria-disabled="true" @endif>
            <span class="el-set-text"><span class="el-set-title">{{ __('Send a test notification') }}</span></span>
        </button>
    </x-el.section>
</div>

<x-el.section :title="__('Email me about')" :footer="__('The bell in the console and the apps tell you either way.')">
    @foreach ($rows as $row)
        <button type="button" class="el-set-row" id="setting-notifications.email.{{ $row['key'] }}" data-setting="notifications.email.{{ $row['key'] }}"
            role="switch" aria-checked="{{ $row['on'] ? 'true' : 'false' }}" wire:click="toggleEmail('{{ $row['key'] }}')">
            <span class="el-set-text"><span class="el-set-title">{{ __($row['label']) }}</span></span>
            <span class="el-toggle" aria-hidden="true"></span>
        </button>
    @endforeach
    <x-el.row setting="notifications.email.account" :title="__('Account & security')" :value="__('Always on')" />
    <x-el.row setting="notifications.email.plan_payments" :title="__('Plan & payments')" :value="__('Always on')" />
</x-el.section>
<div class="el-btn-row"><button type="button" class="el-btn el-btn-text" wire:click="mountAction('resetPage'{!! $resetArguments !!})">{{ $resetLabel }}</button></div>

<style>
    .el-browser-perm { margin: 0; cursor: default; font-size: 13px; color: var(--text-muted); }
    .el-set-time { min-width: 7.5rem; }
    /* A time is written left to right on an Urdu page too, so its arrow stays after it, not on it. */
    [dir='rtl'] .el-set-time { background-position: right 10px center; }
    .el-set-time:disabled { opacity: .6; }
</style>
