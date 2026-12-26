<?php

declare(strict_types=1);

use App\Models\ClientAgreementLink;
use App\Models\Device;
use App\Services\InterfaceFlags;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageSwitch;
use App\Services\Workspaces\CurrentWorkspace;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';
require_once dirname(__DIR__).'/Support/page_world.php';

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

// A file for the changes on a page after a call (AG-08): only a link of one of its people takes one.
$file = [];
$ofPage = function (Device $owner) use (&$file): array {
    return CurrentWorkspace::runAs((int) $owner->workspace_id, function () use ($owner, &$file): array {
        $w = pageWorld(user: $owner->user()->firstOrFail());
        $right = pageLink($w);
        $file = ['code' => app(AgreementLinks::class)->code(ClientAgreementLink::acrossPeople()->where('token_hash', hash('sha256', $right))->sole()), 'name' => 'Plan.pdf', 'type' => 'application/pdf', 'size' => '900', 'sha256' => str_repeat('a', 64)];
        $made = ['right' => $right];
        foreach (['ended' => ['ends_at' => now()->subSecond()], 'taken back' => ['withdrawn_at' => now()]] as $which => $state) {
            $made[$which] = pageLink(pageWorld(user: $owner->user()->firstOrFail()));
            ClientAgreementLink::acrossPeople()->where('token_hash', hash('sha256', $made[$which]))->sole()->update($state);
        }

        return $made;
    }, (int) $owner->user_id);
};

return [
    'public.madad.agreement.files' => ['method' => 'POST', 'body' => &$file, 'flag' => PageSwitch::FLAG, 'answer' => 200, 'links' => $ofPage],
    'public.madad.agreement.show' => ['method' => 'GET', ...$page],
    'public.madad.agreement.answer' => ['method' => 'POST', 'body' => &$press, ...$page],
    'public.madad.agreement.copy' => ['method' => 'GET', ...$page],
];
