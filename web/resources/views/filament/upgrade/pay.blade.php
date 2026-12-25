{{--
    Pay for {Pro} (since v1.7): send exactly this amount to this account, with this reference, then add the receipt.
    Every detail has Copy; nothing important is in a toast. A number, IBAN or reference reads left to right on its own
    (bdi dir="ltr"), so the Urdu page shows "0300 1234567" as it is typed, never its groups swapped (BW-77). Where card
    payments are offered, Pay by card comes first, above the bank details (filament.upgrade._card); the include stands
    alone at the start of its line, so the page is byte for byte the same without it.
--}}
@php
    $copy = fn (string $label, string $value): string => "navigator.clipboard?.writeText(".json_encode($value)."); copied = true; setTimeout(() => copied = false, 2000); new FilamentNotification().title(".\Illuminate\Support\Js::from(__('Copied')).").success().send()";
@endphp
<x-filament-panels::page class="el-settings-page">
    <div class="el-flow" data-flow="pay">
        <a href="{{ $statusUrl }}" class="el-set-back">@svg(...\App\Filament\Support\RtlIcons::of('heroicon-o-chevron-left', ['aria-hidden' => 'true'])) {{ __(':plan request', ['plan' => $plan]) }}</a>
        <h1 class="el-set-h1">{{ __('Pay for :plan', ['plan' => $plan]) }}</h1>

        <section class="el-set-section">
            <div class="el-set-box el-amount" x-data="{ copied: false }">
                <span class="el-copy-label">{{ __('Amount') }}</span>
                <span class="el-amount-value">
                    <span>{{ $amount }}</span>
                    <button type="button" class="el-copy-btn" x-on:click="{{ $copy('amount', $amountDigits) }}" aria-label="{{ __('Copy the amount') }}">
                        <span x-show="! copied">@svg('heroicon-o-document-duplicate', ['aria-hidden' => 'true'])</span>
                        <span x-show="copied" x-cloak>@svg('heroicon-o-check', ['aria-hidden' => 'true'])</span>
                    </button>
                </span>
                <p class="el-set-sub" style="margin-top:4px">{{ __('Send exactly this amount. A different amount can slow down your upgrade.') }}</p>
            </div>
        </section>

@includeWhen($card !== null, 'filament.upgrade._card', ['card' => $card])
        @foreach ($accounts as $account)
            <x-el.section :title="$loop->count > 1 ? ($account['method'] === 'jazzcash' ? __('Pay by JazzCash') : __('Pay by bank transfer')) : __('upgrade_context.pay_to_label')">
                @foreach ($account['rows'] as [$label, $value, $copies, $mono, $copyLabel])
                    <div class="el-set-row el-copy-row" x-data="{ copied: false }">
                        <span class="el-set-text">
                            <span class="el-copy-label">{{ $label }}</span>
                            <span @class(['el-copy-value', 'is-mono' => $mono])>{!! $mono ? '<bdi dir="ltr">'.e($value).'</bdi>' : e($value) !!}</span>
                        </span>
                        @if ($copies !== null)
                            <button type="button" class="el-copy-btn" x-on:click="{{ $copy($label, $copies) }}" aria-label="{{ $copyLabel }}">
                                <span x-show="! copied">@svg('heroicon-o-document-duplicate', ['aria-hidden' => 'true'])</span>
                                <span x-show="copied" x-cloak>@svg('heroicon-o-check', ['aria-hidden' => 'true'])</span>
                            </button>
                        @endif
                    </div>
                @endforeach
            </x-el.section>
        @endforeach

        @if ($instructions)
            <x-el.section :title="__('How to pay')">
                <p class="el-prose el-pre" style="margin:0;padding:16px">{{ $instructions }}</p>
            </x-el.section>
        @endif

        @if ($reference)
            <x-el.section :title="__('Reference')" :footer="$referenceLine">
                <div class="el-set-row el-copy-row" x-data="{ copied: false }">
                    <span class="el-set-text">
                        <span class="el-copy-label">{{ __('Reference') }}</span>
                        <span class="el-copy-value is-mono"><bdi dir="ltr">{{ $reference }}</bdi></span>
                    </span>
                    <button type="button" class="el-copy-btn" x-on:click="{{ $copy('reference', $reference) }}" aria-label="{{ __('Copy the reference') }}">
                        <span x-show="! copied">@svg('heroicon-o-document-duplicate', ['aria-hidden' => 'true'])</span>
                        <span x-show="copied" x-cloak>@svg('heroicon-o-check', ['aria-hidden' => 'true'])</span>
                    </button>
                </div>
            </x-el.section>
        @endif

        @if ($accounts !== [])
            <p class="el-prose" style="padding-inline:16px">{{ $onlyJazzCash ? __('Send to this JazzCash number from JazzCash or any app that sends to JazzCash.') : __('Pay from any bank app, JazzCash, Easypaisa, NayaPay or SadaPay.') }}</p>
            @if ($accountTitle)
                <p class="el-prose" style="padding-inline:16px">{!! __("Your app shows the account title before you confirm. It should say :title. If it doesn't, stop and contact us.", ['title' => e($accountTitle)]) !!}</p>
            @endif
            @if ($jazzCashName)
                <p class="el-prose" style="padding-inline:16px">{!! __("Your app shows the account name before you confirm. It should say :name. If it doesn't, stop and contact us.", ['name' => e($jazzCashName)]) !!}</p>
            @endif
        @endif

        {{-- QA-H06: the refund rule where the money is paid, with the policy one tap away. --}}
        <p class="el-prose el-set-sub" style="padding-inline:16px" data-refund-line>{{ __('If a paid plan is not right for you, ask within :days days of your first payment and we refund it in full.', ['days' => \App\Support\Company::refundDays()]) }} <a class="el-set-link" href="{{ route('site.refund') }}" target="_blank" rel="noopener">{{ __('Read the refund policy') }}</a></p>

        <div class="el-flow-bar">
            @if (in_array($stage, ['awaiting_payment', 'needs_receipt'], true))
                <span class="el-set-text"><span class="el-set-sub" style="font-size:14px;line-height:{{ app()->isLocale('ur') ? 28 : 20 }}px">{{ __('Paid? Add a screenshot of the receipt so we can check it.') }}</span></span>
                <a href="{{ $receiptUrl }}" class="el-btn el-btn-primary">{{ __('Add payment receipt') }}</a>
                <a href="{{ $backUrl }}" class="el-btn el-btn-text" style="flex-basis:100%;justify-content:flex-start;padding-inline:0">{!! htmlspecialchars(__("I'll pay later"), ENT_NOQUOTES) !!}</a>
            @else
                <span class="el-set-text"><span class="el-set-sub" style="font-size:14px;line-height:{{ app()->isLocale('ur') ? 28 : 20 }}px">{{ __('We have your receipt and are checking it.') }}</span></span>
                <a href="{{ $statusUrl }}" class="el-btn el-btn-primary">{{ __('View request') }}</a>
            @endif
        </div>
    </div>
</x-filament-panels::page>
