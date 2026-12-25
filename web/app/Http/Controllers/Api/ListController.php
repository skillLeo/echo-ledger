<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Lists\LabelLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The person's lists (contract 2.0.0-m, docs/API.md "Lists"; since 2.0.0-ce "Labels v2"): the apps' row of lists, each
 * a label with a colour, an icon and a place, the same on every device. Always the device's person in the device's
 * workspace.
 */
final class ListController extends Controller
{
    public function __construct(private readonly LabelLists $lists) {}

    /** GET /api/lists: the person's lists in their order, with how many recordings each holds. */
    public function index(Request $request): JsonResponse
    {
        $device = $this->device($request);

        return response()->json(['data' => $this->lists->index($device->workspace_id, $device->user_id)]);
    }

    /** POST /api/lists: a new, empty list at the end of the row. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // Since 2.0.0-ce: a name from the shared icon list (checked by LabelLists), or null for the dot.
            'icon' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $device = $this->device($request);

        return response()->json(['data' => $this->lists->create($device->workspace_id, $device->user_id, $data['name'], $data['color'] ?? null, $data['icon'] ?? null)], 201);
    }

    /** PATCH /api/lists/{key}: rename (every recording in it with it), recolour and/or a new icon. */
    public function update(Request $request, string $key): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // Since 2.0.0-ce: null takes the icon off.
            'icon' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $device = $this->device($request);

        return response()->json(['data' => $this->lists->update($device->workspace_id, $device->user_id, $key,
            array_key_exists('name', $data), $data['name'] ?? null, array_key_exists('color', $data), $data['color'] ?? null,
            array_key_exists('icon', $data), $data['icon'] ?? null)]);
    }

    /** DELETE /api/lists/{key}: the list goes; its recordings stay, without its label. */
    public function destroy(Request $request, string $key): JsonResponse
    {
        $device = $this->device($request);

        return response()->json($this->lists->delete($device->workspace_id, $device->user_id, $key));
    }

    /** POST /api/lists/{key}/restore (since 2.0.0-ce, while labels_v2 is on): Undo of a delete, within its minute. */
    public function restore(Request $request, string $key): JsonResponse
    {
        $device = $this->labelsV2($request);

        return response()->json($this->lists->restore($device->workspace_id, $device->user_id, $key));
    }

    /**
     * POST /api/lists/defaults (since 2.0.0-ce, while labels_v2 is on): "Add suggested labels" and "Restore default
     * labels": the default labels the person has not got, named in their language; the whole row, and the keys added.
     */
    public function defaults(Request $request): JsonResponse
    {
        $device = $this->labelsV2($request);
        $added = $this->lists->addDefaults($device->workspace_id, $device->user_id, $device->user->preferredLocale());

        return response()->json(['data' => $this->lists->index($device->workspace_id, $device->user_id), 'added' => $added]);
    }

    /** PUT /api/lists/order: every list of the person, once each, in the new order. */
    public function order(Request $request): JsonResponse
    {
        $data = $request->validate([
            'keys' => ['present', 'array', 'max:1000'],
            'keys.*' => ['string', 'max:200'],
        ]);
        $device = $this->device($request);

        return response()->json(['data' => $this->lists->order($device->workspace_id, $device->user_id, array_values($data['keys']))]);
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }

    /** The device, for a call that is there only while labels_v2 is on for its person: else 404 not_found. */
    private function labelsV2(Request $request): Device
    {
        $device = $this->device($request);
        if (! $this->lists->v2($device->workspace_id, $device->user_id)) {
            throw new ApiError(404, 'not_found', 'Not found.');
        }

        return $device;
    }
}
