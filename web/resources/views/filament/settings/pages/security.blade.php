{{--
    Settings › Sign-in & security: the password, two-step sign-in (and its recovery codes), Google, passkeys, the
    browsers signed in, the sign-in activity and Sign out everywhere.
--}}
<x-el.section>
    {{-- What the row does, as the apps' row says it: Change, or Not set without a password. --}}
    <x-el.row setting="security.password" :title="__('Password')" click="mountAction('changePassword')" :value="$hasPassword ? __('Change') : __('settings_context.password_not_set')" />
    <x-el.row setting="security.two_step" :title="__('Two-step sign-in')" :value="$twoStep ? __('On') : __('Off')"
        :click="$twoStep ? 'mountAction(\'disableAppAuthentication\')' : 'setUpTwoStep'" />
    @if ($twoStep)
        <x-el.row setting="security.recovery" :title="__('Recovery codes')" click="mountAction('regenerateAppAuthenticationRecoveryCodes')" />
    @endif
    @if ($google)
        @if ($googleLinked)
            <x-el.row setting="security.google" :title="__('Google sign-in')" :value="__('Connected')" click="mountAction('unlinkGoogle')" />
        @else
            {{-- Since QA-H03 linking asks "Confirm it's you" first (WebProof), then goes to Google. --}}
            <x-el.row setting="security.google" :title="__('Google sign-in')" :value="__('Not connected')" :click="$googleConfigured ? 'linkGoogle' : null" />
        @endif
    @endif
</x-el.section>
@if ($twoStep)
    <p class="el-set-foot">{{ __('Two-step sign-in asks for a code from your authenticator app when you sign in.') }}</p>
@endif

@if ($passkeysOn)
    @include('filament.passkey-script')
    <x-el.section :title="__('Passkeys')" setting="security.passkeys">
        @foreach ($passkeys as $passkey)
            <div class="el-set-row has-icon">
                @svg('heroicon-o-finger-print', ['class' => 'el-set-icon', 'aria-hidden' => 'true'])
                <span class="el-set-text"><span class="el-set-title">{{ $passkey['name'] }}</span><span class="el-set-sub">{{ $passkey['value'] }}</span></span>
                <button type="button" class="el-btn el-btn-text is-danger" wire:click="mountAction('removePasskey', { passkey: '{{ $passkey['id'] }}' })">{{ __('Remove') }}</button>
            </div>
        @endforeach
        @if (count($passkeys) < $maxPasskeys)
            {{-- Since QA-H03 the server gives the options only after "Confirm it's you" (10 minutes): without them the
                 dialog opens. A browser makes a passkey only right after a tap, so once confirmed the page asks for a
                 second tap on Add instead of starting by itself (el-proof-confirmed). --}}
            <div class="el-set-group" x-on:el-proof-confirmed.window="confirmed = true; error = null" x-data="{ name: '', busy: false, error: null, confirmed: false, supported: window.elPasskeys?.supported?.() ?? false,
                    async add() { this.busy = true; this.error = null;
                        try { const options = await $wire.passkeyOptions();
                            if (! options) { this.confirmed = false; $wire.mountAction('confirmIdentity'); return; }
                            this.confirmed = false;
                            const credential = await window.elPasskeys.create(options); await $wire.savePasskey(credential, this.name); this.name = ''; }
                        catch (e) { this.error = e && e.name === 'NotAllowedError' ? @js(__('Adding the passkey was cancelled.')) : @js(__('That passkey could not be added. Try again.')); }
                        finally { this.busy = false; } } }">
                <form class="el-form-field" x-show="supported" x-on:submit.prevent="add()">
                    <label for="el-passkey-name">{{ __('Add a passkey') }}</label>
                    <div class="el-form-inline">
                        <input id="el-passkey-name" type="text" maxlength="80" placeholder="{{ __('Name, for example Work laptop') }}" x-model="name">
                        <button type="submit" class="el-btn el-btn-outline" x-bind:disabled="busy">{{ __('Add') }}</button>
                    </div>
                    <p class="el-prose is-muted" x-show="confirmed" x-cloak role="status">{{ __('Confirmed. Tap Add to make the passkey.') }}</p>
                    <p class="el-error" x-show="error" x-text="error" role="alert"></p>
                </form>
                <p class="el-prose is-muted" x-show="! supported" style="padding-bottom:16px">{!! htmlspecialchars(__("This browser can't make passkeys."), ENT_NOQUOTES) !!}</p>
            </div>
        @else
            {{-- At the most an account can have, the form gives way to why, and how to add another. --}}
            <div class="el-set-group">
                <p class="el-prose is-muted" style="padding-top:12px;padding-bottom:16px" data-passkeys-full>{{ __('You have :n passkeys, the most an account can have. Remove one to add another.', ['n' => $maxPasskeys]) }}</p>
            </div>
        @endif
    </x-el.section>
    <p class="el-set-foot">{{ __('Sign in with your fingerprint, face or device PIN instead of a password.') }}</p>
@endif

@if ($browsersOn)
    <x-el.section :title="__('Signed-in browsers')" setting="security.browsers">
        @foreach ($browsers as $browser)
            <div class="el-set-row has-icon">
                @svg('heroicon-o-globe-alt', ['class' => 'el-set-icon', 'aria-hidden' => 'true'])
                <span class="el-set-text">
                    <span class="el-set-title">{{ $browser['browser'] }}</span>
                    <span class="el-set-sub" id="el-browser-{{ $loop->index }}">{{ $browser['current'] ? __('This browser') : __('Active :when', ['when' => \App\Support\Formats::ago($browser['last_active'])]) }}{{ $browser['country'] ? ', '.$browser['country'] : '' }}</span>
                </span>
                @unless ($browser['current'])
                    <button type="button" class="el-btn el-btn-text is-danger" wire:click="mountAction('signOutBrowser', { browser: '{{ $browser['id'] }}' })" aria-label="{{ __('Sign out :browser', ['browser' => $browser['browser']]) }}" aria-describedby="el-browser-{{ $loop->index }}">{{ __('Sign out') }}</button>
                @endunless
            </div>
        @endforeach
    </x-el.section>
@endif

<x-el.section>
    @if ($activityUrl)
        <x-el.row setting="security.activity" :title="__('Sign-in activity')" :href="$activityUrl" chevron />
    @endif
    <x-el.row setting="security.signout_all" :title="__('Sign out everywhere')" click="mountAction('signOutEverywhere')" danger />
</x-el.section>
