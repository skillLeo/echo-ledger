<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\Brand;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * The console's notifications in the browser (Settings › Notifications, as the apps' NotificationsV2): while a console
 * tab is open, a new item of the bell also shows as the browser's own notification, by its kind, with or without a
 * sound, and not in quiet hours. Kept per person in `console_preferences.browser_notifications`, the same in every
 * browser; each browser still asks its own permission. Off until the person turns it on. Nothing is sent while every
 * console tab is closed: that would need a push service.
 */
final class BrowserNotifications
{
    /** The kinds the server's items come in, in the apps' order (without what only an app sees: recording, call capture, Live Translate, updates). */
    public const KINDS = [
        'transcription' => ['Transcription', 'A transcript is ready, or could not be made.'],
        'enhancement' => ['Enhancement', 'Transcript views, briefs, call notes and answers that are ready.'],
        'uploads' => ['Uploads', 'An upload that needs you.'],
        'sharing' => ['Sharing', 'Something shared with you.'],
        'account' => ['Account & security', 'A new device signed in to your account.'],
        'usage' => ['Usage & limits', 'The monthly transcription limit.'],
        'plan_payments' => ['Plan & payments', 'Your upgrade requests, receipts and when your plan ends.'],
        'other' => ['Other', 'Anything else.'],
    ];

    /** The apps' defaults, but off: a browser shows nothing until the person allows it there. */
    public const DEFAULTS = ['on' => false, 'sounds' => true, 'quiet' => false, 'from' => '22:00', 'to' => '07:00'];

    /** The items the page's check (the notices.browser route) gets: unread, made in the last minutes (a background tab checks less often), at most a few. */
    public const WINDOW_MINUTES = 10;

    public const LIMIT = 5;

    /** @return array{on: bool, sounds: bool, quiet: bool, from: string, to: string, kinds: array<string, bool>} */
    public static function settings(?User $user): array
    {
        $kept = is_array($user?->console_preferences['browser_notifications'] ?? null) ? $user->console_preferences['browser_notifications'] : [];
        $kinds = is_array($kept['kinds'] ?? null) ? $kept['kinds'] : [];
        $settings = ['kinds' => []];
        foreach (['on', 'sounds', 'quiet'] as $key) {
            $settings[$key] = is_bool($kept[$key] ?? null) ? $kept[$key] : self::DEFAULTS[$key];
        }
        foreach (['from', 'to'] as $key) {
            $settings[$key] = self::time($kept[$key] ?? null) ?? self::DEFAULTS[$key];
        }
        foreach (array_keys(self::KINDS) as $kind) {
            $settings['kinds'][$kind] = ($kinds[$kind] ?? true) !== false;
        }

        return $settings;
    }

    /** One setting: on, sounds or quiet (true or false), from or to ("HH:MM"). False when the key or value isn't one. */
    public static function set(User $user, string $key, bool|string $value): bool
    {
        if (in_array($key, ['on', 'sounds', 'quiet'], true) && is_bool($value)) {
            self::store($user, fn (array $kept): array => [...$kept, $key => $value]);

            return true;
        }
        if (in_array($key, ['from', 'to'], true) && is_string($value) && ($time = self::time($value)) !== null) {
            self::store($user, fn (array $kept): array => [...$kept, $key => $time]);

            return true;
        }

        return false;
    }

    /** One kind on or off; false for a kind there isn't. */
    public static function setKind(User $user, string $kind, bool $on): bool
    {
        if (! isset(self::KINDS[$kind])) {
            return false;
        }
        self::store($user, function (array $kept) use ($kind, $on): array {
            $kinds = is_array($kept['kinds'] ?? null) ? $kept['kinds'] : [];
            $kinds[$kind] = $on;

            return [...$kept, 'kinds' => $kinds];
        });

        return true;
    }

    /** Settings › Notifications › Reset to defaults: every browser setting back to the defaults (off). */
    public static function reset(User $user): void
    {
        self::store($user, fn (array $kept): ?array => null);
    }

