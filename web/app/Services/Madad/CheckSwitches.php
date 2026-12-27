<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\MadadCall;
use App\Models\MadadCheckNumber;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Setting;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Which checks speak during calls, and for whom (docs/MADAD_API.md, "MM-07a"). A check that was wrong too often goes off for
 * new people by a rule: they do not get to know it as something that cries wolf, and nobody loses a check they had. The super
 * admin can switch one off for everybody at once, and on again. The next ticket of a call names what is off (CallTicket).
 *
 * This only ever makes Madad quieter. No check is switched on here that was not on, and none comes back by itself.
 */
final class CheckSwitches
{
    /** For each check that is not simply on: `off` (since when) and `by`, or `from`: the week the rule counts it from again. */
    public const SETTING = 'madad.checks';

    /**
     * "Not sure I heard this" is never off. The recording app makes this card, so no ticket keeps it back, and without it a number
     * that two ears heard differently would look sure.
     */
    public const ALWAYS_ON = [7];

    public const BY_HAND = 'hand';

    public const BY_RULE = 'rule';

    public function __construct(private readonly SettingsRepository $settings, private readonly AuditLog $audit) {}

    /** @return list<int> the checks that are off for [$user], in order */
    public function offFor(User $user): array
    {
        $off = array_filter($this->states(), fn (array $state): bool => isset($state['off']));
        $byRule = array_filter($off, fn (array $state): bool => ($state['by'] ?? null) === self::BY_RULE);
        if ($byRule !== []) {
            // Who had a call with checks before a check went off keeps it.
            $first = self::firstCall($user);
            $off = array_filter($off, fn (array $state): bool => ($state['by'] ?? null) !== self::BY_RULE || $first === null || $first->gte(Carbon::parse($state['off'])));
        }
        $checks = array_keys($off);
        sort($checks);

        return $checks;
    }

    /**
     * When [$user] had their first call with checks. A call's row goes with its recording, so the ledger is asked too: what a
     * call cost stays there for more than a year (UsageLedgerEntry::RETENTION_DAYS).
     */
    private static function firstCall(User $user): ?Carbon
    {
        $first = array_filter([
            MadadCall::acrossPeople()->where('user_id', $user->id)->min('created_at'),
            UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $user->id)->where('use_case', CallTicket::USE_CASE)->min('occurred_at'),
        ]);

