<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Models\Passkey;
use App\Services\Accounts\WebProof;
use App\Services\Passkeys;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Support\SoftAuthenticator;

uses(AdminTestHelpers::class);

/*
| Passkeys belong to one relying party. With two names (ServerNamesTest) ECHOLEDGER_PASSKEY_RP_ID keeps them on the
| older name when the main one changes, and pages on either name may use them: the browser asks the older name's
| /.well-known/webauthn which pages may (WebAuthn related origins).
*/

beforeEach(function () {
    config(['echoledger.other_urls' => ['https://second.test'], 'echoledger.passkey_rp_id' => 'second.test']);
});

/** Adds a passkey on the Security page from a page at [$origin]; returns the page. */
function passkeyAddedFrom(object $test, SoftAuthenticator $authenticator, string $origin): object
{
    WebProof::remember();
    $page = $test->panelComponent(EditProfile::class, ['subpage' => 'security']);
    $page->call('savePasskey', $authenticator->create(json_decode((string) $page->instance()->passkeyOptions(), true), $origin), 'Laptop');

    return $page;
}

/** The status of a passkey sign-in from a page at [$origin]. */
function passkeySignInFrom(object $test, SoftAuthenticator $authenticator, string $origin): int
{
    $options = $test->postJson('/passkeys/login/options')->assertOk()->json();

    return $test->postJson('/passkeys/login', ['credential' => $authenticator->get($options, $origin)])->status();
}

it('makes passkeys for the configured relying party and takes them from a page on either name', function () {
    $this->signInAsAdmin();
    $authenticator = new SoftAuthenticator;

    $page = passkeyAddedFrom($this, $authenticator, 'https://echoledger.test');

    $page->assertNotified('Passkey added');
    expect(json_decode((string) $page->instance()->passkeyOptions(), true)['rp']['id'])->toBe('second.test')
        ->and(Passkey::query()->count())->toBe(1);

    Auth::guard('web')->logout();
    expect(passkeySignInFrom($this, $authenticator, 'https://evil.example'))->toBe(422)
        ->and(passkeySignInFrom($this, $authenticator, 'https://second.test'))->toBe(200);
    Auth::guard('web')->logout();
    expect(passkeySignInFrom($this, $authenticator, 'https://echoledger.test'))->toBe(200);
});

it('keeps the host of APP_URL as the relying party when none is set', function () {
    config(['echoledger.passkey_rp_id' => null]);

    expect(Passkeys::rpId())->toBe('echoledger.test');
});

it('lists every name as an origin that may use the passkeys', function () {
    $this->get('/.well-known/webauthn')->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson(['origins' => ['https://echoledger.test', 'https://second.test']]);
});
