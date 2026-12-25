<?php

namespace App\Services\Madad;

use Carbon\CarbonImmutable;

/**
 * The answer of SaidDay: one day, a span of days, two readings (the checks stay quiet then), or unclear. Days are
 * counted from 1 January 1970, without an hour or a zone.
 */
final readonly class SaidWhen
{
    /**
     * @param  list<array{0: int, 1: int}>  $spans  first and last day; none: unclear, two: both can be meant
     * @param  bool  $expected  it follows the moon, which may move it by a day
     * @param  bool  $open  "after Eid", "from Monday": the first day it can be, with no last one
     * @param  bool  $past  "last Friday": all of it lies before the day of the call
     */
    public function __construct(public array $spans = [], public bool $expected = false, public bool $open = false, public bool $past = false) {}

    /** `day`, `days`, `either` or `unclear`. */
    public function kind(): string
    {
        return match (count($this->spans)) {
            1 => $this->spans[0][0] === $this->spans[0][1] ? 'day' : 'days',
            2 => 'either',
            default => 'unclear',
        };
    }

    /**
     * The last day that fits the words, so "not kept" never comes too early. Null when it is unclear, when two readings
     * are possible, when the words have no last day ("after Eid"), and when the day is over: nobody promises last Friday.
     * A day of the moon may come one day later.
     */
    public function lastMoment(): ?CarbonImmutable
    {
        return count($this->spans) === 1 && ! $this->open && ! $this->past ? self::date($this->spans[0][1] + ($this->expected ? 1 : 0)) : null;
    }

    /** @return list<array{0: string, 1: string}> the readings as dates */
    public function days(): array
    {
        return array_map(static fn (array $s): array => [self::date($s[0])->toDateString(), self::date($s[1])->toDateString()], $this->spans);
    }

    public static function date(int $day): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC($day * 86400);
    }
}
