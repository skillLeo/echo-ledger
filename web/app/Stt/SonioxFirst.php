<?php

declare(strict_types=1);

namespace App\Stt;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\EngineRoom;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\Data\StreamingGrant;
use App\Stt\Data\StreamingRequest;
use Illuminate\Support\Facades\Cache;

/**
 * Live captions of a person who chose Urdu, or Arabic, go to Soniox first and to AssemblyAI second, each language behind a
 * switch of its own (ChangeSwitch). Real readers, wrong words in 100: Urdu 12.2 at AssemblyAI and 8.7 at Soniox, Arabic
 * 9.0 and 3.3. Off, nothing here is asked and every start goes where it always went.
 *
 * Nobody may lose words by it. So only while open streams are counted (EngineRoom), and only for an app that keeps the
 * sound and goes on at the next engine by itself (`changes_engine`). AssemblyAI takes the start when Soniox has no room,
 * gives no key within KEY_SECONDS, has refused the app's stream, or when the same call asks again within WATCH_SECONDS:
 * then its stream there never started, or broke at once. From then on that call stays at AssemblyAI. The next one begins
 * at Soniox again.
 *
 * Not for Auto and not for the server's own default language: nobody chose those. Not for dictation and practice, which
 * were not measured. Not beside a running Call Assistant: only AssemblyAI is given the names of its preparation.
 */
final class SonioxFirst
{
    /** @var array<string, string> a chosen language => its switch */
    public const SWITCHES = ['ur' => ChangeSwitch::LIVE_URDU, 'ar' => ChangeSwitch::LIVE_ARABIC];

    /** The longest a start waits for Soniox's keys, both sides together, before AssemblyAI takes it. */
    public const KEY_SECONDS = 4;

    /**
     * A call that asks again so soon had no working stream: an app gives a stream 20 seconds to start and waits 5 or 15
     * before it asks again.
     */
    public const WATCH_SECONDS = 90;

    /** A grant's next one is asked for 20 seconds before its end (the apps' hand-over): that is no failure. */
    private const HANDOVER_SECONDS = 25;

    /** How long a call stays at AssemblyAI after Soniox failed it: as long as captions of one recording can start. */
    private const CALL_HOURS = 4;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly CredentialVault $vault,
        private readonly EngineRoom $room,
        private readonly SonioxFallback $fallbacks,
    ) {}

    /**
     * Whether Soniox is the first engine for the captions of [$recording], which would go to [$today]. [$chosen]: the
     * language somebody chose, null for Auto. [$allowed]: the engines of the person's plan (null: every one). [$soniox]: the
     * app speaks Soniox's stream; [$changes]: it goes on at another engine by itself. Such an app sends whoever takes the
     * start what was said since it asked, so nobody loses a word while the first one is full or down.
     *
     * @param  list<string>|null  $allowed
     */
    public function isFirst(Device $device, SttProviderKey $today, ?string $chosen, ?array $allowed, bool $soniox, bool $changes, ?string $recording): bool
    {
        $switch = self::SWITCHES[$chosen ?? ''] ?? null;

        return $switch !== null && $today === SttProviderKey::AssemblyAi && $soniox && $changes && $recording !== null && $this->room->on()
            && ($allowed === null || in_array(SttProviderKey::Soniox->value, $allowed, true))
            && ChangeSwitch::on($switch, (int) $device->workspace_id)
            && $this->fallbacks->available($chosen);
    }

    /** Whether Soniox, first for [$recording], is asked for it now: it gave keys lately and has not failed this call. */
    public function takes(string $recording, string $language): bool
    {
        return ! SonioxFallback::gaveNoKeyLately() && ! $this->isOver($recording, $language);
    }

    /** Soniox's grant for a start that takes() gave it, or null when it has none now: AssemblyAI takes the start. */
    public function grant(Device $device, StreamingRequest $request): ?StreamingGrant
    {
        $asked = new StreamingRequest($request->useCase, $request->channels, $request->sampleRate, $request->language, $request->keyterms, $request->assist,
            $request->maxSessionSeconds, $request->keyOnConnect, keyWithinSeconds: self::KEY_SECONDS, joinNumbers: $request->language === 'ar');
        $grant = $this->fallbacks->grant($device, $asked, SonioxFallback::KEY_RETRY_SECONDS, false, routed: true, first: true);

        return $grant instanceof StreamingGrant ? $grant : null;
    }

    /** [$recording] has Soniox's grant of [$seconds] (null: no limit) for its captions in [$language]: from now on it is watched. */
    public function given(string $recording, string $language, ?int $seconds): void
    {
        $watched = $seconds === null ? self::WATCH_SECONDS : max(1, min(self::WATCH_SECONDS, $seconds - self::HANDOVER_SECONDS));
        Cache::put(self::watchKey($recording), $language, $watched);
    }

    /** Whether Soniox has failed [$recording]: before, or just now, as it asks again in the same [$language] so soon. */
    public function isOver(string $recording, string $language): bool
    {
        if (Cache::get(self::watchKey($recording)) === $language) {
            Cache::put(self::overKey($recording), true, now()->addHours(self::CALL_HOURS));
        }

        return Cache::has(self::overKey($recording));
    }

    /**
     * What is missing here for a switch to do anything, in plain words for Admin; empty when nothing is.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return array_values(array_filter([
            $this->room->on() ? null : '“Move on before a speech engine is full” is off (Storage, under Monthly limit).',
            $this->vault->has('soniox', 'api_key') ? null : 'Soniox has no key (API Credentials).',
            SonioxFallback::streams('ur') && SonioxFallback::streams('ar') ? null : 'Soniox is switched off for live captions on this server.',
            $this->settings->providerFor(SttUseCase::LiveCaptions) === SttProviderKey::AssemblyAi ? null : 'The engine for live captions is not AssemblyAI.',
        ]));
    }

    private static function watchKey(string $recording): string
    {
        return "soniox-first:watched:{$recording}";
    }

    private static function overKey(string $recording): string
    {
        return "soniox-first:over:{$recording}";
    }
}
