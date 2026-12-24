<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Services\CredentialVault;

/**
 * Whether a Live Assist session's captions provider is set up (docs/API_ASSIST.md `stt`). Only a session with a running
 * recording may start without it (the app's recording has its own captions); Practice, or a live session without a
 * recording, is refused at the start instead (AssistSessionController, 503 provider_not_configured). Since 1.10.11 the
 * session's `stt` block is always null: it carried a Soniox key no app read, which opened any number of streams that
 * nothing counted, so none is made any more. Captions come from `POST /api/stt/token` (the recording's, or a practice's).
 */
final class AssistStt
{
    public function __construct(private readonly CredentialVault $vault) {}

    public function configured(): bool
    {
        return $this->vault->get('soniox', 'api_key') !== null;
    }
}
