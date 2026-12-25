{{--
    Settings › Storage › Get more storage (STO-D): how full the storage is, the add-ons running, the packs as radio cards
    (a month or a year), the next plan up beside them, and "Request +5 GB storage" with what you will pay. The bank
    details come on the next screen, as for a plan. Nothing renews by itself (bank transfer): the page says how renewing
    and cancelling work, and a Renew link (?pack=&period=) opens it with that pack and period chosen. Each radio group is
    one tab stop; the arrow keys move the choice (left and right follow the reading direction).
--}}
@php
    $arrows = 'x-data="{ move(step) { const radios = [...$el.querySelectorAll(\'[role=radio]\')]; if (! radios.length) return; '
        .'const at = Math.max(0, radios.indexOf(document.activeElement)); const next = radios[(at + step + radios.length) % radios.length]; next.focus(); next.click(); }, '
        .'rtl() { return getComputedStyle($el).direction === \'rtl\'; } }" '
        .'x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" '
        .'x-on:keydown.arrow-right.prevent="move(rtl() ? -1 : 1)" x-on:keydown.arrow-left.prevent="move(rtl() ? 1 : -1)"';
@endphp
<x-filament-panels::page class="el-settings-page">
    <div class="el-flow" data-flow="storage-more">
        <a href="{{ $backUrl }}" class="el-set-back">@svg(...\App\Filament\Support\RtlIcons::of('heroicon-o-chevron-left', ['aria-hidden' => 'true'])) {{ __('Storage') }}</a>
        <h1 class="el-set-h1">{{ __('Get more storage') }}</h1>

        <div @class(['el-meter', 'el-set-group', 'is-warning' => ($percent ?? 0) >= 80 && ($percent ?? 0) < 100, 'is-danger' => ($percent ?? 0) >= 100])
            role="group" aria-label="{{ __('Your storage, :value used', ['value' => $usedLine]) }}" style="margin-bottom:16px">
            <div class="el-meter-top"><span class="el-set-title">{{ __('Your storage') }}</span><span class="el-set-value" style="max-width:60%;white-space:normal;text-align:end"><bdi>{{ $usedLine }}</bdi></span></div>
            @if ($percent !== null)
                <div class="el-meter-bar" aria-hidden="true"><div class="el-meter-fill" style="width: {{ $percent }}%"></div></div>
            @endif
            <p class="el-set-sub" style="margin:6px 0 0">{{ $planLine }}</p>
        </div>

        @if ($running !== [] || $upcoming !== [])
            <x-el.section :title="__('Your add-ons')">
                @foreach ([...$running, ...$upcoming] as $addon)
                    <x-el.row :title="new \Illuminate\Support\HtmlString('<bdi>'.e($addon['size']).'</bdi>')" :value="$addon['until']" />
                @endforeach
            </x-el.section>
        @endif

        @if (! $allowed)
            <section class="el-set-section">
                <div class="el-set-box" style="padding:16px">
                    <p class="el-prose" style="margin:0;padding:0">{{ __("Your plan doesn't include storage add-ons.") }}</p>
                    <p class="el-prose is-muted" style="margin:4px 0 0;padding:0">{{ __('A bigger plan comes with more storage.') }}</p>
                    @if ($next)
                        <div class="el-btn-row"><a href="{{ $next['url'] }}" class="el-btn el-btn-primary">{{ __('See plans') }}</a></div>
                    @endif
                </div>
            </section>
        @elseif ($cards === [])
            <section class="el-set-section">
                <div class="el-set-box" style="padding:16px">
                    <p class="el-prose" style="margin:0;padding:0">{{ __('No storage add-ons are on offer right now.') }}</p>
                </div>
            </section>
        @else
            <p class="el-prose is-muted" style="padding:0;margin:16px 0 12px">{{ __('Add storage to your plan. Your plan stays as it is.') }}</p>
            <div class="el-plan-cards" role="radiogroup" aria-label="{{ __('Storage add-ons') }}" {!! $arrows !!}>
                @foreach ($cards as $card)
                    <button type="button" class="el-radio-card" role="radio" wire:click="choose({{ $card['id'] }})" data-addon-card="{{ $card['id'] }}"
                        tabindex="{{ $card['id'] === $this->pack ? '0' : '-1' }}" aria-checked="{{ $card['id'] === $this->pack ? 'true' : 'false' }}" aria-label="{{ $card['size'] }}, {{ $card['price'] }}">
                        <span class="el-radio" aria-hidden="true"></span>
                        <span class="el-set-text">
                            <span class="el-plan-card-name"><bdi>{{ $card['size'] }}</bdi></span>
                            <span class="el-plan-card-price" style="margin-top:2px"><bdi>{{ $card['price'] }}</bdi></span>
                            @if ($card['yearly'] || $card['name'])
                                <span class="el-plan-lines" style="margin-top:8px">
                                    @if ($card['yearly'])<span>{{ __('or :price', ['price' => $card['yearly']]) }}</span>@endif
                                    @if ($card['name'])<span class="is-muted" dir="auto">{{ $card['name'] }}</span>@endif
                                </span>
                            @endif
                        </span>
                    </button>
                @endforeach
            </div>

            @if ($yearly)
                <section class="el-set-section">
                    <div class="el-set-box" role="radiogroup" aria-label="{{ __('Pay for') }}" {!! $arrows !!}>
                        @foreach (['month' => __('1 month'), 'year' => __('1 year')] as $value => $label)
                            <button type="button" class="el-set-row" role="radio" wire:click="choosePeriod('{{ $value }}')" data-addon-period="{{ $value }}"
                                tabindex="{{ $this->period === $value ? '0' : '-1' }}" aria-checked="{{ $this->period === $value ? 'true' : 'false' }}">
                                <span class="el-radio" aria-hidden="true"></span>
                                <span class="el-set-text"><span class="el-set-title">{{ $label }}</span></span>
                            </button>
                        @endforeach
                    </div>
                </section>
            @endif
        @endif

        @if ($allowed)
            <div data-addon-terms style="margin:16px 0 0;display:grid;gap:6px">
                <p class="el-prose is-muted" style="margin:0;padding:0">{!! htmlspecialchars(__("Add-ons don't renew on their own: you pay by bank transfer or JazzCash, with no automatic payments and no part-period charges."), ENT_NOQUOTES) !!}</p>
                <p class="el-prose is-muted" style="margin:0;padding:0">{{ __('We remind you 3 days before one ends. Renewing is a new request; once approved before the end date, the new period starts when the old one ends, with no gap and no overlap.') }}</p>
                <p class="el-prose is-muted" style="margin:0;padding:0">{!! htmlspecialchars(__("To cancel, don't renew: the add-on simply ends. Nothing you stored is deleted."), ENT_NOQUOTES) !!}</p>
            </div>
        @endif

        @if ($next && $allowed)
            <x-el.section :title="__('Or change plan')">
                <x-el.row :title="$next['line']" :href="$next['url']" chevron />
            </x-el.section>
        @endif

        @if ($allowed && $cards !== [])
            <div class="el-flow-bar">
                <span class="el-set-text">
                    <span class="el-copy-label">{{ __('To pay') }}</span>
                    <span class="el-to-pay"><bdi>{{ $toPay ?? '' }}</bdi></span>
                    @if ($payLine)<span class="el-copy-label">{{ $payLine }}</span>@endif
                </span>
                <button type="button" class="el-btn el-btn-primary" wire:click="submit" wire:loading.attr="disabled" @disabled($selected === null)>{{ $requestLabel }}</button>
                @if (app(\App\Services\Entitlements\PaymentDetails::class)->hasBank())
                    <p class="el-copy-label" style="flex-basis:100%">{!! htmlspecialchars(__("You'll see our payment details on the next screen."), ENT_NOQUOTES) !!}</p>
                @elseif (app(\App\Services\Entitlements\PaymentDetails::class)->hasAccounts())
                    <p class="el-copy-label" style="flex-basis:100%">{!! htmlspecialchars(__("You'll see our JazzCash details on the next screen."), ENT_NOQUOTES) !!}</p>
                @endif
                @if ($this->error)
                    <p class="el-error" role="alert" style="flex-basis:100%;margin:0">{{ $this->error }}</p>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>
