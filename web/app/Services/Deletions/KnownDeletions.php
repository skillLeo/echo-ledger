<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use Illuminate\Support\Carbon;

/** The list of deletions as it was put together after a restore (AfterRestore::known()). */
final readonly class KnownDeletions
{
    /**
     * @param  list<DeletionLine>  $lines  oldest first
     * @param  list<string>  $days  the days there is a file of (Ymd)
     * @param  list<string>  $problems  what could not be read
     */
    public function __construct(public array $lines, public array $days, public array $problems) {}

    /** @return list<DeletionLine> the lines from [$since] on; an earlier one was done before the copy was made */
    public function since(?int $since): array
    {
        return array_values(array_filter($this->lines, static fn (DeletionLine $line): bool => $since === null || $line->at >= $since));
    }

    /**
     * The days without a file, from the day before the backup to yesterday. The server the backup is from has one of that
     * first day; a new server, whose own list begins with today's as soon as its cron runs, has not.
     *
     * @param  int  $since  from when the list counts (RestoredCopy::$madeAt)
     * @return list<string> as 2026-12-25
     */
    public function missingDays(int $since): array
    {
        $missing = [];
        $have = array_flip($this->days);
        $first = Carbon::createFromTimestampUTC($since + RestoredCopy::MARGIN_SECONDS)->startOfDay()->subDay();
        for ($day = $first; $day->lt(now()->utc()->startOfDay()); $day->addDay()) {
            if (! isset($have[$day->format('Ymd')])) {
                $missing[] = $day->format('Y-m-d');
            }
        }

        return $missing;
    }
}
