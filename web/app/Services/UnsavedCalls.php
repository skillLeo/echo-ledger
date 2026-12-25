<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Device;
use App\Models\UnsavedCall;
use App\Services\Usage\UsageLedger;
use App\Stt\LanguageChoice;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Read only, keep nothing": a call whose captions run while nothing of it is saved. Such a call is no recording. It
 * has a row of its own (`unsaved_calls`) with no name, title, contact, project or word, so whatever keeps something of a
 * recording cannot find it and is refused (`409 keep_nothing`, App\Http\Middleware\RefuseUnsavedCalls). The row goes
 * when the app ends the call, or MAX_HOURS after its start when the app never comes back. What its captions cost stays
 * counted: minutes only, without the call.
 *
 * An app that crashed may still send such a call as a recording days later, also one that had started as a recording and
 * was then deleted for good. So a mark stays for REMEMBER_DAYS (`unsaved_call_marks`): a code made from the person and the
 * call's `client_ref`, which only the app that has that reference can ask for. It names no person, device or call. It is
 * not in the cache, which every deploy empties.
 */
final class UnsavedCalls
{
    /** The interface flag: off, the server starts no such call (one already running can always be ended). */
    public const FLAG = InterfaceFlags::GT_READ_ONLY;

    /** Hours such a call lasts at most: as long as an open recording may start captions. */
    public const MAX_HOURS = 4;

    /** Such calls a device may have open at once. More than one is only left over from an app that crashed. */
    public const MAX_OPEN = 10;

    /** Days after which an app no longer sends what it found of a call (it was offline, or crashed and was not opened). */
    public const REMEMBER_DAYS = 30;

    private const MARKS = 'unsaved_call_marks';

    public const CODE = 'keep_nothing';

    public const REFUSED = 'This call is read only. Nothing of it is saved.';

    public const OFF = 'Reading a call without saving it is turned off for now. Try again later.';

    public const ASSIST_ON = 'Call Assistant is on and keeps what it hears. End it first, then read the call without saving it.';

    public function __construct(private readonly InterfaceFlags $flags) {}

    /**
     * Opens the call, or gives the one this device opened with the same `client_ref` (a repeated request).
     *
     * @param  array{client_ref: string, language?: string|null}  $data  validated
     */
    public function open(Device $device, array $data): UnsavedCall
    {
        return $this->alone($device, fn (): UnsavedCall => $this->start($device, $data));
    }

