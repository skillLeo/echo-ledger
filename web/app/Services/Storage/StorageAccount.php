<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\UploadStatus;
use App\Exceptions\ApiError;
use App\Models\Plan;
use App\Models\StorageBonus;
use App\Models\User;
use App\Models\UserAddon;
use App\Services\Entitlements\Entitlements;
use App\Support\Formats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A person's storage (STO-B, docs/PLAN_STORAGE.md §2–§4): how much they may keep and how full it is.
 *
 * - The total is the plan's storage + the bonus storage staff gave them (still running) + storage add-ons (STO-D;
 *   0 until `user_addons` exists). A plan without a limit, or the person's own "no limit" override, is Unlimited.
 * - The plan is the biggest storage among the workspaces the person is in: someone in a team records on the team's
 *   plan too. Staff can set the person's own limit instead (Features and limits, `storage_bytes`).
 * - 1 GB = 1,024 MB. The level is Notice, Warning, Urgent or Full (StorageAlertSettings); at Full, and for anything that
 *   does not fit, uploads answer `507 storage_full`. Reading, playing, searching, Ask, exports, deleting and
 *   transcribing stored audio never ask here, so they go on. A smaller plan deletes nothing: the account is full.
 */
final class StorageAccount
{
    /**
     * About 28 MB an hour (a call: two sides of Opus voice at 32 kbit/s, as the phone and, since STO-E, the desktop
     * store it): the guess for hours left before the person has calls of their own.
     */
    public const DEFAULT_BYTES_PER_HOUR = 28 * 1024 * 1024;

    /** At least this much of their own audio (10 minutes) before their own average is used. */
    private const MIN_MS_FOR_AVERAGE = 600_000;

    /** An upload not touched for this long is left out of the room check (it is abandoned). */
    public const UPLOADING_HOURS = 24;

    private ?bool $addons = null;

