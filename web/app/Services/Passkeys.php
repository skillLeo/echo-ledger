<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Passkey;
use App\Models\User;
use App\Support\Brand;
use App\Support\ServerNames;
use Cose\Algorithms;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys for the console (plan B16), with the WebAuthn library doing every check: challenge, origin, relying
 * party, user presence and verification, signature and counter. The options of a ceremony live in the session until
 * the browser answers; each challenge is used once. Since 2.0.0-l the phone adds passkeys too, with its native ceremony:
 * the options wait in the cache under a ceremony id, and the Android app's apk-key-hash origins are accepted beside the
 * console's (the same rp id, so the same passkeys as the website).
 */
final class Passkeys
{
    public const MAX_PER_USER = 10;

    private const REGISTER_KEY = 'passkeys.register';

    /** Each sign-in challenge is kept under its own key with the browser session it was made for, until answered. */
    private const LOGIN_KEY = 'passkeys.login:';

    private const TIMEOUT_MS = 120_000;

    /** The phone's ceremony works 5 minutes (since 2.0.0-l). */
    private const API_TIMEOUT_MS = 300_000;

    private ?SerializerInterface $serializer = null;

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * The relying party id: ECHOLEDGER_PASSKEY_RP_ID, else the host of APP_URL. It stays put when the main name
     * changes, as every passkey made so far works only under the id it was made for.
     */
    public static function rpId(): string
    {
        $configured = mb_strtolower(trim((string) config('echoledger.passkey_rp_id')));

        return $configured !== '' ? $configured : (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
    }

    /** scheme://host[:port] of APP_URL. */
    public static function origin(): string
    {
        return self::originOf((string) config('app.url'));
    }

    /**
     * The origins a passkey answer may come from: each name the server answers to (ServerNames). A page on a name
     * other than the relying party's uses its passkeys once the browser finds that name in /.well-known/webauthn.
     *
     * @return list<string>
     */
    public static function origins(): array
    {
        return array_values(array_unique(array_map(self::originOf(...), ServerNames::all())));
    }

    private static function originOf(string $url): string
    {
        $parts = parse_url($url);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? 'localhost');

        return isset($parts['port']) ? "{$origin}:{$parts['port']}" : $origin;
    }

    /** The user handle a passkey stores: derived from the app key, so it reveals neither the id nor the e-mail. */
    public static function userHandle(User $user): string
    {
        return hash_hmac('sha256', 'passkey-user:'.$user->id, (string) config('app.key'), true);
    }

    /** JSON options for `navigator.credentials.create()`, kept in the console's session until the answer comes. */
    public function registrationOptions(User $user): string
    {
        $json = $this->creationOptions($user);
        session()->put(self::REGISTER_KEY, $json);

        return $json;
    }

    /**
     * The phone's ceremony (since 2.0.0-l, `POST /api/account/passkeys/options`): the same options, kept in the cache
     * for 5 minutes under a ceremony id of this person, as an app has no session.
     *
     * @return array{ceremony: string, options: array<string, mixed>}
     */
    public function apiRegistrationOptions(User $user): array
    {
        $json = $this->creationOptions($user, self::API_TIMEOUT_MS);
        $ceremony = Str::random(40);
        Cache::put(self::apiKey($user, $ceremony), $json, now()->addMilliseconds(self::API_TIMEOUT_MS));
        /** @var array<string, mixed> $options */
        $options = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return ['ceremony' => $ceremony, 'options' => $options];
    }

    /**
     * The Android app's origins (since 2.0.0-l): `android:apk-key-hash:` and the base64url of each signing certificate's
     * SHA-256 (echoledger.android_app.fingerprints, as assetlinks.json lists them). None = phone passkeys are off.
     *
     * @return list<string>
     */
    public static function androidOrigins(): array
    {
        $origins = [];
        foreach ((array) config('echoledger.android_app.fingerprints') as $fingerprint) {
            $hex = str_replace(':', '', trim((string) $fingerprint));
            if (preg_match('/^[0-9A-Fa-f]{64}$/', $hex) === 1) {
                $origins[] = 'android:apk-key-hash:'.self::encode((string) hex2bin($hex));
            }
        }

        return $origins;
    }

    /** `passkeys_available` of GET /api/account: the server knows the Android app's signing key. */
    public static function availableOnPhone(): bool
    {
        return self::androidOrigins() !== [];
    }

    private function creationOptions(User $user, int $timeout = self::TIMEOUT_MS): string
    {
        $exclude = Passkey::query()->where('user_id', $user->id)->get()
            ->map(fn (Passkey $p): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create('public-key', self::decode($p->credential_id)))->all();
        $options = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create(Brand::name(), self::rpId()),
            user: PublicKeyCredentialUserEntity::create($user->email, self::userHandle($user), $user->name),
            challenge: random_bytes(32),
            pubKeyCredParams: [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $exclude,
            timeout: $timeout,
        );

        return $this->toJson($options);
    }

