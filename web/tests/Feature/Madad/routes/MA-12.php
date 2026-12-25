<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\Madad\ComparedAfterCall;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// A call whose captions had another price than the best transcript.
$compared = static function (Device $device): CaptureSession {
    $call = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id, 'duration_ms' => 1_200_000]);
    Fx::transcript($call, 'It costs 50,000 riyals.', TranscriptKind::Live);
    Fx::transcript($call, 'It costs 15,000 riyals.');
    app(ComparedAfterCall::class)->compare($call);

    return $call;
};
$point = static fn (CaptureSession $call): string => app(ComparedAfterCall::class)->of($call)['points'][0]['id'];

return [
    'api.madad.calls.to-confirm' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_window', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => '/api/madad/calls/'.$compared($owner)->id.'/to-confirm']],
    'api.madad.calls.to-confirm.answer' => ['method' => 'PUT', 'right' => 'sessions:write', 'flag' => 'md_window', 'answer' => 200,
        'make' => function (Device $owner) use ($compared, $point): array {
            $call = $compared($owner);

            return ['uri' => "/api/madad/calls/{$call->id}/to-confirm/{$point($call)}", 'body' => ['right' => 'screen']];
        },
        'mixes' => function (Device $owner, Device $stranger) use ($compared, $point): array {
            [$mine, $theirs] = [$compared($owner), $compared($stranger)];
            // Both calls are alike, so only the call is a stranger's in the first; in the second the point is no call's of the owner.
            app(ComparedAfterCall::class)->of($mine);

            return [['uri' => "/api/madad/calls/{$theirs->id}/to-confirm/{$point($mine)}", 'body' => ['right' => 'screen']]];
        }],
];
