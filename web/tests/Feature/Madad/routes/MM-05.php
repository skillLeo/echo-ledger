<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;

$file = fn (Device $of): string => Client::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id])->id;
$call = fn (Device $of): string => CaptureSession::factory()->open()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id])->id;
$pack = fn (string $call, string $file): array => ['uri' => '/api/internal/madad/calls/pack', 'body' => ['call' => $call, 'file_id' => $file]];
$ofProject = fn (string $page, array $more = []): array => ['right' => 'library:read', 'answer' => 200, 'make' => fn (Device $owner): array => ['uri' => "/api/madad/projects/{$file($owner)}/{$page}", ...$more]];
$saysOf = function (Device $owner) use ($file): array {
    $id = $file($owner);

    return ['uri' => "/api/madad/projects/{$id}/speak", 'body' => ['name' => Client::query()->withoutGlobalScopes()->findOrFail($id)->name, 'spoken_to_as' => 'him']];
};

return [
    'api.internal.madad.calls.pack' => ['method' => 'POST', 'flag' => 'md_check', 'answer' => 200,
        'make' => fn (Device $owner): array => $pack($call($owner), $file($owner)),
        'mixes' => fn (Device $owner, Device $stranger): array => [$pack($call($owner), $file($stranger)), $pack($call($stranger), $file($owner))]],
    'api.madad.projects.before' => ['method' => 'GET', 'flag' => 'md_window', ...$ofProject('before')],
    'api.madad.projects.where' => ['method' => 'GET', 'flag' => ['md_window', 'md_people'], ...$ofProject('where')],
    'api.madad.projects.where.save' => ['method' => 'PUT', 'flag' => ['md_window', 'md_people'], ...$ofProject('where', ['body' => ['country' => 'PK', 'city' => 'karachi']]), 'right' => 'sessions:write'],
    'api.madad.projects.speak' => ['method' => 'GET', 'flag' => ['md_window', 'md_people'], ...$ofProject('speak')],
    'api.madad.projects.speak.save' => ['method' => 'PUT', 'flag' => ['md_window', 'md_people'], 'right' => 'sessions:write', 'answer' => 200, 'make' => $saysOf],
];
