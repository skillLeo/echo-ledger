<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Madad\FirstEar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * `POST /api/madad/calls/{session}/ear1` (docs/MADAD_API.md): the live streams of one call, with the translation in them.
 */
final class FirstEarController extends Controller
{
    public function __invoke(Request $request, FirstEar $ear, string $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $asked = $request->validate([
            'sides' => ['required', Rule::array(['me', 'client']), 'min:1'],
            'sides.*' => ['array:language,chosen,into,speaks'],
            'sides.*.language' => ['sometimes', 'nullable', 'string', 'max:16'],
            'sides.*.speaks' => ['sometimes', 'nullable', 'string', 'max:16'],
            'sides.*.chosen' => ['sometimes', 'boolean'],
            'sides.*.into' => ['required', 'string', Rule::in(FirstEar::LANGUAGES)],
            'file_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'sample_rate' => ['sometimes', 'nullable', 'integer', Rule::in([8000, 16000, 24000, 44100, 48000])],
            'reports_all' => ['sometimes', 'boolean'],
        ]);

        return response()->json($ear->for($device, $session, $asked))->header('Cache-Control', 'no-store, private');
    }
}
