<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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
    public function __invoke(Request $request, SttRefusals $refusals): Response
    {
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(SttRefusals::KINDS)],
            'source' => ['required', 'string', Rule::in(SttRefusals::SOURCES)],
        ]);
        $refusals->record($data['kind'], $data['source']);

        return response()->noContent();
    }
}
