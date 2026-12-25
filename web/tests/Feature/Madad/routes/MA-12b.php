<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Models\CaptureSession;
use App\Models\Device;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

$recorded = static function (Device $device): CaptureSession {
    $call = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id]);
    Fx::transcript($call, 'Hello.', TranscriptKind::Live);

    return $call;
};
$lines = ['contract' => '1.3.0', 'lines' => [['id' => 'me-1', 'side' => 'me', 'n' => 1, 'rev' => 1, 'state' => 'clear', 'start_ms' => 0, 'end_ms' => 900, 'ears' => 1,
    'heard' => ['text' => 'Hello.'], 'shown' => ['text' => 'Hello.', 'from' => 'ear1'], 'facts' => []]]];

return [
    'api.madad.calls.lines' => ['method' => 'PUT', 'right' => 'sessions:write', 'flag' => 'md_window', 'answer' => 201,
        'make' => fn (Device $owner): array => ['uri' => '/api/madad/calls/'.$recorded($owner)->id.'/lines', 'body' => $lines],
        // The owner's lines for somebody else's recording.
        'mixes' => fn (Device $owner, Device $stranger): array => [['uri' => '/api/madad/calls/'.$recorded($stranger)->id.'/lines', 'body' => $lines]]],
];
