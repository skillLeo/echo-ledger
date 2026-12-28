<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\ProviderEndpoints;
use App\Support\Limits;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Asks a company whether it knows the key saved for calls, or the server's own one (API Credentials): the smallest request
 * that needs the key, with no sound and no words in it. The company's answer is read for its status only and never shown, kept or logged, as it can repeat the key.
 */
final class EngineKeyCheck
{
    public const PER_HOUR = 5;

    private const SECONDS = 10;

    /** The hosts of a place, where a company's keys belong to one (services/madad-engines names the same ones). */
    private const HOSTS = [
        'soniox' => ['us' => 'api.soniox.com', 'eu' => 'api.eu.soniox.com', 'jp' => 'api.jp.soniox.com', 'in' => 'api.in.soniox.com'],
        'elevenlabs' => ['global' => 'api.elevenlabs.io', 'us' => 'api.us.elevenlabs.io', 'eu' => 'api.eu.residency.elevenlabs.io', 'in' => 'api.in.residency.elevenlabs.io', 'sg' => 'api.sg.residency.elevenlabs.io'],
        'munsit' => ['ae' => 'ae.api.munsit.com', 'sa' => 'sa.api.munsit.com', 'global' => 'api.munsit.com'],
    ];

    private const UNKNOWN = 'The company does not know this key. Copy it again, the whole key.';

    public function __construct(private readonly EngineKeys $keys, private readonly CredentialVault $vault, private readonly SettingsRepository $settings) {}

    /** @return array{state: 'works'|'limited'|'no', text: string} */
    public function check(string $company): array
    {
        $key = $this->keys->key($company);
        $place = $this->keys->place($company);
        if ($key === null) {
            return self::no('Save a key first.');
        }
        if ($place === null && EngineKeys::places($company) !== []) {
            return self::no('Choose the place of this key and save it first.');
        }

        $address = $company === 'assemblyai' ? AssemblyAiDriver::api(AssemblyAiDriver::region($this->settings)) : self::address($company, $place);

        return $this->test($company, $key, $address, 'madad-key-check:'.$company, $place === null ? self::UNKNOWN
            : 'The company does not know this key at this place. Check the place, or copy the whole key again.', hears: $company !== 'anthropic');
    }

    /** Whether the server's own key of [$provider], as CredentialVault names it, can be tested here. */
    public static function knows(string $provider): bool
    {
        return self::companyOf($provider) !== null;
    }

    /**
     * The same for the server's own key of [$provider], at the address where the transcripts use it.
     *
     * @return array{state: 'works'|'limited'|'no', text: string}
     */
    public function checkOwn(string $provider): array
    {
        $key = $this->vault->get($provider, 'api_key');
        $company = self::companyOf($provider);
        if ($key === null || $company === null) {
            return self::no('Save a key first.');
        }
        $address = $this->ownAddress($provider, $company);
        if ($address === null) {
            return self::no($provider === 'azure' ? 'Set the region for this key in Settings first.' : 'Set the address for this key in Settings first.');
        }

        return $this->test($company, $key, $address, 'own-key-check:'.$provider,
            self::UNKNOWN.(in_array($provider, ['assemblyai', 'azure', 'elevenlabs'], true) ? ' If it was made for another region, change that in Settings.' : ''),
            // The server's own keys of these two write texts (EngineKeys::COMPANIES).
            hears: ! in_array($provider, ['anthropic', 'openai'], true));
    }

    private static function companyOf(string $provider): ?string
    {
        return array_find_key(EngineKeys::COMPANIES, static fn (array $company): bool => ($company['transcripts'] ?? null) === $provider);
    }

    /** Where the server itself sends the key of [$provider], as its drivers do (App\Stt\Drivers); null while Settings do not say it. */
    private function ownAddress(string $provider, string $company): ?string
    {
        $set = fn (string $name): string => is_string($value = $this->settings->get($name)) ? rtrim($value, '/') : '';

        return match ($provider) {
            'assemblyai' => AssemblyAiDriver::api(AssemblyAiDriver::region($this->settings)),
            'elevenlabs' => match (true) {
                $set('elevenlabs.base_url') === '' => self::address($company, 'global'),
                ProviderEndpoints::allowsElevenLabs($set('elevenlabs.base_url')) => $set('elevenlabs.base_url'),
                default => null,
            },
            // Microsoft's pages name this request at the address of a region only, not at that of a resource.
            'azure' => match (true) {
                ProviderEndpoints::allowsAzureRegion($set('azure.region')) => self::address($company, $set('azure.region')),
                preg_match('~^https://[a-z0-9]{2,32}\.api\.cognitive\.microsoft\.com\z~', $set('azure.endpoint')) === 1 => $set('azure.endpoint'),
                default => null,
            },
            'soniox' => self::address($company, 'us'),
            default => self::address($company, null),
        };
    }

    /** The company's own host, at [$place] where its keys belong to one. */
    private static function address(string $company, ?string $place): string
    {
        return 'https://'.match ($company) {
            'groq' => 'api.groq.com',
            'assemblyai' => 'api.assemblyai.com',
            'gemini' => 'generativelanguage.googleapis.com',
            'azure_mai' => "{$place}.api.cognitive.microsoft.com",
            'openai' => 'api.openai.com',
            'echonova' => 'api.echonova.ai',
            'anthropic' => 'api.anthropic.com',
            default => self::HOSTS[$company][$place ?? ''] ?? throw new InvalidArgumentException("No address for {$company}."),
        };
    }

