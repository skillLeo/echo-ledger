<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\Device;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/call_tickets.php';

return [
    'api.madad.calls.ticket' => ['method' => 'POST', 'right' => 'stt:token', 'answer' => 200,
        'make' => function (Device $owner): array {
            callTicketsSetUp();
            callChecksFor($owner);

            return ['uri' => '/api/madad/calls/'.Fx::session($owner->user, $owner, ['status' => SessionStatus::Recording])->id.'/ticket'];
        }],
    // It takes no id at all, so there is none to mix: an address with one does not exist.
    'api.internal.madad.call-keys' => ['method' => 'GET', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => '/api/internal/madad/call-keys'],
        'mixes' => fn (Device $owner, Device $stranger): array => [['uri' => '/api/internal/madad/call-keys/'.$stranger->id]]],
];
