<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CompanyRoom;
use App\Services\Madad\Engines;
use Illuminate\Http\JsonResponse;

/**
 * `GET /api/internal/madad/engines` (docs/MADAD_API.md): the engines that may be used now, what the models may be asked, and
 * the room at their companies.
 */
final class EnginesController extends Controller
{
    public function __invoke(Engines $engines, AiSteps $asks, CompanyRoom $room): JsonResponse
    {
        $companies = array_values(array_unique(array_column($engines->open(), 'company')));
        $give = $engines->give();

        return response()->json([
            'engines' => (object) $give['engines'],
            'models' => (object) $give['models'],
            'asks' => (object) $asks->give(),
            'companies' => (object) array_combine($companies, array_map($room->of(...), $companies)),
        ])->header('Cache-Control', 'no-store, private');
    }
}
