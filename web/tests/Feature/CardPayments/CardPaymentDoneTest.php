<?php

declare(strict_types=1);

use App\Filament\Pages\Upgrade\CardPaymentDone;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

require_once __DIR__.'/Support/freemius_helpers.php';

/*
 * Back from Freemius's checkout (behind the card_payments flag): a good signature for the signed-in person's own email
 * says "Payment received", then "You're on {Pro}" once the webhook has switched the plan on. A bad or missing
 * signature, or someone else's payment, gets one neutral line. The page never changes a plan.
 */

beforeEach(function () {
    Mail::fake();
    Carbon::setTestNow(Carbon::parse('2027-01-10 09:00:00', 'UTC'));
    Filament::setCurrentPanel('app');
    $this->person = Fx::user(['name' => 'Nida Shah', 'email' => 'nida.shah@example.test']);
    $this->workspace = Workspace::query()->findOrFail($this->person->current_workspace_id);
    $this->workspace->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
    fsxConfigure();
    fsxMapPlans();
    app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], [$this->person->id], 'off');
    $this->actingAs($this->person, 'web');
});

afterEach(fn () => Carbon::setTestNow());

/** What Freemius adds to the return address after Nida bought Pro; [$overrides] on top. */
function cpdParams(array $overrides = []): array
{
    return ['user_id' => FSX_USER_ID, 'plan_id' => FSX_PRO, 'email' => 'nida.shah@example.test', 'license_id' => '5001',
        'action' => 'purchase', 'billing_cycle' => 'monthly', 'expiration' => '2027-02-10 09:00:00', ...$overrides];
}

/** The return page's own part (its back link, then the box) at [$url], as the signed-in person sees it. */
function cpdPage(object $test, string $url, int $status = 200): string
{
    SettingsContext::forget();
    $html = (string) $test->get($url)->assertStatus($status)->getContent();
    if ($status !== 200) {
        return $html;
    }
    $start = strpos($html, 'data-flow="card-done"');
    expect($start)->not->toBeFalse();

    return substr($html, (int) $start, (int) strpos($html, '</section>', (int) $start) - (int) $start);
}

/** The neutral page: no plan, no "Payment received", nothing checked again. */
function cpdNeutral(string $html): void
{
    expect($html)->toContain('data-state="unconfirmed"')->toContain(e("We couldn't confirm this payment here"))
        ->toContain('Your plan starts once the payment is confirmed.')
        ->not->toContain('Payment received')->not->toContain('Pro')->not->toContain('wire:poll');
}

it('says Payment received for a good signature, and You\'re on Pro once the webhook has switched it on', function () {
    $url = fsxReturnUrl(cpdParams());
    $request = fsxStartedRequest($this->person);

    $html = cpdPage($this, $url);
    expect($html)->toContain('data-state="pending"')->toContain('Payment received')
        ->toContain('Pro starts in a moment. This page updates when it does.')->toContain('wire:poll.5s')
        ->not->toContain(e("You're on Pro"))
        ->and($this->workspace->fresh()->plan_id)->toBe(Plan::free()->id); // the page changes no plan

    fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
    expect($request->fresh()->approved_plan)->toBe('pro');

    $html = cpdPage($this, $url);
    expect($html)->toContain('data-state="active"')->toContain(e("You're on Pro"))
        ->toContain(e(__('Thank you. :plan is on until :date.', ['plan' => 'Pro', 'date' => UpgradeFlow::longDay($this->workspace->fresh()->plan_expires_at)])))
        ->not->toContain('Payment received')->not->toContain('wire:poll')
        ->toContain('href="'.e(route('filament.app.auth.profile', ['subpage' => 'plan'])).'"');
});

it('names no plan for a Freemius plan that is not mapped, but still says Payment received', function () {
    $html = cpdPage($this, fsxReturnUrl(cpdParams(['plan_id' => '39999'])));

    expect($html)->toContain('data-state="pending"')->toContain('Your plan starts in a moment. This page updates when it does.');
});

