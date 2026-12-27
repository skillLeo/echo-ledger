<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;

require_once dirname(__DIR__).'/Support/pack_world.php';

// A file with a deal and a private rule in it: whoever may not have it must see neither its name nor a number.
$file = function (Device $of): Client {
    $file = Client::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id, 'name' => 'MARKFILE Harbor']);
    packDeal(packCall($file, '2026-12-01 15:00:00'), packTopic($file, 'website', 'price', ['en' => 'Website']), 1000, 'Five thousand is fine.', 5000);
    factsRule(['client' => $file]);

    return $file;
};

return [
    'api.madad.projects.index' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_people', 'answer' => 200, 'list' => true,
        'make' => fn (Device $owner): array => ['uri' => '/api/madad/projects', 'secret' => $file($owner)->name]],
    'api.madad.projects.show' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_people', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => "/api/madad/projects/{$file($owner)->id}"]],
    'api.madad.projects.save' => ['method' => 'PATCH', 'right' => 'sessions:write', 'flag' => 'md_people', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => "/api/madad/projects/{$file($owner)->id}", 'body' => ['kind' => 'supplier']]],
];
