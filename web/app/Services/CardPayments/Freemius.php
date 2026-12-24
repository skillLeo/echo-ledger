<?php

declare(strict_types=1);

namespace App\Services\CardPayments;

use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Freemius, the merchant of record of card payments: its three credentials (Admin › API Credentials › Freemius: the
 * product ID, the public key and the secret key, never sent anywhere), the sandbox switch and each paid plan's Freemius
 * plan ID (Admin › Plans › Card payments), the hosted checkout's address, and the two signatures Freemius makes with
 * the secret key: the webhook's `x-signature` over the raw body, and the success redirect's `signature` over its URL.
 * Both are hex HMAC-SHA256, compared in constant time.
 */
final class Freemius
{
    /** The credential vault's provider. */
    public const PROVIDER = 'freemius';

    public const CHECKOUT_URL = 'https://checkout.freemius.com/product/%s/plan/%s/';

    /** On: checkout links carry the sandbox parameters (test payments). */
    public const SANDBOX_SETTING = 'freemius.sandbox';

    /** When test mode was last turned off (ISO 8601), for testModeRecent(). */
    public const SANDBOX_OFF_SETTING = 'freemius.sandbox_off_at';

    /** Days after test mode is turned off during which a license that does not say it is live goes to staff. */
    public const SANDBOX_DOUBT_DAYS = 30;

    /** Plan key => Freemius plan ID (digits). */
    public const PLAN_IDS_SETTING = 'freemius.plan_ids';

    /** Who did it, in the audit log: no member of staff, the payment itself. */
    public const ACTOR = 'Card payment (Freemius)';

    /** A Freemius ID: digits only. */
    public const ID_PATTERN = '/^\d{1,20}$/';

    /** Our plans are sold by the month (Plan::priceText()); Freemius's billing cycles are `monthly` and `annual`. */
    public const CYCLE_MONTHLY = 'monthly';

    public const CYCLE_ANNUAL = 'annual';

    public function __construct(private readonly CredentialVault $vault, private readonly SettingsRepository $settings) {}

    /** The product ID, digits only; null while it is missing or not an ID. */
    public function productId(): ?string
    {
        return self::id($this->vault->get(self::PROVIDER, 'product_id'));
    }

    /** All three credentials are saved, the product ID as digits. */
    public function configured(): bool
    {
        return $this->productId() !== null && $this->vault->has(self::PROVIDER, 'public_key') && $this->vault->has(self::PROVIDER, 'secret_key');
    }

    public function sandbox(): bool
    {
        return $this->settings->get(self::SANDBOX_SETTING) === true;
    }

    /**
     * Whether test mode is on, or was turned off less than SANDBOX_DOUBT_DAYS ago (SANDBOX_OFF_SETTING): a test checkout
     * link made then may still be paid, and its license need not say it is a test, so a license that does not say it
     * is live goes to staff meanwhile.
     */
    public function testModeRecent(): bool
    {
        if ($this->sandbox()) {
            return true;
        }
        $off = $this->settings->get(self::SANDBOX_OFF_SETTING);
        if (! is_string($off) || trim($off) === '') {
            // Never noted as turned off: recent while any checkout was opened in test mode (saving Admin › Plans › Card
            // payments with test mode off notes it then).
            return UpgradeRequest::query()->where('card_sandbox', true)->exists();
        }
        try {
            return Carbon::parse($off)->greaterThan(now()->subDays(self::SANDBOX_DOUBT_DAYS));
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * The saved Freemius plan IDs of our plans, the ones that are digits.
     *
     * @return array<string, string> plan key => Freemius plan ID
     */
    public function planIds(): array
    {
        $out = [];
        foreach ((array) $this->settings->get(self::PLAN_IDS_SETTING, []) as $key => $id) {
            $id = self::id($id);
            if (is_string($key) && $id !== null) {
                $out[$key] = $id;
            }
        }

        return $out;
    }

    public function planIdFor(string $planKey): ?string
    {
        return $this->planIds()[$planKey] ?? null;
    }

    /** Our plan for a Freemius plan ID, or null when none is mapped to it (or the plan is gone). */
    public function planFor(?string $fsPlanId): ?Plan
    {
        $key = $fsPlanId !== null ? array_search($fsPlanId, $this->planIds(), true) : false;

        return is_string($key) ? Plan::query()->where('key', $key)->first() : null;
    }

    /**
     * The hosted checkout for the Freemius plan [$fsPlanId], the person's [$email] filled in and locked, by the month or
     * the year. In sandbox mode with `sandbox` and `s_ctx_ts`, from [$ctx] (now when null).
     */
    public function checkoutUrl(string $fsPlanId, string $email, string $cycle = self::CYCLE_MONTHLY, ?int $ctx = null): string
    {
        $product = (string) $this->productId();
        $query = [
            'user_email' => $email,
            'readonly_user' => 'true',
            'billing_cycle' => $cycle === self::CYCLE_ANNUAL ? self::CYCLE_ANNUAL : self::CYCLE_MONTHLY,
        ];
        if ($this->sandbox()) {
            $ctx ??= now()->getTimestamp();
            $query['sandbox'] = self::sandboxToken($ctx, $product, (string) $this->vault->get(self::PROVIDER, 'secret_key'), (string) $this->vault->get(self::PROVIDER, 'public_key'));
            $query['s_ctx_ts'] = (string) $ctx;
        }

        return sprintf(self::CHECKOUT_URL, rawurlencode($product), rawurlencode($fsPlanId)).'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** The sandbox token of a checkout link: md5 of the time, the product ID, the secret key, the public key and "checkout". */
    public static function sandboxToken(int $ctx, string $productId, string $secretKey, string $publicKey): string
    {
        return md5($ctx.$productId.$secretKey.$publicKey.'checkout');
    }

    /** Whether [$signature] (the `x-signature` header) is the secret key's HMAC-SHA256 of the raw [$body]. */
    public function signs(string $body, ?string $signature): bool
    {
        $secret = $this->vault->get(self::PROVIDER, 'secret_key');
        $signature = strtolower(trim((string) $signature));
        if ($secret === null || preg_match('/^[0-9a-f]{64}$/', $signature) !== 1) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    /**
     * Whether the success redirect [$url] (the whole absolute address as the browser asked for it) carries the secret
     * key's HMAC-SHA256 of itself with its `signature` parameter taken out.
     */
    public function signsUrl(string $url): bool
    {
        $secret = $this->vault->get(self::PROVIDER, 'secret_key');
        if ($secret === null || preg_match('/[?&]signature=([0-9a-fA-F]{64})(?=&|#|$)/', $url, $found) !== 1) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', self::withoutSignature($url), $secret), strtolower($found[1]));
    }

    /** [$url] with its `signature` parameter taken out, the rest exactly as it was. */
    public static function withoutSignature(string $url): string
    {
        $url = (string) preg_replace('/&signature=[^&#]*/', '', $url);

        // Signed with it first: "?signature=…&a=1" becomes "?a=1".
        return (string) preg_replace(['/\?signature=[^&#]*&/', '/\?signature=[^&#]*(?=#|$)/'], ['?', ''], $url);
    }

    /** [$value] as a Freemius ID (digits), or null. */
    public static function id(mixed $value): ?string
    {
        if (is_int($value) && $value > 0) {
            return (string) $value;
        }

        return is_string($value) && preg_match(self::ID_PATTERN, trim($value)) === 1 ? trim($value) : null;
    }
}
