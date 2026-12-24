{{--
    Back from paying by card (behind the card_payments flag): "You're on {Pro}" once the signed webhook has switched the
    plan on, "Payment received" until then (checked again every few seconds), or one neutral line when the address
    Freemius sent back can't be confirmed here. Nothing on this page changes a plan.
--}}
<x-filament-panels::page class="el-settings-page">
    <div class="el-flow" data-flow="card-done" data-state="{{ $state }}">
        <a href="{{ $backUrl }}" class="el-set-back">@svg(...\App\Filament\Support\RtlIcons::of('heroicon-o-chevron-left', ['aria-hidden' => 'true'])) {{ $backLabel }}</a>

        <section class="el-set-section" role="status" aria-live="polite">
            <div class="el-set-box el-approved">
                @if ($state === 'active')
                    @svg('heroicon-o-check-circle', ['aria-hidden' => 'true'])
                    <h1 class="el-set-h1" style="margin-bottom:4px">{{ __("You're on :plan", ['plan' => $plan]) }}</h1>
                @elseif ($state === 'pending')
                    @svg('heroicon-o-clock', ['aria-hidden' => 'true', 'style' => 'color:var(--accent)'])
                    <h1 class="el-set-h1" style="margin-bottom:4px">{{ __('Payment received') }}</h1>
                    {{-- Checks again every few seconds (less often in a tab in the background); gone once the plan is on. --}}
                    <span wire:poll.5s></span>
                @else
                    @svg('heroicon-o-information-circle', ['aria-hidden' => 'true', 'style' => 'color:var(--text-muted)'])
                    <h1 class="el-set-h1" style="margin-bottom:4px">{{ __("We couldn't confirm this payment here") }}</h1>
                @endif
                <p class="el-prose" style="margin:0">{{ $line }}</p>
                <a href="{{ $backUrl }}" class="el-btn el-btn-primary" style="margin-top:16px;min-width:160px">{{ __('Done') }}</a>
            </div>
        </section>
    </div>
</x-filament-panels::page>
