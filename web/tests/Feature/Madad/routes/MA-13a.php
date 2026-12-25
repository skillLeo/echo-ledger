<?php

declare(strict_types=1);

use App\Models\Device;
use App\Models\MadadCall;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/call_tickets.php';

$numbers = static fn (string $call): array => ['uri' => '/api/internal/madad/calls/numbers', 'body' => ['call' => $call, 'part' => 1,
    'rows' => [['language' => 'ur', 'engine' => 'mai-2.5', 'job' => 'ear2', 'asked' => 1, 'right' => 1, 'tries' => 1, 'cost_micro_usd' => 100]]]];
/** A call that is over, so its flag decides: one whose ticket still runs may book what it spent (CallNumbersTest). */
$over = static function (Device $device, int $hoursAgo) use ($numbers): array {
    callChecksFor($device);
    $session = Fx::session($device->user, $device);
    MadadCall::query()->create(['capture_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'tickets' => 1,
        'held_cents' => 50, 'ticket_ends_at' => now()->subHours($hoursAgo)]);

    return $numbers($session->id);
};

return [
    'api.internal.madad.calls.numbers' => ['method' => 'POST', 'flag' => CALL_FLAGS, 'answer' => 200,
        'make' => static fn (Device $owner): array => $over($owner, 1),
        // The call is the only thing it names: one that got no ticket, one that nobody made, and one that ended too long ago.
        'mixes' => static fn (Device $owner, Device $stranger): array => [
            $numbers(Fx::session($owner->user, $owner)->id), $numbers(Fx::session($stranger->user, $stranger)->id), $numbers((string) Str::ulid()), $over($stranger, 30),
        ]],
];
