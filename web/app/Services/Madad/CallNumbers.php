<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\MadadCall;
use App\Models\MadadNumber;
use App\Models\MadadScreenNumber;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Workspaces\TestWorkspaces;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How well the engines hear the calls, and what that costs (docs/MADAD_API.md, "MA-13a"). The relay sends what a call used
 * in parts: known words and whole numbers, nothing else. A part is counted in the week's table, which names nobody, and its
 * money goes into the usage ledger of the person whose call it is, both or neither, and once however often it comes.
 */
final class CallNumbers
{
    /** What the relay may count, and the highest each may be in one row of one part. */
    public const COUNTS = [
        'asked' => 10_000, 'right' => 10_000, 'wrong' => 10_000, 'tries' => 10_000,
        ...self::NO_ANSWER,
        'within_1200' => 10_000, 'within_2500' => 10_000, 'within_6000' => 10_000,
        'sound_ms' => 86_400_000, 'cost_micro_usd' => 5_000_000,
    ];

    /** Why a clip got no answer. The relay's rarer reasons (switched off, too short, …) count as `other`. */
    public const NO_ANSWER = [
        'no_timeout' => 10_000, 'no_rate_limited' => 10_000, 'no_auth' => 10_000, 'no_refused' => 10_000, 'no_network' => 10_000,
        'no_bad_answer' => 10_000, 'no_cannot_tell' => 10_000, 'no_other' => 10_000,
    ];

    /** What the person saw of the key facts of a language, and the highest each may be in one part. */
    public const SCREEN = [
        'clear' => 10_000, 'marked' => 10_000, 'question' => 10_000, 'unchecked' => 10_000, 'clear_checked' => 10_000, 'clear_wrong' => 10_000,
        'red_lines' => 10_000, 'red_gone_6000' => 10_000, 'speech_ms' => 86_400_000,
    ];

    /** What people did with the cards of one check, and the highest each may be in one part. */
    public const CARDS = [
        'shown' => 1_000, 'not_important' => 1_000, 'wrong' => 1_000, 'closed' => 1_000, 'answered' => 1_000, 'expired' => 1_000, 'taken_back' => 1_000,
    ];

    /** How often a rule held a card back; with check 0 a number, before any check looked at it. */
    public const QUIET = ['times' => 10_000];

    public const MAX_ROWS = 100;

    public const MAX_PARTS = 100_000;

    public function __construct(private readonly CallRights $rights) {}

