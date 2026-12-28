<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\UsageLedgerEntry;
use App\Services\SettingsRepository;
use App\Services\Workspaces\TestWorkspaces;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The pages after a call in numbers, for the super admin: how many were made, sent, opened and answered on a day, how long the
 * answer took and what a page cost. It keeps the first time of each step beside the count of the month (PagesAMonth) and nothing
 * else: no name, no words, no sum of a page. A page that is taken back or whose project is deleted stays in the numbers.
 *
 * @phpstan-type Row array{pages: int, sent: int, opened: int, yes: int, changes: int, no: int, minutes: int|null, cents_a_page: float|null, reading_cents: float|null}
 * @phpstan-type Day array{day: string, pages: int, sent: int, opened: int, yes: int, changes: int, no: int, minutes: int|null, cents_a_page: float|null, reading_cents: float|null}
 */
final class PageNumbers
{
    public const DAYS = 30;

    /** What is paid for a page itself. The call is read for its project too, page or not, so that stands apart. */
    private const PAGE_COSTS = ['client_page_write', 'client_page_check', 'client_page_voice'];

    private const READING_COST = 'client_call_facts';

    private const TABLE = 'madad_pages_made';

    /** The presses that are counted, and where their first time stands. */
    private const STEPS = ['sent' => 'sent_at', 'opened' => 'opened_at', 'yes' => 'yes_at', 'changes' => 'changes_at', 'no' => 'no_at'];

    private const ANSWERS = ['yes', 'changes', 'no'];

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * Somebody pressed on the page [$pageId]. Only the other person opens and answers: what the owner writes down for them is no
     * answer here. It is counted once the press is saved, and a count that fails never costs anybody their press.
     */
    public static function pressed(string $pageId, string $what, int $at, bool $isByLink): void
    {
        $column = self::STEPS[$what] ?? null;
        if ($column === null || ($what !== 'sent' && ! $isByLink)) {
            return;
        }
        DB::afterCommit(static function () use ($pageId, $column, $at): void {
            try {
                DB::table(self::TABLE)->where('page_id', $pageId)->whereNull($column)->update([$column => Carbon::createFromTimestamp($at)]);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** @return list<Day> the last days in the console's time zone, the newest first */
    public function days(): array
    {
        [$pages, $page, $reading] = $this->read();
        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $day = Carbon::now($this->settings->displayTimezone())->startOfDay()->subDays($i)->toDateString();
            $days[] = ['day' => $day, ...$this->row($pages, $page[$day] ?? 0.0, $reading[$day] ?? [], $day)];
        }

        return $days;
    }

    /** @return Row all these days together */
    public function total(): array
    {
        [$pages, $page, $reading] = $this->read();

        return $this->row($pages, array_sum($page), array_merge(...array_values($reading)), null);
    }

    /**
     * @param  list<array<string, Carbon|null>>  $pages
     * @param  array<string, float>  $reading  US dollars for each call that was read
     * @param  string|null  $day  null for all of them
     * @return Row
     */
    private function row(array $pages, float $paid, array $reading, ?string $day): array
    {
        $isOn = fn (?Carbon $at): bool => $at !== null && ($day === null ? $at->gte($this->from()) : $at->toDateString() === $day);
        $count = static fn (string $step): int => count(array_filter($pages, static fn (array $page): bool => $isOn($page[$step])));
        $minutes = [];
        foreach ($pages as $page) {
            $answers = array_filter(array_map(static fn (string $what): ?Carbon => $page[self::STEPS[$what]], self::ANSWERS));
            $first = $answers === [] ? null : min($answers);
            if ($first !== null && $page['sent_at'] !== null && $isOn($first)) {
                $minutes[] = max(0, $page['sent_at']->diffInMinutes($first));
            }
        }
        $made = $count('made_at');

        return ['pages' => $made, 'sent' => $count('sent_at'), 'opened' => $count('opened_at'), 'yes' => $count('yes_at'), 'changes' => $count('changes_at'), 'no' => $count('no_at'),
            'minutes' => $minutes === [] ? null : (int) round((float) collect($minutes)->median()),
            'cents_a_page' => $made === 0 ? null : 100 * $paid / $made,
            'reading_cents' => $reading === [] ? null : 100 * array_sum($reading) / count($reading)];
    }

    /**
     * @return array{list<array<string, Carbon|null>>, array<string, float>, array<string, array<string, float>>} the pages with their
     *                                                                                                            times, US dollars for pages by day, and for the reading of each call by the day its page was made
     */
    private function read(): array
    {
        $zone = $this->settings->displayTimezone();
        $from = $this->from()->utc();
        $times = ['made_at', ...array_values(self::STEPS)];
        // A page that was made earlier counts on the day it was answered.
        $rows = TestWorkspaces::leaveOut(DB::table(self::TABLE), 'workspace_id')
            ->where(static function (Builder $any) use ($times, $from): void {
                foreach ($times as $time) {
                    $any->orWhere($time, '>=', $from);
                }
            })->get(['capture_session_id', ...$times]);
        $local = static fn (string $at): Carbon => Carbon::parse($at, 'UTC')->setTimezone($zone);
        $pages = array_values($rows->map(static fn (object $row): array => array_map(static fn (string $time): ?Carbon => $row->{$time} === null ? null : $local($row->{$time}), array_combine($times, $times)))->all());

        $ledger = static fn () => TestWorkspaces::leaveOut(UsageLedgerEntry::query()->withoutGlobalScopes(), 'workspace_id')->toBase();
        $page = [];
        foreach ($ledger()->whereIn('use_case', self::PAGE_COSTS)->where('occurred_at', '>=', $from)->get(['capture_session_id', 'occurred_at', 'cost_usd'])->chunk(500) as $some) {
            $madeAt = DB::table(self::TABLE)->whereIn('capture_session_id', $some->pluck('capture_session_id')->filter()->unique()->values()->all())->pluck('made_at', 'capture_session_id');
            foreach ($some as $paid) {
                // On the day of its page, also when it was paid after midnight. A try that gave no page counts on its own day.
                $at = $local($madeAt[$paid->capture_session_id ?? ''] ?? $paid->occurred_at);
                if ($at->gte($from)) {
                    $page[$at->toDateString()] = ($page[$at->toDateString()] ?? 0.0) + (float) $paid->cost_usd;
                }
            }
        }
        $made = $rows->filter(static fn (object $row): bool => Carbon::parse($row->made_at, 'UTC')->gte($from))->pluck('made_at', 'capture_session_id');
        $reading = [];
        foreach ($made->keys()->chunk(500) as $calls) {
            foreach ($ledger()->where('use_case', self::READING_COST)->whereIn('capture_session_id', $calls->all())->get(['capture_session_id', 'cost_usd']) as $paid) {
                $day = $local($made[$paid->capture_session_id])->toDateString();
                $reading[$day][$paid->capture_session_id] = ($reading[$day][$paid->capture_session_id] ?? 0.0) + (float) $paid->cost_usd;
            }
        }

        return [$pages, $page, $reading];
    }

    /** The beginning of the first day that is shown. */
    private function from(): Carbon
    {
        return Carbon::now($this->settings->displayTimezone())->startOfDay()->subDays(self::DAYS - 1);
    }
}
