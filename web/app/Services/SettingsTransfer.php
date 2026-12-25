<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Usage\StreamingStarts;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Support\Brand;
use InvalidArgumentException;

/**
 * Settings as a portable JSON file (plan B19). Only the non-secret console settings travel; provider keys and webhook
 * secrets live in the credential vault and are never read here. Reading a file keeps known keys only; the Settings
 * page then validates the values like a form submit.
 */
final class SettingsTransfer
{
    public const FORMAT = 'echoledger-console-settings';

    public const VERSION = 1;

    public const MAX_BYTES = 262144;

    /** The settings keys that are exported and imported: everything the Settings page edits. */
    public const PORTABLE = [
        'retention_days',
        'trash.keep_hours',
        'provider.live_captions',
        'provider.dictation',
        'provider.final_transcript',
        'provider.voice_note',
        'routing.final',
        'routing.urdu_wait_hours',
        'routing.in_person_speakers',
        'routing.open_premium_for',
        'captions.channels',
        'default_language',
        'languages.auto_more',
        'languages.auto_fallback',
        'accuracy.double_check',
        'accuracy.double_check_clients',
        'accuracy.double_check_short',
        'arabic.dialect',
        'client_ai.monthly_usd',
        'claude.model',
        'views.short_model',
        'screens.describe',
        'screens.describe_monthly',
        'views.default_ur',
        'views.default_en',
        'views.default_ar',
        'views.monthly_usd',
        'views.max_chars',
        'views.edit_wait_seconds',
        'unsure.style',
        'unsure.threshold',
        'unsure.note',
        'display.timezone',
        'signup.mode',
        'signup.allowed_domains',
        'signup.per_ip_day',
        'abuse.hours_per_day',
        'console.members',
        'mail.host',
        'mail.port',
        'mail.encryption',
        'mail.username',
        'mail.from_address',
        'support.email',
        'mail.from_name',
        'vocabulary.keyterms',
        'vocabulary.replacements',
        'markers.tags',
        'assemblyai.region',
        'assemblyai.streaming_model',
        'assemblyai.streaming_mode',
        'assemblyai.fastest_min_silence_ms',
        'assemblyai.fast_english',
        'assemblyai.async_models',
        'assemblyai.streaming_starts_per_minute',
        'groq.plan',
        'gemini.model',
        'elevenlabs.base_url',
        'elevenlabs.model_id',
        'azure.region',
        'azure.endpoint',
        'azure.model',
        'whisper.base_url',
        'whisper.chunk_seconds',
        'whisper.vad',
        'app.pins',
        'budget.monthly_minutes',
        'budget.monthly_usd',
        'budget.warn_percent',
        'budget.ai_stop_percent',
        'streaming.open_grants',
        'streaming.charge_unreported',
        'streaming.short_grants',
        'streaming.require_reports_all',
        'streaming.grants_per_hour_free',
        'streaming.grants_per_hour_paid',
        'budget.prices',
        'live_translate.game_target',
        'live_translate.game_spoken',
        'live_translate.game_speed',
        'live_translate.monthly_usd',
        'live_translate.watch_target',
        'live_translate.watch_speed',
        'assist.connection',
        'relay.url',
        'assist.hedge_after_ms',
    ];

    public function __construct(private readonly SettingsRepository $settings) {}

    /** @return array{format: string, version: int, settings: array<string, mixed>} */
    public function export(): array
    {
        $all = $this->settings->all();
        $portable = [];
        foreach (self::PORTABLE as $key) {
            $portable[$key] = $all[$key] ?? null;
        }

        return ['format' => self::FORMAT, 'version' => self::VERSION, 'settings' => $portable];
    }

    /**
     * The portable settings found in [$json].
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException with a message that is safe to show
     */
    public function read(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException('That file is too large to be a settings file.');
        }
        $doc = json_decode($json, true);
        if (! is_array($doc) || ($doc['format'] ?? null) !== self::FORMAT) {
            throw new InvalidArgumentException('That is not an '.Brand::name().' console settings file.');
        }
        $settings = $doc['settings'] ?? null;
        if (! is_array($settings)) {
            throw new InvalidArgumentException('The file has no settings.');
        }

        $settings = array_intersect_key($settings, array_flip(self::PORTABLE));
        // The caption speed must be one of the known presets; anything else is dropped (the stored value stays).
        if (array_key_exists('assemblyai.streaming_mode', $settings)
            && (! is_string($settings['assemblyai.streaming_mode']) || ! array_key_exists($settings['assemblyai.streaming_mode'], AssemblyAiDriver::STREAMING_MODES))) {
            unset($settings['assemblyai.streaming_mode']);
        }
        // The languages opened for ElevenLabs are a list, or dropped (a text or a number would read as none: off).
        if (array_key_exists('routing.open_premium_for', $settings) && ! is_array($settings['routing.open_premium_for'])) {
            unset($settings['routing.open_premium_for']);
        }
        // New live sessions per minute is a whole number from 1 to the ceiling, or dropped.
        $starts = $settings[StreamingStarts::SETTING] ?? null;
        if (array_key_exists(StreamingStarts::SETTING, $settings) && (! is_int($starts) || $starts < StreamingStarts::ACCOUNT_MIN || $starts > StreamingStarts::ACCOUNT_MAX)) {
            unset($settings[StreamingStarts::SETTING]);
        }
        // Fast English captions is a real yes or no: a string ("false") or a number is dropped.
        if (array_key_exists('assemblyai.fast_english', $settings) && ! is_bool($settings['assemblyai.fast_english'])) {
            unset($settings['assemblyai.fast_english']);
        }
        // Fastest's silence is whole milliseconds between the floor and the ceiling, or dropped.
        $silence = $settings['assemblyai.fastest_min_silence_ms'] ?? null;
        if (array_key_exists('assemblyai.fastest_min_silence_ms', $settings)
            && (! is_int($silence) || $silence < AssemblyAiDriver::FASTEST_MIN_SILENCE_FLOOR || $silence > AssemblyAiDriver::FASTEST_MIN_SILENCE_CEILING)) {
            unset($settings['assemblyai.fastest_min_silence_ms']);
        }

        return $settings;
    }
}
