<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Services\SettingsRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The storage levels and how often each is told (STO-B, docs/PLAN_STORAGE.md §3), as the super admin sets them on
 * Admin › Storage alerts. Kept in the settings table; anything missing or out of range reads as the default.
 *
 * - Levels: Notice 80 %, Warning 90 %, Urgent 95 %; Full is the limit itself (100 %), where uploads stop.
 * - Counts per level and channel (push = an Activity item, which the apps turn into a notification; email): a number of
 *   times, either once while the level lasts or a day. A day's sends are spread over the hours outside the quiet hours
 *   (three a day: morning, afternoon, evening).
 * - Quiet hours, in one time zone (Pakistan by default): nothing is sent in them.
 * - Templates: each level's email subject and opening words, in English and Urdu; empty is the built-in words.
 */
final class StorageAlertSettings
{
    public const LEVELS = ['notice', 'warning', 'urgent', 'full'];

    public const CHANNELS = ['push', 'email'];

    public const LANGUAGES = ['en', 'ur'];

    public const PERCENTS = ['notice' => 80, 'warning' => 90, 'urgent' => 95, 'full' => 100];

    public const PER_ONCE = 'once';

    public const PER_DAY = 'day';

    /** The table of §3: Notice once/once, Warning daily/once, Urgent twice a day/daily, Full three times a day/daily. */
    public const COUNTS = [
        'notice' => ['push' => ['times' => 1, 'per' => self::PER_ONCE], 'email' => ['times' => 1, 'per' => self::PER_ONCE]],
        'warning' => ['push' => ['times' => 1, 'per' => self::PER_DAY], 'email' => ['times' => 1, 'per' => self::PER_ONCE]],
        'urgent' => ['push' => ['times' => 2, 'per' => self::PER_DAY], 'email' => ['times' => 1, 'per' => self::PER_DAY]],
        'full' => ['push' => ['times' => 3, 'per' => self::PER_DAY], 'email' => ['times' => 1, 'per' => self::PER_DAY]],
    ];

    public const QUIET = ['on' => true, 'start' => '22:00', 'end' => '08:00', 'timezone' => 'Asia/Karachi'];

    /** Admin alert when the server's own disk is this full (§6 Reports). */
    public const DISK_PERCENT = 80;

    /** The most times a level may be told a day: one an hour of the day. */
    public const MAX_TIMES = 24;

    public const KEY_PERCENTS = 'storage_alerts.percents';

    public const KEY_COUNTS = 'storage_alerts.counts';

    public const KEY_QUIET = 'storage_alerts.quiet';

    public const KEY_TEMPLATES = 'storage_alerts.templates';

    public const KEY_DISK_PERCENT = 'storage_alerts.disk_percent';

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * Each level's percent, rising (a level set at or above the next one is moved under it); Full is always 100.
     *
     * @return array<string, int>
     */
    public function percents(): array
    {
        $stored = (array) ($this->settings->get(self::KEY_PERCENTS) ?? []);
        $out = [];
        $ceiling = 100;
        foreach (['urgent', 'warning', 'notice'] as $level) {
            $value = is_numeric($stored[$level] ?? null) ? (int) $stored[$level] : self::PERCENTS[$level];
            $value = max(1, min($ceiling - 1, $value));
            $out[$level] = $value;
            $ceiling = $value;
        }

        return ['notice' => $out['notice'], 'warning' => $out['warning'], 'urgent' => $out['urgent'], 'full' => 100];
    }

    /**
     * How often [$level] is told on [$channel].
     *
     * @return array{times: int, per: string}
     */
    public function count(string $level, string $channel): array
    {
        $stored = (array) ($this->settings->get(self::KEY_COUNTS) ?? []);
        $value = $stored[$level][$channel] ?? null;
        $default = self::COUNTS[$level][$channel] ?? ['times' => 0, 'per' => self::PER_ONCE];
        if (! is_array($value)) {
            return $default;
        }
        $times = is_numeric($value['times'] ?? null) ? max(0, min(self::MAX_TIMES, (int) $value['times'])) : $default['times'];
        $per = in_array($value['per'] ?? null, [self::PER_ONCE, self::PER_DAY], true) ? (string) $value['per'] : $default['per'];

        return ['times' => $times, 'per' => $per];
    }

    /** @return array<string, array<string, array{times: int, per: string}>> every level's counts */
    public function counts(): array
    {
        $out = [];
        foreach (self::LEVELS as $level) {
            foreach (self::CHANNELS as $channel) {
                $out[$level][$channel] = $this->count($level, $channel);
            }
        }

        return $out;
    }

