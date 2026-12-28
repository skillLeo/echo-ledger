<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\Workspaces\TestWorkspaces;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * How often the answer to a tried sentence was good, and how often somebody corrected it (docs/MADAD_API.md, "MM-15d"). Counts
 * only, for the super admin's page about the checks. They stand apart from the numbers of real calls, and no check goes off by
 * them: a sentence somebody made up proves nothing about calls (CheckSwitches).
 */
final class TryNumbers
{
    /** The answer was that a call would show nothing: no check spoke. */
    public const NO_CHECK = 0;

    /** Of one person the same word about the same check counts once a day, however often they press; our own test account's never. */
    public static function count(int $userId, int $check, bool $good): void
    {
        $mark = hash_hmac('sha256', "madad-try|{$userId}|{$check}|".($good ? 'good' : 'wrong'), (string) config('app.key'));
        if (TestWorkspaces::isPerson($userId) || ! Cache::add('madad-try:'.$mark, true, now()->addDay())) {
            return;
        }
        $row = ['week' => CallNumbers::week(now()), 'check' => $check];
        DB::table('madad_try_numbers')->insertOrIgnore($row);
        DB::table('madad_try_numbers')->where($row)->increment($good ? 'good' : 'wrong');
    }

    /** @return array<int, array{good: int, wrong: int}> for each check with an answer since [$week], a Monday */
    public static function since(string $week): array
    {
        return DB::table('madad_try_numbers')->where('week', '>=', $week)->groupBy('check')
            ->selectRaw('`check`, SUM(good) AS good, SUM(wrong) AS wrong')->get()
            ->mapWithKeys(fn (stdClass $row): array => [(int) $row->check => ['good' => (int) $row->good, 'wrong' => (int) $row->wrong]])->all();
    }
}
