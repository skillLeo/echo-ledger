<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/freemius_helpers.php';

/*
 * Pay by card on Pay for {Pro} (behind the card_payments flag): shown only with the flag on for the person, Freemius set
 * up and the plan mapped to a Freemius plan; it notes the start on the request and sends the person to Freemius's
 * hosted checkout with their email locked. Nobody else's request, and nothing while the flag is off.
 */

beforeEach(function () {
    Mail::fake();
    Filament::setCurrentPanel('app');
    $this->person = Fx::user(['name' => 'Nida Shah', 'email' => 'nida.shah@example.test']);
    Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    app(SettingsRepository::class)->setMany(['payment.bank' => 'Example Bank', 'payment.account_title' => 'EXAMPLE PRIVATE LIMITED', 'payment.account_number' => '0123456789']);
    $this->actingAs($this->person, 'web');
});

/** The person's plan request for [$plan], waiting for the payment. */
function cardRequest(User $user, string $plan = 'pro'): UpgradeRequest
{
    SettingsContext::forget();

    return app(UpgradeRequests::class)->create($user, (int) $user->current_workspace_id, $plan, null);
}

/** Card payments ready for [$user]: the flag on for them, Freemius set up, Pro and Business mapped. */
function cardReadyFor(User ...$users): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], array_map(fn (User $u): int => $u->id, $users), 'off');
    fsxConfigure();
    fsxMapPlans();
}

function cardPayPage(object $test, UpgradeRequest $request): string
{
    SettingsContext::forget();

    return (string) $test->get(UpgradeFlow::payUrl($request))->assertOk()->getContent();
}

it('shows no card button and answers 404 while the flag is off, even with everything else ready', function () {
    fsxConfigure();
    fsxMapPlans();
    $request = cardRequest($this->person);

    expect(cardPayPage($this, $request))->not->toContain('data-card-pay')->not->toContain('Pay by card');
    $this->post(route('upgrade.card-checkout', ['request' => $request->id]))->assertNotFound();
    expect($request->fresh()->card_started_at)->toBeNull();
});

it('shows Pay by card above the bank details, with the email it pays as, once all three are there', function () {
    cardReadyFor($this->person);
    $request = cardRequest($this->person);
    $html = cardPayPage($this, $request);

    expect($html)->toContain('data-card-pay')->toContain(' Pay by card</button>')->toContain('You pay as nida.shah@example.test.')
        ->toContain('action="'.route('upgrade.card-checkout', ['request' => $request->id]).'"')->toContain('Or pay by bank transfer')
        ->and(strpos($html, 'data-card-pay'))->toBeLessThan(strpos($html, 'EXAMPLE PRIVATE LIMITED'))
        ->and(substr_count($html, 'el-btn el-btn-primary'))->toBe(1)
        ->and($html)->not->toContain(FSX_SECRET)->not->toContain(FSX_PUBLIC);
});

it('hides the card button without Freemius set up or without the plan\'s Freemius plan ID', function () {
    cardReadyFor($this->person);
    $request = cardRequest($this->person);
    fsxMapPlans(['business' => FSX_BUSINESS]);
    expect(cardPayPage($this, $request))->not->toContain('data-card-pay');
    $this->post(route('upgrade.card-checkout', ['request' => $request->id]))->assertRedirect(UpgradeFlow::statusUrl($request));

    fsxMapPlans();
    fsxConfigure(product: null);
    expect(cardPayPage($this, $request))->not->toContain('data-card-pay');
    $this->post(route('upgrade.card-checkout', ['request' => $request->id]))->assertRedirect(UpgradeFlow::statusUrl($request));
    expect($request->fresh()->card_started_at)->toBeNull();
});

it('sends the person to Freemius\'s checkout with their email locked, the plan and the month, and notes the start', function () {
    cardReadyFor($this->person);
    Carbon::setTestNow(Carbon::parse('2027-01-10 09:30:00', 'UTC'));
    $request = cardRequest($this->person);

    $to = (string) $this->post(route('upgrade.card-checkout', ['request' => $request->id]))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($to, PHP_URL_QUERY), $query);

    expect(strtok($to, '?'))->toBe('https://checkout.freemius.com/product/'.FSX_PRODUCT.'/plan/'.FSX_PRO.'/')
        ->and($query)->toBe(['user_email' => 'nida.shah@example.test', 'readonly_user' => 'true', 'billing_cycle' => 'monthly'])
        ->and($request->fresh()->card_plan_id)->toBe(FSX_PRO)
        ->and($request->fresh()->card_started_at?->toDateTimeString())->toBe('2027-01-10 09:30:00')
        // Nothing is decided by going to the checkout.
        ->and($request->fresh()->status)->toBe(UpgradeRequest::PENDING);
    Carbon::setTestNow();
});

