<?php

declare(strict_types=1);

use App\Models\Device;
use App\Services\InterfaceFlags;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';

return [
    'api.madad.calls.agreement' => ['method' => 'GET', 'right' => 'library:read', 'flag' => InterfaceFlags::MD_AGREED, 'answer' => 200,
        'make' => static function (Device $owner): array {
            $w = factsWorld($owner->user()->firstOrFail(), ['workspace_id' => $owner->workspace_id]);
            $call = $w['session']->id;
            factsAgreement($w, ['lines' => ['call' => $call, 'at' => '2027-01-05T08:19:50.000000Z', 'points' => []]]);

            return ['uri' => "/api/madad/calls/{$call}/agreement"];
        }],
];
