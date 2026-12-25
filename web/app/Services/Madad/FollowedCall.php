<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Models\CaptureSession;
use App\Models\MadadCall;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;

/** The call that a person can follow in the browser (MC-13): their own, in the workspace they are in, and only while it runs. */
final class FollowedCall
{
    /**
     * Whether the call goes on. One that ended waits as `recording` until its sound is here, or until the person says what to
     * do with it; then `ended_at` is set (docs/API.md, contract 2.0.0-z).
     */
    public static function goesOn(CaptureSession $call): bool
    {
        return $call->ended_at === null && CallTicket::runs($call->status, $call->created_at);
    }

    /**
     * The address of the page for [$user]'s newest call that runs now; null without one, or while the page is not open for them.
     * Only a call that got its ticket is one: a talk in the room, or a recording without captions, has nothing to follow.
     */
    public static function address(?User $user): ?string
    {
        if (config('madad.open') !== true || $user === null || ! app(InterfaceFlags::class)->active('md_window', $user)) {
            return null;
        }
        $workspace = app(Workspaces::class)->current($user);
        $call = $workspace === null ? null : CaptureSession::query()
            ->where(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'status' => SessionStatus::Recording])
            ->whereIn('id', MadadCall::acrossPeople()->where(['user_id' => $user->id, 'workspace_id' => $workspace->id])->select('capture_session_id'))
            ->whereNull('ended_at')->where('created_at', '>', now()->subHours(CallTicket::MAX_CALL_HOURS))->latest('created_at')->first(['id', 'status', 'created_at', 'ended_at']);

        return $call !== null && self::goesOn($call) ? route('madad.calls.follow', ['session' => $call->id], false) : null;
    }
}
