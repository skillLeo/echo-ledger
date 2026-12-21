<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Models\AssistSession;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The suggestion on the card, shared by the requests of one HTTP-mode session (docs/API_ASSIST.md 1.9.0-q): whoever
 * ends a suggestion sends its end, and the stream that was writing it then stops without another event about it. The
 * card is the one place that decides who ends it: every change is made with the session's lock held, so exactly one of
 * "the writer finishes it" and "another stream supersedes or cancels it" happens.
 *
 * A record is `{id, status, kind, turn_id, model, mode, input_tokens, started_at}`; `status` is `writing`, `done`,
 * `skipped`, `failed`, or what ended it (`superseded`, `cancelled`). Numbers and ids only: never the call's words.
 *
 * While Me speaks, a new question's answer takes the card *beside* the one Me is reading (`new_question`): that one
 * is let finish instead of being superseded, and is kept in the card's `beside` list until its writer ends it. The next
 * suggestion that takes the card the usual way supersedes both, and a cancel ends both.
 */
class Card
{
    public const TTL_SECONDS = 10800;

    /** How long a request waits for the lock; past it the change is made anyway (the lock only orders the requests). */
    private const LOCK_WAIT_SECONDS = 3;

    /** @return array<string, mixed>|null */
    public function current(AssistSession $session): ?array
    {
        $record = Cache::get(self::key($session));

        return is_array($record) ? $record : null;
    }

    /**
     * Takes the card for a new suggestion. A suggestion still being written on it ends `superseded` here: the returned
     * record is what the caller sends the end for, before its own `suggestion_start`. With [$only] (an upgrade), the
     * card is taken only while that suggestion is on it in the status [$onlyStatus] (`done` for an upgrade; `writing`
     * for the fallback that takes over from its own suggestion).
     *
     * With [$beside] (a new question while Me speaks) the one being written is let finish beside it instead.
     *
     * @param  array<string, mixed>  $record  the new suggestion, status `writing`
     * @return array{claimed: bool, ended: array<string, mixed>|null, also: list<array<string, mixed>>}
     */
    public function claim(AssistSession $session, array $record, ?string $only = null, string $onlyStatus = 'done', bool $beside = false): array
    {
        return $this->locked($session, function () use ($session, $record, $only, $onlyStatus, $beside): array {
            $old = $this->current($session);
            if ($only !== null && ($old === null || $old['id'] !== $only || $old['status'] !== $onlyStatus)) {
                return ['claimed' => false, 'ended' => null, 'also' => []];
            }
            $ended = null;
            $also = [];
            $besides = $this->besides($session);
            if ($beside) {
                if ($old !== null && $old['status'] === 'writing') {
                    $besides[] = $old;
                }
            } else {
                if ($old !== null && $old['status'] === 'writing') {
                    $ended = [...$old, 'status' => 'superseded'];
                    Cache::put(self::endKey($session, (string) $old['id']), 'superseded', 900);
                }
                foreach ($besides as $other) {
                    $also[] = [...$other, 'status' => 'superseded'];
                    Cache::put(self::endKey($session, (string) $other['id']), 'superseded', 900);
                }
                $besides = [];
            }
            Cache::put(self::key($session), $record, self::TTL_SECONDS);
            Cache::put(self::besideKey($session), $besides, self::TTL_SECONDS);

            return ['claimed' => true, 'ended' => $ended, 'also' => $also];
        });
    }

    /** Whether [$id] is still being written: the card's suggestion, or one let finish beside it (nobody has ended it). */
    public function writing(AssistSession $session, string $id): bool
    {
        $record = $this->current($session);
        if ($record !== null && $record['id'] === $id && $record['status'] === 'writing') {
            return true;
        }

        return in_array($id, array_column($this->besides($session), 'id'), true);
    }

    /** Whether something is being written on the card now (its own answer, or one let finish beside it). */
    public function busy(AssistSession $session): bool
    {
        return ($this->current($session)['status'] ?? null) === 'writing' || $this->besides($session) !== [];
    }

    /** Whether [$id] is on the card, finished (the draft an upgrade may replace). */
    public function done(AssistSession $session, string $id): bool
    {
        $record = $this->current($session);

        return $record !== null && $record['id'] === $id && $record['status'] === 'done';
    }

