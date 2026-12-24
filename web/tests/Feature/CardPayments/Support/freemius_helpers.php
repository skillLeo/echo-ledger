<?php

declare(strict_types=1);

use App\Models\UpgradeRequest;
use App\Models\User;
use App\Services\CardPayments\CardCheckout;
use App\Services\CardPayments\Freemius;
use App\Services\CredentialVault;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use Illuminate\Testing\TestResponse;

// Shared by the card payment tests: made-up Freemius credentials, plan IDs and signed fixture events.

if (defined('FSX_PRODUCT')) {
    return;
}

/** Made-up credentials, for the tests only. */
const FSX_PRODUCT = '24680';

const FSX_PUBLIC = 'pk_madeup_public_key_for_tests_0001';

const FSX_SECRET = 'sk_madeup_secret_key_for_tests_0001';

/** The Freemius plan IDs the tests map Pro and Business to. */
const FSX_PRO = '31001';

const FSX_BUSINESS = '31002';

/** Saves the made-up product ID and keys, as the admin would on API Credentials. */
function fsxConfigure(?string $product = FSX_PRODUCT): void
{
    $vault = app(CredentialVault::class);
    $product !== null ? $vault->put(Freemius::PROVIDER, 'product_id', $product) : $vault->forget(Freemius::PROVIDER, 'product_id');
    $vault->put(Freemius::PROVIDER, 'public_key', FSX_PUBLIC);
    $vault->put(Freemius::PROVIDER, 'secret_key', FSX_SECRET);
}

/** Maps our plans to Freemius plan IDs (Admin › Plans › Card payments); Pro and Business by default. */
function fsxMapPlans(array $ids = ['pro' => FSX_PRO, 'business' => FSX_BUSINESS], bool $sandbox = false): void
{
    app(SettingsRepository::class)->setMany([Freemius::PLAN_IDS_SETTING => $ids, Freemius::SANDBOX_SETTING => $sandbox]);
}

/** The x-signature Freemius sends: hex HMAC-SHA256 of the raw body with the secret key. */
function fsxSign(string $body, string $secret = FSX_SECRET): string
{
    return hash_hmac('sha256', $body, $secret);
}

/** The Freemius user the fixtures pay as. */
const FSX_USER_ID = '880';

/**
 * A license object as Freemius sends it: Pro, a month from now, not cancelled; [$overrides] on top.
 *
 * @return array<string, mixed>
 */
function fsxLicense(array $overrides = []): array
{
    return [
        'id' => '5001', 'plan_id' => FSX_PRO, 'pricing_id' => '41', 'user_id' => FSX_USER_ID,
        'expiration' => now()->utc()->addMonth()->format('Y-m-d H:i:s'), 'is_cancelled' => false, ...$overrides,
    ];
}

/**
 * A Freemius event of [$type] for [$email]: its id, its time (now), the product, the user and [$license] (none: no
 * license object); [$extra] replaces top-level keys.
 *
 * @return array<string, mixed>
 */
function fsxEvent(string $type, string $email, ?array $license = [], array $extra = []): array
{
    static $next = 7000;
    $objects = ['user' => ['id' => FSX_USER_ID, 'email' => $email]];
    if ($license !== null) {
        $objects['license'] = fsxLicense($license);
    }

    return [
        'id' => (string) ++$next, 'type' => $type, 'created' => now()->utc()->format('Y-m-d H:i:s'),
        'plugin_id' => FSX_PRODUCT, 'user_id' => FSX_USER_ID, 'objects' => $objects, ...$extra,
    ];
}

/** POSTs [$event] (an array, or a raw body) to the webhook, signed unless [$signature] says otherwise ('' sends none). */
function fsxPost(object $test, array|string $event, ?string $signature = null): TestResponse
{
    $body = is_string($event) ? $event : (string) json_encode($event);
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    $signature ??= fsxSign($body);
    if ($signature !== '') {
        $server['HTTP_X_SIGNATURE'] = $signature;
    }

    return $test->call('POST', '/api/webhooks/freemius', [], [], [], $server, $body);
}

/** [$user]'s request for [$plan] that went to card checkout (CardCheckout::start()). */
function fsxStartedRequest(User $user, string $plan = 'pro'): UpgradeRequest
{
    $request = app(UpgradeRequests::class)->create($user, (int) $user->current_workspace_id, $plan, null);
    app(CardCheckout::class)->start($user, $request);

    return $request->fresh();
}

/**
 * The address Freemius's checkout sends the person back to: [$params] added to the return page's address (or
 * [$base]), then the signature Freemius adds: the HMAC of the whole address with the secret key.
 */
function fsxReturnUrl(array $params, string $secret = FSX_SECRET, ?string $base = null): string
{
    $url = ($base ?? url('/app/settings/plan/card-payment')).'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

    return $url.'&signature='.hash_hmac('sha256', $url, $secret);
}
