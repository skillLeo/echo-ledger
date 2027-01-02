<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\DeviceConfigPayload;
use App\Services\Projects\ProjectLooks;
use App\Services\Projects\ProjectTree;
use App\Stt\LanguageChoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConfigController extends Controller
{
    /** GET /api/config */
    public function show(Request $request, DeviceConfigPayload $config): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();

        return response()->json($config->build($device));
    }

    /** GET /api/clients: every project, with its place in the tree (since v1.5). */
    public function clients(Request $request, ProjectTree $projects): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();

        // Since 2.0.0-ai (UX-09): archived projects only with ?archived=1, which lists them with the rest.
        return response()->json(['data' => $projects->payloads($device->workspace_id, $device->user_id, $request->boolean('archived'))]);
    }

    /**
     * One client folder as devices see it (the counts come from `withCount`); ProjectTree adds the tree fields.
     *
     * @return array<string, mixed>
     */
    public static function clientPayload(Client $client): array
    {
        return [
            'id' => $client->id,
            'name' => $client->name,
            'color' => $client->color,
            'avatar' => $client->avatar,
            // Since 2.0.0-cd: its icon, colour token and description, its files and its last activity (`withActivity`).
            ...ProjectLooks::payload($client),
            'pinned' => (bool) $client->pinned,
            'retention_days' => $client->retention_days,
            // Since 2.0.0-am (STO-A): "Keep this project's recordings forever": retention never moves them.
            'keep_forever' => $client->keep_forever === true,
            // Since 2.0.0-dt: its maker's yes, so a share link opens what came into it by itself too.
            'link_yes' => $client->link_yes_at !== null,
            // Since v1.1.2: the client's default language (null = the console default / automatic).
            'language' => LanguageChoice::normalize($client->language),
            // Since v1.4: call notes and memory after each call for this client.
            'ai_notes' => (bool) ($client->ai_notes ?? true),
            // Since v1.5: false = the desktop keeps no screen moments of meetings filed under it.
            'screens' => (bool) ($client->screens ?? true),
            // Since v1.8 (contract 1.8.0-e): `always` = "Always transcribe calls in this project"; `ask` by default.
            'transcribe_calls' => $client->transcribe_calls === 'always' ? 'always' : 'ask',
            'keyterm_count' => (int) $client->getAttribute('keyterms_count'),
            'session_count' => (int) $client->getAttribute('capture_sessions_count'),
            // Since 2.0.0-ai (UX-09): when it was archived; null while it is not.
            'archived_at' => $client->archived_at?->toAtomString(),
            'updated_at' => $client->updated_at?->toAtomString(),
        ];
    }
}