it('gives the neutral line for a missing, wrong or stale signature, or a changed address', function () {
    $good = fsxReturnUrl(cpdParams());
    $unsigned = url('/app/settings/plan/card-payment').'?'.http_build_query(cpdParams(), '', '&', PHP_QUERY_RFC3986);

    cpdNeutral(cpdPage($this, $unsigned));
    cpdNeutral(cpdPage($this, fsxReturnUrl(cpdParams(), 'sk_some_other_secret')));
    cpdNeutral(cpdPage($this, str_replace('plan_id='.FSX_PRO, 'plan_id='.FSX_BUSINESS, $good)));
    cpdNeutral(cpdPage($this, $good.'&extra=1'));
    cpdNeutral(cpdPage($this, (string) preg_replace('/signature=[0-9a-f]{64}/', 'signature=nothex', $good)));
    cpdNeutral(cpdPage($this, url('/app/settings/plan/card-payment')));

    // Freemius not set up: nothing can be confirmed.
    fsxConfigure(null);
    cpdNeutral(cpdPage($this, $good));
});

it('gives the neutral line for a payment signed for another email', function () {
    cpdNeutral(cpdPage($this, fsxReturnUrl(cpdParams(['email' => 'someone.else@example.test']))));
    // The email's case does not matter.
    expect(cpdPage($this, fsxReturnUrl(cpdParams(['email' => 'Nida.Shah@Example.TEST']))))->toContain('data-state="pending"');
});

it('never shows another person\'s plan: their address is neutral, and their license is not yours', function () {
    fsxStartedRequest($this->person);
    fsxPost($this, fsxEvent('license.created', 'nida.shah@example.test', ['expiration' => '2027-02-10 09:00:00']))->assertOk();
    $nidas = fsxReturnUrl(cpdParams());

    $bob = Fx::user(['name' => 'Bob Other', 'email' => 'bob.other@example.test']);
    app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], [$this->person->id, $bob->id], 'off');
    app('auth')->forgetGuards();
    $this->actingAs($bob, 'web');

    cpdNeutral(cpdPage($this, $nidas));
    // Bob's own signed address naming Nida's license: still only Bob's, so his plan has not started.
    $html = cpdPage($this, fsxReturnUrl(cpdParams(['email' => 'bob.other@example.test'])));
    expect($html)->toContain('data-state="pending"')->not->toContain(e("You're on Pro"))->not->toContain('Nida');
});

it('accepts the address as APP_URL names it, for a server behind a proxy', function () {
    config(['app.url' => 'https://echo.example.test']);
    $signed = fsxReturnUrl(cpdParams(), FSX_SECRET, 'https://echo.example.test/app/settings/plan/card-payment');

    // Opened here as http://localhost/…, signed by Freemius as https://echo.example.test/….
    expect(cpdPage($this, (string) preg_replace('#^https://echo\.example\.test#', '', $signed)))->toContain('data-state="pending"');
});

it('is not there while the flag is off for the person, and asks a visitor to sign in', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], [], 'off');
    // 404 with or without Freemius's signed address, as Pay by card is: a 403 would talk about the person's role.
    $closed = cpdPage($this, fsxReturnUrl(cpdParams()), 404);
    cpdPage($this, url('/app/settings/plan/card-payment'), 404);
    expect($closed)->not->toContain('Payment received')->not->toContain('your role here');

    app('auth')->forgetGuards();
    auth()->guard('web')->logout();
    $this->get(fsxReturnUrl(cpdParams()))->assertRedirect();
});

it('speaks Urdu in the new design', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $prefs = is_array($this->person->console_preferences) ? $this->person->console_preferences : [];
    $prefs['shell'] = ['app_language' => 'ur'];
    $this->person->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    $this->actingAs($this->person->fresh(), 'web');

    expect(cpdPage($this, fsxReturnUrl(cpdParams())))->toContain('ادائیگی موصول ہو گئی')->toContain('کچھ ہی دیر میں شروع ہو جائے گا')
        ->not->toContain('Payment received');
    expect(cpdPage($this, fsxReturnUrl(cpdParams(), 'sk_some_other_secret')))->toContain('ہم یہاں اس ادائیگی کی تصدیق نہیں کر سکے');
    app()->setLocale('en');
});

it('lists the return address on API Credentials, for the Freemius dashboard', function () {
    $this->signInAsAdmin();
    Filament::setCurrentPanel('admin');
    $this->get('/admin/api-credentials')->assertOk()->assertSee('Freemius return address after checkout (card payments):')
        ->assertSee(rtrim((string) config('app.url'), '/').'/app/settings/plan/card-payment');
});

it('is in no menu, at one fixed address for everyone (Freemius has one return address)', function () {
    expect(CardPaymentDone::shouldRegisterNavigation())->toBeFalse()
        ->and(route('filament.app.pages.upgrade.card-done', absolute: false))->toBe('/app/settings/plan/card-payment');
});