        return $first === [] ? null : Carbon::parse(min($first));
    }

    /**
     * Switches off, for new people, every check that is proven to be wrong too often. Once a day, at midnight (UTC): done at
     * the moment of somebody's "wrong", the activity log would say when that call was.
     */
    public function look(): void
    {
        foreach ($this->sums(forTheRule: true) as $check => $sum) {
            if (! isset($this->states()[$check]['off']) && self::tooOftenWrong($sum['shown'], $sum['wrong'], $sum['calls_wrong'])) {
                $this->switchOff($check, self::BY_RULE, "{$sum['wrong']} of {$sum['shown']} cards were wrong, in {$sum['calls_wrong']} calls or more");
            }
        }
    }

    /**
     * Whether it is proven (the exact 95% range) that more than 1 in 20 of the cards that were [$shown] were [$wrong], and not
     * only one angry person says so: of these [$calls] a person has one a week at most, and the rule looks at fewer weeks than
     * it needs calls (CallNumbers::firstThisWeek).
     */
    public static function tooOftenWrong(int $shown, int $wrong, int $calls): bool
    {
        $range = ExactShare::range(min($wrong, $shown), $shown);

        return $range !== null && $range[0] > (float) config('madad.MM-07a.most_wrong_percent') && $calls >= (int) config('madad.MM-07a.calls_wrong');
    }

    /** Off for everybody (by hand), or for new people only (by the rule). */
    public function switchOff(int $check, string $by = self::BY_HAND, string $why = ''): void
    {
        if (in_array($check, self::ALWAYS_ON, true)) {
            return;
        }
        if (! $this->change($check, ['off' => now()->toAtomString(), 'by' => $by], onlyWhenOn: $by === self::BY_RULE)) {
            return; // switched off by hand a moment ago: for everybody, which the rule may not make less
        }
        $this->audit->record('settings_changed', null, null, self::name($check).' is off '.($by === self::BY_RULE ? 'for new people' : 'for everybody').($why === '' ? '' : ': '.$why));
    }

    /**
     * On again, for everybody. What made it go off is still in the weeks that the rule looks at, so for this check the rule
     * begins again with the next week.
     */
    public function switchOn(int $check): void
    {
        $this->change($check, ['from' => CallNumbers::week(now()->addWeek())]);
        $this->audit->record('settings_changed', null, null, self::name($check).' is on again');
    }

    /**
     * @param  array<string, string>  $state
     * @return bool false when [$onlyWhenOn] and the check is off already
     */
    private function change(int $check, array $state, bool $onlyWhenOn = false): bool
    {
        $changed = DB::transaction(function () use ($check, $state, $onlyWhenOn): bool {
            Setting::query()->insertOrIgnore(['key' => self::SETTING, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            $row = Setting::query()->where('key', self::SETTING)->lockForUpdate()->firstOrFail();
            $states = (array) $row->value;
            if ($onlyWhenOn && isset($states[$check]['off'])) {
                return false;
            }

            return $row->update(['value' => [$check => $state] + $states]);
        }, attempts: 3);
        $this->settings->flush();

        return $changed;
    }

    /** @return array<int, array<string, string>> */
    private function states(): array
    {
        return array_diff_key(array_filter((array) $this->settings->get(self::SETTING, []), is_array(...)), array_flip(self::ALWAYS_ON));
    }

    /** "Check 4, That day is a day off" */
    private static function name(int $check): string
    {
        return "Check {$check}, ".config("madad.MM-07a.checks.{$check}").',';
    }

    /**
     * For the page: a row for each check, over the weeks the rule looks at. The languages in which it was wrong stand beside
     * the sum, because a sum hides the one language in which it is wrong.
     *
     * @return array<int, array{check: int, name: string, shown: int, wrong: int, calls_wrong: int, range: array{float, float}|null, languages: list<string>, held: list<string>, tried: array{good: int, wrong: int}|null, off: Carbon|null, by: string|null, from: Carbon|null}>
     */
    public function report(): array
    {
        $held = DB::table('madad_quiet_numbers')->where('week', '>=', self::since())->groupBy('check', 'rule')
            ->selectRaw('`check`, rule, SUM(times) AS times')->orderByDesc('times')->orderBy('rule')->get()->groupBy('check');
        $names = (array) config('madad.MA-13a.languages');
        $tried = TryNumbers::since(self::since());
        $report = [];
        foreach ($this->sums() as $check => $sum) {
            $state = $this->states()[$check] ?? [];
            $report[$check] = [
                'check' => $check, 'name' => (string) config("madad.MM-07a.checks.{$check}"),
                'shown' => $sum['shown'], 'wrong' => $sum['wrong'], 'calls_wrong' => $sum['calls_wrong'],
                'range' => ExactShare::range(min($sum['wrong'], $sum['shown']), $sum['shown']),
                'languages' => array_map(fn (string $language): string => $names[$language].' '.$sum['languages'][$language], array_keys($sum['languages'])),
                'held' => self::held($held[$check] ?? collect()),
                'tried' => $tried[$check] ?? null,
                'off' => isset($state['off']) ? Carbon::parse($state['off']) : null, 'by' => $state['by'] ?? null, 'from' => isset($state['from']) ? Carbon::parse($state['from']) : null,
            ];
        }

        return $report;
    }

    /** @return list<string> what held numbers back before any check looked at them, the most frequent first */
    public function heldBefore(): array
    {
        return self::held(DB::table('madad_quiet_numbers')->where('week', '>=', self::since())->where('check', 0)->groupBy('rule')
            ->selectRaw('rule, SUM(times) AS times')->orderByDesc('times')->orderBy('rule')->get());
    }

    /** @return array{good: int, wrong: int}|null what people said about tried sentences for which no check spoke */
    public function triedInSilence(): ?array
    {
        return TryNumbers::since(self::since())[TryNumbers::NO_CHECK] ?? null;
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return list<string> "a range 12", the three most frequent
     */
    private static function held(Collection $rows): array
    {
        return $rows->take(3)->map(fn (stdClass $row): string => config("madad.MM-07a.rules.{$row->rule}", $row->rule).' '.number_format((int) $row->times))->values()->all();
    }

    /** The Monday from which the rule looks: this week and the ones before it. */
    private static function since(): string
    {
        return CallNumbers::week(now()->subWeeks((int) config('madad.MM-07a.weeks') - 1));
    }

    /**
     * What each check did in these weeks; [$forTheRule] only what counts for it after somebody switched the check on again.
     *
     * @return array<int, array{shown: int, wrong: int, calls_wrong: int, languages: array<string, string>}>
     */
    private function sums(bool $forTheRule = false): array
    {
        $rows = MadadCheckNumber::query()->where('week', '>=', self::since())->orderBy('language')->get()->groupBy('check');
        $sums = [];
        foreach (array_keys((array) config('madad.MM-07a.checks')) as $check) {
            $from = $forTheRule ? ($this->states()[$check]['from'] ?? '') : '';
            $of = ($rows[$check] ?? collect())->filter(fn (MadadCheckNumber $n): bool => $n->week->toDateString() >= $from);
            $sums[$check] = [
                'shown' => (int) $of->sum('shown'), 'wrong' => (int) $of->sum('wrong'), 'calls_wrong' => (int) $of->sum('calls_wrong'),
                'languages' => $of->groupBy('language')->filter(fn (Collection $l): bool => $l->sum('wrong') > 0)
                    ->map(fn (Collection $l): string => $l->sum('wrong').' of '.$l->sum('shown'))->all(),
            ];
        }

        return $sums;
    }
}
