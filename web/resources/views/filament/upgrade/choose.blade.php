{{--
    Upgrade (since v1.7): the plans above yours as radio cards, a promo code, a note, and "Request {Pro}" with what you
    will pay. The bank details come on the next screen. Since 2.0.0-ap, "Change plan": the plans below yours too, and
    for a lower one what changes (nothing is deleted), with a box to tick when recordings are kept for fewer days.
--}}
<x-filament-panels::page class="el-settings-page">
    <div class="el-flow" data-flow="choose">
        <a href="{{ $backUrl }}" class="el-set-back">@svg(...\App\Filament\Support\RtlIcons::of('heroicon-o-chevron-left', ['aria-hidden' => 'true'])) {{ \App\Filament\Support\ConsoleV2::any() ? __('Plan & billing') : __('Plan & usage') }}</a>
        <h1 class="el-set-h1">{{ $title }}</h1>
        @if ($workspaceLine)<p class="el-prose" style="padding:0;margin:0 0 4px">{{ $workspaceLine }}</p>@endif
        <p class="el-prose is-muted" style="padding:0;margin:0 0 16px">{{ $featureLine }}</p>
        @if ($waitingLine)<p class="el-prose" style="padding:0;margin:-8px 0 16px" data-plan-next>{{ $waitingLine }}</p>@endif

        @php($grouped = $lowerCards !== [] && $cards !== [])
        @foreach (array_filter([['id' => 'higher', 'title' => __('Higher plans'), 'cards' => $cards], ['id' => 'lower', 'title' => __('Lower plans'), 'cards' => $lowerCards]], fn ($g) => $g['cards'] !== []) as $group)
        @if ($grouped)<h2 class="el-set-head" id="el-plans-{{ $group['id'] }}" @if ($group['id'] === 'lower') style="margin-top:20px" @endif>{{ $group['title'] }}</h2>@endif
        <div class="el-plan-cards" role="radiogroup" @if ($grouped) aria-labelledby="el-plans-{{ $group['id'] }}" @else aria-label="{{ __('Plan') }}" @endif data-plan-group="{{ $group['id'] }}">
            @foreach ($group['cards'] as $card)
                <button type="button" class="el-radio-card" role="radio" wire:click="choose('{{ $card['key'] }}')" data-plan-card="{{ $card['key'] }}"
                    aria-checked="{{ $card['key'] === $this->plan ? 'true' : 'false' }}" aria-label="{{ $card['name'] }}, {{ $card['price'] }}">
                    <span class="el-radio" aria-hidden="true"></span>
                    <span class="el-set-text">
                        <span class="el-plan-card-name">{{ $card['name'] }}</span>
                        <span class="el-plan-card-price" style="margin-top:2px">{{ $card['price'] }}</span>
                        <span class="el-plan-lines" style="margin-top:10px">
                            @if ($card['everything'])<span class="is-muted">{{ __('Everything in :plan, plus:', ['plan' => $card['everything']]) }}</span>@endif
                            @foreach ($card['lines'] as $line)<span>{{ $line }}</span>@endforeach
                        </span>
                    </span>
                </button>
            @endforeach
        </div>
        @endforeach

        @if ($change)
            <x-el.section :title="__('What changes')" data-plan-change>
                @foreach ($change['rows'] as $row)
                    <x-el.row :title="$row['title']" :value="$row['value']" :sub="$row['sub']" @class(['is-warning' => $row['tone'] === 'warning']) />
                @endforeach
            </x-el.section>
            @if ($change['needs_confirm'])
                <label class="el-check-row" data-plan-confirm>
                    <input type="checkbox" wire:model.live="confirmRetention">
                    <span>{{ __('I understand that older recordings will move to Trash.') }}</span>
                </label>
            @endif
        @endif

        {{-- Call Assistant on your plan, and on the plan chosen when it has its own (ca_tiers). --}}
        @foreach ($assistant as $group)
            <x-el.section :title="$group['title']" data-plan-assistant="{{ $group['id'] }}">
                @foreach ($group['rows'] as $row)
                    <x-el.row :title="$row['title']" :value="$row['value']" :sub="$row['sub']" data-row="assistant-{{ $row['id'] }}" />
                @endforeach
            </x-el.section>
        @endforeach

        @if ($studentLine && ! $noPayment)
            <p class="el-prose" style="padding:0;margin:12px 0 0;color:var(--success)" role="status" data-student-price>{{ $studentLine }}</p>
        @endif

        @if (! $noPayment)
        <section class="el-set-section">
            <div class="el-set-box">
                @if (! $this->promoOpen && ! $promoOk)
                    <x-el.row :title="__('Promo code')" :value="__('Add')" click="$set('promoOpen', true)" />
                @else
                    <form class="el-form-field" wire:submit="applyPromo">
                        <label for="el-promo">{{ __('Promo code') }}</label>
                        <div class="el-form-inline">
                            <input id="el-promo" type="text" wire:model="promo" maxlength="24" autocomplete="off" spellcheck="false" autocapitalize="characters"
                                @if (blank($this->promo)) x-init="$nextTick(() => $el.focus())" @endif
                                style="text-transform:uppercase" x-on:input="$event.target.value = $event.target.value.toUpperCase().replace(/[^A-Z0-9-]/g, '')"
                                @if ($this->promoError) aria-invalid="true" aria-describedby="el-promo-error" @endif>
                            @if ($promoOk)
                                <button type="button" class="el-btn el-btn-text" wire:click="removePromo">{{ __('Remove') }}</button>
                            @else
                                <button type="submit" class="el-btn el-btn-outline">{{ __('Apply') }}</button>
                            @endif
                        </div>
                        @if ($this->promoError)
                            <p class="el-error" id="el-promo-error" role="alert">{{ $this->promoError }}</p>
                        @elseif ($promoLine)
                            <p class="el-field-help" style="color:var(--success);font-size:14px;line-height:{{ app()->isLocale('ur') ? 28 : 20 }}px" role="status">{{ $promoLine }}</p>
                        @endif
                    </form>
                @endif
            </div>
        </section>
        @endif

        <section class="el-set-section">
            <div class="el-set-box">
                <div class="el-form-field">
                    <label for="el-note">{{ __('Note for our team (optional)') }}</label>
                    <textarea id="el-note" rows="2" maxlength="500" wire:model="note" placeholder="{!! htmlspecialchars(__("For example, an invoice in my company's name"), ENT_COMPAT) !!}"></textarea>
                </div>
            </div>
        </section>

        <div class="el-flow-bar">
            <span class="el-set-text">
                <span class="el-copy-label">{{ __('To pay') }}</span>
                <span class="el-to-pay">{{ $noPayment ? __('Nothing') : ($toPay ?? '') }}@if ($percent > 0 && $price && ! $free && ! $noPayment)<s>{{ $price }}</s>@endif</span>
                @if ($percent > 0 && ! $free && ! $noPayment)<span class="el-copy-label">{{ $firstMonths }}</span>@endif
            </span>
            <button type="button" class="el-btn el-btn-primary" wire:click="submit" wire:loading.attr="disabled" @disabled($selected === null || (($change['needs_confirm'] ?? false) && ! $this->confirmRetention))>
                {{ match (true) {
                    $noPayment => __('Move to :plan', ['plan' => $selected?->name ?? '']),
                    $free => __('Switch on :plan', ['plan' => $selected?->name ?? '']),
                    default => __('Request :plan', ['plan' => $selected?->name ?? '']),
                } }}
            </button>
            @if (! $free && ! $noPayment && app(\App\Services\Entitlements\PaymentDetails::class)->hasBank())
                <p class="el-copy-label" style="flex-basis:100%">{!! htmlspecialchars(__("You'll see our payment details on the next screen."), ENT_NOQUOTES) !!}</p>
            @elseif (! $free && ! $noPayment && app(\App\Services\Entitlements\PaymentDetails::class)->hasAccounts())
                <p class="el-copy-label" style="flex-basis:100%">{!! htmlspecialchars(__("You'll see our JazzCash details on the next screen."), ENT_NOQUOTES) !!}</p>
            @endif
            @if ($this->error)
                <p class="el-error" role="alert" style="flex-basis:100%;margin:0">{{ $this->error }}</p>
            @endif
        </div>
    </div>
</x-filament-panels::page>
