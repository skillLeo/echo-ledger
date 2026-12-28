<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Enums\SttProviderKey;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Stt\LanguageRouter;
use App\Support\Brand;

/**
 * The features registry (since v1.6, P1, docs/API.md "Entitlements"): every feature a plan can grant, with its name and
 * description as the apps show them, and whether it is free or costs money to run. Free features are in every plan;
 * paid ones only in the plans that grant them. Also the limits a plan sets and the engines it may use.
 *
 * Names and descriptions say what a feature does in plain words, never which provider, model or vendor does it (since
 * v1.8.1, D-129): the apps show them on the plan badge, its screen-reader name and the upgrade sheet. The keys never
 * change: the apps key on them.
 */
final class Features
{
    public const FREE = 'free';

    public const PAID = 'paid';

    /** @var array<string, array{name: string, description: string, cost: string}> */
    public const ALL = [
        'record' => ['name' => 'Record and upload', 'description' => 'Record calls, meetings and voice notes on your phone and computer, and upload files.', 'cost' => self::FREE],
        'organise' => ['name' => 'Organise', 'description' => 'Projects, labels, pins and filing rules for your recordings.', 'cost' => self::FREE],
        'search' => ['name' => 'Search', 'description' => 'Find any word in your recordings and transcripts.', 'cost' => self::FREE],
        'share_links' => ['name' => 'Share links', 'description' => 'Links to a recording or a project that you can take back at any time.', 'cost' => self::FREE],
        'export' => ['name' => 'Export', 'description' => 'Transcripts as text and subtitles.', 'cost' => self::FREE],
        'ready_check' => ['name' => 'Ready check', 'description' => 'Checks that your phone or computer will record your calls.', 'cost' => self::FREE],
        'platform_transcription' => ['name' => 'Transcription on '.Brand::TOKEN, 'description' => 'Your recordings are transcribed for you, with no key of your own.', 'cost' => self::PAID],
        'views' => ['name' => 'Roman Urdu, English and Urdu', 'description' => 'Read any call in Roman Urdu, English or Urdu, side by side with what was said.', 'cost' => self::PAID],
        'double_check' => ['name' => 'Double-check', 'description' => 'A second engine listens again to the words the first one was unsure of, and to every short note.', 'cost' => self::PAID],
        'screen_moments' => ['name' => 'Screen moments', 'description' => 'What was on the screen during a meeting, next to the words that were said.', 'cost' => self::PAID],
        'connector' => ['name' => 'Ask an AI assistant', 'description' => 'Ask your AI assistant about your recordings.', 'cost' => self::PAID],
        'team' => ['name' => 'Team workspace', 'description' => 'Invite people to a shared workspace, with roles and seats.', 'cost' => self::PAID],
        'premium_engines' => ['name' => 'Premium engines', 'description' => 'Extra transcription engines for the hardest calls and languages.', 'cost' => self::PAID],
        'live_translate' => ['name' => 'Live Translate', 'description' => 'Live subtitles in your language for games and videos.', 'cost' => self::PAID],
        'ai_notes' => ['name' => 'AI notes', 'description' => 'Project notes, memory and Ask about a project.', 'cost' => self::PAID],
        // Madad (madad/main): shown only while its flag is on (FLAGGED).
        'call_translate' => ['name' => 'Translated captions', 'description' => 'Read the other person in your language while they speak.', 'cost' => self::PAID],
    ];

    /**
     * Madad: features people see only while their interface flag is on: in the apps' entitlements for the people it is
     * on for, everywhere else (plan cards, the console, the website, whose visitors are not signed in) once it is on for
     * everyone. Until then a plan may grant one (Admin › Plans lists every feature) and the server gates it as any other:
     * a request for it answers `feature_not_in_plan` where the plan leaves it out.
     *
     * @var array<string, string> feature => interface flag
     */
    public const FLAGGED = ['call_translate' => 'gt_captions'];

    /**
     * Since V23-15 (plan CA-A10): the Call Assistant's own features a plan can leave out, kept in the plan's `features`
     * with the others and switched in Admin › Plans' Call Assistant section. Apart from ALL: they reach the apps in the
     * relay token and `call_assistant.features` (AssistPlans), not in the features list, the plan cards or the upgrade
     * lines. A plan that never set one has the server's default for it (config/assist.php `plans.*.features`).
     *
     * @var array<string, array{name: string, description: string, cost: string}>
     */
    public const CALL_ASSISTANT = [
        'screen_help' => ['name' => 'Screen help', 'description' => 'The Assistant looks at one window the person chooses, when they ask. Free tries it with its few looks a month.', 'cost' => self::PAID],
        'project_folder' => ['name' => 'Project folder', 'description' => 'The Assistant reads a folder of the person\'s project files (Business and Personal by default).', 'cost' => self::PAID],
    ];

    /** The limits a plan sets, with the plan column each one is kept in. */
    public const LIMITS = [
        'monthly_minutes' => 'monthly_minutes',
        'devices' => 'max_devices',
        'storage_bytes' => 'storage_bytes',
        'retention_days' => 'retention_days',
        'seats' => 'seats',
        'max_file_minutes' => 'max_file_minutes',
        'uploads_per_day' => 'uploads_per_day',
        'ai_usd_month' => 'ai_credits_usd',
    ];

    /** What the limits are called in messages and on the Plans page. */
    public const LIMIT_LABELS = [
        'monthly_minutes' => 'Transcription minutes a month',
        'devices' => 'Devices',
        'storage_bytes' => 'Storage',
        'retention_days' => 'Keeps recordings (days)',
        'seats' => 'People',
        'max_file_minutes' => 'Longest recording (minutes)',
        'uploads_per_day' => 'Recordings a day',
        'ai_usd_month' => 'AI work a month (US$)',
    ];

