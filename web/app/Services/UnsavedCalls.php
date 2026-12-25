<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Device;
use App\Models\UnsavedCall;
use App\Services\Usage\UsageLedger;
use App\Stt\LanguageChoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * "Read only, keep nothing": a call whose captions run while nothing of it is saved. Such a call is no recording. It
 * has a row of its own (`unsaved_calls`) with no name, title, contact, project or word, so whatever keeps something of a
 * recording cannot find it and is refused (`409 keep_nothing`, App\Http\Middleware\RefuseUnsavedCalls). The row goes
 * when the app ends the call, or MAX_HOURS after its start when the app never comes back. What its captions cost stays
 * counted: minutes only, without the call.
 */
final class UnsavedCalls
{
    /** The interface flag: off, the server starts no such call (one already running can always be ended). */
    public const FLAG = InterfaceFlags::GT_READ_ONLY;

    /** Hours such a call lasts at most: as long as an open recording may start captions. */
    public const MAX_HOURS = 4;

    /** Such calls a device may have open at once. More than one is only left over from an app that crashed. */
    public const MAX_OPEN = 10;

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
        $existing = $this->ofRef($device, $data['client_ref']);
        if ($existing instanceof UnsavedCall) {
            return $existing;
        }
        if (! $this->flags->active(self::FLAG, $device->user, $device->workspace_id)) {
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
            return UnsavedCall::query()->create([
                'workspace_id' => $device->workspace_id,
                'user_id' => $device->user_id,
                'device_id' => $device->id,
                'client_ref' => $data['client_ref'],
                'language' => LanguageChoice::normalize($data['language'] ?? null),
                'started_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Two requests with the same client_ref at once: the other one opened it a moment ago.
            return $this->ofRef($device, $data['client_ref']) ?? throw $e;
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

    /** The call this device opened with [$clientRef], or null. */
    public function ofRef(Device $device, string $clientRef): ?UnsavedCall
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

    /** Removes every call that started MAX_HOURS ago or longer (its app crashed or was removed). Returns how many. */
    public function sweep(): int
    {
        $count = 0;
        UnsavedCall::query()->where('started_at', '<=', now()->subHours(self::MAX_HOURS))->lazyById(200)
            ->each(function (UnsavedCall $call) use (&$count): void {
                $this->remove($call);
                $count++;
            });

        return $count;
    }

    public static function refusal(): ApiError
    {
        return new ApiError(409, self::CODE, self::REFUSED);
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
