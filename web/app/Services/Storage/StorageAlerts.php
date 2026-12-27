<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Filament\Auth\EditProfile;
use App\Mail\StorageAlertMail;
use App\Models\User;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use App\Support\Formats;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Warnings as storage fills up (STO-B, docs/PLAN_STORAGE.md §3). Each person's level (`users.alert_level`) follows
 * their storage at once on every upload and delete (settle(), from StorageMeter): a level that goes down takes its
 * Activity item away then. The hourly `storage:alerts` run tells each level by push (the Activity item the apps turn into
 * a notification) and by email, never more than the admin's counts (StorageAlertSettings), never in the quiet hours.
 *
 * What was sent is kept per level and channel in `users.alert_sent_at` for as long as the person stays at some level:
 * once-levels are told once, daily ones once per part of the day; it is forgotten when they drop below every level, so
 * filling up again is told again. A recording refused because storage is full is told at once, whatever the hour,
 * once per recording (refused()).
 */
final class StorageAlerts
{
    /** Levels in order: a higher index is a fuller account. */
    private const RANK = ['notice' => 1, 'warning' => 2, 'urgent' => 3, 'full' => 4];

    /** The problem of a disk that is filling up, and how far under its limit it is over. */
    public const DISK_PROBLEM = 'disk-filling';

    private const DISK_CLEAR_POINTS = 5;

    public function __construct(
        private readonly StorageAccount $account,
        private readonly StorageAlertSettings $settings,
        private readonly ActivityFeed $feed,
    ) {}

    /**
     * The person's level from their counter and total: kept in `alert_level`; one that went down (or away) takes the
     * Activity item with it, and below every level what was sent is forgotten. Returns the level.
     */
    public function settle(int $userId): ?string
    {
        $row = DB::table('users')->where('id', $userId)->first(['id', 'used_bytes', 'alert_level']);
        if ($row === null) {
            return null;
        }
        $level = $this->account->level((int) $row->used_bytes, $this->account->totalBytes($userId));
        $was = is_string($row->alert_level) ? $row->alert_level : null;
        if ($level === $was) {
            return $level;
        }
        if ($was !== null && (self::RANK[$level] ?? 0) < (self::RANK[$was] ?? 0)) {
            $this->feed->storageAlertResolved($userId);
        }
        DB::table('users')->where('id', $userId)->update($level === null ? ['alert_level' => null, 'alert_sent_at' => null] : ['alert_level' => $level]);

        return $level;
    }

