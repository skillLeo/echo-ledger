<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\OldPapers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Papers of a file that wait for a yes to their price (docs/MADAD_API.md, MM-03d), for the person who made the file and nobody
 * else. Each answer is the whole state.
 */
final class OldPapersController extends Controller
{
    /** GET /api/madad/projects/{project}/old-papers */
    public function index(Request $request, string $project): JsonResponse
    {
        return self::answer(self::papers($request, $project));
    }

    /** POST /api/madad/projects/{project}/old-papers/read: 202, or 409 price_changed and nothing is read. */
    public function read(Request $request, string $project): JsonResponse
    {
        $papers = self::papers($request, $project);
        /** @var array{paper_ids: list<string>, usd: float|int} $seen */
        $seen = $request->validate(['paper_ids' => ['required', 'array', 'list', 'min:1', 'max:'.config('madad.MM-03d.most_papers')], 'paper_ids.*' => ['required', 'string', 'size:26'],
            'usd' => ['required', 'numeric', 'min:0', 'max:10000']]);
        $papers->read($seen['paper_ids'], (float) $seen['usd']);

        return self::answer($papers, 202);
    }

    private static function papers(Request $request, string $project): OldPapers
    {
        /** @var Device $device */
        $device = $request->user();
        $file = Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first() ?? throw new NotFoundHttpException;

        return OldPapers::of($file, $device->user()->firstOrFail());
    }

    private static function answer(OldPapers $papers, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $papers->shown()], $status)->header('Cache-Control', 'no-store, private');
    }
}
