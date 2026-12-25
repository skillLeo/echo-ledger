<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;
use Illuminate\Support\Facades\Http;

require_once dirname(__DIR__, 2).'/Assist/Support/assist_helpers.php';
require_once dirname(__DIR__).'/Support/call_tickets.php';

return [
    'api.madad.projects.try' => ['method' => 'POST', 'right' => 'sessions:write', 'flag' => 'md_people', 'answer' => 200,
        'make' => function (Device $owner): array {
            assistRelaySetUp();
            callTicketsSetUp();
            callChecksFor($owner);
            Http::fake(['relay.example.com/v1/madad/try' => Http::response(['answer' => 'quiet', 'micro_usd' => 0])]);
            $file = Client::factory()->create(['user_id' => $owner->user_id, 'workspace_id' => $owner->workspace_id]);

            return ['uri' => "/api/madad/projects/{$file->id}/try", 'body' => ['text' => 'The website is 4,000 riyals.']];
        }],
];
