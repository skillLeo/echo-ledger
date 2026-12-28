<?php

declare(strict_types=1);

namespace App\Services\Workspaces;

use App\Models\Workspace;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The workspaces of our own test accounts (`workspaces.is_test`, set by echoledger:test-account), which stand in no number
 * about customers: people, workspaces, plans, usage and costs, on every admin page and in every report. A number about one
 * workspace or one person still tells what it used. What guards the bill, the disk or somebody's work counts everybody: the
 * alerts (CostAlerts, SpendAlerts, AssistBudgetAlerts, UnusualUsage), the limits, the disk and what waits for staff.
 *
 * A server without a test account asks its queries as before.
 */
final class TestWorkspaces
{
    /** @return list<int> */
    public static function ids(): array
    {
        return self::whole(Workspace::query()->where('is_test', true)->pluck('id')->all());
    }

    public static function has(?int $workspaceId): bool
    {
        return $workspaceId !== null && Workspace::query()->whereKey($workspaceId)->where('is_test', true)->exists();
    }

    /**
     * The people who are test accounts: every workspace that they own is a test. A customer who is in a test workspace, or
     * was given one beside their own, stays a customer.
     *
     * @return list<int>
     */
    public static function people(): array
    {
        $tests = self::ids();
        if ($tests === []) {
            return [];
        }
        $owners = fn () => DB::table('workspace_user')->where('role', 'owner');

        return self::whole($owners()->whereIn('workspace_id', $tests)
            ->whereNotIn('user_id', $owners()->whereNotIn('workspace_id', $tests)->select('user_id'))->distinct()->pluck('user_id')->all());
    }

    public static function isPerson(int $userId): bool
    {
        return in_array($userId, self::people(), true);
    }

    /**
     * [$query] without the rows of a test workspace. A row without a workspace stays.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function leaveOut(Builder $query, string $workspaceColumn): Builder
    {
        return self::without($query, $workspaceColumn, self::ids());
    }

    /**
     * [$query] without the rows of a test account's person: for a table that knows the person only.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function leaveOutPeople(Builder $query, string $userColumn): Builder
    {
        return self::without($query, $userColumn, self::people());
    }

    /**
     * @template T of Builder
     *
     * @param  T  $query
     * @param  list<int>  $ids
     * @return T
     */
    private static function without(Builder $query, string $column, array $ids): Builder
    {
        if ($ids !== []) {
            $query->where(fn (Builder $q) => $q->whereNull($column)->orWhereNotIn($column, $ids));
        }

        return $query;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private static function whole(array $ids): array
    {
        return array_map(fn (mixed $id): int => (int) $id, array_values($ids));
    }
}
