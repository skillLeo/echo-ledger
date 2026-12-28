<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\SettingsRepository;
use App\Services\Usage\UsagePeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How many pages after a call a workspace may make in a month (Admin › Plans, `pages_a_month`; empty: no limit). A page is one call,
 * whatever happens with it later: new versions, answers, reminders and another try are the same page. One on which nothing stands
 * is given back, one whose call is deleted is not.
 *
 * It is asked before a page is made (PageDrafts::want), and once more before anything is paid for it (PageMaker::step): one that was given
 * back can be made again, because its owner named the other voice. What is there already is checked, sent and answered with
 * none left too, and the other person never reads of it.
 *
 * @phpstan-type Month array{limit: int|null, used: int, is_counted: bool, is_full: bool, next: Carbon}
 */
final class PagesAMonth
{
    private const TABLE = 'madad_pages_made';

    public function __construct(private readonly AssistPlans $plans, private readonly SettingsRepository $settings) {}

    /**
     * Where the workspace stands this month, for the call [$callId]: `is_counted` when it has its page already, `is_full` when it can get none.
     *
     * @return Month `used` is never more than the limit; `next` is when the next month begins
     */
    public function of(string $callId, User $owner, int $workspaceId): array
    {
        $limit = $this->limit($owner, $workspaceId);
        $used = $this->used($workspaceId);
        $isCounted = DB::table(self::TABLE)->where('capture_session_id', $callId)->exists();

        return ['limit' => $limit, 'used' => $limit === null ? $used : min($used, $limit), 'is_counted' => $isCounted, 'is_full' => $limit !== null && ! $isCounted && $used >= $limit,
            'next' => UsagePeriod::current($this->settings)['end']];
    }

    /** Takes one page of the month for the call, unless it has its own already. False: none is left, and nothing was counted. */
    public function take(string $callId, User $owner, int $workspaceId): bool
    {
        return DB::transaction(function () use ($callId, $owner, $workspaceId): bool {
            // Two calls in the same second: the second one waits here, so it never takes the last page too.
            Workspace::query()->whereKey($workspaceId)->lockForUpdate()->value('id');
            if (DB::table(self::TABLE)->where('capture_session_id', $callId)->exists()) {
                return true;
            }
            $limit = $this->limit($owner, $workspaceId);
            if ($limit !== null && $this->used($workspaceId) >= $limit) {
                return false;
            }
            $this->count($callId, $owner, $workspaceId);

            return true;
        });
    }

    /** The page [$pageId] was made of the call. It counts, also with none left: nobody is refused at the end. */
    public function made(string $callId, User $owner, int $workspaceId, string $pageId): void
    {
        $this->count($callId, $owner, $workspaceId);
        DB::table(self::TABLE)->where('capture_session_id', $callId)->update(['page_id' => $pageId]);
    }

    /** Nothing stands on the page of this call. One that went to "Next" stays counted, whatever happens with its lines later. */
    public function giveBack(string $callId): void
    {
        DB::table(self::TABLE)->where('capture_session_id', $callId)->whereNull('page_id')->delete();
    }

    private function count(string $callId, User $owner, int $workspaceId): void
    {
        DB::table(self::TABLE)->insertOrIgnore(['workspace_id' => $workspaceId, 'user_id' => $owner->id, 'capture_session_id' => $callId, 'made_at' => now()]);
    }

    private function used(int $workspaceId): int
    {
        $month = UsagePeriod::current($this->settings);

        return DB::table(self::TABLE)->where('workspace_id', $workspaceId)->where('made_at', '>=', $month['start'])->where('made_at', '<', $month['end'])->count();
    }

    /** Null: no limit. The super admin has none, unless they look at everything as a plan. */
    private function limit(User $owner, int $workspaceId): ?int
    {
        return $this->plans->hasNoLimit((int) $owner->id) ? null : $this->plans->plan($workspaceId, (int) $owner->id)->pages_a_month;
    }
}
