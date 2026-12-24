<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\Pages\Plans;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Services\CardPayments\Freemius;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

require_once __DIR__.'/Support/freemius_helpers.php';

/*
 * Card payments' settings: Freemius's three credentials in the vault (API Credentials), the sandbox switch and each paid
 * plan's Freemius plan ID (Admin › Plans › Card payments), the hosted checkout's address and the two signatures.
 */

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
});

describe('the credentials', function () {
    it('counts as set up only with all three saved and the product ID as digits', function () {
        $freemius = app(Freemius::class);
        expect($freemius->configured())->toBeFalse();

        fsxConfigure();
        expect($freemius->configured())->toBeTrue()->and($freemius->productId())->toBe(FSX_PRODUCT);

        app(CredentialVault::class)->put(Freemius::PROVIDER, 'product_id', 'my-product');
        expect($freemius->configured())->toBeFalse()->and($freemius->productId())->toBeNull();

        fsxConfigure();
        app(CredentialVault::class)->forget(Freemius::PROVIDER, 'secret_key');
        expect(app(Freemius::class)->configured())->toBeFalse();
    });

    it('has a section on API Credentials whose boxes stay empty and save into the vault', function () {
        $this->signInAsAdmin();
        Filament::setCurrentPanel('admin');

        $this->get('/admin/api-credentials')->assertOk()->assertSee('Freemius (card payments, optional)')
            ->assertSee('card_payments interface flag')->assertDontSee(FSX_SECRET);

        Livewire::test(ApiCredentials::class)->fillForm(['freemius__product_id' => FSX_PRODUCT, 'freemius__public_key' => FSX_PUBLIC, 'freemius__secret_key' => FSX_SECRET])
            ->call('save')->assertNotified('Saved 3 credential(s)')->assertSet('data.freemius__secret_key', null);
        expect(app(Freemius::class)->configured())->toBeTrue()
            ->and(json_encode(AuditEvent::query()->get()->toArray()))->not->toContain(FSX_SECRET)->not->toContain(FSX_PUBLIC);
    });
});

describe('the checkout address', function () {
    it('opens the plan on Freemius\'s hosted checkout with the email locked, by the month', function () {
        fsxConfigure();
        $url = app(Freemius::class)->checkoutUrl(FSX_PRO, 'nida+work@example.test');

        expect($url)->toBe('https://checkout.freemius.com/product/'.FSX_PRODUCT.'/plan/'.FSX_PRO.'/?user_email=nida%2Bwork%40example.test&readonly_user=true&billing_cycle=monthly')
            ->not->toContain('sandbox')->not->toContain(FSX_SECRET)->not->toContain(FSX_PUBLIC);
        expect(app(Freemius::class)->checkoutUrl(FSX_PRO, 'a@example.test', Freemius::CYCLE_ANNUAL))->toContain('billing_cycle=annual');
    });

    it('adds the sandbox token and its time in test mode, by the documented formula', function () {
        fsxConfigure();
        fsxMapPlans(sandbox: true);
        $ctx = 1798000000;
        parse_str((string) parse_url(app(Freemius::class)->checkoutUrl(FSX_PRO, 'nida@example.test', ctx: $ctx), PHP_URL_QUERY), $query);

        expect($query['sandbox'])->toBe(md5($ctx.FSX_PRODUCT.FSX_SECRET.FSX_PUBLIC.'checkout'))
            ->and($query['s_ctx_ts'])->toBe((string) $ctx)
            ->and(Freemius::sandboxToken($ctx, FSX_PRODUCT, FSX_SECRET, FSX_PUBLIC))->toBe(md5('1798000000'.FSX_PRODUCT.FSX_SECRET.FSX_PUBLIC.'checkout'));
    });

    it('maps a Freemius plan ID back to our plan, and nothing for one it does not know', function () {
        fsxMapPlans(['pro' => FSX_PRO, 'business' => 'not digits']);
        $freemius = app(Freemius::class);

        expect($freemius->planIds())->toBe(['pro' => FSX_PRO])
            ->and($freemius->planFor(FSX_PRO)?->key)->toBe('pro')
            ->and($freemius->planFor(FSX_BUSINESS))->toBeNull()
            ->and($freemius->planFor(null))->toBeNull()
            ->and($freemius->planIdFor('business'))->toBeNull();
    });
});

