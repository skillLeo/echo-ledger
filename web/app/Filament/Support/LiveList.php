<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The console's live lists (docs: the Library and a project's Recordings and Files show the same thing at the same
 * time). One source for every list page: a short fingerprint of what the page shows, checked every few seconds while a
 * row on screen is moving, every 10 seconds otherwise while the page is open, at once when the window gets focus and
 * when the Library says it changed (el-library-changed). The page is drawn again only when the fingerprint changed
 * (App\Filament\Concerns\FollowsLiveList), so nothing jumps and an open page catches what another device did.
 */
final class LiveList
{
    /** While a row on screen is uploading or being transcribed: the Library's own live poll. */
    public const MOVING_POLL = CaptureSessionsTable::LIVE_POLL;

    /** Otherwise: a quiet check while the page is open (a recording from another device, a dropped connection). */
    public const IDLE_POLL = '10s';

    /**
     * A list of recordings as it stands: changes when one comes or goes (filed, moved, trashed, restored) and when one,
     * its transcript or its audio changes (status, title, upload).
     *
     * @param  Builder<CaptureSession>  $sessions
     * @return list<int|string>
     */
    public static function recordings(Builder $sessions): array
    {
        $scope = (clone $sessions)->reorder();
        $ids = (clone $scope)->select('capture_sessions.id');

        return [
            (clone $scope)->count(),
            (string) (clone $scope)->max('capture_sessions.updated_at'),
            (string) Transcript::query()->whereIn('capture_session_id', $ids)->max('updated_at'),
            (string) Recording::query()->whereIn('capture_session_id', clone $ids)->max('updated_at'),
        ];
    }

    /**
     * Any other list (files, projects, shares, notices): its count and the newest change.
     *
     * @param  Builder<covariant Model>  $rows
     * @return list<int|string>
     */
    public static function rows(Builder $rows, string $updatedColumn = 'updated_at'): array
    {
        $scope = (clone $rows)->reorder();

        return [(clone $scope)->count(), (string) (clone $scope)->max($updatedColumn)];
    }

    /**
     * Whether a row among these is moving (uploading, being transcribed, a view being made): the page then checks as
     * often as the Library does, and once every five minutes counts as a change, so a view that went quiet stops
     * "Converting…" by itself (as in the Library's own poll).
     *
     * @param  iterable<mixed>  $rows
     */
    public static function moving(iterable $rows): bool
    {
        return CaptureSessionsTable::showsPending($rows);
    }

    /** @param  list<int|string>|bool  ...$parts */
    public static function stamp(array|bool ...$parts): string
    {
        return md5((string) json_encode($parts));
    }

    /** The five-minute step a moving page adds to its fingerprint. */
    public static function step(): int
    {
        return intdiv(now()->getTimestamp(), 300);
    }
}
