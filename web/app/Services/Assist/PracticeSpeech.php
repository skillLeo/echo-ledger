<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\Device;

/**
 * A practice's speech (V23-08): the desktop hears the person's answers with a streaming speech token and reports the
 * time with use case `practice` and its Live Assist session (docs/API.md 2.0.0-aw). That time is the practice's: its
 * cost comes off the month's Practice budget (AssistPlans::spent), never the person's transcription minutes, so someone
 * with none left can still practise. A session of the person's that is not a practice is billed as dictation, as before.
 */
final class PracticeSpeech
{
    /** The use case of a practice's speech, in `POST /api/stt/token`, `POST /api/usage` and the usage ledger. */
    public const USE_CASE = 'practice';

    /**
     * The practice session [$sessionId] names, when it is [$device]'s person's: null when none is named or it is not a
     * practice (dictation then), `404 session_not_found` when it is nobody's or someone else's.
     */
    public function session(Device $device, ?string $sessionId): ?AssistSession
    {
        if ($sessionId === null || $sessionId === '') {
            return null;
        }
        $session = AssistSession::query()->withoutGlobalScopes()->withTrashed()->whereKey($sessionId)->where('user_id', $device->user_id)->first();
        if (! $session instanceof AssistSession) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }

        return $session->practice ? $session : null;
    }
}
