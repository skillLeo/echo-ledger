<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Usage\StreamingGrants;
use App\Stt\SttRefusals;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/stt/refusals (ADM-01, docs/API.md "Refused live sessions"): an app says AssemblyAI refused one of its
 * live sessions, and why in one word. Only the kind and the source are kept, counted per day; nothing about the person,
 * the device or the provider's words. 204.
 */
final class SttRefusalController extends Controller
{
    public function __invoke(Request $request, SttRefusals $refusals, StreamingGrants $grants): Response
    {
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(SttRefusals::KINDS)],
            'source' => ['required', 'string', Rule::in(SttRefusals::SOURCES)],
        ]);
        /** @var Device $device */
        $device = $request->user();
        // The alert reaches every admin, so a report counts only from a device the server gave a streaming token in
        // the last hour or two (a refusal follows the token at once); any other is answered the same and dropped.
        if ($grants->recent($device)) {
            $refusals->record($data['kind'], $data['source']);
        }

        return response()->noContent();
    }
}