    /**
     * @param  string  $unknown  what to say when the company does not know the key
     * @param  bool  $hears  the key is there to turn speech into text, and not only for texts
     * @return array{state: 'works'|'limited'|'no', text: string}
     */
    private function test(string $company, #[SensitiveParameter] string $key, string $address, string $limit, string $unknown, bool $hears): array
    {
        if (! Limits::take($limit, self::PER_HOUR, 3600)) {
            return self::no('Tested '.self::PER_HOUR.' times in this hour. Try again in '.max(1, (int) ceil(RateLimiter::availableIn($limit) / 60)).' minutes.');
        }
        $started = hrtime(true);
        try {
            $answer = $this->ask($company, $key, $address);
        } catch (ConnectionException) {
            return self::no('No answer within '.self::SECONDS.' seconds. Try again later.');
        } catch (Throwable) {
            // Not reported and not shown: such an error can hold what was sent.
            return self::no('The test could not be sent. Save the key again, then test it once more.');
        }

        return self::read($company, $answer, intdiv(hrtime(true) - $started, 1_000_000), $unknown, $hears);
    }

    /**
     * The request for each company, from its own documents (read 2026-12-25):
     * docs.soniox.com/stt/api-reference/models/get_models · console.groq.com/docs/api-reference (list models) ·
     * elevenlabs.io/docs/api-reference/models/list · www.assemblyai.com/docs/api-reference/transcripts/list ·
     * aistudio.google.com/api-reference/models/list-models · learn.microsoft.com/azure/ai-services/speech-service/
     * rest-speech-to-text-short (issueToken) · developers.openai.com/api/reference/resources/models/methods/list ·
     * echonova.ai/docs/developers/overview (its voices: "charges nothing") · docs.munsit.com/text-to-speech/models ·
     * platform.claude.com/docs/en/api/models-list (and /errors, /versioning).
     */
    private function ask(string $company, #[SensitiveParameter] string $key, string $address): Response
    {
        // A key goes to the company's own host and nowhere else, so an answer that points to another address ends here.
        $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(self::SECONDS)->timeout(self::SECONDS);
        $bearer = fn (): PendingRequest => $http->withHeaders(['Authorization' => 'Bearer '.$key]);

        return match ($company) {
            'soniox' => $bearer()->get("{$address}/v1/models"),
            'groq' => $bearer()->get("{$address}/openai/v1/models"),
            'elevenlabs' => $http->withHeaders(['xi-api-key' => $key])->get("{$address}/v1/models"),
            'assemblyai' => $http->withHeaders(['Authorization' => $key])->get("{$address}/v2/transcript", ['limit' => 1]),
            'gemini' => $http->withHeaders(['x-goog-api-key' => $key])->get("{$address}/v1beta/models", ['pageSize' => 1]),
            'azure_mai' => $http->withHeaders(['Ocp-Apim-Subscription-Key' => $key])->withBody('', 'application/x-www-form-urlencoded')
                ->post("{$address}/sts/v1.0/issueToken"),
            'openai' => $bearer()->get("{$address}/v1/models"),
            'echonova' => $bearer()->get("{$address}/v1/text-to-speech/voices"),
            'munsit' => $http->withHeaders(['x-api-key' => $key])->get("{$address}/api/v1/models"),
            'anthropic' => $http->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2026-10-21'])->get("{$address}/v1/models", ['limit' => 1]),
            default => throw new InvalidArgumentException("No company named {$company}."),
        };
    }

    /** @return array{state: 'works'|'limited'|'no', text: string} */
    private static function read(string $company, Response $answer, int $ms, string $unknown, bool $hears): array
    {
        $status = $answer->status();

        return match (true) {
            $answer->successful() => ['state' => 'works', 'text' => "Works. It answered in {$ms} ms."],
            // A key that may only do its own work is known, and that is all this can say.
            $status === 403 || ($status === 401 && self::namesRights($answer)) => ['state' => 'limited',
                'text' => 'The company knows this key but did not allow the test. Check there that the key may '.($hears ? 'turn speech into text.' : 'be used for this.')],
            $status === 401 || ($status === 400 && $company === 'gemini') => self::no($unknown),
            $status === 402 => self::no('The account has no money left.'),
            // Its own number for a spend limit that is reached, and for an account on hold.
            $status === 400 && $company === 'anthropic' => self::no('The account takes no requests now. Look at its spend limit and its messages there.'),
            $status === 429 => self::no('The account is at its limit. Try again in a few minutes.'),
            default => self::no("The company could not answer ({$status}). Try again later."),
        };
    }

    /** Two companies answer 401 for a key without this right too, and say so in their own code or words. */
    private static function namesRights(Response $answer): bool
    {
        return preg_match('/missing_permissions|insufficient_permissions|insufficient permissions|missing scopes/i', mb_substr($answer->body(), 0, 4000)) === 1;
    }

    /** @return array{state: 'no', text: string} */
    private static function no(string $text): array
    {
        return ['state' => 'no', 'text' => $text];
    }
}
