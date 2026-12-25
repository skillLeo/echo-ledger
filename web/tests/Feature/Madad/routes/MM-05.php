<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;

$file = fn (Device $of): string => Client::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id])->id;
$call = fn (Device $of): string => CaptureSession::factory()->open()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id])->id;
$pack = fn (string $call, string $file): array => ['uri' => '/api/internal/madad/calls/pack', 'body' => ['call' => $call, 'file_id' => $file]];

return [
    'api.internal.madad.calls.pack' => ['method' => 'POST', 'flag' => 'md_check', 'answer' => 200,
        'make' => fn (Device $owner): array => $pack($call($owner), $file($owner)),
        'mixes' => fn (Device $owner, Device $stranger): array => [$pack($call($owner), $file($stranger)), $pack($call($stranger), $file($owner))]],
    'api.madad.files.before' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_window', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => "/api/madad/files/{$file($owner)}/before"]],
];
