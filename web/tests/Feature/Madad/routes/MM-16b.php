<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;

return [
    'api.madad.calls.who' => ['method' => 'POST', 'right' => 'sessions:write', 'flag' => 'md_window', 'answer' => 200, 'list' => true,
        'make' => function (Device $owner): array {
            $file = Client::factory()->create(['user_id' => $owner->user_id, 'workspace_id' => $owner->workspace_id, 'name' => 'Harbor Foods MARKWHO']);
            $file->contacts()->create(['name' => 'Ali Hassan', 'phone' => '+966 50 123 4567']);

            return ['uri' => '/api/madad/calls/who', 'body' => ['name' => 'Ali Hassan'], 'secret' => 'MARKWHO'];
        }],
];
