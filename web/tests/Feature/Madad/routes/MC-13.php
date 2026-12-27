<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\Device;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/call_tickets.php';

$call = function (Device $owner, string $end = ''): array {
    callTicketsSetUp();
    callChecksFor($owner);

    return ['uri' => '/madad/calls/'.Fx::session($owner->user, $owner, ['status' => SessionStatus::Recording, 'ended_at' => null])->id.$end];
};

return [
    'madad.calls.follow' => ['method' => 'GET', 'flag' => 'md_window', 'answer' => 200, 'make' => fn (Device $owner): array => $call($owner)],
    'madad.calls.follow.ticket' => ['method' => 'POST', 'flag' => 'md_window', 'answer' => 200, 'make' => fn (Device $owner): array => $call($owner, '/ticket')],
];
