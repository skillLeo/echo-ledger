<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The key that signs the tickets of captioned calls (Ed25519) and nothing else. Its private half stays here, encrypted
 * in the vault; the relay reads the public one (`GET /api/internal/madad/call-keys`), so nobody copies a key, and a leak
 * at the relay can make no ticket.
 *
 * A new key takes over without a gap: both are in the relay's list, and the old one goes on signing until the relay has
 * the new one. A single fetch does not show that, as its answer may be lost on the way. But the relay asks again after
 * 30 seconds when it got no answer it can read, and otherwise after 10 minutes: so a fetch with a minute of silence
 * after it does. That holds for one relay, and there is one: with a second, each must be known to have the key.
 */
final class CallKeys
{
    public const PROVIDER = 'madad_call';

    public const CURRENT = 'key';

    public const PREVIOUS = 'previous_key';

    /** Which key the relay was given last and when, and since when it has it. Never a key. */
    public const FETCHED = 'madad.call_key_fetched';

    /** The relay has a key when it did not ask again for this long. */
    public const SILENCE_SECONDS = 60;

    /** The old key stays in the list this long after its last ticket: a ticket's 15 minutes and one more. */
    public const OVERLAP_SECONDS = 960;

    public function __construct(private readonly CredentialVault $vault, private readonly SettingsRepository $settings) {}

    public function ready(): bool
    {
        return $this->read(self::CURRENT) !== null;
    }