describe('the signatures', function () {
    it('accepts the secret key\'s HMAC of the raw body and nothing else', function () {
        fsxConfigure();
        $freemius = app(Freemius::class);
        $body = '{"id":"9001","type":"license.created"}';

        expect($freemius->signs($body, fsxSign($body)))->toBeTrue()
            ->and($freemius->signs($body, strtoupper(fsxSign($body))))->toBeTrue()
            ->and($freemius->signs($body, null))->toBeFalse()
            ->and($freemius->signs($body, ''))->toBeFalse()
            ->and($freemius->signs($body, fsxSign($body, 'another-made-up-secret')))->toBeFalse()
            ->and($freemius->signs($body.' ', fsxSign($body)))->toBeFalse()
            ->and($freemius->signs($body, substr(fsxSign($body), 0, 63)))->toBeFalse();
    });

    it('checks the success redirect\'s signature over the whole address without it', function () {
        fsxConfigure();
        $freemius = app(Freemius::class);
        $base = 'https://echoledger.test/app/settings/plan/card-payment?user_id=77&plan_id='.FSX_PRO.'&email=nida%40example.test&license_id=5001&action=purchase&billing_cycle=monthly&expiration=2027-01-23+10%3A00%3A00';
        $signed = $base.'&signature='.hash_hmac('sha256', $base, FSX_SECRET);

        expect($freemius->signsUrl($signed))->toBeTrue()
            ->and($freemius->signsUrl($base))->toBeFalse()
            ->and($freemius->signsUrl(str_replace('plan_id='.FSX_PRO, 'plan_id='.FSX_BUSINESS, $signed)))->toBeFalse()
            ->and($freemius->signsUrl($base.'&signature='.hash_hmac('sha256', $base, 'another-made-up-secret')))->toBeFalse()
            ->and(Freemius::withoutSignature('https://x.test/p?signature=abc&a=1'))->toBe('https://x.test/p?a=1')
            ->and(Freemius::withoutSignature('https://x.test/p?a=1&signature=abc&b=2'))->toBe('https://x.test/p?a=1&b=2');
    });
});

describe('Admin › Plans › Card payments', function () {
    it('saves the test mode and a Freemius plan ID per paid plan, digits only, each plan its own', function () {
        $this->signInAsAdmin();
        Filament::setCurrentPanel('admin');

        Livewire::test(Plans::class)->mountTableAction('cardPayments')
            ->setTableActionData(['sandbox' => true, 'plan_ids' => ['pro' => FSX_PRO, 'business' => '']])
            ->callMountedTableAction()->assertHasNoTableActionErrors()->assertNotified('Card payment settings saved');

        expect(app(SettingsRepository::class)->get(Freemius::PLAN_IDS_SETTING))->toBe(['pro' => FSX_PRO])
            ->and(app(Freemius::class)->sandbox())->toBeTrue()
            ->and(AuditEvent::query()->where('summary', 'Card payment settings changed')->exists())->toBeTrue();

        Livewire::test(Plans::class)->callTableAction('cardPayments', data: ['sandbox' => false, 'plan_ids' => ['pro' => '31 001']])
            ->assertHasTableActionErrors(['plan_ids.pro']);
        Livewire::test(Plans::class)->callTableAction('cardPayments', data: ['sandbox' => false, 'plan_ids' => ['pro' => FSX_PRO, 'business' => FSX_PRO]])
            ->assertHasTableActionErrors(['plan_ids.business']);
        expect(app(SettingsRepository::class)->get(Freemius::PLAN_IDS_SETTING))->toBe(['pro' => FSX_PRO])
            ->and(app(SettingsRepository::class)->get(Freemius::SANDBOX_OFF_SETTING))->toBeNull();

        // Turned off: when is noted, and for SANDBOX_DOUBT_DAYS after it test mode still counts as recent.
        Livewire::test(Plans::class)->callTableAction('cardPayments', data: ['sandbox' => false, 'plan_ids' => ['pro' => FSX_PRO, 'business' => '']])
            ->assertHasNoTableActionErrors();
        expect(app(Freemius::class)->sandbox())->toBeFalse()->and(app(SettingsRepository::class)->get(Freemius::SANDBOX_OFF_SETTING))->toBeString()
            ->and(app(Freemius::class)->testModeRecent())->toBeTrue();
        $this->travel(Freemius::SANDBOX_DOUBT_DAYS + 1)->days();
        expect(app(Freemius::class)->testModeRecent())->toBeFalse();
    });

    it('lists only the current plans with a price, filled in as saved, for staff who change server settings', function () {
        fsxMapPlans(['business' => FSX_BUSINESS], sandbox: true);
        $this->signInAsAdmin();
        Filament::setCurrentPanel('admin');
        $data = Livewire::test(Plans::class)->mountTableAction('cardPayments')->get('mountedActions')[0]['data'];

        expect(array_keys($data['plan_ids']))->toEqualCanonicalizing(['pro', 'business'])->not->toContain(Plan::free()->key)
            ->and($data['plan_ids']['business'])->toBe(FSX_BUSINESS)->and($data['sandbox'])->toBeTrue();

        // Billing may answer requests and edit plans, not where card payments go.
        $billing = Fx::user();
        $billing->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
        $this->actingAs($billing->fresh(), 'web');
        Livewire::test(Plans::class)->assertTableActionHidden('cardPayments');
    });
});