    /**
     * Counts one part of a call and books its money. A call of our own test account is booked and not counted.
     *
     * @param  mixed  $body  what the relay sent, as it was sent
     * @return bool false when this part was counted before
     */
    public function take(mixed $body): bool
    {
        [$callId, $part, $rows, $screen, $checks, $quiet] = self::read($body);
        $call = $this->call($callId);
        if (self::ledger($call)->where('report_id', self::reportId($callId, $part))->exists()) {
            return false;
        }
        try {
            DB::transaction(function () use ($call, $callId, $part, $rows, $screen, $checks, $quiet): void {
                $this->book($call, $callId, $part, $rows);
                if (TestWorkspaces::has($call->workspace_id)) {
                    return;
                }
                $checks = self::onceInTheCall($call, $checks); // before the weeks, so two parts of a call never wait for each other
                self::count($rows, $screen, now());
                self::add('madad_check_numbers', ['language', 'check'], $checks, now());
                self::add('madad_quiet_numbers', ['language', 'check', 'rule'], $quiet, now());
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            return false; // the same part, sent twice at the same moment: the other one counted it
        }

        return true;
    }

    /**
     * Adds to the week of [$at]. For the relay's parts, and for the comparison after a call, which adds `final_checked` and
     * `final_same` to an engine that was heard in the call, and `clear_checked` and `clear_wrong` to its language.
     *
     * @param  list<array<string, string|int>>  $rows  language, engine, job and counts
     * @param  list<array<string, string|int>>  $screen  language and counts
     */
    public static function count(array $rows, array $screen, Carbon $at): void
    {
        self::add('madad_numbers', ['language', 'engine', 'job'], $rows, $at);
        self::add('madad_screen_numbers', ['language'], $screen, $at);
    }

    /**
     * Adds to [$rows] the calls: a call counts once for a check that came in it, and once for one that was called wrong in it,
     * however many parts it has. Its own row remembers that. For the second a person counts once a week, whatever number of
     * calls they have: nobody makes a check look wrong to many. Of more than a few 'wrong' for one check in one part only
     * those few count: nobody fills the table by tapping.
     *
     * @param  list<array<string, string|int>>  $rows
     * @return list<array<string, string|int>>
     */
    private static function onceInTheCall(MadadCall $call, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $own = MadadCall::acrossPeople()->whereKey($call->capture_session_id)->lockForUpdate()->first();
        [$came, $wrong] = [(int) $own?->checks_came, (int) $own?->checks_wrong];
        usort($rows, fn (array $a, array $b): int => $a['check'] <=> $b['check']); // always in the same order, as in add()
        $left = array_fill(1, 9, (int) config('madad.MM-07a.wrong_in_a_part'));
        foreach ($rows as $at => $row) {
            $check = (int) $row['check'];
            $bit = 1 << ($check - 1);
            $counted = min((int) $row['wrong'], $left[$check]);
            $left[$check] -= $counted;
            $rows[$at] = [...$row, 'wrong' => $counted, 'calls' => (int) ($row['shown'] > 0 && ($came & $bit) === 0), 'calls_wrong' => (int) ($counted > 0 && ($wrong & $bit) === 0 && self::firstThisWeek($call->user_id, $check))];
            $came |= $row['shown'] > 0 ? $bit : 0;
            $wrong |= $counted > 0 ? $bit : 0;
        }
        MadadCall::acrossPeople()->whereKey($call->capture_session_id)->toBase()->update(['checks_came' => $came, 'checks_wrong' => $wrong]);

        return $rows;
    }

    /**
     * Whether this is the first time this week that [$userId] calls the check wrong, and marks that they did. The mark is a
     * keyed hash: it leads to nobody, and it goes when the week is over. It is written together with the counts, so a part that
     * failed leaves none, and a deploy, which empties the cache, takes none away.
     */
    private static function firstThisWeek(int $userId, int $check): bool
    {
        $week = self::week(now());

        return DB::table('madad_check_marks')->insertOrIgnore([
            'mark' => hash_hmac('sha256', "madad-check|{$userId}|{$check}|{$week}", (string) config('app.key')), 'week' => $week,
        ]) === 1;
    }

    /**
     * Forgets who called a check wrong as soon as nothing needs it any more: the marks of the weeks that are over, and what
     * stands in a call's own row beside its person, once the call is too late for another part (call() refuses it then). The
     * row's `updated_at` stays as it was.
     */
    public static function forgetMarks(): void
    {
        DB::table('madad_check_marks')->where('week', '<', self::week(now()))->delete();
        MadadCall::acrossPeople()->where('ticket_ends_at', '<', now()->subHours((int) config('madad.MA-13a.hours_late')))
            ->where(fn ($q) => $q->where('checks_came', '!=', 0)->orWhere('checks_wrong', '!=', 0))
            ->toBase()->update(['checks_came' => 0, 'checks_wrong' => 0]);
    }

    /**
     * @param  list<string>  $names  what a row of the table is about, beside its week
     * @param  list<array<string, string|int>>  $rows
     */
    private static function add(string $table, array $names, array $rows, Carbon $at): void
    {
        $week = self::week($at);
        $sums = [];
        foreach ($rows as $row) {
            $key = ['week' => $week, ...array_intersect_key($row, array_flip($names))];
            $sum = $sums[implode('|', $key)] ?? ['key' => $key, 'counts' => []];
            foreach (array_diff_key($row, $key) as $name => $count) {
                $sum['counts'][$name] = ($sum['counts'][$name] ?? 0) + (int) $count;
            }
            $sums[implode('|', $key)] = $sum;
        }
        ksort($sums); // always in the same order, so two parts at the same moment never wait for each other
        foreach ($sums as ['key' => $key, 'counts' => $counts]) {
            DB::table($table)->insertOrIgnore($key);
            $counts = array_filter($counts);
            if ($counts !== []) {
                DB::table($table)->where($key)->incrementEach($counts);
            }
        }
    }

    /** The Monday of [$at]'s week, as the table has it. */
    public static function week(Carbon $at): string
    {
        return $at->copy()->utc()->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    /**
     * One week for the page, with the week before beside it: each language on its own, in the config's order, with what
     * people saw and a line for each engine and job. There is no line for all languages together, and none may be added: an
     * average hides the language that is heard badly.
     *
     * `before` is the same row a week earlier, null when there was none; a language has it when anything of it was counted
     * then. `change` says of a rate 'better' or 'worse', and null when the difference can be chance.
     *
     * @return list<array{language: string, name: string, before: bool, screen: array<string, mixed>|null, lines: list<array<string, mixed>>}>
     */
    public static function report(string $week): array
    {
        $before = self::inWeek(Carbon::parse($week, 'UTC')->subWeek()->toDateString());
        $report = [];
        foreach (self::inWeek($week) as $language => $now) {
            $was = $before[$language] ?? null;
            $lines = [];
            foreach ($now['lines'] as $key => $line) {
                $lines[] = [...$line, 'before' => $old = $was['lines'][$key] ?? null, 'change' => $old === null ? [] : [
                    'right' => self::change([$line['right'], $line['right'] + $line['wrong']], [$old['right'], $old['right'] + $old['wrong']]),
                    'quick' => self::change([$line['within'][2500], $line['tries']], [$old['within'][2500], $old['tries']]),
                    'answered' => self::change([$line['tries'] - array_sum($line['silent']), $line['tries']], [$old['tries'] - array_sum($old['silent']), $old['tries']]),
                    'final' => self::change([$line['final_same'], $line['final_checked']], [$old['final_same'], $old['final_checked']]),
                ]];
            }
            [$screen, $old] = [$now['screen'], $was['screen'] ?? null];
            $report[] = [...$now, 'before' => $was !== null, 'lines' => $lines, 'screen' => $screen === null ? null : [...$screen, 'before' => $old, 'change' => $old === null ? [] : [
                'unmarked' => self::change([$screen['checked'] - $screen['wrong'], $screen['checked']], [$old['checked'] - $old['wrong'], $old['checked']]),
                'red_gone' => self::change([$screen['red_gone'], $screen['red_lines']], [$old['red_gone'], $old['red_lines']]),
            ]]];
        }

        return $report;
    }

    /**
     * Whether a rate got better or worse: only when the two ranges in which the true ones lie do not touch. With few facts a
     * large difference is chance.
     *
     * @param  array{int, int}  $now  so many good ones, of so many
     * @param  array{int, int}  $before
     */
    private static function change(array $now, array $before): ?string
    {
        [$now, $before] = [ExactShare::range(...$now), ExactShare::range(...$before)];

        return match (true) {
            $now === null || $before === null => null,
            $now[0] > $before[1] => 'better',
            $now[1] < $before[0] => 'worse',
            default => null,
        };
    }

    /**
     * One week by language, and in it the lines by job and engine, all in the config's order.
     *
     * @return array<string, array{language: string, name: string, screen: array<string, mixed>|null, lines: array<string, array<string, mixed>>}>
     */
    private static function inWeek(string $week): array
    {
        $lines = MadadNumber::query()->whereDate('week', $week)->get()->groupBy('language');
        $screens = MadadScreenNumber::query()->whereDate('week', $week)->get()->keyBy('language');
        $jobs = (array) config('madad.MA-13a.jobs');
        $engines = (array) config('madad.MA-13a.engines');
        $all = [];
        foreach ((array) config('madad.MA-13a.languages') as $language => $name) {
            if (! isset($lines[$language]) && ! isset($screens[$language])) {
                continue;
            }
            $all[(string) $language] = [
                'language' => (string) $language,
                'name' => (string) $name,
                'screen' => isset($screens[$language]) ? self::seen($screens[$language]) : null,
                'lines' => ($lines[$language] ?? collect())
                    ->sortBy(fn (MadadNumber $n): string => sprintf('%03d|%03d', array_search($n->job, array_keys($jobs), true), array_search($n->engine, array_keys($engines), true)))
                    ->mapWithKeys(fn (MadadNumber $n): array => ["{$n->job}|{$n->engine}" => self::line($n, $jobs, $engines)])->all(),
            ];
        }

        return $all;
    }

    /** @return array<string, mixed> */
    private static function seen(MadadScreenNumber $n): array
    {
        return [
            'clear' => $n->clear, 'marked' => $n->marked, 'question' => $n->question, 'unchecked' => $n->unchecked,
            'share' => self::share($n->clear_checked - $n->clear_wrong, $n->clear_wrong), 'checked' => $n->clear_checked, 'wrong' => $n->clear_wrong,
            'red_lines' => $n->red_lines, 'red_gone' => $n->red_gone_6000, 'minutes' => $n->speech_ms / 60_000,
        ];
    }

    /**
     * @param  array<string, string>  $jobs
     * @param  array<string, array{name: string, provider: string}>  $engines
     * @return array<string, mixed>
     */
    private static function line(MadadNumber $n, array $jobs, array $engines): array
    {
        $silent = [];
        foreach (array_keys(self::NO_ANSWER) as $reason) {
            $silent[substr($reason, 3)] = (int) $n->getAttribute($reason);
        }

        return [
            'engine' => $engines[$n->engine]['name'] ?? $n->engine, 'job' => $jobs[$n->job] ?? $n->job,
            'asked' => $n->asked, 'right' => $n->right, 'wrong' => $n->wrong, 'unknown' => max(0, $n->asked - $n->right - $n->wrong),
            'share' => self::share($n->right, $n->wrong),
            'tries' => $n->tries, 'silent' => array_filter($silent),
            'within' => [1200 => $n->within_1200, 2500 => $n->within_2500, 6000 => $n->within_6000],
            'seconds' => $n->sound_ms / 1000, 'cost_usd' => $n->cost_micro_usd / 1_000_000,
            'final_checked' => $n->final_checked, 'final_same' => $n->final_same,
        ];
    }

    /**
     * The percentage that was right, of how many, its 95% range, and whether that proves at most 1 in 100 wrong.
     *
     * @return array{of: int, percent: float|null, range: array{float, float}|null, most_wrong: float|null, proven: bool}
     */
    private static function share(int $right, int $wrong): array
    {
        $of = $right + $wrong;

        return ['of' => $of, 'percent' => $of > 0 ? 100 * $right / $of : null, 'range' => ExactShare::range($right, $of), 'most_wrong' => ExactShare::mostWrong($wrong, $of), 'proven' => ExactShare::proven($wrong, $of)];
    }

    /** `checks/{call}/{part}`: the `/` keeps the apps from claiming one, and the same part cannot be booked twice. */
    public static function reportId(string $callId, int $part): string
    {
        return "checks/{$callId}/{$part}";
    }

    /**
     * The call, its part and its rows, or 422. A refusal names the row and the field only by names this class knows: what was
     * sent instead stands in no answer and no log.
     *
     * @return array{string, int, list<array<string, string|int>>, list<array<string, string|int>>, list<array<string, string|int>>, list<array<string, string|int>>}
     */
    private static function read(mixed $body): array
    {
        if (! is_array($body) || array_diff_key($body, ['call' => 0, 'part' => 0, 'rows' => 0, 'screen' => 0, 'checks' => 0, 'quiet' => 0]) !== []) {
            throw self::refused('The body holds call, part, rows, screen, checks and quiet, and nothing else.');
        }
        $callId = $body['call'] ?? null;
        if (! is_string($callId) || preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/iD', $callId) !== 1) {
            throw self::refused('call is the id of a recording.');
        }
        $part = $body['part'] ?? null;
        if (! is_int($part) || $part < 1 || $part > self::MAX_PARTS) {
            throw self::refused('part is a whole number from 1.');
        }
        $known = fn (string $list, string $card = 'MA-13a'): array => array_keys((array) config("madad.{$card}.{$list}"));
        $language = ['language' => $known('languages')];
        $rows = self::rows('rows', $body['rows'] ?? [], $language + ['engine' => $known('engines'), 'job' => $known('jobs')], self::COUNTS);
        $screen = self::rows('screen', $body['screen'] ?? [], $language, self::SCREEN);
        $checks = self::rows('checks', $body['checks'] ?? [], $language + ['check' => $known('checks', 'MM-07a')], self::CARDS);
        $quiet = self::rows('quiet', $body['quiet'] ?? [], $language + ['check' => [0, ...$known('checks', 'MM-07a')], 'rule' => $known('rules', 'MM-07a')], self::QUIET);
        if ([...$rows, ...$screen, ...$checks, ...$quiet] === []) {
            throw self::refused('There is nothing to count.');
        }
        foreach ($rows as $at => $row) {
            if ($row['asked'] < $row['right'] + $row['wrong']) {
                throw self::refused('rows '.($at + 1).': more facts are right or wrong than were asked.');
            }
            $answers = $row['tries'] - array_sum(array_intersect_key($row, self::NO_ANSWER));
            if ($row['within_1200'] > $row['within_2500'] || $row['within_2500'] > $row['within_6000'] || $row['within_6000'] > $answers) {
                throw self::refused('rows '.($at + 1).': more answers than tries.');
            }
        }
        foreach ($screen as $at => $row) {
            if ($row['clear_wrong'] > $row['clear_checked'] || $row['red_gone_6000'] > $row['red_lines']) {
                throw self::refused('screen '.($at + 1).': a part is larger than its whole.');
            }
        }

        return [strtolower($callId), $part, $rows, $screen, $checks, $quiet];
    }

    /**
     * @param  array<string, list<string|int>>  $names  field => what may stand in it
     * @param  array<string, int>  $counts  field => the highest it may be
     * @return list<array<string, string|int>> every field of every row
     */
    private static function rows(string $list, mixed $rows, array $names, array $counts): array
    {
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            throw self::refused("{$list} is a list of at most ".self::MAX_ROWS.' rows.');
        }
        $read = [];
        foreach ($rows as $at => $row) {
            $no = $list.' '.($at + 1);
            if (! is_array($row) || array_diff_key($row, $names, $counts) !== []) {
                throw self::refused("{$no} has a field that is not known.");
            }
            $new = [];
            foreach ($names as $field => $known) {
                $word = $row[$field] ?? null;
                if (! in_array($word, $known, true)) {
                    throw self::refused("{$no}: {$field} is not on the list.");
                }
                $new[$field] = $word;
            }
            foreach ($counts as $field => $most) {
                $count = $row[$field] ?? 0;
                if (! is_int($count) || $count < 0 || $count > $most) {
                    throw self::refused("{$no}: {$field} is a whole number from 0 to {$most}.");
                }
                $new[$field] = $count;
            }
            $read[] = $new;
        }

        return $read;
    }

    private static function refused(string $why): ApiError
    {
        return new ApiError(422, 'validation_failed', $why);
    }

    /**
     * The call the relay names: one that got a ticket. The rights must still be on for its person, or its last ticket still
     * run: what was spent before somebody turned them off is booked. A day after its last ticket a call takes no more.
     */
    private function call(string $callId): MadadCall
    {
        $call = MadadCall::acrossPeople()->find($callId);
        $user = $call instanceof MadadCall ? User::query()->find($call->user_id) : null;
        $ended = $call?->ticket_ends_at;
        if ($call === null || $user === null || $ended === null || $ended->lt(now()->subHours((int) config('madad.MA-13a.hours_late')))
            || ($ended->lt(now()->subSeconds(CallTicket::LEEWAY_SECONDS)) && $this->rights->switchedOn($user, $call->workspace_id) === [])) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }

        return $call;
    }

    /**
     * The part's money in the person's ledger, a row for each company, and one more for its translations when the call has money of its
     * own for them. Whose call it is comes from the server's own row. A part without money has its one row too, for that row is what makes a part count once.
     *
     * @param  list<array<string, string|int>>  $rows
     */
    private function book(MadadCall $call, string $callId, int $part, array $rows): void
    {
        $engines = (array) config('madad.MA-13a.engines'); // read whole: an engine's id has dots, which a config path splits at
        $companies = [];
        foreach ($rows as $row) {
            $has_purse = $row['job'] === 'translation' && $call->translator_cents !== null;
            $company = ($has_purse ? CallTicket::TRANSLATOR : CallTicket::USE_CASE).' '.$engines[$row['engine']]['provider'];
            $companies[$company]['cost'] = ($companies[$company]['cost'] ?? 0) + (int) $row['cost_micro_usd'];
            $companies[$company]['sound'] = ($companies[$company]['sound'] ?? 0) + (int) $row['sound_ms'];
            $companies[$company]['engines'][$row['engine']] = true;
        }
        ksort($companies);
        $paid = array_filter($companies, fn (array $c): bool => $c['cost'] > 0)
            ?: (array_slice($companies, 0, 1) ?: [CallTicket::USE_CASE.' soniox' => ['cost' => 0, 'sound' => 0, 'engines' => []]]);
        // Erased for good meanwhile: the money is booked all the same, without the recording and its device.
        $recording = CaptureSession::acrossPeople()->withTrashed()->find($callId, ['id', 'device_id']);
        $id = self::reportId($callId, $part);
        $n = 0;
        foreach ($paid as $company => $spent) {
            [$use_case, $provider] = explode(' ', $company, 2);
            UsageLedgerEntry::query()->create([
                'workspace_id' => $call->workspace_id,
                'user_id' => $call->user_id,
                'device_id' => $recording?->device_id,
                'capture_session_id' => $recording?->id,
                'report_id' => ++$n === 1 ? $id : "{$id}/{$n}",
                'source' => UsageLedgerEntry::SOURCE_SERVER,
                'use_case' => $use_case,
                'provider' => $provider,
                'model' => count($spent['engines']) === 1 ? (string) array_key_first($spent['engines']) : null,
                'duration_ms' => $spent['sound'],
                'channels' => 1,
                // The checks take no minutes of the person's plan: their month is counted in money (CallTicket::left).
                'billed_ms' => 0,
                'unit_price_usd' => 0,
                'cost_usd' => $spent['cost'] / 1_000_000,
                'billable' => true,
                'occurred_at' => now(),
            ]);
        }
    }

    /** @return Builder<UsageLedgerEntry> */
    private static function ledger(MadadCall $call): Builder
    {
        return UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $call->user_id);
    }
}