    /**
     * Makes a new key; the one before it goes on signing until the relay has the new one. While the relay may still get
     * a ticket of the key before that, there is no room for a third: `409`.
     */
    public function rotate(?int $userId = null): void
    {
        $current = $this->read(self::CURRENT);
        $previous = $this->read(self::PREVIOUS);
        if ($current !== null && $previous !== null && $this->relayHas($current['kid'])) {
            $free = $this->overlapEnds();
            if ($free->isFuture()) {
                throw new ApiError(409, 'key_change_running', 'The last change of this key is still under way. Try again in '.max(1, (int) ceil(now()->diffInSeconds($free, true) / 60)).' minutes. For a stolen key: end the old key now, make the new one, then end the old key once more.');
            }
            $previous = null;
        }
        // A key the relay never got has signed nothing: the new one takes its place, and the old one goes on signing.
        if ($current !== null && $previous === null) {
            $this->write(self::PREVIOUS, $current, $userId);
        }
        $this->write(self::CURRENT, ['kid' => Str::random(8), 'seed' => base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES))], $userId);
        $this->settings->set(self::FETCHED, null);
    }

    /**
     * For a stolen key, after rotate(): the old one signs and counts no more, from now on here and from its next look at
     * the relay. Until that look (10 minutes at most) the relay refuses the tickets of the new one, and calls have captions
     * without checks.
     */
    public function endPrevious(): void
    {
        $this->vault->forget(self::PROVIDER, self::PREVIOUS);
    }

    public function hasPrevious(): bool
    {
        return $this->read(self::PREVIOUS) !== null;
    }

    /**
     * The public keys for the relay, the newest first, and that it asked for them.
     *
     * @return list<array{kid: string, alg: string, public: string}>
     */
    public function give(): array
    {
        $current = $this->read(self::CURRENT);
        if ($current === null) {
            return [];
        }
        $keys = [self::publicKey($current)];
        $previous = $this->read(self::PREVIOUS);
        if ($previous === null) {
            return $keys;
        }
        if (! $this->relayHas($current['kid'])) {
            $this->settings->set(self::FETCHED, ['kid' => $current['kid'], 'at' => now()->getTimestamp()]);
        } else {
            // Kept from the first silence on, so that the next fetch does not start it again.
            $state = $this->fetched($current['kid']);
            if (! isset($state['since'])) {
                $this->settings->set(self::FETCHED, [...$state, 'since' => $state['at'] + self::SILENCE_SECONDS]);
            }
            if ($this->overlapEnds()->isPast()) {
                $this->vault->forget(self::PROVIDER, self::PREVIOUS);

                return $keys;
            }
        }

        return [...$keys, self::publicKey($previous)];
    }

    /**
     * A ticket of [$claims]; `503` while there is no key.
     *
     * @param  array<string, mixed>  $claims
     */
    public function sign(array $claims): string
    {
        $key = $this->signing() ?? throw self::notSetUp();

        return self::ticket($claims, $key['kid'], (string) base64_decode($key['seed'], true));
    }

    public static function notSetUp(): ApiError
    {
        return new ApiError(503, 'provider_not_configured', 'Checks during calls are not set up on the server yet.');
    }

    /** For the admin page: whether there is a key, and whether the relay has it. Never the key or its name. */
    public function status(): string
    {
        $current = $this->read(self::CURRENT);

        return match (true) {
            $current === null => 'No key yet: calls get no checks.',
            ! $this->hasPrevious() => 'A key is set. The relay reads its public half by itself.',
            $this->relayHas($current['kid']) => 'A key is set and the relay has it. The old one ends by itself.',
            default => 'A new key is set. The old one goes on signing until the relay has read the new one, within about 11 minutes.',
        };
    }

    /**
     * A compact JWS (Ed25519) of [$claims], in their order.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function ticket(array $claims, string $kid, #[SensitiveParameter] string $seed): string
    {
        $part = static fn (array $json): string => self::encode((string) json_encode($json, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $signed = $part(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $kid]).'.'.$part($claims);
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));

        return $signed.'.'.self::encode(sodium_crypto_sign_detached($signed, $secret));
    }

    /** @return array{kid: string, seed: string}|null the key that signs now */
    private function signing(): ?array
    {
        $current = $this->read(self::CURRENT);
        $previous = $this->read(self::PREVIOUS);

        return $current !== null && $previous !== null && ! $this->relayHas($current['kid']) ? $previous : $current;
    }

    private function relayHas(string $kid): bool
    {
        $state = $this->fetched($kid);

        return $state !== null && (isset($state['since']) || now()->getTimestamp() - $state['at'] >= self::SILENCE_SECONDS);
    }

    /** When the old key leaves the list; only once the relay has the new one. */
    private function overlapEnds(): Carbon
    {
        $state = $this->fetched((string) ($this->read(self::CURRENT)['kid'] ?? ''));

        return Carbon::createFromTimestamp(($state['since'] ?? ($state['at'] ?? now()->getTimestamp()) + self::SILENCE_SECONDS) + self::OVERLAP_SECONDS);
    }

    /** @return array{kid: string, at: int, since?: int}|null what the relay was given, when it was the key [$kid] */
    private function fetched(string $kid): ?array
    {
        $state = $this->settings->get(self::FETCHED);

        return is_array($state) && ($state['kid'] ?? null) === $kid && is_int($state['at'] ?? null) ? $state : null;
    }

    /** @return array{kid: string, seed: string}|null */
    private function read(string $slot): ?array
    {
        $key = json_decode($this->vault->get(self::PROVIDER, $slot) ?? '', true);

        return is_array($key) && is_string($key['kid'] ?? null) && is_string($key['seed'] ?? null)
            && strlen((string) base64_decode($key['seed'], true)) === SODIUM_CRYPTO_SIGN_SEEDBYTES ? ['kid' => $key['kid'], 'seed' => $key['seed']] : null;
    }

    /** @param  array{kid: string, seed: string}  $key */
    private function write(string $slot, #[SensitiveParameter] array $key, ?int $userId): void
    {
        $this->vault->put(self::PROVIDER, $slot, (string) json_encode($key), $userId);
    }

    /**
     * @param  array{kid: string, seed: string}  $key
     * @return array{kid: string, alg: string, public: string}
     */
    private static function publicKey(#[SensitiveParameter] array $key): array
    {
        $pair = sodium_crypto_sign_seed_keypair((string) base64_decode($key['seed'], true));

        return ['kid' => $key['kid'], 'alg' => 'EdDSA', 'public' => self::encode(sodium_crypto_sign_publickey($pair))];
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
