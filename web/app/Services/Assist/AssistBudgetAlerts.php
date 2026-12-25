<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Staff\StaffAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Call Assistant budget alert (PR-C02): when what a person's live sessions, or their Practice, cost this month passes
 * 80% of that month's AI budget, the staff who see usage get one notification about them that month, in the bell and
 * Activity, whichever kind passed first. Only what was spent counts, never a reservation still in flight. An alert
 * only: nothing stops (the allowance itself is what stops Call Assistant). Never anything that was said: names and sums.
 */
final class AssistBudgetAlerts
{
    public const PERCENT = 80;

    public const KIND = 'assist_budget';

    public function __construct(private readonly AssistPlans $plans, private readonly ActivityFeed $feed) {}

    /**
     * After a Call Assistant call's cost, or a practice's speech (PracticeSpeech), reached the usage ledger: checks the
     * person once the transaction is in (the spend it measures is committed, and a rollback takes no alert with it).
     * Never throws.
     */
    public function check(UsageLedgerEntry $entry): void
    {
        if ($entry->use_case === PracticeSpeech::USE_CASE) {
            $workspaceId = (int) $entry->workspace_id;
            $userId = (int) $entry->user_id;
            DB::afterCommit(fn () => $this->checkPerson($workspaceId, $userId, true));

            return;
        }
        if ($entry->use_case !== 'live_assist' || ! str_starts_with((string) $entry->report_id, 'assist/')) {
            return;
        }
        $suggestionId = substr((string) $entry->report_id, strlen('assist/'));
        DB::afterCommit(fn () => $this->checkCall($suggestionId));
    }

    /** Checks the person whose call [$suggestionId] was, against the allowance of its kind. */
    public function checkCall(string $suggestionId): void
    {
        try {
            $sessionId = AssistUsage::query()->where('suggestion_id', $suggestionId)->value('assist_session_id');
            $session = $sessionId === null ? null : AssistSession::query()->withoutGlobalScopes()->withTrashed()->find($sessionId);
            if ($session instanceof AssistSession) {
                $this->checkPerson($session->workspace_id, $session->user_id, $session->practice);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Checks [$userId] against this month's allowance of the kind (live, or Practice's) in [$workspaceId]. Never throws. */
    public function checkPerson(int $workspaceId, int $userId, bool $practice): void
    {
        try {
            $month = $this->plans->month();
            // Told already this month (remembered until it ends; without the cache, each item's own key still holds).
            $told = 'assist-budget-alert:'.$userId.':'.$month;
            if (Cache::has($told)) {
                return;
            }
            $budget = $this->plans->allowance($workspaceId, $practice, $userId)['cents'];
            // The super admin has no limit, so there is no 80% of one to tell about; while they view it as a plan
            // (since V23-15) it is a test, not a customer's spend.
            if ($budget <= 0 || $this->plans->isSuperAdmin($userId)) {
                return;
            }
            $spent = $this->plans->spent($userId, $practice, withPending: false);
            if (round($spent * 100 / $budget * 100, 4) < self::PERCENT) {
                return;
            }
            $person = User::query()->find($userId);
            if ($person instanceof User) {
                $this->tell($person, $practice, $spent, $budget / 100, $month);
                Cache::put($told, true, now()->endOfMonth()->addDay());
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** One item per member of staff who sees usage, about [$person] this [$month]: an item they have already stays. */
    private function tell(User $person, bool $practice, float $spent, float $budget, string $month): void
    {
        $params = ['name' => $person->name, 'email' => $person->email, 'spent' => '$'.number_format($spent, 2), 'budget' => '$'.number_format($budget, 2)];
        $title = ActivityFeed::line('Call Assistant at :percent% of a monthly budget', ['percent' => self::PERCENT]);
        $body = ActivityFeed::line($practice ? ':name (:email) used :spent of :budget on Practice this month.' : ':name (:email) used :spent of :budget on live calls this month.', $params);
        $url = ViewCustomer::getUrl(['record' => $person], panel: 'admin', isAbsolute: false);
        // Not each(): it would stop at the first who has the item already.
        foreach (User::query()->where(fn ($q) => $q->where('is_super_admin', true)->orWhereNotNull('staff_role_id'))->get() as $staff) {
            if (StaffAccess::can('usage.view', $staff)) {
                $this->feed->once($staff, self::KIND, self::KIND.':'.$person->id.':'.$month, $title, $body, 'heroicon-o-chart-bar', $url, $person);
            }
        }
    }
}
