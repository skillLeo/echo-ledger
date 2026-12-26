<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * The lock of a page's link. It opens by itself for 24 hours after it was sent; then it asks for the last four digits of the
 * phone. Five wrong tries: an hour's pause. Fifteen: the link stops for everybody. No clock inside: the time comes in, in
 * seconds, and what must be kept comes out (wrong, pauseUntil).
 */
final class Lock
{
    private const FREE = 24 * 60 * 60;

    private const PAUSE = 60 * 60;

    private const IN_A_ROW = 5;

    private const MOST = 15;

    /** @param  string  $last4  empty: nobody knows a phone of this person, and no digits open it */
    public function __construct(
        private readonly int $sentAt,
        #[\SensitiveParameter] private readonly string $last4,
        private int $wrong = 0,
        private int $pauseUntil = 0,
    ) {}

    /** @param  bool  $isKnown  this phone or computer has opened the link before */
    public function look(int $at, bool $isKnown = false): LockState
    {
        return match (true) {
            $this->wrong >= self::MOST => LockState::Stopped,
            $isKnown || $at - $this->sentAt <= self::FREE => LockState::Open,
            $at < $this->pauseUntil => LockState::Wait,
            default => LockState::Ask,
        };
    }

    public function tryDigits(#[\SensitiveParameter] string $digits, int $at): LockState
    {
        $now = $this->look($at);
        $digits = PageText::plainDigits($digits);
        // Three digits or none are no try: they tell nobody anything.
        if ($now !== LockState::Ask || preg_match('/^\d{4}$/D', $digits) !== 1) {
            return $now;
        }
        if (preg_match('/^\d{4}$/D', $this->last4) === 1 && hash_equals($this->last4, $digits)) {
            $this->wrong -= $this->wrong % self::IN_A_ROW; // the row of tries ends; the ones that led to a pause stay counted

            return LockState::Open;
        }
        $this->wrong++;
        if ($this->wrong % self::IN_A_ROW === 0) {
            $this->pauseUntil = $at + self::PAUSE;
        }

        return $this->look($at);
    }

    public function wrong(): int
    {
        return $this->wrong;
    }

    public function pauseUntil(): int
    {
        return $this->pauseUntil;
    }
}
