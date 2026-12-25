{{--
    Settings › Calls & meetings: the account's part of the apps' page (desktop CallsV2.tsx), the same on every device of
    the account while call rules are on: After each call (four choices with their help lines), When to ask under Ask me,
    Don't keep short calls, and the call rules for an app or a contact, with Show these offers again. The console records
    no call itself; each app's own rows (which apps record by themselves, websites) stay in that app. Each change is
    saved at once and drawn again from what was saved. A contact's Don't record asks first and says what it does in the
    apps' honest words (decision 25).
--}}
@php
    $frame = \App\Filament\Support\ConsoleV2::frame();
    $choices = \App\Filament\Auth\EditProfile::CALL_CHOICES;
    $whens = \App\Filament\Auth\EditProfile::CALL_ASK_WHEN;
    $actions = \App\Filament\Auth\EditProfile::CALL_ACTIONS;
@endphp
<x-el.section :title="__('After each call')" setting="calls.after" :footer="__('This is your account\'s setting, the same on your computers and the website. The phone keeps its own After each call setting.')">
    <div role="radiogroup" aria-label="{{ __('After each call') }}" data-radio-keys data-call-after>
        @foreach ($choices as $value => [$label, $hint])
            <button type="button" class="el-set-row el-call-choice" role="radio" aria-checked="{{ $after === $value ? 'true' : 'false' }}" tabindex="{{ $after === $value ? '0' : '-1' }}"
                wire:click="setCallChoice('{{ $value }}')" data-call-choice="{{ $value }}">
                <span class="el-radio" aria-hidden="true"></span>
                <span class="el-set-text"><span class="el-set-title">{{ __($label) }}</span><span class="el-set-sub">{{ __($hint) }}</span></span>
            </button>
        @endforeach
    </div>
</x-el.section>

@if ($after === 'ask')
    <x-el.section :title="__('When to ask')" setting="calls.ask_when">
        <div role="radiogroup" aria-label="{{ __('When to ask') }}" data-radio-keys>
            @foreach ($whens as $value => $label)
                <button type="button" class="el-set-row el-call-choice" role="radio" aria-checked="{{ $askWhen === $value ? 'true' : 'false' }}" tabindex="{{ $askWhen === $value ? '0' : '-1' }}"
                    wire:click="setCallAskWhen('{{ $value }}')" data-call-ask-when="{{ $value }}">
                    <span class="el-radio" aria-hidden="true"></span>
                    <span class="el-set-text"><span class="el-set-title">{{ __($label) }}</span></span>
                </button>
            @endforeach
        </div>
    </x-el.section>
@endif

<x-el.section :footer="__('Automatically recorded calls shorter than :seconds seconds, and missed calls, aren\'t kept. This is your account\'s setting, the same on your computers and the website. The phone keeps its own setting for short calls.', ['seconds' => $seconds])">
    <button type="button" class="el-set-row" id="setting-calls.short_calls" data-setting="calls.short_calls" role="switch" aria-checked="{{ $dontKeepShort ? 'true' : 'false' }}"
        wire:click="setShortCalls({{ $dontKeepShort ? 'false' : 'true' }})">
        <span class="el-set-text"><span class="el-set-title">{{ __('Don\'t keep short calls') }}</span></span>
        <span class="el-toggle" aria-hidden="true"></span>
    </button>
</x-el.section>

