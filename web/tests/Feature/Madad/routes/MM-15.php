<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Device;

/** The address of the sources of a file of [$of] that has one document. */
$file = function (Device $of): string {
    $client = Client::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id]);
    ClientFile::query()->withoutGlobalScopes()->create(['workspace_id' => $of->workspace_id, 'user_id' => $of->user_id, 'client_id' => $client->id,
        'name' => 'OWNERS-DOCUMENT.pdf', 'mime' => 'application/pdf', 'size_bytes' => 900, 'path' => 'client-files/owners.elr', 'status' => 'ready']);

    return "/api/madad/projects/{$client->id}/sources";
};

return [
    'api.madad.projects.sources.index' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_window', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => $file($owner)]],
    'api.madad.projects.sources.text' => ['method' => 'POST', 'right' => 'sessions:write', 'flag' => 'md_window', 'answer' => 201,
        'make' => fn (Device $owner): array => ['uri' => $file($owner).'/text', 'body' => ['text' => 'The office opens at nine.']]],
];
