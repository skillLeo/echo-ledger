<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\Places;
use App\Services\Madad\Where;
use App\Support\Api\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `GET` and `PUT /api/madad/projects/{project}/where` (docs/MADAD_API.md): where the person of our user's own file is. */
final class WhereController extends Controller
{
    public function show(Request $request, string $project): JsonResponse
    {
        return self::answer([...Where::page(self::own($request, $project)), 'choices' => Places::all()]);
    }

    public function save(Request $request, string $project): JsonResponse
    {
        $own = self::own($request, $project);
        ['country' => $country, 'city' => $city] = [...['city' => null], ...FieldErrors::validate($request->all(), [
            'country' => ['present', 'nullable', 'string', 'max:2'], 'city' => ['sometimes', 'nullable', 'string', 'max:32'],
        ])];
        $place = Places::find($country, $city);
        if ($country !== null && Places::find($country) === null) {
            throw FieldErrors::fail(['country' => [['invalid', 'That country is not in the list.']]]);
        }
        if ($city !== null && ($country === null || $place === null)) {
            throw FieldErrors::fail(['city' => [['invalid', 'That city is not in the list of this country.']]]);
        }
        Where::say($own, $place);

        return self::answer(Where::page($own));
    }

    private static function own(Request $request, string $project): Client
    {
        /** @var Device $device */
        $device = $request->user();

        return Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first() ?? throw new NotFoundHttpException;
    }

    /** @param  array<string, mixed>  $body */
    private static function answer(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'no-store, private');
    }
}