    /**
     * The hourly run: every person with storage in use or a level. Returns what was sent.
     *
     * @return array{people: int, push: int, email: int}
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $sent = ['people' => 0, 'push' => 0, 'email' => 0];
        $quiet = $this->settings->isQuiet($now);
        User::query()->where(fn ($q) => $q->where('used_bytes', '>', 0)->orWhereNotNull('alert_level'))
            ->orderBy('id')->chunkById(200, function (Collection $users) use ($now, $quiet, &$sent): void {
                foreach ($users as $user) {
                    /** @var User $user */
                    $sent['people']++;
                    try {
                        $level = $this->settle($user->id);
                        if ($level === null || $quiet || $user->isSuspended() || $user->deletes_at !== null) {
                            continue;
                        }
                        $user->refresh();
                        foreach (StorageAlertSettings::CHANNELS as $channel) {
                            if ($this->due($user, $level, $channel, $now) && $this->send($user, $level, $channel)) {
                                $this->remember($user, $level, $channel, $now);
                                $sent[$channel]++;
                            }
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        $this->checkDisk();

        return $sent;
    }

    /** Whether [$level] may be told on [$channel] now, under its count. */
    public function due(User $user, string $level, string $channel, CarbonInterface $now): bool
    {
        $count = $this->settings->count($level, $channel);
        if ($count['times'] <= 0) {
            return false;
        }
        $entry = $this->entry($user, $level, $channel);
        if ($count['per'] === StorageAlertSettings::PER_ONCE) {
            return $entry['count'] < $count['times'];
        }
        $slot = $this->settings->slot($now, $count['times']);
        if ($entry['day'] !== $slot['day']) {
            return true;
        }

        return $entry['today'] < $count['times'] && $slot['slot'] > $entry['slot'];
    }

    /** @return array{count: int, day: string|null, today: int, slot: int, last_at: string|null} */
    private function entry(User $user, string $level, string $channel): array
    {
        $raw = is_array($user->alert_sent_at) ? ($user->alert_sent_at['levels'][$level][$channel] ?? null) : null;

        return [
            'count' => is_array($raw) ? (int) ($raw['count'] ?? 0) : 0,
            'day' => is_array($raw) && is_string($raw['day'] ?? null) ? $raw['day'] : null,
            'today' => is_array($raw) ? (int) ($raw['today'] ?? 0) : 0,
            'slot' => is_array($raw) ? (int) ($raw['slot'] ?? -1) : -1,
            'last_at' => is_array($raw) && is_string($raw['last_at'] ?? null) ? $raw['last_at'] : null,
        ];
    }

    private function remember(User $user, string $level, string $channel, CarbonInterface $now): void
    {
        $count = $this->settings->count($level, $channel);
        $slot = $this->settings->slot($now, max(1, $count['times']));
        $entry = $this->entry($user, $level, $channel);
        $sameDay = $entry['day'] === $slot['day'];
        $state = is_array($user->alert_sent_at) ? $user->alert_sent_at : [];
        $state['since'] ??= $now->toIso8601String();
        $state['levels'][$level][$channel] = [
            'count' => $entry['count'] + 1,
            'day' => $slot['day'],
            'today' => ($sameDay ? $entry['today'] : 0) + 1,
            'slot' => $slot['slot'],
            'last_at' => $now->toIso8601String(),
        ];
        $user->forceFill(['alert_sent_at' => $state])->saveQuietly();
    }

    /** Sends one alert. False when nothing went (no email wanted, or it failed). */
    private function send(User $user, string $level, string $channel): bool
    {
        $used = (int) $user->used_bytes;
        $total = $this->account->totalBytes($user->id);
        if ($total === null) {
            return false;
        }
        if ($channel === 'push') {
            [$title, $body] = self::pushWords($level, $used, $total, $this->settings->percents()[$level]);
            $this->feed->storageAlert($user, $level, $title, $body, self::freeUpUrl());

            return true;
        }
        if (! EmailPreferences::wants($user, EmailPreferences::USAGE)) {
            return false;
        }
        try {
            Mail::to($user->email)->queue($this->mail($user, $level, $used, $total));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The email of [$level] for [$user], in their language. */
    public function mail(User $user, string $level, int $used, int $total): StorageAlertMail
    {
        $language = self::language($user);
        $percent = (float) StorageAccount::percent($used, $total);
        // In Urdu each size of the intro sits in its own isolate (First Strong Isolate … Pop Directional Isolate), so
        // "983 MB" reads as written inside the right-to-left sentence, never "MB 983". The intro is filled here, not by
        // the translator, so it isolates its sizes itself; the used line's :replacements are isolated by the translator
        // (IsolatingTranslator). The subject keeps plain words.
        $size = fn (int $bytes, bool $isolate = false): string => $isolate && $language === 'ur' ? "\u{2068}".Formats::size($bytes)."\u{2069}" : Formats::size($bytes);
        $fill = fn (string $text, bool $isolate = false): string => strtr($text, [
            '{used}' => $size($used, $isolate), '{total}' => $size($total, $isolate), '{percent}' => (string) (int) floor($percent),
        ]);
        $template = $this->settings->template($level, $language);
        $plan = $this->account->plan($user->id);
        $days = $plan->full_device_days;
        $next = match ($level) {
            'notice' => __('Nothing changes yet. When your storage is full, new recordings can\'t be saved to your account.', [], $language),
            'warning' => __('When your storage is full, new recordings can\'t be saved to your account. Free up space now, or get more storage.', [], $language),
            'urgent' => __('When it\'s full, new calls are not saved to your account until there is space.', [], $language),
            default => $days > 0
                ? __('New calls are kept on your device for up to :days days and upload by themselves once there is space.', ['days' => $days], $language)
                : __('New calls are not recorded until there is space.', [], $language),
        };

        return new StorageAlertMail(
            level: $level,
            language: $language,
            subjectText: $fill($template['subject']),
            intro: $fill($template['intro'], true),
            next: $next,
            usedLine: __(':used of :total used', ['used' => Formats::size($used), 'total' => Formats::size($total)], $language),
            percent: $percent,
            freeUpUrl: self::freeUpUrl(),
            moreUrl: EditProfile::settingsUrl('plan'),
            moreLabel: $plan->addons_allowed ? __('Get more storage', [], $language) : __('Upgrade', [], $language),
        );
    }

    /**
     * A new recording refused because the person's storage is full: told at once, whatever the hour, once per
     * recording ([$recordingKey], the artifact's sha256: a device that tries again, even as a new one-shot session,
     * sends the same file). When the refusal happens inside a transaction (the one-shot create, finish) it is told once
     * that transaction is rolled back, so the Activity item and the level are not rolled back with it.
     */
    public function refused(int $userId, string $recordingKey): void
    {
        $tell = fn () => $this->refusedCall($userId, $recordingKey);
        if (app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            DB::afterRollBack($tell);
            DB::afterCommit($tell);

            return;
        }
        $tell();
    }

    /** Tells the refusal now (see refused(), which picks when). */
    public function refusedCall(int $userId, string $recordingKey): void
    {
        try {
            if (! Cache::add('storage-refused:'.$userId.':'.$recordingKey, true, now()->addDay())) {
                return;
            }
            $user = User::query()->find($userId);
            if (! $user instanceof User) {
                return;
            }
            $this->settle($userId);
            $this->feed->storageAlert($user, 'refused', ActivityFeed::line('A recording couldn\'t be saved'),
                ActivityFeed::line('Storage full: it stays on your device for now. Free up space or get more storage.'), self::freeUpUrl());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The Activity words of a level, shown in the reader's language.
     *
     * @return array{0: array{key: string, params: array<string, mixed>}, 1: array{key: string, params: array<string, mixed>}}
     */
    public static function pushWords(string $level, int $used, int $total, int $percent): array
    {
        $sizes = ['used' => Formats::size($used), 'total' => Formats::size($total)];

        return match ($level) {
            'notice' => [ActivityFeed::line('You\'ve used :percent% of your storage', ['percent' => $percent]), ActivityFeed::line(':used of :total used. Free up space or get more storage.', $sizes)],
            'warning' => [ActivityFeed::line('Storage :percent% full', ['percent' => $percent]), ActivityFeed::line(':used of :total used. Free up space or get more storage.', $sizes)],
            'urgent' => [ActivityFeed::line('Storage almost full'), ActivityFeed::line('Storage almost full: :used of :total. New calls won\'t be saved when it\'s full.', $sizes)],
            default => [ActivityFeed::line('Storage full'), ActivityFeed::line('Storage full. New recordings can\'t be saved to your account. Free up space or get more storage.')],
        };
    }

    /** The language the person chose for the apps: Urdu or English. */
    public static function language(User $user): string
    {
        $chosen = is_array($user->console_preferences['shell'] ?? null) ? ($user->console_preferences['shell']['app_language'] ?? 'en') : 'en';

        return in_array($chosen, StorageAlertSettings::LANGUAGES, true) ? (string) $chosen : 'en';
    }

    public static function freeUpUrl(): string
    {
        return EditProfile::settingsUrl('storage');
    }

    /**
     * The admin's alert (§6 Reports): the server's own disk at the admin's percent (80 % by default) is a problem the super
     * admins get one mail about, and one when it is 5 points under it again, so a disk at the limit does not go to and fro.
     * A bucket the server cannot measure says nothing. Returns whether somebody has been told.
     *
     * @param  array{accounts_bytes: int, disk_total: int|null, disk_used: int|null, percent: float|null}|null  $report  the disk as StorageReport::disk() sees it (null: look now)
     */
    public function checkDisk(?array $report = null): bool
    {
        $report ??= app(StorageReport::class)->disk();
        if ($report['percent'] === null) {
            return false;
        }
        $limit = $this->settings->diskPercent();
        if ($report['percent'] < $limit) {
            if ($report['percent'] < $limit - self::DISK_CLEAR_POINTS || $report['percent'] <= 0.0) {
                ErrorAlerts::over(self::DISK_PROBLEM);
            }

            return false;
        }
        $percent = (int) floor((float) $report['percent']);

        return ErrorAlerts::problem(self::DISK_PROBLEM, "The disk is {$percent}% full", [
            Formats::size((int) $report['disk_used']).' of '.Formats::size((int) $report['disk_total']).' used, '.Formats::size((int) $report['accounts_bytes']).' of it by people\'s accounts.',
        ], AlarmKind::DiskFilling, ['percent' => $percent]);
    }
}
