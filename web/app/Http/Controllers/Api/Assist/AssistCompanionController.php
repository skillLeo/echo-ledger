<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Assist;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\AssistSession;
use App\Models\Device;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelayToken;
use App\Services\InterfaceFlags;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Show on my phone, the server's part (V23-33, docs/API_ASSIST.md 1.10.5): `POST /api/assist/companion` gives the
 * person's own phone a token to follow their running Call Assistant session read-only on the relay. The session is the
 * device's person's in the device's workspace, still running; the token carries its person, workspace and id with
 * `role: "companion"`, the phone's own audience and nothing to spend, and minting it leaves the session as it is
 * (RelayToken::companion). The phone asks again for each refresh, so turning ca_phone_view off stops both.
 */
final class AssistCompanionController extends Controller
{
    public function __construct(
        private readonly RelayToken $relay,
        private readonly RelayHealth $health,
        private readonly InterfaceFlags $flags,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        // Not offered to this person: as live_assist does, the route is not there.
        if (! $this->flags->active(InterfaceFlags::CA_PHONE_VIEW, $device->user, $device->workspace_id)) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate(['session_id' => ['sometimes', 'nullable', 'string', 'ulid']]);

        // Whose session first: someone else's answers 403 however the relay is set up.
        $session = isset($data['session_id']) ? $this->named($device, (string) $data['session_id']) : $this->newestRunning($device);
        if ($session === null || ! self::running($session)) {
            throw new ApiError(409, 'session_not_live', 'Your session is not running on your computer yet.');
        }
        // HTTP mode has no relay to follow, however the relay is set up; and a relay that doesn't say it takes the phone's
        // token (its own audience) would refuse it: said here, before the phone tries.
        if ($session->transport !== AssistTransport::TRANSPORT_RELAY) {
            throw self::notOffered();
        }
        $this->relay->assertReady();
        if (! $this->health->offersCompanion()) {
            throw self::notOffered();
        }

        return response()->json(['session_id' => $session->id, 'relay' => $this->relay->companion($session)])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * The session [$id] when it is the device's person's in the device's workspace. Anyone else's, and an id nobody has,
     * answer alike: 403 wrong_session, which tells nothing about it.
     */
    private function named(Device $device, string $id): AssistSession
    {
        $session = AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)
            ->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->find($id);
        if (! $session instanceof AssistSession) {
            throw new ApiError(403, 'wrong_session', 'This session is not yours.');
        }

        return $session;
    }

    /** The person's newest running session in the device's workspace, if any (running(), in the query). */
    private function newestRunning(Device $device): ?AssistSession
    {
        $session = new AssistSession;

        return AssistSession::query()->withoutGlobalScope(WorkspaceScope::class)
            ->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->where('status', 'active')
            ->whereRaw('COALESCE(last_token_at, started_at) >= ?', [$session->fromDateTime(self::cutoff())])
            ->orderByDesc('started_at')->orderByDesc('id')->first();
    }

    private static function notOffered(): ApiError
    {
        return new ApiError(409, 'companion_not_offered', 'Show on my phone is not available for this session.');
    }

    /** Before this, a session nobody refreshed a token for is over (`assist.abandoned_after_seconds`). */
    private static function cutoff(): CarbonInterface
    {
        return now()->subSeconds((int) config('assist.abandoned_after_seconds', 1200));
    }

    /**
     * Not ended, and its app still refreshing the token: a session nobody refreshed a token for in
     * `assist.abandoned_after_seconds` is over (the app is gone), as the server ends it at the next start.
     */
    private static function running(AssistSession $session): bool
    {
        return ! $session->ended() && ($session->last_token_at ?? $session->started_at)->greaterThanOrEqualTo(self::cutoff());
    }
}
