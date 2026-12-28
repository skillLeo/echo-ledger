<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;

return [
    'api.madad.projects.names.add' => ['method' => 'POST', 'flag' => 'md_window', 'right' => 'sessions:write', 'answer' => 201,
        'make' => fn (Device $owner): array => [
            'uri' => '/api/madad/projects/'.Client::factory()->create(['user_id' => $owner->user_id, 'workspace_id' => $owner->workspace_id])->id.'/names',
            'body' => ['name' => 'Zentrix'],
        ]],
];
