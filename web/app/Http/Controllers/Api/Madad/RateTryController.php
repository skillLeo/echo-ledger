<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\TryNumbers;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `POST /api/madad/projects/{project}/try/rating` (docs/MADAD_API.md): whether the answer to a tried sentence was good. */
final class RateTryController extends Controller
{
    public function __invoke(Request $request, string $project): Response
    {
        /** @var Device $device */
        $device = $request->user();
        if (! Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->exists()) {
            throw new NotFoundHttpException;
        }
        // Nothing else is read from the body: the sentence and its answer are not kept, also not here.
        $said = $request->validate([
            'check' => ['required', 'integer', Rule::in([TryNumbers::NO_CHECK, ...array_keys((array) config('madad.MM-07a.checks'))])],
            'good' => ['required', 'boolean'],
        ]);
        TryNumbers::count((int) $device->user_id, (int) $said['check'], (bool) $said['good']);

        return response()->noContent();
    }
}