    /**
     * Checks the browser's answer and saves the passkey; null when it does not verify (the reason is logged). With
     * [$ceremony] (since 2.0.0-l) the options are the phone's, from the cache, and the Android app's origins count too.
     */
    public function register(User $user, string $responseJson, string $name, ?string $ceremony = null): ?Passkey
    {
        $optionsJson = $ceremony === null ? session()->pull(self::REGISTER_KEY) : Cache::pull(self::apiKey($user, $ceremony));
        if (! is_string($optionsJson) || Passkey::query()->where('user_id', $user->id)->count() >= self::MAX_PER_USER) {
            return null;
        }
        try {
            $credential = $this->serializer()->deserialize($responseJson, PublicKeyCredential::class, 'json');
            $options = $this->serializer()->deserialize($optionsJson, PublicKeyCredentialCreationOptions::class, 'json');
            if (! $credential->response instanceof AuthenticatorAttestationResponse || ! hash_equals($options->user->id, self::userHandle($user))) {
                return null;
            }
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies($ceremony !== null)->creationCeremony())
                ->check($credential->response, $options, self::rpId());
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $passkey = Passkey::query()->create([
            'user_id' => $user->id,
            'name' => Str::limit(trim($name) !== '' ? trim($name) : 'Passkey', 80, ''),
            'credential_id' => self::encode($record->publicKeyCredentialId),
            'credential' => $this->toJson($record),
        ]);
        $this->audit->record('passkey_added', $user->id, $passkey, "Passkey added: {$passkey->name}");

        return $passkey;
    }

    /** JSON options for `navigator.credentials.get()`: any passkey of this site may answer. */
    public function loginOptions(): string
    {
        $challenge = random_bytes(32);
        $options = PublicKeyCredentialRequestOptions::create(
            challenge: $challenge,
            rpId: self::rpId(),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: self::TIMEOUT_MS,
        );
        $json = $this->toJson($options);
        // Not in the session: the sign-in page asks quietly on load and again for its button, and the two requests may
        // save the session in either order, leaving the answer's challenge out. Each stays its own until its time is over.
        Cache::put(self::loginKey($challenge), ['session' => self::browser(), 'options' => $json], now()->addMilliseconds(self::TIMEOUT_MS));

        return $json;
    }

    /** The user a verified passkey answer belongs to; null for anything that does not verify. */
    public function verifyLogin(string $responseJson): ?User
    {
        try {
            $credential = $this->serializer()->deserialize($responseJson, PublicKeyCredential::class, 'json');
            if (! $credential->response instanceof AuthenticatorAssertionResponse) {
                return null;
            }
            // The challenge the answer signed, asked by this browser session, once.
            $kept = Cache::pull(self::loginKey($credential->response->clientDataJSON->challenge));
            if (! is_array($kept) || ! hash_equals(self::browser(), (string) ($kept['session'] ?? '')) || ! is_string($kept['options'] ?? null)) {
                return null;
            }
            $options = $this->serializer()->deserialize($kept['options'], PublicKeyCredentialRequestOptions::class, 'json');
            $passkey = Passkey::query()->where('credential_id', self::encode($credential->rawId))->first();
            if (! $passkey instanceof Passkey || ! $passkey->user instanceof User) {
                return null;
            }
            $record = $this->serializer()->deserialize($passkey->credential, CredentialRecord::class, 'json');
            // The handle stored with the passkey, which the device's answer has to match, not one made with today's app key.
            $updated = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
                ->check($record, $credential->response, $options, self::rpId(), $record->userHandle);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $passkey->update(['credential' => $this->toJson($updated), 'last_used_at' => now()]);

        return $passkey->user;
    }

    private static function loginKey(string $challenge): string
    {
        return self::LOGIN_KEY.hash('sha256', $challenge);
    }

    /** The browser session a challenge is for, by its form token: made with the page, the same for both requests. */
    private static function browser(): string
    {
        return hash('sha256', (string) session()->token());
    }

    /** Renames one of the person's passkeys (since 2.0.0-l); null when it is not theirs. */
    public function rename(User $user, string $id, string $name): ?Passkey
    {
        $passkey = Passkey::query()->where('user_id', $user->id)->find($id);
        if (! $passkey instanceof Passkey) {
            return null;
        }
        $passkey->update(['name' => Str::limit($name, 80, '')]);
        $this->audit->record('passkey_renamed', $user->id, $passkey, "Passkey renamed: {$passkey->name}");

        return $passkey;
    }

    public function remove(User $user, string $id): bool
    {
        $passkey = Passkey::query()->where('user_id', $user->id)->find($id);
        if (! $passkey instanceof Passkey) {
            return false;
        }
        $passkey->delete();
        $this->audit->record('passkey_removed', $user->id, $passkey, "Passkey removed: {$passkey->name}");

        return true;
    }

    /**
     * Removes every passkey of [$user] (since QA-H03, "Forgot password?": a passkey counts as both steps of a sign-in,
     * so whoever added one would otherwise stay in after the owner took the account back). Returns their names, A-Z.
     *
     * @return list<string>
     */
    public function removeAll(User $user): array
    {
        $names = [];
        foreach (Passkey::query()->where('user_id', $user->id)->orderBy('name')->get() as $passkey) {
            $passkey->delete();
            $this->audit->record('passkey_removed', $user->id, $passkey, "Passkey removed with the password reset: {$passkey->name}");
            $names[] = $passkey->name;
        }

        return $names;
    }

    private static function apiKey(User $user, string $ceremony): string
    {
        return 'passkeys.register.api:'.$user->id.':'.hash('sha256', $ceremony);
    }

    public static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }

    private function ceremonies(bool $phone = false): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins($phone ? [...self::origins(), ...self::androidOrigins()] : self::origins());
        $factory->setSecuredRelyingPartyId(['localhost']); // plain http only for local development

        return $factory;
    }

    private function toJson(object $value): string
    {
        return $this->serializer()->serialize($value, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ]);
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(AttestationStatementSupportManager::create()))->create();
    }
}
