<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\TrySentence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `POST /api/madad/projects/{project}/try` (docs/MADAD_API.md): what Madad would show if the other side said this sentence. */
final class TrySentenceController extends Controller
{
    public function __invoke(Request $request, TrySentence $sentence, string $project): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $own = Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first()
            ?? throw new NotFoundHttpException;
        // The last rule also refuses bytes that are no text.
        $text = $request->validate(['text' => ['required', 'string', 'max:'.TrySentence::MAX_LETTERS, 'regex:/\S/u']])['text'];

        return response()->json($sentence->ask($own, $device, $text))->header('Cache-Control', 'no-store, private');
    }
}
