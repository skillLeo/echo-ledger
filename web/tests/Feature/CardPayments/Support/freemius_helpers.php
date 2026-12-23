<?php

declare(strict_types=1);

use App\Services\CardPayments\Freemius;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;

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
