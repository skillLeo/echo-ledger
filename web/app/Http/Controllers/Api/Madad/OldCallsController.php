<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\User;
use App\Services\Madad\OldCalls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Old calls of a file as a source (docs/MADAD_API.md, MM-15c), for the person who made the file and nobody else: the price
 * first, the yes to it, how far the reading is, and which voice of a recording is theirs. Each answer is the whole state.
 */
final class OldCallsController extends Controller
{
    /** GET /api/madad/projects/{project}/old-calls */
    public function index(Request $request, string $project): JsonResponse
    {
        return self::answer(OldCalls::of(...$this->file($request, $project)));
    }

    /** POST /api/madad/projects/{project}/old-calls/read: 202, or 409 price_changed and nothing is read. */
    public function read(Request $request, string $project): JsonResponse
    {
        $old = OldCalls::of(...$this->file($request, $project));
        /** @var array{calls: int, usd: float|int} $seen */
        $seen = $request->validate(['calls' => ['required', 'integer', 'min:1', 'max:'.config('madad.MM-15c.most_calls')], 'usd' => ['required', 'numeric', 'min:0', 'max:10000']]);
        $old->read((int) $seen['calls'], (float) $seen['usd']);

        return self::answer($old, 202);
    }

    /** POST /api/madad/projects/{project}/old-calls/stop */
    public function stop(Request $request, string $project): JsonResponse
    {
        $old = OldCalls::of(...$this->file($request, $project));
        $old->stop();

        return self::answer($old);
    }

    /** POST /api/madad/projects/{project}/old-calls/voice: `voice` is one of the two of the question, or null for "Not sure". */
    public function voice(Request $request, string $project): JsonResponse
    {
        [$file, $person] = $this->file($request, $project);
        /** @var array{recording_id: string, voice: string|null, usd?: float|int|null} $said */
        $said = $request->validate(['recording_id' => ['required', 'string', 'size:26'], 'voice' => ['present', 'nullable', 'string', 'max:64'], 'usd' => ['nullable', 'numeric', 'min:0', 'max:10000']]);
        $recording = CaptureSession::query()->whereKey($said['recording_id'])
            ->where(['client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'user_id' => $file->user_id])->first() ?? throw new NotFoundHttpException;
        $old = OldCalls::of($file, $person);
        $old->answer($recording, $said['voice'], (float) ($said['usd'] ?? 0));

        return self::answer($old);
    }

    /** @return array{Client, User} */
    private function file(Request $request, string $project): array
    {
        /** @var Device $device */
        $device = $request->user();
        $file = Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first() ?? throw new NotFoundHttpException;

        return [$file, $device->user()->firstOrFail()];
    }

    private static function answer(OldCalls $old, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $old->shown()], $status)->header('Cache-Control', 'no-store, private');
    }
}
