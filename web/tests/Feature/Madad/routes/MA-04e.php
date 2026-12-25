<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\Device;
use App\Services\Madad\CallTicket;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/call_tickets.php';

$ask = fn (string ...$calls): array => ['uri' => '/api/internal/madad/calls/must-stop', 'body' => ['calls' => $calls]];

return [
    // Asked about every running call at once: one that may not go on is named in `stop`, where one thing alone would get 404.
    'api.internal.madad.calls.must-stop' => ['method' => 'POST', 'flag' => CALL_FLAGS, 'answer' => 200, 'refused_in' => 'stop',
        'make' => function (Device $owner) use ($ask): array {
            callTicketsSetUp();
            callChecksFor($owner);
            Fx::token($owner);
            $call = Fx::session($owner->user, $owner, ['status' => SessionStatus::Recording]);
            app(CallTicket::class)->for($owner, $call->id);

            return $ask($call->id);
        },
        // A call nobody knows, and somebody's recording that has no ticket.
        'mixes' => fn (Device $owner, Device $stranger): array => [$ask(Fx::MISSING_ID, Fx::session($stranger->user, $stranger, ['status' => SessionStatus::Recording])->id)]],
];
