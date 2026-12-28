<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\People;
use App\Support\Api\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `GET /api/madad/projects`, `GET` and `PATCH /api/madad/projects/{project}` (docs/MADAD_API.md): our user's own people and projects. */
final class PeopleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $device = self::device($request);

        return self::answer(People::all((int) $device->workspace_id, (int) $device->user_id));
    }

    public function show(Request $request, string $project): JsonResponse
    {
        return self::answer(People::one(self::own($request, $project)));
    }

    /** The label only. A new name goes through today's address of a project. */
    public function save(Request $request, string $project): JsonResponse
    {
        $own = self::own($request, $project);
        $own->update(FieldErrors::validate($request->all(), ['kind' => ['present', 'nullable', 'string', Rule::in(Client::KINDS)]]));

        return self::answer(['project' => People::label($own)]);
    }

    private static function own(Request $request, string $project): Client
    {
        $device = self::device($request);

        return Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first() ?? throw new NotFoundHttpException;
    }

    private static function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }

    /** @param  array<string, mixed>  $body */
    private static function answer(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'no-store, private');
    }
}