    /**
     * The writer ends its own suggestion ([$status] `done`, `skipped` or `failed`). False when someone else ended it
     * first: the writer then says nothing about it.
     */
    public function finish(AssistSession $session, string $id, string $status): bool
    {
        return $this->locked($session, function () use ($session, $id, $status): bool {
            $besides = $this->besides($session);
            if (in_array($id, array_column($besides, 'id'), true)) {
                // One Me was reading while a newer question came: it is done now, off the card's list.
                Cache::put(self::besideKey($session), array_values(array_filter($besides, fn (array $r): bool => $r['id'] !== $id)), self::TTL_SECONDS);

                return true;
            }
            $record = $this->current($session);
            if ($record === null || $record['id'] !== $id || $record['status'] !== 'writing') {
                return false;
            }
            Cache::put(self::key($session), [...$record, 'status' => $status], self::TTL_SECONDS);

            return true;
        });
    }

    /**
     * Ends the suggestion being written on the card ([$id], or whichever is on it when null) as [$status] (`cancelled`):
     * the returned record is what the caller sends the end for.
     *
     * @return array<string, mixed>|null null when nothing is being written
     */
    public function end(AssistSession $session, ?string $id, string $status): ?array
    {
        return $this->locked($session, function () use ($session, $id, $status): ?array {
            $record = $this->current($session);
            if ($record === null || $record['status'] !== 'writing' || ($id !== null && $record['id'] !== $id)) {
                return null;
            }
            $ended = [...$record, 'status' => $status];
            Cache::put(self::key($session), $ended, self::TTL_SECONDS);
            Cache::put(self::endKey($session, (string) $record['id']), $status, 900);

            return $ended;
        });
    }

    /**
     * Ends the suggestions let finish beside the card ([$id], or all of them when null) as [$status] (a cancel ends
     * every shown one): the returned records are what the caller sends the ends for.
     *
     * @return list<array<string, mixed>>
     */
    public function endBeside(AssistSession $session, ?string $id, string $status): array
    {
        return $this->locked($session, function () use ($session, $id, $status): array {
            $ended = [];
            $kept = [];
            foreach ($this->besides($session) as $record) {
                if ($id === null || $record['id'] === $id) {
                    $ended[] = [...$record, 'status' => $status];
                    Cache::put(self::endKey($session, (string) $record['id']), $status, 900);
                } else {
                    $kept[] = $record;
                }
            }
            Cache::put(self::besideKey($session), $kept, self::TTL_SECONDS);

            return $ended;
        });
    }

    /**
     * Me pressed cancel while a prepared answer (or an opening) is on the card: it stays, `kept`, so the answer fitted
     * to it that another request is writing is dropped instead of replacing it.
     */
    public function keep(AssistSession $session): void
    {
        $this->locked($session, function () use ($session): void {
            $record = $this->current($session);
            if ($record !== null && $record['status'] === 'done' && in_array($record['kind'] ?? null, ['prepared', 'opening'], true)) {
                Cache::put(self::key($session), [...$record, 'status' => 'kept'], self::TTL_SECONDS);
            }
        });
    }

    /** What ended [$id] while its writer was still working (`superseded` or `cancelled`), or null. */
    public function endedAs(AssistSession $session, string $id): ?string
    {
        $status = Cache::get(self::endKey($session, $id));

        return is_string($status) ? $status : null;
    }

    /** The writer's progress, for the estimate in an end another stream sends: characters written so far. */
    public function progress(AssistSession $session, string $id, int $chars): void
    {
        Cache::put(self::progressKey($session, $id), $chars, 900);
    }

    public function chars(AssistSession $session, string $id): int
    {
        return (int) Cache::get(self::progressKey($session, $id), 0);
    }

    public function forget(AssistSession $session): void
    {
        Cache::forget(self::key($session));
        Cache::forget(self::besideKey($session));
    }

    /** @return list<array<string, mixed>> the suggestions let finish beside the card */
    private function besides(AssistSession $session): array
    {
        $list = Cache::get(self::besideKey($session));

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $change
     * @return T
     */
    private function locked(AssistSession $session, \Closure $change): mixed
    {
        try {
            return Cache::lock('assist.live.card.lock.'.$session->id, 10)->block(self::LOCK_WAIT_SECONDS, $change);
        } catch (LockTimeoutException) {
            return $change();
        }
    }

    private static function key(AssistSession $session): string
    {
        return 'assist.live.card.'.$session->id;
    }

    private static function besideKey(AssistSession $session): string
    {
        return 'assist.live.card.beside.'.$session->id;
    }

    private static function endKey(AssistSession $session, string $id): string
    {
        return 'assist.live.card.end.'.$session->id.'.'.$id;
    }

    private static function progressKey(AssistSession $session, string $id): string
    {
        return 'assist.live.card.chars.'.$session->id.'.'.$id;
    }
}
