<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\Storage\StorageAddons;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Storage add-ons for the apps (STO-D, docs/API.md "Storage add-ons"): the packs the device's person may buy, their
 * running add-ons and newest storage request, and asking for a pack. Paying, receipts and cancelling go through the
 * upgrade request endpoints, which only ever answer the person's own requests.
 */
final class StorageAddonController extends Controller
{
    public function __construct(private readonly StorageAddons $addons) {}

    /** GET /api/v1/storage/addons — `library:read`. */
    public function index(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();

        return response()->json(['data' => $this->addons->summary($device->user)]);
    }

    /** POST /api/v1/storage/addon-requests — `sessions:write`, throttled as upgrade requests (5 a day per person). */
    public function store(Request $request, UpgradeRequests $requests): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $data = $request->validate([
            'addon_id' => ['required', 'integer', 'min:1'],
            'period' => ['sometimes', 'string', Rule::in(StorageAddons::PERIODS)],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);
        $created = $this->addons->request($device->user, $device->workspace_id, (int) $data['addon_id'], (string) ($data['period'] ?? 'month'), $data['message'] ?? null);

        return response()->json($requests->payload($created, created: true), 201);
    }
}