    /** The kind an item of the bell sounds as (the apps' Category::of_activity); one this version doesn't know is Other. */
    public static function kindOf(?string $activityKind): string
    {
        $kind = (string) $activityKind;

        return match (true) {
            in_array($kind, ['transcript_ready', 'transcript_failed'], true) => 'transcription',
            in_array($kind, ['views_ready', 'views_failed', 'enhancement_ready', 'notes_ready'], true) => 'enhancement',
            $kind === 'upload_failed' => 'uploads',
            in_array($kind, ['device_paired', 'sign_in', 'security'], true) => 'account',
            in_array($kind, ['budget_warn', 'budget_reached', 'storage_warn', 'storage_alert'], true) => 'usage',
            in_array($kind, ['shared_with_you', 'share_viewed'], true) => 'sharing',
            str_starts_with($kind, 'upgrade_') || $kind === 'plan_ending' || $kind === 'plan_ended' => 'plan_payments',
            default => 'other',
        };
    }

    /**
     * What the page's check (the notices.browser route) gets while browser notifications are on (null when off): the server's time, the
     * sound and quiet-hours settings (the page knows its own clock), and the newest unread items of the kinds that are
     * on, each with its words in the reader's language and where it opens. The page shows each one once.
     *
     * @return array{now: string, sounds: bool, quiet: array{from: string, to: string}|null, items: list<array{tag: string, at: string, kind: string, title: string, body: string, url: string}>}|null
     */
    public static function fresh(?User $user): ?array
    {
        $settings = self::settings($user);
        if ($user === null || ! $settings['on']) {
            return null;
        }
        $items = [];
        $rows = $user->unreadNotifications()->where('created_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))->latest()->limit(self::LIMIT)->get();
        foreach ($rows as $notification) {
            /** @var DatabaseNotification $notification */
            $kind = self::kindOf(ActivityFeed::kindOf($notification));
            if (! $settings['kinds'][$kind]) {
                continue;
            }
            $words = ActivityFeed::localized($notification);
            $at = $notification->created_at?->toIso8601ZuluString() ?? now()->toIso8601ZuluString();
            $items[] = [
                // One per item and time: an item made again (the same recording failing again) shows again.
                'tag' => 'el-'.$notification->getKey().'-'.$at,
                'at' => $at,
                'kind' => $kind,
                'title' => mb_substr(trim($words['title']) !== '' ? $words['title'] : Brand::name(), 0, 200),
                'body' => mb_substr($words['body'], 0, 400),
                'url' => route('notices.open', ['notification' => $notification->getKey()], absolute: false),
            ];
        }

        return [
            'now' => now()->toIso8601ZuluString(),
            'sounds' => $settings['sounds'],
            'quiet' => $settings['quiet'] ? ['from' => $settings['from'], 'to' => $settings['to']] : null,
            'items' => $items,
        ];
    }

    /** "HH:MM" (00:00 to 23:59), or null. */
    private static function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
    }

    /**
     * Writes only `browser_notifications` into `console_preferences`, read again under a lock of the person's row, so
     * a theme or a sort saved by another request at the same moment is never written over.
     *
     * @param  callable(array<string, mixed>): ?array<string, mixed>  $change
     */
    private static function store(User $user, callable $change): void
    {
        $saved = DB::transaction(function () use ($user, $change): ?array {
            $row = User::query()->whereKey($user->id)->lockForUpdate()->first(['id', 'console_preferences']);
            $preferences = is_array($row?->console_preferences) ? $row->console_preferences : [];
            $kept = is_array($preferences['browser_notifications'] ?? null) ? $preferences['browser_notifications'] : [];
            $next = $change($kept);
            if ($next === null) {
                unset($preferences['browser_notifications']);
            } else {
                $preferences['browser_notifications'] = $next;
            }
            $preferences = $preferences === [] ? null : $preferences;
            User::query()->whereKey($user->id)->update(['console_preferences' => $preferences === null ? null : json_encode($preferences)]);

            return $preferences;
        });
        $user->console_preferences = $saved;
        $user->syncOriginalAttribute('console_preferences');
    }
}
