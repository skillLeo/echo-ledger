<?php

declare(strict_types=1);

namespace App\Services\CardPayments;

use App\Models\UpgradeRequest;
use App\Models\User;
use App\Services\InterfaceFlags;

/**
 * Pay by card on a plan request's Pay step (behind the card_payments flag): offered when the flag is on for the
 * person, Freemius is set up and the request's plan has a Freemius plan ID. Starting it notes on the request which
 * Freemius plan and when, so the license Freemius then reports finds its workspace (CardPaymentEvents), and sends the
 * person to Freemius's hosted checkout with their account's email locked. Nothing changes a plan here: only a signed
 * webhook does.
 */
final class CardCheckout
{
    public function __construct(private readonly Freemius $freemius, private readonly InterfaceFlags $flags) {}

    /** Whether the card_payments flag is on for [$user], in the request's workspace. */
    public function switchedOn(User $user, UpgradeRequest $request): bool
    {
        return $this->flags->active(InterfaceFlags::CARD_PAYMENTS, $user, $request->workspace_id);
    }

    /**
     * Whether [$user] is offered Pay by card on [$request]: the flag is on for them, Freemius is set up, it is their own
     * plan request still waiting for the payment, and its plan has a Freemius plan ID. Not for a lower plan (it starts
     * when the paid plan ends, which a card license does not wait for) nor a discounted price (a promo code or the
     * student offer is priced for bank transfer only): those are paid by bank transfer.
     */
    public function offered(User $user, UpgradeRequest $request): bool
    {
        return $request->user_id === $user->id
            && ! $request->isStorage()
            && $request->stage() === UpgradeRequest::STAGE_AWAITING_PAYMENT
            && $request->direction !== UpgradeRequest::LOWER
            && $request->percent === null
            && $this->freemius->planIdFor($request->plan) !== null
            && $this->freemius->configured()
            && $this->switchedOn($user, $request);
    }

    /** Notes that [$user] went to pay [$request] by card, and gives Freemius's checkout for its plan, their email locked. */
    public function start(User $user, UpgradeRequest $request): string
    {
        $fsPlanId = (string) $this->freemius->planIdFor($request->plan);
        // A checkout once opened in test mode stays marked: its test payments never count once test mode is off.
        $request->forceFill(['card_plan_id' => $fsPlanId, 'card_started_at' => now(), 'card_sandbox' => (bool) $request->card_sandbox || $this->freemius->sandbox()])->save();

        // Plans are paid by the month (the request's page says ":plan, 1 month").
        return $this->freemius->checkoutUrl($fsPlanId, (string) $user->email, Freemius::CYCLE_MONTHLY);
    }
}
