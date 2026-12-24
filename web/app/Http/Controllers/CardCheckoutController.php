<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Support\UpgradeFlow;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Services\CardPayments\CardCheckout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /app/settings/plan/requests/{request}/card (behind the card_payments flag): Pay by card on the person's own plan
 * request. Anyone else's request, an unknown one, and every request while the flag is off for the person are the same
 * 404. A request no longer waiting for its payment (or one paid by bank transfer only) goes back to its page; otherwise
 * the start is noted and the browser goes to Freemius's hosted checkout.
 */
final class CardCheckoutController extends Controller
{
    public function __invoke(Request $http, string $request, CardCheckout $checkout): RedirectResponse
    {
        $user = $http->user();
        abort_unless($user instanceof User, 403);
        $upgrade = UpgradeRequest::query()->forPlans()->where('user_id', $user->id)->whereKey($request)->first();
        abort_unless($upgrade instanceof UpgradeRequest && $checkout->switchedOn($user, $upgrade), 404);
        if (! $checkout->offered($user, $upgrade)) {
            return redirect(UpgradeFlow::statusUrl($upgrade));
        }

        return redirect()->away($checkout->start($user, $upgrade));
    }
}
