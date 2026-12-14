<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\Storage\FreeUp;
use App\Services\Storage\StorageAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The person's storage for the apps (STO-B, docs/API.md "Storage (since 2.0.0-al)"): how full it is, and Free up space.
 * Always the device's own person: their recordings, files and Trash in every workspace they are in, nobody else's.
 */
final class StorageController extends Controller
{
    /** GET /api/v1/storage */
    public function show(Request $request, StorageAccount $account): JsonResponse
    {
        return response()->json(['data' => $account->summary($this->person($request))]);
    }

    /** POST /api/v1/storage/free-up: `preview` true counts only; false does it and answers the storage after. */
    public function freeUp(Request $request, FreeUp $freeUp, StorageAccount $account): JsonResponse
    {
        $data = $request->validate([
            'preview' => ['required', 'boolean'],
            'old_audio_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'large_imports' => ['sometimes', 'boolean'],
            'large_min_mb' => ['nullable', 'integer', 'min:1', 'max:10240'],
            'empty_trash' => ['sometimes', 'boolean'],
        ]);
        $options = [
            'old_audio_days' => isset($data['old_audio_days']) ? (int) $data['old_audio_days'] : null,
            'large_imports' => (bool) ($data['large_imports'] ?? false),
            'large_min_mb' => isset($data['large_min_mb']) ? (int) $data['large_min_mb'] : null,
            'empty_trash' => (bool) ($data['empty_trash'] ?? false),
        ];
        $person = $this->person($request);
        $preview = (bool) $data['preview'];
        $result = $preview ? $freeUp->preview($person, $options) : $freeUp->apply($person, $options);

        return response()->json(['data' => [
            'preview' => $preview,
            ...$result,
            ...($preview ? [] : ['storage' => $account->summary($person)]),
        ]]);
    }

    private function person(Request $request): User
    {
        /** @var Device $device */
        $device = $request->user();

        return $device->user;
    }
}
