<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\MadadCall;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Assist\AssistPlans;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\Madad\Pack\NameForms;
use App\Services\Madad\Pack\Sentences;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\SettingsRepository;
use App\Services\Usage\UsagePeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What Madad's AI may cost us, in US cents (config/madad.php, MA-04d): one call all together, its checks while it runs and its
 * reading after it; the translator of a call, which has money of its own beside that; and one person's month. In a plan with a
 * month of its own (`month_cents_all`) everything Madad asks counts there; in every other plan only the checks during calls do, and the rest is paid from the plan's AI credits alone.
 *
 * Whoever wants to spend is checked here and booked in the same transaction, under the lock on the person, at the highest price
 * it can have (CallTicket, ClientWorkspace::spend). So two questions at the same moment never spend the same cent.
 *
 * These are limits of ours: no text for a customer names them.
 */
final readonly class Spending
{
    /** The month is used up. The key of its words in lang/ur.json. */
    public const USED_UP = 'Madad has read as much as it can this month. It goes on next month.';

    /** A yes to more than the month has left. A key of lang/ur.json too. */
    public const TOO_MUCH = 'This is more than Madad can read this month. Read less now, or try again next month.';

    /** The reading of a finished call, in the usage ledger. */
    private const READING = 'client_call_facts';

    /** What the relay reports of a call that goes on. */
    private const DURING_CALLS = [CallTicket::USE_CASE, CallTicket::TRANSLATOR];

    /** Everything Madad asks for, in the usage ledger. */
    private const ALL = [...self::DURING_CALLS, self::READING, 'client_paper_facts', 'client_paper_pages', 'client_page_write', 'client_page_check', 'client_page_voice', Sentences::USE_CASE, NameForms::USE_CASE, TrySentence::USE_CASE];

    public function __construct(private SettingsRepository $settings, private AssistPlans $plans, private AiSteps $steps) {}

    /**
     * What the call [$callId] may still spend while it runs. A part of it is kept for its reading after it, for as long as finished
     * calls are read: without that a long call would be forgotten.
     */
    public function ofCall(User $user, string $callId): int
    {
        $most = (int) config('madad.MA-04d.ticket_cents');
        $live = $this->spent($user, [CallTicket::USE_CASE], $callId);

        return min($most - $live - $this->spent($user, [self::READING], $callId), $most - ($this->steps->isOn(Paying::STEP) ? (int) config('madad.MA-04d.after_call_cents') : 0) - $live);
    }

    /**
     * What the translator of the call [$callId] may still spend, in the two sums that the relay chooses from: `cents`, and `ar_ur` when
     * both sides speak Arabic and Urdu with each other. Only the relay hears which languages those are, and they may change. It
     * never takes from the money of the call, and gets no more than [$left], which the month has left after that.
     *
     * @return array{cents: int, ar_ur: int}
     */
    public function ofTranslator(User $user, string $callId, int $left): array
    {
        $spent = $this->spent($user, [CallTicket::TRANSLATOR], $callId);

        return array_map(static fn (int $most): int => max(0, min($most - $spent, $left)), self::translatorMost());
    }

    /**
     * What the translator of one call may cost. The sum for Arabic and Urdu is never the smaller one, and without the first there is none.
     *
     * @return array{cents: int, ar_ur: int}
     */
    public static function translatorMost(): array
    {
        $cents = max(0, (int) config('madad.MX-59.purse_cents'));

        return ['cents' => $cents, 'ar_ur' => $cents === 0 ? 0 : max($cents, (int) config('madad.MX-59.purse_cents_ar_ur'))];
    }

    /** What the checks of the call [$callId] cost until now, as far as it is reported. */
    public function ofChecks(User $user, string $callId): int
    {
        return $this->spent($user, [CallTicket::USE_CASE], $callId);
    }

    /**
     * What [$user] may still spend this month in the workspace [$workspaceId], less what their calls hold that go on; without
     * [$exceptCall], which asks for its own money. The server's super admin has no month's limit.
     */
    public function ofMonth(User $user, int $workspaceId, ?string $exceptCall = null): int
    {
        [$most, $counts] = $this->month($user, $workspaceId);

        return $this->plans->hasNoLimit($user->id) ? $most : max(0, $most - $this->spent($user, $counts) - $this->held($user, $exceptCall));
    }

    /** Whether it is used up by what was spent, and not only held by calls that go on. */
    public function isMonthSpent(User $user, int $workspaceId): bool
    {
        [$most, $counts] = $this->month($user, $workspaceId);

        return ! $this->plans->hasNoLimit($user->id) && $this->spent($user, $counts) >= $most;
    }

    /**
     * Those of [$calls] that can be read to their end for what one call may cost: with what each of them cost already, and with
     * its last question at its highest price. The longer of its minutes and its lines counts. One that was read already and is
     * read [$again] costs as much as it did, if that was more: its first reading goes with the first part of the second.
     *
     * @template T of array{capture_session_id: string, transcript_id: string, ms: int}
     *
     * @param  list<T>  $calls
     * @return list<T>
     */
    public function readable(int $userId, array $calls, bool $again = false): array
    {
        $cost = $given = $lines = [];
        $count = DB::connection()->getDriverName() === 'sqlite' ? 'json_array_length' : 'json_length';
        foreach (array_chunk($calls, 1000) as $some) {
            $ids = array_column($some, 'capture_session_id');
            $lines += Transcript::query()->whereKey(array_column($some, 'transcript_id'))->selectRaw("id, {$count}(segments) as spoken")->toBase()->pluck('spoken', 'id')->all();
            $cost += $this->booked($userId, [CallTicket::USE_CASE, self::READING])->whereIn('capture_session_id', $ids)
                ->groupBy('capture_session_id', 'use_case')->selectRaw('capture_session_id, use_case, sum(cost_usd) as usd')->toBase()->get()
                ->groupBy('capture_session_id')->map(static fn ($rows): array => $rows->pluck('usd', 'use_case')->all())->all();
            $given += MadadCall::acrossPeople()->whereKey($ids)->get()->keyBy('capture_session_id')->all();
        }
        ['most' => $most, 'usual' => $usual] = config('madad.MA-04d.after_call_question');

        return array_values(array_filter($calls, function (array $call) use ($cost, $given, $lines, $again, $most, $usual): bool {
            $of = $cost[$call['capture_session_id']] ?? [];
            $read = self::cents((float) ($of[self::READING] ?? 0));
            $left = (int) config('madad.MA-04d.ticket_cents') - $read - $this->mostOfChecks($given[$call['capture_session_id']] ?? null, self::cents((float) ($of[CallTicket::USE_CASE] ?? 0)));
            $parts = 1 + max(0, (int) ceil(((int) ($lines[$call['transcript_id']] ?? 0) - CallReader::PART) / (CallReader::PART - CallReader::COMMON)));
            $whole = max(100 * ReadForFacts::priceFor([$call['ms']])['usd'], $parts * $usual, $again ? $read : 0);

            return max(0, $whole - $usual) + $most <= $left;
        }));
    }

    /** What the papers, finished calls and sentences of [$file] may still cost this month; null: nobody counts them. */
    public function ofFile(Client $file): ?int
    {
        $user = User::query()->find($file->user_id);

        return $user !== null && $this->countsAll($user, (int) $file->workspace_id) ? $this->ofMonth($user, (int) $file->workspace_id) : null;
    }

    /** Whether nothing of [$file] can be asked any more this month. */
    public function isUsedUp(Client $file): bool
    {
        $left = $this->ofFile($file);

        return $left !== null && $left < 1;
    }

    /**
     * Before a question of this server is booked, in that transaction: may it cost [$worst]? Of the call it is about, when there
     * is one, and of the month.
     *
     * @param  array{user: int, workspace: int, client: ?string, session: ?string}  $payer
     * @param  array{input_tokens: int, output_tokens: int, model: string}  $worst
     *
     * @throws NotRead limit: its call has cost what a call may cost
     * @throws ApiError ai_budget_reached: the month
     */
    public function check(array $payer, array $worst): void
    {
        // The ticket of a call takes the same lock before it reads what is left.
        $user = User::query()->whereKey($payer['user'])->lockForUpdate()->first();
        if ($user === null) {
            return; // Its account goes, and with it what it asked for.
        }
        $next = self::priceOf($worst);
        if ($payer['session'] !== null) {
            $this->checkCall($user, $payer['session'], $next);
        }
        if ($this->countsAll($user, $payer['workspace']) && $next > $this->ofMonth($user, $payer['workspace'])) {
            throw new ApiError(403, 'ai_budget_reached', self::USED_UP);
        }
    }

    /** @param  array{input_tokens: int, output_tokens: int, model: string}  $worst */
    public static function priceOf(array $worst): float
    {
        [$in, $out] = ClaudeClientAi::price($worst['model'], $worst['input_tokens']);

        return ($worst['input_tokens'] * $in + $worst['output_tokens'] * $out) / 10_000;
    }

    private function checkCall(User $user, string $callId, float $next): void
    {
        $left = (int) config('madad.MA-04d.ticket_cents') - $this->spent($user, [self::READING], $callId);
        $checks = $this->ofChecks($user, $callId);
        $call = MadadCall::acrossPeople()->find($callId);
        if ($next <= $left - $this->mostOfChecks($call, $checks)) {
            return;
        }
        // What was only set aside for its checks may come back with the relay's report.
        throw new NotRead('limit', later: ! self::isReported($call) && $next <= $left - $checks, asked: false);
    }

    /** The most that the checks of a call can have cost, of which [$reported] cents are booked. */
    private function mostOfChecks(?MadadCall $call, int $reported): int
    {
        return self::isReported($call) ? $reported : max($reported, $call->live_cents ?? (int) config('madad.MA-04d.ticket_cents'));
    }

    /** The relay reports with a delay, at the latest a day after the last ticket. Until then all that its tickets gave may be gone. */
    private static function isReported(?MadadCall $call): bool
    {
        return $call?->ticket_ends_at === null || $call->ticket_ends_at->lt(now()->subHours((int) config('madad.MA-13a.hours_late')));
    }

    private function countsAll(User $user, int $workspaceId): bool
    {
        return $this->month($user, $workspaceId)[1] === self::ALL;
    }

    /** @return array{0: int, 1: list<string>} how much, and what counts */
    private function month(User $user, int $workspaceId): array
    {
        $all = (array) config('madad.MA-04d.month_cents_all');
        $plan = (string) $this->plans->plan($workspaceId, $user->id)->key;

        return isset($all[$plan]) ? [(int) $all[$plan], self::ALL] : [(int) config('madad.MA-04d.month_cents'), self::DURING_CALLS];
    }

    /** What is held back for the calls of [$user] that go on. */
    private function held(User $user, ?string $exceptCall): int
    {
        $calls = fn (): Builder => CaptureSession::acrossPeople()->withTrashed()->select('id')->where('user_id', $user->id);

        return (int) MadadCall::acrossPeople()->where('user_id', $user->id)->when($exceptCall !== null, fn ($q) => $q->whereKeyNot($exceptCall))
            // The call goes on: its next ticket holds the same money, however long the app was away.
            ->where(fn ($q) => $q->whereIn('capture_session_id', $calls()->where('status', SessionStatus::Recording)->whereNull('deleted_at')
                ->where('created_at', '>', now()->subHours(CallTicket::MAX_CALL_HOURS)->subSeconds(CallTicket::STOPPED_SECONDS)))
                // It is over a moment ago: the relay hears it with its next question, and may spend until then.
                ->orWhere(fn ($q) => $q->where('ticket_ends_at', '>', now()->subSeconds(CallTicket::LEEWAY_SECONDS))
                    ->where(fn ($q) => $q->whereIn('capture_session_id', $calls()->where('updated_at', '>', now()->subSeconds(CallTicket::STOPPED_SECONDS)))
                        // Its recording was erased for good, nobody knows when: held until its ticket ends.
                        ->orWhereNotIn('capture_session_id', $calls()))))
            ->toBase()->selectRaw('coalesce(sum(held_cents + coalesce(translator_cents, 0)), 0) as cents')->value('cents');
    }

    /**
     * What was booked, a question on its way at its highest price: of one call since it began, or of [$user]'s month.
     *
     * @param  list<string>  $useCases
     */
    private function spent(User $user, array $useCases, ?string $callId = null): int
    {
        return self::cents((float) $this->booked($user->id, $useCases)
            ->when($callId !== null, fn ($q) => $q->where('capture_session_id', $callId), fn ($q) => $q->where('occurred_at', '>=', UsagePeriod::current($this->settings)['start']))
            ->sum('cost_usd'));
    }

    /**
     * @param  list<string>  $useCases
     * @return Builder<UsageLedgerEntry>
     */
    private function booked(int $userId, array $useCases): Builder
    {
        return UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $userId)->whereIn('use_case', $useCases)->where('billable', true);
    }

    private static function cents(float $usd): int
    {
        return (int) ceil(round(100 * $usd, 4));
    }
}