    /**
     * Engines a plan may use: the person's own Groq key, the desktop's on-device transcription, and the server's own
     * engines (the premium ones are ElevenLabs and Gemini).
     */
    public const ENGINES = ['own_groq', 'on_device', 'assemblyai', 'groq', 'soniox', 'azure_mai', 'elevenlabs', 'gemini'];

    public const PREMIUM_ENGINES = ['elevenlabs', 'gemini'];

    /** Engines that run on the person's own key or device and cost the server nothing. */
    public const OWN_ENGINES = ['own_groq', 'on_device'];

    /**
     * The registry as people read it: ALL with the product's name in the names and descriptions that have it, less those
     * hidden() now (a flag that is off, premium engines while none is on): for [$person] when given, else for everyone.
     *
     * @return array<string, array{name: string, description: string, cost: string}>
     */
    public static function all(?User $person = null, ?int $workspaceId = null): array
    {
        $shown = array_diff_key(self::ALL, array_flip(self::hidden($person, $workspaceId)));

        return array_map(fn (array $f): array => ['name' => Brand::fill($f['name']), 'description' => Brand::fill($f['description'])] + $f, $shown);
    }

    /** @return list<string> the keys of all() */
    public static function keys(?User $person = null, ?int $workspaceId = null): array
    {
        return array_values(array_diff(array_keys(self::ALL), self::hidden($person, $workspaceId)));
    }

    /** @return list<string> the paid ones of keys() */
    public static function paid(?User $person = null, ?int $workspaceId = null): array
    {
        return array_values(array_filter(self::keys($person, $workspaceId), fn (string $f): bool => self::ALL[$f]['cost'] === self::PAID));
    }

    /**
     * The flagged features (FLAGGED) people do not see yet: those whose flag is off for [$person] when given, else those
     * whose flag is not on for everyone.
     *
     * @return list<string>
     */
    public static function hidden(?User $person = null, ?int $workspaceId = null): array
    {
        $flags = app(InterfaceFlags::class);
        $hidden = array_keys(array_filter(self::FLAGGED, fn (string $flag): bool => $person !== null
            ? ! $flags->active($flag, $person, $workspaceId)
            : ! $flags->forEveryone($flag)));

        return app(LanguageRouter::class)->premiumOn() === [] ? [...$hidden, 'premium_engines'] : $hidden;
    }

    /**
     * [$engines] as the apps may show them: without a premium engine that is off here.
     *
     * @param  list<string>  $engines
     * @return list<string>
     */
    public static function enginesOn(array $engines): array
    {
        $on = array_map(fn (SttProviderKey $e): string => $e->value, app(LanguageRouter::class)->premiumOn());

        return array_values(array_diff($engines, array_diff(self::PREMIUM_ENGINES, $on)));
    }

    /**
     * A plan's own sentence (Admin › Plans) as people may read it: it speaks of premium engines only while one is on, and
     * names only those that are on. While none is, the words go with their bracket ("…, premium engines (…), Live Translate"
     * loses that part); a sentence that still speaks of them, or of an engine that is off, stays away: null.
     */
    public static function sentence(?string $text): ?string
    {
        if (blank($text)) {
            return null;
        }
        $on = app(LanguageRouter::class)->premiumOn();
        // Their companies' names, as staff write them: an engine's own key, in any capitals.
        $off = array_values(array_diff(self::PREMIUM_ENGINES, array_map(fn (SttProviderKey $e): string => $e->value, $on)));
        $words = 'premium engines?(?:\s*\([^)]*\))?';
        if ($on === []) {
            $text = (string) preg_replace([
                "/,\s*{$words}(?=\s*,|\s+and\b)/iu",          // "roles, premium engines, notes" and "roles, premium engines and notes"
                "/(?:,\s*and|\s+and|,)\s+{$words}(?=\s*(?:[.;]|$))/iu", // "… and premium engines."
                "/(?<=^|\.\s){$words}(?:\s*,\s*|\s+and\s+)/iu",   // "Premium engines, a team …"
            ], '', (string) $text);
            $text = mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
        } else {
            $text = (string) preg_replace_callback('/(premium engines?)\s*\(([^)]*)\)/iu', function (array $m) use ($off): string {
                $names = array_filter(array_map('trim', preg_split('/,|&|\band\b/iu', $m[2]) ?: []),
                    fn (string $name): bool => $name !== '' && array_filter($off, fn (string $gone): bool => mb_stripos($name, $gone) !== false) === []);

                return $names === [] ? $m[1] : $m[1].' ('.implode(', ', $names).')';
            }, (string) $text);
        }
        $never = [...$off, ...($on === [] ? ['premium engine', 'پریمیم انجن'] : [])];

        return array_filter($never, fn (string $word): bool => mb_stripos($text, $word) !== false) === [] ? $text : null;
    }

    public static function isFree(string $feature): bool
    {
        return (self::ALL[$feature]['cost'] ?? self::PAID) === self::FREE;
    }

    /** A feature's description as people read it (the product's name in it), flagged or not, or '' for an unknown one. */
    public static function description(string $feature): string
    {
        return isset(self::ALL[$feature]) ? Brand::fill(self::ALL[$feature]['description']) : '';
    }

    /** The feature's name as people read it (the product's name in it, as all() has it), or its key for an unknown one. */
    public static function name(string $feature): string
    {
        return isset(self::ALL[$feature]) ? Brand::fill(self::ALL[$feature]['name']) : $feature;
    }
}
