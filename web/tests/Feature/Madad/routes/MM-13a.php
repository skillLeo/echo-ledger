<?php

declare(strict_types=1);

use App\Models\Device;
use App\Services\InterfaceFlags;
use App\Services\Madad\AgreementLinks;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';

// What the button of the right link sends. The same press is tried on every link that does not open.
$press = [];

$links = function (Device $owner) use (&$press): array {
    $w = factsWorld($owner->user()->firstOrFail());
    $agreement = factsAgreement($w, ['status' => 'sent', 'sent_at' => now()]);
    $links = app(AgreementLinks::class);
    $made = [];
    foreach (['right' => [], 'ended' => ['ends_at' => now()->subSecond()], 'taken back' => ['withdrawn_at' => now()]] as $which => $state) {
        ['link' => $link, 'url' => $url] = $links->make($agreement->id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
        $link->update($state);
        $made[$which] = basename($url);
        if ($which === 'right') {
            $press = ['answer' => 'yes', 'fingerprint' => $agreement->text_hash, 'code' => $links->code($link)];
        }
    }

    return $made;
};

$page = ['flag' => InterfaceFlags::MD_AGREED, 'answer' => 200, 'links' => $links];

return [
    'public.madad.agreement.show' => ['method' => 'GET', ...$page],
    'public.madad.agreement.answer' => ['method' => 'POST', 'body' => &$press, ...$page],
    'public.madad.agreement.copy' => ['method' => 'GET', ...$page],
];
