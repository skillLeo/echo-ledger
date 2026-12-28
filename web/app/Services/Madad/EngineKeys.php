<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SttProviderKey;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use SensitiveParameter;

/**
 * The keys calls are heard and checked with: one for each company, from a project or an account of its own, so that a
 * call never uses up the limits the customers' transcripts need. They lie in the vault under names of their own
 * (`madad_<company>`), encrypted, and only give() lets them out, to the relay.
 */
final class EngineKeys
{
    /**
     * The companies. `transcripts`: the name in the vault of the key the server may have there already (for the transcripts;
     * at OpenAI and Anthropic for the Call Assistant, at Anthropic for AI notes too). `places`: where its keys belong to one place and are not known at another, by the names the relay has
     * for them (services/madad-engines, `Region`).
     */
    public const COMPANIES = [
        'soniox' => ['transcripts' => 'soniox', 'places' => ['us', 'eu', 'jp', 'in']],
        'groq' => ['transcripts' => 'groq'],
        'elevenlabs' => ['transcripts' => 'elevenlabs', 'places' => ['global', 'us', 'eu', 'in', 'sg']],
        'assemblyai' => ['transcripts' => 'assemblyai'],
        'gemini' => ['transcripts' => 'gemini'],
        'azure_mai' => ['transcripts' => 'azure', 'places' => ['southeastasia', 'centralindia', 'centralus', 'eastus', 'northeurope', 'swedencentral', 'westeurope', 'westus', 'westus2']],
        'openai' => ['transcripts' => 'openai'],
        'echonova' => [],
        'munsit' => ['places' => ['ae', 'sa', 'global']],
        'anthropic' => ['transcripts' => 'anthropic'],
    ];

    public function __construct(private readonly CredentialVault $vault) {}

    /** @return list<string> the places [$company]'s keys belong to; none when a key works everywhere */
    public static function places(string $company): array
    {
        return self::COMPANIES[$company]['places'] ?? [];
    }

    public function key(string $company): ?string
    {
        return $this->vault->get(self::name($company), 'api_key');
    }

    public function place(string $company): ?string
    {
        $place = $this->vault->get(self::name($company), 'region');

        return in_array($place, self::places($company), true) ? $place : null;
    }

    /** What the page may say of a key: 'Not set', or when it was saved and its last four letters. */
    public function describe(string $company): string
    {
        return $this->vault->describe(self::name($company), 'api_key');
    }

    public function saveKey(string $company, #[SensitiveParameter] string $key, ?int $userId): void
    {
        $this->vault->put(self::name($company), 'api_key', $key, $userId);
    }

    public function savePlace(string $company, string $place, ?int $userId): void
    {
        $this->vault->put(self::name($company), 'region', $place, $userId);
    }

    public function takeAway(string $company): void
    {
        $this->vault->forget(self::name($company), 'api_key');
        $this->vault->forget(self::name($company), 'region');
    }

    /** Whether [$key] is the one the server uses for something else at [$company] (COMPANIES, `transcripts`). */
    public function isTranscriptsKey(string $company, #[SensitiveParameter] string $key): bool
    {
        $name = self::COMPANIES[$company]['transcripts'] ?? null;
        $theirs = $name === null ? null : $this->vault->get($name, 'api_key');

        return $theirs !== null && hash_equals(trim($theirs), trim($key));
    }

    /**
     * Whether [$company] may get anything of a call. While nobody has said which may, none does; nor while the list names
     * a company nobody knows: it may be a slip for one that must stay closed. ElevenLabs, moreover, only while it may hear
     * customers at all (SettingsRepository::mayHear).
     */
    public function mayBeUsed(string $company): bool
    {
        $closed = config('madad.MA-04d.engines_not_allowed');

        return is_array($closed) && $this->unknownNames() === [] && ! in_array($company, $closed, true)
            && ($company !== SttProviderKey::ElevenLabs->value || app(SettingsRepository::class)->mayHear(SttProviderKey::ElevenLabs));
    }

    /** @return list<string> names in the list of closed companies that are none of COMPANIES */
    public function unknownNames(): array
    {
        $closed = config('madad.MA-04d.engines_not_allowed');
        $unknown = array_filter(is_array($closed) ? $closed : [], fn (mixed $name): bool => ! is_string($name) || ! isset(self::COMPANIES[$name]));

        return array_values(array_map(fn (mixed $name): string => is_scalar($name) ? (string) $name : get_debug_type($name), $unknown));
    }

    /**
     * The keys for the relay. A company is left out when it may not be used, has no key or no place, or when its key has
     * become the transcripts' one since it was saved.
     *
     * @return array<string, array{key: string, region?: string}>
     */
    public function give(): array
    {
        $keys = [];
        foreach (array_keys(self::COMPANIES) as $company) {
            $key = $this->mayBeUsed($company) ? $this->key($company) : null;
            $place = $this->place($company);
            if ($key === null || ($place === null && self::places($company) !== []) || $this->isTranscriptsKey($company, $key)) {
                continue;
            }
            $keys[$company] = ['key' => $key, ...($place === null ? [] : ['region' => $place])];
        }

        return $keys;
    }

    private static function name(string $company): string
    {
        return 'madad_'.$company;
    }
}