    /** @param  array{client_ref: string, language?: string|null}  $data */
    private function start(Device $device, array $data): UnsavedCall
    {
        $existing = $this->ofRef($device, $data['client_ref']);
        if ($existing instanceof UnsavedCall) {
            return $existing;
        }
        // Ended already: a late repeat of its first request opens nothing.
        if ($this->remembers($device, $data['client_ref'])) {
            throw self::refusal();
        }
        if (! $this->offered($device)) {
            throw new ApiError(403, 'turned_off', self::OFF, ['feature' => 'read_only']);
        }
        // The Call Assistant keeps what it hears: it ends first, so nothing of this call reaches it.
        $assist = AssistSession::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('user_id', $device->user_id)->where('device_id', $device->id)
            ->where('status', 'active')->where('practice', false)->value('id');
        if ($assist !== null) {
            throw new ApiError(409, 'session_active', self::ASSIST_ON, ['session_id' => $assist, 'practice' => false, 'device_id' => $device->id]);
        }
        if (UnsavedCall::query()->where('device_id', $device->id)->count() >= self::MAX_OPEN) {
            throw new ApiError(409, 'too_many_open_sessions', 'Too many calls are still open. End some first.');
        }
        try {
            return DB::transaction(function () use ($device, $data): UnsavedCall {
                self::remember((int) $device->user_id, $data['client_ref']);

                return UnsavedCall::query()->create([
                    'workspace_id' => $device->workspace_id,
                    'user_id' => $device->user_id,
                    'device_id' => $device->id,
                    'client_ref' => $data['client_ref'],
                    'language' => LanguageChoice::normalize($data['language'] ?? null),
                    'started_at' => now(),
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two requests with the same client_ref at once: the other one opened it a moment ago.
            return $this->ofRef($device, $data['client_ref']) ?? throw $e;
        }
    }

    /** Whether the person can start such a call now. */
    public function offered(Device $device): bool
    {
        return $this->flags->active(self::FLAG, $device->user, $device->workspace_id);
    }

    /**
     * Leaves the mark: from now on nothing the person's apps send with [$clientRef] becomes a recording. Also for a
     * recording that was deleted for good while it ran (App\Services\SessionLifecycle::forget).
     */
    public static function remember(int $userId, string $clientRef): void
    {
        // The day only, so the mark does not say when the call was.
        DB::table(self::MARKS)->insertOrIgnore(['mark' => self::mark($userId, $clientRef, (string) config('app.key')), 'forget_on' => now()->addDays(self::REMEMBER_DAYS + 1)->toDateString()]);
    }

    /**
     * Whether the person opened a call without saving it with [$clientRef], running or ended, on any of their devices (an
     * app signed in again is a new one). Nothing of it is ever stored as a recording.
     */
    public function remembers(Device $device, string $clientRef): bool
    {
        // Also with the keys before the last change of the app's key: a mark made with one of them still counts.
        $marks = array_map(static fn (string $key): string => self::mark((int) $device->user_id, $clientRef, $key), [(string) config('app.key'), ...(array) config('app.previous_keys')]);

        return DB::table(self::MARKS)->whereIn('mark', $marks)->exists();
    }

    /**
     * Runs [$start] while no other such call and no Call Assistant starts on this device, so two starts at once cannot
     * pass each other's check. `429 rate_limited` when the other one takes too long.
     *
     * @template T
     *
     * @param  Closure(): T  $start
     * @return T
     */
    public function alone(Device $device, Closure $start): mixed
    {
        try {
            return Cache::lock('unsaved-call-start:'.$device->id, 30)->block(5, $start);
        } catch (LockTimeoutException) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 2]);
        }
    }

    /** The person's own running call of this id, or null. */
    public function find(Device $device, string $id): ?UnsavedCall
    {
        return $this->own($device)->find($id);
    }

    /** The call of this id when this device opened it less than MAX_HOURS ago: its captions may start. */
    public function running(Device $device, string $id): ?UnsavedCall
    {
        return $this->own($device)->where('device_id', $device->id)->where('started_at', '>', now()->subHours(self::MAX_HOURS))->find($id);
    }

    /** Whether this device reads a call without saving it now. */
    public function onDevice(Device $device): bool
    {
        return $this->own($device)->where('device_id', $device->id)->where('started_at', '>', now()->subHours(self::MAX_HOURS))->exists();
    }

    /** The running call this device opened with [$clientRef], or null. */
    private function ofRef(Device $device, string $clientRef): ?UnsavedCall
    {
        return $this->own($device)->where('device_id', $device->id)->where('client_ref', $clientRef)->first();
    }

    /** Ends the person's own call of this id and removes it. False when there is none. */
    public function end(Device $device, string $id): bool
    {
        $call = $this->find($device, $id);
        if (! $call instanceof UnsavedCall) {
            return false;
        }
        $this->remove($call);

        return true;
    }

    /**
     * Removes every call that started MAX_HOURS ago or longer (its app crashed or was removed), and every mark whose day
     * has come. Returns how many calls.
     */
    public function sweep(): int
    {
        $count = 0;
        UnsavedCall::query()->where('started_at', '<=', now()->subHours(self::MAX_HOURS))->lazyById(200)
            ->each(function (UnsavedCall $call) use (&$count): void {
                $this->remove($call);
                $count++;
            });
        DB::table(self::MARKS)->where('forget_on', '<=', now()->toDateString())->delete();

        return $count;
    }

    public static function refusal(): ApiError
    {
        return new ApiError(409, self::CODE, self::REFUSED);
    }

    /** What stays of a call for REMEMBER_DAYS: nothing can be read from it, it can only be compared. */
    private static function mark(int $userId, string $clientRef, string $key): string
    {
        return hash_hmac('sha256', $userId.'|'.$clientRef, $key);
    }

    private function remove(UnsavedCall $call): void
    {
        UsageLedger::forgetStreamingModel($call->id);
        $call->delete();
    }

    /** @return Builder<UnsavedCall> */
    private function own(Device $device): Builder
    {
        return UnsavedCall::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id);
    }
}
