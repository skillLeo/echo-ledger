<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;

$file = fn (Device $of): string => Client::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id])->id;
$call = fn (Device $of): string => CaptureSession::factory()->open()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id])->id;
$pack = fn (string $call, string $file): array => ['uri' => '/api/internal/madad/calls/pack', 'body' => ['call' => $call, 'file_id' => $file]];
$ofFile = fn (string $page, array $more = []): array => ['right' => 'library:read', 'answer' => 200, 'make' => fn (Device $owner): array => ['uri' => "/api/madad/files/{$file($owner)}/{$page}", ...$more]];

return [
    'api.internal.madad.calls.pack' => ['method' => 'POST', 'flag' => 'md_check', 'answer' => 200,
        'make' => fn (Device $owner): array => $pack($call($owner), $file($owner)),
        'mixes' => fn (Device $owner, Device $stranger): array => [$pack($call($owner), $file($stranger)), $pack($call($stranger), $file($owner))]],
    'api.madad.files.before' => ['method' => 'GET', 'flag' => 'md_window', ...$ofFile('before')],
    'api.madad.files.where' => ['method' => 'GET', 'flag' => ['md_window', 'md_people'], ...$ofFile('where')],
    'api.madad.files.where.save' => ['method' => 'PUT', 'flag' => ['md_window', 'md_people'], ...$ofFile('where', ['body' => ['country' => 'PK', 'city' => 'karachi']]), 'right' => 'sessions:write'],
];
