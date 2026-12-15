<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\StorageBonus;
use App\Models\User;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\Entitlements\Entitlements;
use App\Support\Formats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Staff's storage actions on a customer (STO-B, docs/PLAN_STORAGE.md §6 Users): bonus storage, the person's own limit
 * and a reminder. Each is in the audit log, with sizes only.
 */
final class StorageAdmin
{
    public const GB = 1024 ** 3;

    public function __construct(
        private readonly StorageAccount $account,
        private readonly StorageMeter $meter,
        private readonly StorageAlerts $alerts,
        private readonly AuditLog $audit,
    ) {}

    /** Gives [$gb] GB on top of the plan until [$until] (null: no end). */
    public function giveBonus(User $user, float $gb, ?Carbon $until, string $reason, User $staff): StorageBonus
    {
        if ($gb <= 0 || $gb > 100_000) {
            throw new InvalidArgumentException('Give between 0 and 100,000 GB.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Say why.');
        }
        $bonus = StorageBonus::query()->create([
            'user_id' => $user->id,
            'bytes' => (int) round($gb * self::GB),
            'expires_at' => $until,
            'reason' => Str::limit($reason, 500, ''),
            'granted_by' => $staff->id,
        ]);
        $this->audit->record('storage_bonus_given', $staff->id, $user, 'Gave '.Formats::bytes($bonus->bytes).' of bonus storage to '.Str::limit($user->email, 120, '')
            .($until !== null ? ' until '.$until->toDateString() : ''), ['bytes' => $bonus->bytes, 'expires_at' => $until?->toIso8601String(), 'reason' => $bonus->reason]);
        $this->meter->refresh($user->id);

        return $bonus;
    }

    /** Ends a bonus now. */
    public function endBonus(StorageBonus $bonus, User $staff): void
    {
        $bonus->forceFill(['expires_at' => now()])->save();
        $this->audit->record('storage_bonus_ended', $staff->id, User::query()->find($bonus->user_id), 'Ended a bonus of '.Formats::bytes($bonus->bytes), ['bonus_id' => $bonus->id, 'user_id' => $bonus->user_id]);
        $this->meter->refresh($bonus->user_id);
    }

    /**
     * The person's own storage limit: GB, "none" for Unlimited, or empty for the plan's again. Kept with their other
     * limits (Features and limits), so it reads the same everywhere.
     */
    public function setLimit(User $user, ?string $value, User $staff): void
    {
        $value = trim((string) $value);
        $overrides = is_array($user->entitlement_overrides) ? $user->entitlement_overrides : [];
        $limits = is_array($overrides['limits'] ?? null) ? $overrides['limits'] : [];
        if ($value === '') {
            unset($limits['storage_bytes']);
            $words = 'the plan\'s';
        } elseif (strtolower($value) === 'none') {
            $limits['storage_bytes'] = null;
            $words = 'Unlimited';
        } elseif (is_numeric($value) && (float) $value >= 0 && (float) $value <= 1_000_000) {
            $limits['storage_bytes'] = (int) round((float) $value * self::GB);
            $words = Formats::bytes($limits['storage_bytes']);
        } else {
            throw new InvalidArgumentException('Write a number of GB, "none" for Unlimited, or leave it empty.');
        }
        $overrides['limits'] = $limits;
        $user->forceFill(['entitlement_overrides' => $overrides])->save();
        app(Entitlements::class)->forget();
        $this->audit->record('storage_limit_changed', $staff->id, $user, 'Storage limit of '.Str::limit($user->email, 120, '').' set to '.$words);
        $this->meter->refresh($user->id);
    }

    /**
     * Tells the person their storage level now, by push and email (if they take usage emails), outside the counts (staff chose to). False when the
     * person is below every level.
     */
    public function sendReminder(User $user, User $staff): bool
    {
        $level = $this->alerts->settle($user->id);
        $total = $this->account->totalBytes($user->id);
        if ($level === null || $total === null) {
            return false;
        }
        $user->refresh();
        $used = (int) $user->used_bytes;
        [$title, $body] = StorageAlerts::pushWords($level, $used, $total, app(StorageAlertSettings::class)->percents()[$level]);
        app(ActivityFeed::class)->storageAlert($user, $level, $title, $body, StorageAlerts::freeUpUrl());
        // The email only when the person still takes usage emails (Account → Emails); the push always.
        if (EmailPreferences::wants($user, EmailPreferences::USAGE)) {
            Mail::to($user->email)->queue($this->alerts->mail($user, $level, $used, $total));
        }
        $this->audit->record('storage_reminder_sent', $staff->id, $user, 'Storage reminder sent to '.Str::limit($user->email, 120, '').' ('.$level.')');

        return true;
    }
}
