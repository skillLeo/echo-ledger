<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\Device;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/call_tickets.php';

return [
    // The app has to know why there is no ticket, so a flag that is off is 403 with turned_off.
    'api.madad.calls.ticket' => ['method' => 'POST', 'right' => 'stt:token', 'flag' => CALL_FLAGS, 'off' => 403, 'answer' => 200,
        'make' => function (Device $owner): array {
            callTicketsSetUp();
            callChecksFor($owner);

            return ['uri' => '/api/madad/calls/'.Fx::session($owner->user, $owner, ['status' => SessionStatus::Recording])->id.'/ticket'];
        }],
    // The public keys: they name nobody and are sent nothing.
    'api.internal.madad.call-keys' => ['method' => 'GET', 'nobodys' => true, 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => '/api/internal/madad/call-keys']],
];
