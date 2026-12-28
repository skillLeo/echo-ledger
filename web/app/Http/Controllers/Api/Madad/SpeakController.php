<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\SpeakTo;
use App\Support\Api\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `GET` and `PUT /api/madad/projects/{project}/speak` (docs/MADAD_API.md): how the people of our user's own file are spoken to, and our user. */
final class SpeakController extends Controller
{
    public function show(Request $request, string $project): JsonResponse
    {
        return self::answer($request, self::own($request, $project));
    }

    public function save(Request $request, string $project): JsonResponse
    {
        $own = self::own($request, $project);
        ['name' => $name, 'spoken_to_as' => $form] = FieldErrors::validate($request->all(), [
            'name' => ['required', 'string', 'max:255'], 'spoken_to_as' => ['present', 'nullable', 'string', Rule::in(SpeakTo::FORMS)],
        ]);
        if (! SpeakTo::sayOf($own, $name, $form)) {
            throw FieldErrors::fail(['name' => [['invalid', 'That person is not in this file.']]]);
        }

        return self::answer($request, $own);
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

    private static function answer(Request $request, Client $file): JsonResponse
    {
        return response()->json(['me' => SpeakTo::ours(self::device($request)->user), 'people' => SpeakTo::people($file)])->header('Cache-Control', 'no-store, private');
    }
}
