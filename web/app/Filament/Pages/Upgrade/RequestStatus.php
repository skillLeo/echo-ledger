<?php

declare(strict_types=1);

namespace App\Filament\Pages\Upgrade;

use App\Exceptions\ApiError;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\User;
use App\Services\Entitlements\PaymentProofs;
use App\Support\Brand;
use Filament\Actions\Action;
use Filament\Panel;
use Filament\Support\Exceptions\Halt;

/**
 * The request's page (since v1.7): its card for the stage it is at, its steps with their times, the details (plan,
 * amount, reference, transaction ID), the receipts sent, and Payment details, Add receipt and Cancel request while it
 * is open. An approved request opened here says "You're on {Pro}".
 */
class RequestStatus extends RequestPage
{
    protected static ?string $slug = 'settings/plan/requests/{request}';

    protected string $view = 'filament.upgrade.status';

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'upgrade.request';
    }

    public function getTitle(): string
    {
        return __(':plan request', ['plan' => $this->planName()]);
    }

    public function cancelRequestAction(): Action
    {
        return Action::make('cancelRequest')->label(__('Cancel request'))->color('danger')
            ->requiresConfirmation()->modalIcon(null)
            ->modalHeading(__('Cancel this request?'))
            ->modalDescription(__("If you've already paid, add your receipt instead. Cancelling doesn't refund a payment."))
            ->modalCancelActionLabel(__('Keep request'))->modalSubmitActionLabel(__('Cancel request'))
            ->action(function (): void {
                /** @var User $user */
                $user = auth()->user();
                try {
                    app(PaymentProofs::class)->cancel($this->upgradeRequest(), $user);
                } catch (ApiError $e) {
                    Notification::make()->title($e->apiCode() === 'request_decided' ? __('This request has already been decided.') : __("Couldn't reach :brand. Try again.", ['brand' => Brand::name()]))->danger()->send();

                    throw new Halt;
                }
                SettingsContext::forget();
                Notification::make()->title(__('Request cancelled'))->success()->send();
            });
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $request = $this->upgradeRequest();
        $payload = UpgradeFlow::payload($request);
        $payment = UpgradeFlow::payment($request);
        $stage = UpgradeFlow::stage($request);
        $open = UpgradeFlow::isOpen($request);

        return [
            'request' => $request,
            'stage' => $stage,
            'open' => $open,
            'card' => UpgradeFlow::card($request),
            'steps' => UpgradeFlow::timeline($request),
            'plan' => $this->planName(),
            'details' => array_values(array_filter([
                $request->isStorage()
                    ? [__('Storage'), $request->addon_period === 'year' ? __(':plan, 1 year', ['plan' => $this->planName()]) : __(':plan, 1 month', ['plan' => $this->planName()]), null]
                    : [__('Plan'), __(':plan, 1 month', ['plan' => $this->planName()]), null],
                [__('Amount'), UpgradeFlow::amount($request), null],
                is_string($payload['promo_code'] ?? null) ? [__('Promo code'), (string) $payload['promo_code'], null] : null,
                // Since PR-H06: priced with the student offer.
                ($payload['offer'] ?? null) === 'student' ? [__('Student offer'), __(':percent% off', ['percent' => (int) $request->percent]), null] : null,
                UpgradeFlow::reference($request) !== null ? [__('Reference'), (string) UpgradeFlow::reference($request), (string) UpgradeFlow::reference($request)] : null,
                [__('Requested'), UpgradeFlow::day($request->created_at, year: true), null],
                is_string($payment['reference'] ?? null) && $payment['reference'] !== '' ? [__('Transaction ID'), (string) $payment['reference'], null] : null,
                is_string($payment['payer_name'] ?? null) && $payment['payer_name'] !== '' ? [__('upgrade_context.paid_from_label'), (string) $payment['payer_name'], null] : null,
            ])),
            'proofs' => $this->proofs(),
            'erased' => ($payment['erased'] ?? false) === true,
            'canAdd' => in_array($stage, ['awaiting_payment', 'needs_receipt'], true),
            'payUrl' => UpgradeFlow::payUrl($request),
            'receiptUrl' => UpgradeFlow::receiptUrl($request),
            'backUrl' => $this->backUrl(),
            // Since STO-D: a storage request goes back to Settings › Storage, and an approved one says the storage is added.
            'backLabel' => $request->isStorage() ? __('Storage') : null,
            'approvedTitle' => $request->isStorage() ? __(':size storage added', ['size' => UpgradeFlow::addonSize($request)]) : null,
            'announce' => session()->pull('el.receipt.sent') === true ? __("Receipt sent. We'll check your payment.") : null,
            'approvedLine' => UpgradeFlow::approvedLine($request, $request->isStorage() ? $this->planName() : UpgradeFlow::planName($request->approved_plan ?? $request->plan)),
        ];
    }
}