<x-el.section :title="__('Call rules')" setting="calls.rules"
    :footer="[__('For a contact or an app, on your computers and the website. The phone keeps its own After each call setting.'), ...($notes !== [] ? $notes : [__('A rule for a contact comes first, then one for the app, then After each call.')])]">
    @forelse ($rules as $rule)
        <div class="el-set-row has-icon el-call-rule" data-call-rule="{{ $rule['id'] }}" wire:key="call-rule-{{ $rule['id'] }}-{{ $rule['action'] }}">
            @if ($frame && $rule['app'] !== null)
                @include('filament.v2.components.source-logo', ['app' => $rule['app'], 'device' => null, 'fallback' => 'phone', 'size' => 'sm'])
            @else
                @svg($rule['kind'] === 'source' ? 'heroicon-o-phone' : ($rule['kind'] === 'group' ? 'heroicon-o-user-group' : 'heroicon-o-user'), ['class' => 'el-set-icon', 'aria-hidden' => 'true'])
            @endif
            <span class="el-set-text">
                <span class="el-set-title"><bdi>{{ $rule['subject'] }}</bdi></span>
                @if ($rule['line'] !== null)
                    <span class="el-set-sub">{{ $rule['line'] }}</span>
                @endif
            </span>
            @if ($rule['kind'] !== 'group')
                <span class="el-set-control el-call-rule-control">
                    <select class="el-select" aria-label="{{ __('Choice for :name', ['name' => $rule['subject']]) }}" data-call-rule-choice
                        x-data x-on:change="$wire.setCallRuleAction(@js($rule['id']), $event.target.value).then((ok) => { if (! ok) $el.value = @js($rule['action']) })">
                        @foreach ($actions as $value => $label)
                            <option value="{{ $value }}" @selected($rule['action'] === $value)>{{ __($label) }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="el-btn el-btn-text" aria-label="{{ __('Remove the rule for :name', ['name' => $rule['subject']]) }}"
                        wire:click="removeCallRule(@js($rule['id']))" data-call-rule-remove>{{ __('Remove') }}</button>
                </span>
            @endif
        </div>
    @empty
        <div class="el-set-row"><span class="el-set-text"><span class="el-set-sub">{{ __('No rules yet.') }}</span></span></div>
    @endforelse
</x-el.section>

<x-el.section :title="__('For an app')">
    <form class="el-form-field el-call-rule-form" wire:submit="addAppCallRule" data-call-rule-form="app">
        <label>{{ __('App') }}
            <select wire:model="callRuleApp">
                @foreach ($apps as $value => $name)
                    <option value="{{ $value }}">{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <label>{{ __('Choice') }}
            <select wire:model="callRuleAppAction">
                @foreach ($actions as $value => $label)
                    <option value="{{ $value }}">{{ __($label) }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="el-btn el-btn-outline">{{ __('Add rule') }}</button>
    </form>
</x-el.section>

@php($contactName = trim((string) preg_replace('/\s+/u', ' ', $this->callRuleName)))
<x-el.section :title="__('For a contact')"
    :footer="$this->callRuleNameAction === 'dont_record' && $contactName !== '' ? __('Stops and deletes the recording as soon as :name is known', ['name' => $contactName]) : __('By the name the call\'s window shows.')">
    <form class="el-form-field el-call-rule-form" wire:submit="addContactCallRule" data-call-rule-form="contact">
        <label>{{ __('Name') }}
            <input type="text" wire:model.live.debounce.400ms="callRuleName" maxlength="120" autocomplete="off" dir="auto">
        </label>
        <label>{{ __('Choice') }}
            <select wire:model.live="callRuleNameAction">
                @foreach ($actions as $value => $label)
                    <option value="{{ $value }}">{{ __($label) }}</option>
                @endforeach
            </select>
        </label>
        {{-- Off from what is typed, not from the last round trip: Enter right after the name adds it (the name goes with the submit). --}}
        <button type="submit" class="el-btn el-btn-outline" x-data x-bind:disabled="! String($wire.callRuleName ?? '').trim()" data-call-rule-add>{{ __('Add rule') }}</button>
    </form>
</x-el.section>

<x-el.section>
    <x-el.row setting="calls.offers_reset" :title="__('Show these offers again')" click="showCallOffersAgain" :value="$this->callOffersDone ? __('Done') : null" />
</x-el.section>

<div class="el-btn-row"><button type="button" class="el-btn el-btn-text" wire:click="mountAction('resetPage'{!! $resetArguments !!})">{{ $resetLabel }}</button></div>
