<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\User;
use App\Services\Workspaces\TestWorkspaces;
use App\Support\Formats;
use Illuminate\Support\Facades\DB;

/**
 * The admin's storage report (STO-B, docs/PLAN_STORAGE.md §6): people above each level, and what every account holds
 * against the server's real disk. Sizes and counts only.
 */
final class StorageReport
{
    public function __construct(private readonly StorageAccount $account) {}

    /**
     * Every account's storage together, and the disk the recordings are on (null when the server cannot read it: a
     * bucket).
     *
     * @return array{accounts_bytes: int, disk_total: int|null, disk_free: int|null, disk_used: int|null, percent: float|null}
     */
    public function disk(): array
    {
        $space = app(RecordingFiles::class)->diskSpace();
        $total = $space['total'];
        $free = $space['free'];
        $used = $total !== null && $free !== null ? max(0, $total - $free) : null;

        return [
            'accounts_bytes' => (int) DB::table('users')->sum('used_bytes'),
            'disk_total' => $total,
            'disk_free' => $free,
            'disk_used' => $used,
            'percent' => $total !== null && $total > 0 && $used !== null ? round($used * 100 / $total, 1) : null,
        ];
    }

    /**
     * How many customers are at each level now (from `users.alert_level`, kept by StorageAlerts).
     *
     * @return array<string, int>
     */
    public function levelCounts(): array
    {
        $counts = TestWorkspaces::leaveOutPeople(DB::table('users'), 'id')->whereNotNull('alert_level')->groupBy('alert_level')->selectRaw('alert_level, COUNT(*) AS n')->pluck('n', 'alert_level');

        return array_map(fn (string $level): int => (int) ($counts[$level] ?? 0), array_combine(StorageAlertSettings::LEVELS, StorageAlertSettings::LEVELS));
    }

    /** The person's storage in a line for the admin: "6.2 GB of 10 GB (62%)". */
    public function line(User $user): string
    {
        $used = (int) $user->used_bytes;
        $total = $this->account->totalBytes($user->id);

        return $total === null
            ? Formats::size($used).' of Unlimited'
            : Formats::size($used).' of '.Formats::size($total).' ('.StorageAccount::percent($used, $total).'%)';
    }
}
