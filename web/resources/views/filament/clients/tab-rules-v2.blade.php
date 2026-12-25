{{--
    projects_v2 Settings' filing rules, in the Settings cards' own look (the classic Rules tab keeps filament.clients.tab-rules):
    one row to add a rule (its kind, its words or app, Add), how a recording is matched, then the rules, each with Remove;
    none yet is one quiet line. A recording that ends in no project comes here when its caller is one of these contacts,
    else when its title contains one of these words, else when it comes from one of these apps.
--}}
<div class="v2-po-card" data-rules-card>
    <form class="v2-ps-rule-form" wire:submit="addRule" aria-label="{{ __('Add a rule') }}" data-rule-form>
        <label class="el-sr" for="rule-kind">{{ __('Kind') }}</label>
        <select id="rule-kind" class="el-field-input" wire:model.live="ruleKind">
            @foreach ($kinds as $value => $label)
                <option value="{{ $value }}">{{ __($label) }}</option>
            @endforeach
        </select>
        <label class="el-sr" for="rule-value">{{ __('Value') }}</label>
        @if ($this->ruleKind === 'app')
            <select id="rule-value" class="el-field-input" wire:model="ruleValue">
                <option value="">{{ __('Choose an app') }}</option>
                @foreach ($apps as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        @else
            <input id="rule-value" class="el-field-input" maxlength="120" wire:model="ruleValue" autocomplete="off"{!! $this->ruleKind === 'contact' ? ' dir="ltr"' : '' !!}
                placeholder="{{ $this->ruleKind === 'contact' ? __('+92 300 1234567 or name@example.com') : __('Words in the title, like Acme weekly') }}">
        @endif
        <button type="submit" class="v2-ps-btn v2-ps-btn--primary" data-rule-add>{{ __('Add') }}</button>
    </form>
    @error('ruleValue')<p class="v2-ps-error" role="alert">{{ $message }}</p>@enderror
    <p class="v2-po-muted">{{ __('Recordings that end without a project are filed here by the first match: a contact, then a title, then an app.') }}</p>

    @if ($rules->isEmpty())
        <p class="v2-po-muted" data-rules-none>{{ __('Without rules, recordings come here when the caller is one of the project\'s contacts or when you move them.') }}</p>
    @else
        <ul class="v2-ps-rule-list" role="list" data-rules-list>
            @foreach ($rules as $rule)
                <li class="v2-ps-row" wire:key="rule-{{ $rule->id }}">
                    <span class="v2-ps-text">
                        <span class="v2-ps-label" dir="auto">{{ $rule->kind === 'app' ? ($apps[$rule->value] ?? $rule->value) : $rule->value }}</span>
                        <span class="v2-po-muted">{{ isset($kinds[$rule->kind]) ? __($kinds[$rule->kind]) : $rule->kind }}</span>
                    </span>
                    <button type="button" class="v2-ps-btn" wire:click="removeRule({{ $rule->id }})"
                        wire:confirm="{{ $rule->client_contact_id !== null ? __('Remove this rule and the contact it added?') : __('Remove this rule?') }}">{{ __('Remove') }}</button>
                </li>
            @endforeach
        </ul>
    @endif
</div>
