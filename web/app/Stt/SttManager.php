<?php

declare(strict_types=1);

namespace App\Stt;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\Client;
use App\Models\ClientBrief;
use App\Models\ClientContact;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\Contracts\SttProvider;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\Drivers\AzureMaiDriver;
use App\Stt\Drivers\ElevenLabsDriver;
use App\Stt\Drivers\GeminiDriver;
use App\Stt\Drivers\GroqWhisperDriver;
use App\Stt\Drivers\ParakeetLocalDriver;
use App\Stt\Drivers\SonioxDriver;
use App\Stt\Drivers\WhisperCppLocalDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;

/** Resolves STT drivers per use-case (admin-selected on the Settings page). */
final class SttManager
{
    public function __construct(
        private readonly Container $container,
        private readonly SettingsRepository $settings,
    ) {}

    public function driver(SttProviderKey $key): SttProvider
    {
        return match ($key) {
            SttProviderKey::AssemblyAi => $this->container->make(AssemblyAiDriver::class),
            SttProviderKey::ElevenLabs => $this->container->make(ElevenLabsDriver::class),
            SttProviderKey::AzureMai => $this->container->make(AzureMaiDriver::class),
            SttProviderKey::WhisperCppLocal => $this->container->make(WhisperCppLocalDriver::class),
            SttProviderKey::ParakeetLocal => $this->container->make(ParakeetLocalDriver::class),
            SttProviderKey::Soniox => $this->container->make(SonioxDriver::class),
            SttProviderKey::Groq => $this->container->make(GroqWhisperDriver::class),
            SttProviderKey::Gemini => $this->container->make(GeminiDriver::class),
        };
    }

    public function forUseCase(SttUseCase $useCase): SttProvider
    {
        return $this->driver($this->settings->providerFor($useCase));
    }

    /**
     * The client's keyterms, then the global vocabulary (duplicates dropped). Each provider trims the list to what it
     * accepts, so the client's terms are kept first. While the server takes numbers, days and prices out of them
     * (KeytermPolicy::toSend()), how many terms had one is logged, never which. Where riyals are switched on (ChangeSwitch), no
     * term is only a currency.
     *
     * @param  bool  $neverNumbers  a call of Madad: none of them goes to its engine, whatever the server's switch says
     * @param  int|null  $workspaceId  the workspace of a recording without a project
     * @return list<string>
     */
    public function keytermsFor(?Client $client, bool $neverNumbers = false, ?int $workspaceId = null): array
    {
        $noCurrencies = ChangeSwitch::on(ChangeSwitch::RIYALS, $client->workspace_id ?? $workspaceId);
        $terms = KeytermPolicy::sanitize([
            ...($client?->keytermList() ?? []),
            ...($client !== null ? self::learnedTerms($client) : []),
            ...app(SettingsRepository::class)->globalKeyterms(),
        ]);
        $terms = $noCurrencies ? KeytermPolicy::withoutCurrencies($terms) : $terms;
        $sent = $neverNumbers ? KeytermPolicy::forEngines($terms) : KeytermPolicy::toSend($terms);
        $sent = $noCurrencies ? KeytermPolicy::withoutCurrencies($sent) : $sent;
        if ($sent !== $terms && ! KeytermPolicy::listsAreBroken()) {
            Log::info('Numbers taken out of word hints', ['count' => count(array_filter($terms, static fn (string $term): bool => KeytermPolicy::forEngines([$term]) !== [$term]))]);
        }

        return $sent;
    }

    /**
     * Words the client's workspace already knows (since v1.4): its contacts' names and the people and glossary terms
     * of its brief ("Ali (owner)" gives "Ali"; "Laravel: the PHP framework" gives "Laravel").
     *
     * @return list<string>
     */
    public static function learnedTerms(Client $client): array
    {
        $terms = ClientContact::query()->where('client_id', $client->id)->pluck('name')->filter()->map(fn ($n): string => (string) $n)->all();
        $brief = ClientBrief::query()->withoutGlobalScopes()->where('client_id', $client->id)->first();
        if ($brief !== null) {
            $sections = ClientBrief::clean($brief->sections);
            foreach ([...$sections['people'], ...$sections['glossary']] as $line) {
                $term = trim((string) preg_split('/[:(,–-]/u', $line)[0]);
                if ($term !== '' && mb_strlen($term) <= 40) {
                    $terms[] = $term;
                }
            }
        }

        return array_values(array_unique($terms));
    }

    /** @return list<string> roles devices should upload (docs/API.md GET /api/config) */
    public function requiredArtifacts(SttProviderKey $key): array
    {
        return $this->driver($key)->capabilities()->needsChannelArtifacts
            ? ['primary', 'channel_1', 'channel_2']
            : ['primary'];
    }

    /** ogg_opus | flac | wav */
    public function preferredPrimary(SttProviderKey $key): string
    {
        $mimes = $this->driver($key)->capabilities()->acceptedMimes;
        if ($mimes === [] || in_array('audio/ogg', $mimes, true)) {
            return 'ogg_opus';
        }

        return in_array('audio/flac', $mimes, true) ? 'flac' : 'wav';
    }

    /** Public webhook URL carrying our transcript id, or null when the app URL is not publicly reachable. */
    public function webhookUrl(SttProviderKey $key, string $transcriptId): ?string
    {
        $base = rtrim((string) config('app.url'), '/');
        $host = (string) parse_url($base, PHP_URL_HOST);
        $local = $host === '' || $host === 'localhost' || str_ends_with($host, '.test') || str_ends_with($host, '.local')
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false && filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($local || ! str_starts_with($base, 'https://')) {
            return null; // the reconciler polls instead (PLAN.md D11)
        }

        return $base.'/api/webhooks/stt/'.$key->value.'?rid='.rawurlencode($transcriptId);
    }
}