    public const FULL_MESSAGE = 'Storage full: new recordings can\'t be saved to your account. Free up space or get more storage.';

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly StorageMeter $meter,
        private readonly StorageAlertSettings $settings,
    ) {}

    /**
     * The plan whose storage applies: the biggest among the person's workspaces (Unlimited wins), else the default plan.
     * Since 2.0.0-ap, with [$instead] for the workspace [$changed]: as it would be on that plan (a plan change's preview).
     */
    public function plan(int $userId, ?int $changed = null, ?Plan $instead = null): Plan
    {
        $best = null;
        foreach (DB::table('workspace_user')->where('user_id', $userId)->orderBy('workspace_id')->pluck('workspace_id') as $workspaceId) {
            $plan = $instead !== null && (int) $workspaceId === $changed ? $instead : $this->entitlements->plan((int) $workspaceId);
            if ($best === null || self::bigger($plan->storage_bytes, $best->storage_bytes)) {
                $best = $plan;
            }
        }

        return $best ?? Plan::defaultPlan();
    }

    private static function bigger(?int $a, ?int $b): bool
    {
        return $b !== null && ($a === null || $a > $b);
    }

    /** The plan's storage for the person, or their own limit staff set; null = Unlimited. [$changed], [$instead]: as plan(). */
    public function planBytes(int $userId, ?int $changed = null, ?Plan $instead = null): ?int
    {
        $overrides = $this->entitlements->overrides($userId)['limits'];
        if (array_key_exists('storage_bytes', $overrides)) {
            return $overrides['storage_bytes'] === null ? null : (int) $overrides['storage_bytes'];
        }

        return $this->plan($userId, $changed, $instead)->storage_bytes;
    }

    /** Bonus storage staff gave and that has not ended (since 2.0.0-ap: or that still runs at [$at]). */
    public function bonusBytes(int $userId, ?Carbon $at = null): int
    {
        if ($at === null) {
            return (int) StorageBonus::query()->where('user_id', $userId)->active()->sum('bytes');
        }

        return (int) StorageBonus::query()->where('user_id', $userId)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $at))->sum('bytes');
    }

    /**
     * Storage add-ons the person bought and that are running (STO-D, `user_addons`); 0 before that table exists. Since
     * 2.0.0-ap with [$at]: those running then, approved renewals starting by then included.
     */
    public function addonBytes(int $userId, ?Carbon $at = null): int
    {
        if (! $this->hasAddons()) {
            return 0;
        }
        if ($at === null) {
            return (int) UserAddon::query()->where('user_id', $userId)->running()->sum('bytes');
        }

        return (int) $this->addonsAt($userId, $at)->sum('bytes');
    }

    /** Since 2.0.0-ap: whether the person has storage add-ons running at [$at] (null: now) or after it. */
    public function hasAddonsFrom(int $userId, ?Carbon $at = null): bool
    {
        return $this->hasAddons() && UserAddon::query()->where('user_id', $userId)->whereNull('ended_reason')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at ?? now()))->exists();
    }

    /** @return Builder<UserAddon> the add-ons running at [$at] (started by then, not ended, not stopped by staff) */
    private function addonsAt(int $userId, Carbon $at): Builder
    {
        return UserAddon::query()->where('user_id', $userId)->whereNull('ended_reason')->where('starts_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at));
    }

    private function hasAddons(): bool
    {
        return $this->addons ??= Schema::hasTable('user_addons');
    }

    /** Plan + bonus + add-ons; null = Unlimited. */
    public function totalBytes(int $userId, ?int $changed = null, ?Plan $instead = null, ?Carbon $at = null): ?int
    {
        $plan = $this->planBytes($userId, $changed, $instead);

        return $plan === null ? null : $plan + $this->bonusBytes($userId, $at) + $this->addonBytes($userId, $at);
    }

    /** The counter (StorageMeter). */
    public function usedBytes(int $userId): int
    {
        return (int) DB::table('users')->where('id', $userId)->value('used_bytes');
    }

    public static function percent(int $used, ?int $total): ?float
    {
        if ($total === null) {
            return null;
        }

        return $total <= 0 ? 100.0 : round($used * 100 / $total, 1);
    }

    /** notice | warning | urgent | full, or null below the first level and when Unlimited. */
    public function level(int $used, ?int $total): ?string
    {
        if ($total === null) {
            return null;
        }
        if ($used >= $total) {
            return 'full';
        }
        $percent = $used * 100 / max(1, $total);
        $level = null;
        foreach ($this->settings->percents() as $name => $from) {
            if ($name !== 'full' && $percent >= $from) {
                $level = $name;
            }
        }

        return $level;
    }

    /**
     * The person's own bytes per hour of call, from their recordings with audio (10 minutes at least), else the guess.
     * A recording that carries no bytes (STO-E: it reads the same file another of the person's recordings carries) is
     * left out, so a duplicate does not halve the size per hour.
     */
    public function bytesPerHour(int $userId): int
    {
        $row = DB::table('capture_sessions as s')
            ->where('s.user_id', $userId)->whereNull('s.deleted_at')->whereNull('s.audio_deleted_at')->where('s.duration_ms', '>', 0)
            ->whereExists(fn ($q) => $q->from('recordings')->whereColumn('recordings.capture_session_id', 's.id')->whereNotNull('stored_path')->where('stored_size_bytes', '>', 0))
            ->selectRaw('COALESCE(SUM(s.duration_ms), 0) AS ms')
            ->selectRaw('COALESCE(SUM((SELECT COALESCE(SUM(COALESCE(r.stored_size_bytes, 0)), 0) FROM recordings r WHERE r.capture_session_id = s.id AND r.stored_path IS NOT NULL)), 0) AS bytes')
            ->first();
        $ms = (int) ($row->ms ?? 0);
        $bytes = (int) ($row->bytes ?? 0);

        return $ms >= self::MIN_MS_FOR_AVERAGE && $bytes > 0 ? max(1, (int) round($bytes / ($ms / 3_600_000))) : self::DEFAULT_BYTES_PER_HOUR;
    }

    /** Whole hours of calls the free space holds at the person's own average; null when Unlimited. */
    public function hoursLeft(int $userId, int $used, ?int $total): ?int
    {
        if ($total === null) {
            return null;
        }

        return intdiv(max(0, $total - $used), max(1, $this->bytesPerHour($userId)));
    }

    /**
     * Audio being sent now and not stored yet (pending, uploading or putting together, touched in the last day): it
     * counts against the room, so several uploads started at 99% cannot all get in.
     */
    public function uploadingBytes(int $userId): int
    {
        return (int) DB::table('recordings as r')->join('capture_sessions as s', 's.id', '=', 'r.capture_session_id')
            ->where('s.user_id', $userId)->whereNull('s.deleted_at')->whereNull('r.stored_path')
            ->whereIn('r.upload_status', [UploadStatus::Pending->value, UploadStatus::Uploading->value, UploadStatus::Assembling->value])
            ->where('r.updated_at', '>=', now()->subHours(self::UPLOADING_HOURS))
            ->sum('r.declared_size_bytes');
    }

    /** Whether nothing more fits. */
    public function isFull(int $userId): bool
    {
        $total = $this->totalBytes($userId);

        return $total !== null && $this->usedBytes($userId) >= $total;
    }

    /**
     * `507 storage_full` when the account is full or [$incoming] bytes do not fit (§4), counting the audio still being
     * sent (uploadingBytes). The body says it in words and carries the numbers the apps show, and how many days a device
     * keeps a call meanwhile.
     */
    public function assertRoom(int $userId, int $incoming): void
    {
        $total = $this->totalBytes($userId);
        if ($total === null) {
            return;
        }
        $used = $this->usedBytes($userId);
        if ($used < $total && $used + $this->uploadingBytes($userId) + max(0, $incoming) <= $total) {
            return;
        }
        throw new ApiError(507, 'storage_full', self::FULL_MESSAGE, [
            'limit' => 'storage_bytes',
            'used_bytes' => $used,
            'total_bytes' => $total,
            'incoming_bytes' => max(0, $incoming),
            'level' => $used >= $total ? 'full' : $this->level($used, $total),
            'full_device_days' => $this->plan($userId)->full_device_days,
            'actions' => ['free_up', 'get_more'],
        ]);
    }

    /**
     * The storage banner over every console page and its once-a-day "Storage full" sheet (as the apps' StorageBanner and
     * StorageFullSheet): from the warning level up, its words and where its two buttons go; null below it, with
     * unlimited storage, or for nobody. Reads the counter and the total only, so it is cheap on every page.
     *
     * @return array{level: 'warning'|'urgent'|'full', text: string, sheet: string, get_more_url: string, get_more_label: string, free_up_url: string}|null
     */
    public function banner(?User $user): ?array
    {
        $total = $user === null ? null : $this->totalBytes($user->id);
        if ($user === null || $total === null) {
            return null;
        }
        $used = $this->usedBytes($user->id);
        $level = $this->level($used, $total);
        if (! in_array($level, ['warning', 'urgent', 'full'], true)) {
            return null;
        }
        $plan = $this->plan($user->id);
        // The safety net off (0 days): the apps don't record calls while storage is full, so nothing waits on a device.
        $netOff = (int) $plan->full_device_days === 0;

        return [
            'level' => $level,
            'text' => match (true) {
                $level !== 'full' => __('Storage almost full: :used of :total. New calls won\'t be saved when it\'s full.', ['used' => Formats::size($used), 'total' => Formats::size($total)]),
                $netOff => __('Storage full: new calls aren\'t recorded until there\'s space.'),
                default => __('Storage full. New recordings can\'t be saved to your account. Free up space or get more storage.'),
            },
            'sheet' => $netOff
                ? __('New calls aren\'t recorded until you free up space or get more storage.')
                : __('New recordings stay on your phone or computer and upload once you free up space or get more storage.'),
            'get_more_url' => app(StorageAddons::class)->buyUrl($user),
            'get_more_label' => $plan->addons_allowed ? __('Get more storage') : __('Upgrade'),
            'free_up_url' => StorageAlerts::freeUpUrl(),
        ];
    }

    /**
     * The person's storage as `GET /api/v1/storage` gives it. Only reads: the total is the counter (kept on every upload
     * and delete, and every night), the parts are counted from the rows.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $parts = $this->meter->count($user->id);
        $used = $this->usedBytes($user->id);
        $total = $this->totalBytes($user->id);
        $plan = $this->plan($user->id);

        return [
            'used_bytes' => $used,
            'total_bytes' => $total,
            'free_bytes' => $total === null ? null : max(0, $total - $used),
            'percent' => self::percent($used, $total),
            'level' => $this->level($used, $total) ?? 'ok',
            'breakdown' => ['audio' => $parts['audio'], 'screens' => $parts['screens'], 'files' => $parts['files'], 'trash' => $parts['trash']],
            'hours_left' => $this->hoursLeft($user->id, $used, $total),
            'bytes_per_hour' => $this->bytesPerHour($user->id),
            'plan' => ['key' => $plan->key, 'name' => $plan->name, 'storage_bytes' => $this->planBytes($user->id)],
            'bonus_bytes' => $this->bonusBytes($user->id),
            'addon_bytes' => $this->addonBytes($user->id),
            // Since STO-D: the add-ons counting now, and where "Get more storage" opens (the packs, or the plans).
            'addons' => $this->hasAddons() ? app(StorageAddons::class)->running($user->id)->map(fn (UserAddon $addon): array => StorageAddons::addonPayload($addon))->values()->all() : [],
            'get_more_url' => app(StorageAddons::class)->buyUrl($user),
            'addons_allowed' => $plan->addons_allowed,
            'full_device_days' => $plan->full_device_days,
            'levels' => $this->settings->percents(),
            'text' => $total === null
                ? __(':used used', ['used' => Formats::size($used)])
                : __(':used of :total used', ['used' => Formats::size($used), 'total' => Formats::size($total)]),
        ];
    }
}
