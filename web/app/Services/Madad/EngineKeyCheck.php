<?php

declare(strict_types=1);

namespace App\Services\Madad;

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
 * Asks a company whether it knows the key saved for calls: the smallest request that needs the key, with no sound and no
 * words in it. The company's answer is read for its status only and never shown, kept or logged, as it can repeat the key.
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

    public function __construct(private readonly EngineKeys $keys) {}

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
        $limit = 'madad-key-check:'.$company;
        if (! Limits::take($limit, self::PER_HOUR, 3600)) {
            return self::no('Tested '.self::PER_HOUR.' times in this hour. Try again in '.max(1, (int) ceil(RateLimiter::availableIn($limit) / 60)).' minutes.');
        }
        $started = hrtime(true);
        try {
            $answer = $this->ask($company, $key, $place);
        } catch (ConnectionException) {
            return self::no('No answer within '.self::SECONDS.' seconds. Try again later.');
        } catch (Throwable) {
            // Not reported and not shown: such an error can hold what was sent.
            return self::no('The test could not be sent. Save the key again, then test it once more.');
        }

        return self::read($company, $answer, intdiv(hrtime(true) - $started, 1_000_000));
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
    private function ask(string $company, #[SensitiveParameter] string $key, ?string $place): Response
    {
        // A key goes to the company's own host and nowhere else, so an answer that points to another address ends here.
        $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(self::SECONDS)->timeout(self::SECONDS);
        $bearer = fn (): PendingRequest => $http->withHeaders(['Authorization' => 'Bearer '.$key]);
        $host = self::HOSTS[$company][$place ?? ''] ?? '';

        return match ($company) {
            'soniox' => $bearer()->get("https://{$host}/v1/models"),
            'groq' => $bearer()->get('https://api.groq.com/openai/v1/models'),
            'elevenlabs' => $http->withHeaders(['xi-api-key' => $key])->get("https://{$host}/v1/models"),
            'assemblyai' => $http->withHeaders(['Authorization' => $key])->get('https://api.assemblyai.com/v2/transcript', ['limit' => 1]),
            'gemini' => $http->withHeaders(['x-goog-api-key' => $key])->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 1]),
            'azure_mai' => $http->withHeaders(['Ocp-Apim-Subscription-Key' => $key])->withBody('', 'application/x-www-form-urlencoded')
                ->post("https://{$place}.api.cognitive.microsoft.com/sts/v1.0/issueToken"),
            'openai' => $bearer()->get('https://api.openai.com/v1/models'),
            'echonova' => $bearer()->get('https://api.echonova.ai/v1/text-to-speech/voices'),
            'munsit' => $http->withHeaders(['x-api-key' => $key])->get("https://{$host}/api/v1/models"),
            'anthropic' => $http->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2026-10-21'])->get('https://api.anthropic.com/v1/models', ['limit' => 1]),
            default => throw new InvalidArgumentException("No company named {$company}."),
        };
    }

    /** @return array{state: 'works'|'limited'|'no', text: string} */
    private static function read(string $company, Response $answer, int $ms): array
    {
        $status = $answer->status();

        return match (true) {
            $answer->successful() => ['state' => 'works', 'text' => "Works. It answered in {$ms} ms."],
            // A key that may only hear is known, and that is all this can say.
            $status === 403 || ($status === 401 && self::namesRights($answer)) => ['state' => 'limited',
                'text' => 'The company knows this key but did not allow the test. Check there that the key may turn speech into text.'],
            $status === 401 || ($status === 400 && $company === 'gemini') => self::no(EngineKeys::places($company) === []
                ? 'The company does not know this key. Copy it again, the whole key.'
                : 'The company does not know this key at this place. Check the place, or copy the whole key again.'),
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
