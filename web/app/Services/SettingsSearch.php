<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The groups and sections of the console's Settings page (plan B19) and the search over them. Group names match the
 * desktop app and the phone; a section is found by its name, its keywords or its group.
 */
final class SettingsSearch
{
    /** @var array<string, string> group => label, in tab order */
    public const GROUPS = [
        'general' => 'General',
        'recording' => 'Recording',
        'captions' => 'Captions',
        'dictation' => 'Dictation',
        'privacy' => 'Privacy & security',
        'devices' => 'Devices',
        'storage' => 'Storage',
        'game' => 'Game translate',
        'watch' => 'Watch translate',
        'email' => 'Email',
        'about' => 'About',
    ];

    /** @var array<string, array{0: string, 1: string, 2: string}> section => [group, title, keywords] */
    public const SECTIONS = [
        'language' => ['general', 'Language & time', 'default language time zone timezone english urdu hindi automatic'],
        'vocabulary' => ['general', 'Vocabulary', 'keyterms names jargon corrections replace always write words riyals reals currency test account everyone'],
        'assist_connection' => ['general', 'Call Assistant connection', 'live assist relay vps shared hosting automatic connection transport health check address server backup model hedge first word'],
        'engine' => ['recording', 'Transcription engine', 'final transcript voice notes provider assemblyai elevenlabs azure whisper soniox accuracy'],
        'routing' => ['recording', 'Engine per language', 'language urdu arabic english auto other engine routing order fallback backup wait hours busy retry groq whisper soniox elevenlabs assemblyai gemini script show as views roman claude budget longest transcript characters edit'],
        'bookmarks' => ['recording', 'Bookmarks', 'tags markers one tap during a call'],
        'screens' => ['recording', 'Screen moments', 'screens screenshots shared screen pictures meeting describe text description claude haiku search'],
        'assemblyai' => ['recording', 'AssemblyAI', 'data region europe eu united states us streaming model caption speed latency fastest quiet silence milliseconds final transcript models'],
        'groq' => ['recording', 'Groq (Whisper large-v3)', 'plan free developer rate requests audio seconds hour day pacing whisper'],
        'gemini' => ['recording', 'Google Gemini', 'gemini google model pro preview verbatim challenger may hear customers switch off'],
        'elevenlabs' => ['recording', 'ElevenLabs', 'scribe base url batch model may hear customers switch off'],
        'azure' => ['recording', 'Azure Speech', 'region endpoint mai transcribe model'],
        'whisper' => ['recording', 'whisper.cpp (self-hosted)', 'server url slice length vad'],
        'captions' => ['captions', 'Live captions', 'engine provider channels client only cost streaming urdu arabic soniox assemblyai first test account everyone'],
        'dictation' => ['dictation', 'Dictation', 'engine provider voice typing keyboard'],
        'access' => ['privacy', 'Sign-in and access', 'two-factor 2fa passkeys browsers sessions audit log password'],
        'signup' => ['privacy', 'Members and sign-up', 'who can sign up register registration accounts new people invite invitation anyone nobody google members console viewers'],
        'pins' => ['privacy', 'Certificate pins', 'pinning spki sha256 tls certificate security'],
        'devices' => ['devices', 'Signed-in devices', 'pair sign in revoke phone computer devices page'],
        'retention' => ['storage', 'Storage and retention', 'delete days undo bin trash restore deleted recordings transcripts erase keep hours'],
        'limit' => ['storage', 'Monthly limit', 'budget minutes dollars usd warn percent prices cost usage ai stops pause live sessions open unreported full length turn off now switch emergency transcription dictation translate views titles project'],
        'plan' => ['storage', 'Plan limits', 'plan workspace minutes gigabytes pairings quota raise'],
        'game' => ['game', 'Game translate', 'live translate pubg codm voice chat arabic english speed budget soniox cost dollars'],
        'watch' => ['watch', 'Watch translate', 'live translate subtitles films videos youtube urdu speed soniox'],
        'email' => ['email', 'Email', 'smtp mail server host port encryption tls ssl starttls user username password sender from address name test email send dns spf dkim dmarc support contact help'],
        'about' => ['about', 'About', 'version export import backup settings file json'],
    ];

    /** Whether [$section] belongs in the result of [$query]; every section when the query is blank. */
    public static function matches(?string $query, string $section): bool
    {
        $words = self::words($query);
        if ($words === []) {
            return true;
        }
        [$group, $title, $keywords] = self::SECTIONS[$section];
        $haystack = mb_strtolower("{$title} {$keywords} ".self::GROUPS[$group]);
        foreach ($words as $word) {
            if (! str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The sections that match [$query]; none for a blank query.
     *
     * @return list<string>
     */
    public static function results(?string $query): array
    {
        if (self::words($query) === []) {
            return [];
        }

        return array_values(array_filter(array_keys(self::SECTIONS), fn (string $id): bool => self::matches($query, $id)));
    }

    /** How many sections of [$group] match [$query]; 0 for a blank query (no badge). */
    public static function count(?string $query, string $group): int
    {
        return count(array_filter(self::results($query), fn (string $id): bool => self::SECTIONS[$id][0] === $group));
    }

    /** The group to jump to for [$query]: the first one with a match. */
    public static function firstGroup(?string $query): ?string
    {
        foreach (array_keys(self::GROUPS) as $group) {
            if (self::count($query, $group) > 0) {
                return $group;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function words(?string $query): array
    {
        return array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim((string) $query))) ?: [], fn (string $word): bool => $word !== ''));
    }
}