it('adds the sandbox token in test mode, from the time of the click', function () {
    cardReadyFor($this->person);
    fsxMapPlans(sandbox: true);
    Carbon::setTestNow(Carbon::createFromTimestamp(1799000000, 'UTC'));
    $request = cardRequest($this->person, 'business');

    $to = (string) $this->post(route('upgrade.card-checkout', ['request' => $request->id]))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($to, PHP_URL_QUERY), $query);

    expect($to)->toContain('/plan/'.FSX_BUSINESS.'/')
        ->and($query['sandbox'])->toBe(md5('1799000000'.FSX_PRODUCT.FSX_SECRET.FSX_PUBLIC.'checkout'))
        ->and($query['s_ctx_ts'])->toBe('1799000000');
    Carbon::setTestNow();
});

it('starts nobody else\'s request: another person\'s is 404 and stays untouched', function () {
    $other = Fx::user();
    Workspace::query()->whereKey($other->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    cardReadyFor($this->person, $other);
    $theirs = cardRequest($other);

    $this->actingAs($this->person, 'web');
    $this->post(route('upgrade.card-checkout', ['request' => $theirs->id]))->assertNotFound();
    $this->post(route('upgrade.card-checkout', ['request' => '01JZZZZZZZZZZZZZZZZZZZZZZZ']))->assertNotFound();
    expect($theirs->fresh()->card_started_at)->toBeNull();

    auth()->logout();
    $this->post(route('upgrade.card-checkout', ['request' => $theirs->id]))->assertRedirect();
    expect($theirs->fresh()->card_started_at)->toBeNull();
});

it('goes back to the request once it no longer waits for the payment', function () {
    cardReadyFor($this->person);
    $request = cardRequest($this->person);
    app(PaymentProofs::class)->markPaid($request->fresh(), 'FT26313ABC7781', 'Nida Shah');

    expect(cardPayPage($this, $request))->not->toContain('data-card-pay');
    $this->post(route('upgrade.card-checkout', ['request' => $request->id]))->assertRedirect(UpgradeFlow::statusUrl($request));
    expect($request->fresh()->card_started_at)->toBeNull();
});

it('keeps a discounted price and a lower plan to bank transfer', function () {
    cardReadyFor($this->person);
    // A promo code's or the student offer's percent, as UpgradeRequests::create() keeps it.
    $discounted = cardRequest($this->person);
    $discounted->forceFill(['percent' => 50, 'amount_due_pkr' => 1500])->save();
    expect(cardPayPage($this, $discounted))->not->toContain('data-card-pay');
    $this->post(route('upgrade.card-checkout', ['request' => $discounted->id]))->assertRedirect(UpgradeFlow::statusUrl($discounted));

    app(PaymentProofs::class)->cancel($discounted->fresh(), $this->person);
    Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => now()->addDays(10)]);
    $lower = cardRequest($this->person, 'pro');
    expect($lower->direction)->toBe(UpgradeRequest::LOWER)->and(cardPayPage($this, $lower))->not->toContain('data-card-pay');
});

it('says Pay by card in Urdu, the email kept whole', function () {
    // The console speaks the person's language in the new design.
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    cardReadyFor($this->person);
    $request = cardRequest($this->person);
    $prefs = is_array($this->person->console_preferences) ? $this->person->console_preferences : [];
    $prefs['shell'] = ['app_language' => 'ur'];
    $this->person->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    $this->actingAs($this->person->fresh(), 'web');

    $html = cardPayPage($this, $request);
    expect($html)->toContain(' کارڈ سے ادائیگی کریں</button>')->toContain('یا بینک ٹرانسفر سے ادائیگی کریں')
        ->toContain("آپ \u{2068}nida.shah@example.test\u{2069} کے ساتھ ادائیگی کریں گے۔")->not->toContain('Pay by card')
        ->and(app(InterfaceFlags::class)->active('ui_v2.settings', $this->person))->toBeTrue();
    app()->setLocale('en');
});
