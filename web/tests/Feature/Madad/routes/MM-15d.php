<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;

return [
    'api.madad.projects.try.rating' => ['method' => 'POST', 'right' => 'sessions:write', 'flag' => 'md_people', 'answer' => 204,
        'make' => function (Device $owner): array {
            $file = Client::factory()->create(['user_id' => $owner->user_id, 'workspace_id' => $owner->workspace_id]);

            return ['uri' => "/api/madad/projects/{$file->id}/try/rating", 'body' => ['check' => 1, 'good' => true]];
        }],
];