    /** @return array{on: bool, start: string, end: string, timezone: string} */
    public function quiet(): array
    {
        $stored = (array) ($this->settings->get(self::KEY_QUIET) ?? []);
        $time = fn (mixed $v, string $d): string => is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1 ? $v : $d;
        $zone = $stored['timezone'] ?? null;

        return [
            'on' => array_key_exists('on', $stored) ? (bool) $stored['on'] : self::QUIET['on'],
            'start' => $time($stored['start'] ?? null, self::QUIET['start']),
            'end' => $time($stored['end'] ?? null, self::QUIET['end']),
            'timezone' => is_string($zone) && in_array($zone, timezone_identifiers_list(), true) ? $zone : self::QUIET['timezone'],
        ];
    }

    public function diskPercent(): int
    {
        $value = $this->settings->get(self::KEY_DISK_PERCENT);

        return is_numeric($value) ? max(1, min(100, (int) $value)) : self::DISK_PERCENT;
    }

    /** Minutes since midnight of "HH:MM". */
    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    /** Whether [$at] falls in the quiet hours (a window over midnight included). */
    public function isQuiet(CarbonInterface $at): bool
    {
        $quiet = $this->quiet();
        if (! $quiet['on'] || $quiet['start'] === $quiet['end']) {
            return false;
        }
        $local = Carbon::instance($at)->setTimezone($quiet['timezone']);
        $now = $local->hour * 60 + $local->minute;
        $start = self::minutes($quiet['start']);
        $end = self::minutes($quiet['end']);

        return $start < $end ? $now >= $start && $now < $end : $now >= $start || $now < $end;
    }

    /**
     * The local day of [$at] and which of [$times] equal parts of the day's waking hours (outside the quiet hours) it is
     * in: with three a day, 0 morning, 1 afternoon, 2 evening.
     *
     * @return array{day: string, slot: int}
     */
    public function slot(CarbonInterface $at, int $times): array
    {
        $quiet = $this->quiet();
        $local = Carbon::instance($at)->setTimezone($quiet['timezone']);
        $now = $local->hour * 60 + $local->minute;
        $active = $quiet['on'] && $quiet['start'] !== $quiet['end'];
        $start = $active ? self::minutes($quiet['end']) : 0;
        $length = $active ? (self::minutes($quiet['start']) - $start + 1440) % 1440 : 1440;
        // The waking day starts at the end of the quiet hours: an hour after midnight still belongs to the day before.
        $since = ($now - $start + 1440) % 1440;
        $day = $now < $start ? $local->copy()->subDay() : $local;
        $slot = $length > 0 ? intdiv(min($since, $length - 1) * max(1, $times), $length) : 0;

        return ['day' => $day->toDateString(), 'slot' => max(0, min(max(1, $times) - 1, $slot))];
    }

    /**
     * A level's email subject and opening words in [$language]: the admin's, else the built-in ones; `{used}`,
     * `{total}` and `{percent}` are filled in by the email.
     *
     * @return array{subject: string, intro: string}
     */
    public function template(string $level, string $language): array
    {
        $stored = (array) ($this->settings->get(self::KEY_TEMPLATES) ?? []);
        $own = $stored[$language][$level] ?? null;
        $default = self::defaultTemplate($level, $language);

        return [
            'subject' => is_array($own) && filled($own['subject'] ?? null) ? (string) $own['subject'] : $default['subject'],
            'intro' => is_array($own) && filled($own['intro'] ?? null) ? (string) $own['intro'] : $default['intro'],
        ];
    }

    /**
     * The built-in words, the English ones translated through lang/ur.json.
     *
     * @return array{subject: string, intro: string}
     */
    public static function defaultTemplate(string $level, string $language): array
    {
        [$subject, $intro] = self::TEMPLATE_WORDS[$level] ?? self::TEMPLATE_WORDS['notice'];

        return ['subject' => __($subject, [], $language), 'intro' => __($intro, [], $language)];
    }

    /** English words of each level's email; the placeholders stay as they are for the email to fill in. */
    public const TEMPLATE_WORDS = [
        'notice' => ['You\'ve used {percent}% of your storage', 'You have used {percent}% of your storage: {used} of {total}.'],
        'warning' => ['Your storage is {percent}% full', 'Your storage is {percent}% full: {used} of {total}. Free up some space so new calls keep being saved.'],
        'urgent' => ['Storage almost full', 'Storage almost full: {used} of {total}. New calls won\'t be saved when it\'s full.'],
        'full' => ['Storage full: new recordings can\'t be saved', 'Your storage is full: {used} of {total}. New recordings can\'t be saved to your account until you free up space or get more storage.'],
    ];
}
