<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;
use App\Models\MadadCall;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/call_tickets.php';

$agreement = static fn (string $call): array => ['uri' => '/api/internal/madad/calls/agreement', 'body' => [
    'call' => $call, 'file_v' => 1, 'langs' => ['en', 'ar'], 'agreed_at' => now()->toAtomString(),
    'items' => [['topic' => ['id' => 'website', 'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ']],
        'words' => ['en' => '4,500 SAR', 'ar' => '4,500 ريال', 'ur' => '4,500 ریال'],
        'deal' => ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'proof' => [
            ['kind' => 'this_call', 'line_id' => 'me-1', 'start_ms' => 0, 'end_ms' => 900, 'said_by' => 'me', 'quote' => 'The website is 4,500 riyals.', 'quote_lang' => 'en'],
            ['kind' => 'user', 'text' => 'I said it', 'at' => now()->toAtomString(), 'said_by' => 'me'],
            ['kind' => 'this_call', 'line_id' => 'them-1', 'start_ms' => 1000, 'end_ms' => 1900, 'said_by' => 'them', 'quote' => 'Yes, that is right.', 'quote_lang' => 'en'],
        ]]]],
]];
/** A call that goes on, in a file of its person; [$rights] is what its newest ticket gave. */
$call = static function (Device $device, array $rights = ['agreed']) use ($agreement): array {
    callChecksFor($device);
    // In the call's own workspace: whoever an earlier case signed in may stand in another one.
    $file = Client::factory()->create(['user_id' => $device->user_id, 'workspace_id' => $device->workspace_id]);
    $session = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id, 'client_id' => $file->id, 'status' => 'recording', 'started_at' => now(), 'ended_at' => null]);
    MadadCall::query()->create(['capture_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'tickets' => 1,
        'rights' => $rights, 'client_id' => $file->id, 'file_version' => 1, 'held_cents' => 50, 'ticket_ends_at' => now()->addMinutes(10)]);

    return $agreement($session->id);
};

return [
    'api.internal.madad.calls.agreement' => ['method' => 'POST', 'flag' => 'md_agreed', 'answer' => 200,
        'make' => static fn (Device $owner): array => $call($owner),
        // The call is the only thing it names: one that got no ticket, one that nobody made, and one whose ticket allows no agreement.
        'mixes' => static fn (Device $owner, Device $stranger): array => [
            $agreement(Fx::session($owner->user, $owner)->id), $agreement(Fx::session($stranger->user, $stranger)->id), $agreement((string) Str::ulid()), $call($stranger, ['checks']),
        ]],
];
