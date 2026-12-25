<?php

declare(strict_types=1);

use App\Models\Device;
use App\Services\InterfaceFlags;
use App\Services\Madad\AgreementLinks;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';

/** An agreement of [$of] that was sent, with an open link: the path of its links. */
$links = function (Device $of): string {
    $w = factsWorld($of->user()->firstOrFail(), ['workspace_id' => $of->workspace_id]);
    $agreement = factsAgreement($w, ['status' => 'sent', 'sent_at' => now()]);
    app(AgreementLinks::class)->make($agreement->id, $w['client']->id, (int) $of->workspace_id, (int) $of->user_id);

    return "/api/madad/agreements/{$agreement->id}/links";
};
$flag = ['flag' => InterfaceFlags::MD_AGREED];

return [
    'api.madad.agreements.links.show' => ['method' => 'GET', 'right' => 'library:read', ...$flag, 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => $links($owner)]],
    'api.madad.agreements.links.store' => ['method' => 'POST', 'right' => 'sessions:write', ...$flag, 'answer' => 201,
        'make' => fn (Device $owner): array => ['uri' => $links($owner), 'body' => ['client_ref' => 'press-1']]],
    'api.madad.agreements.links.destroy' => ['method' => 'DELETE', 'right' => 'sessions:write', ...$flag, 'answer' => 204,
        'make' => fn (Device $owner): array => ['uri' => $links($owner)]],
];
