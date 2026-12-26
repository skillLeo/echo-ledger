<?php

declare(strict_types=1);

use App\Models\ClientAgreementLink;
use App\Models\Device;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageSwitch;
use App\Services\Workspaces\CurrentWorkspace;

require_once dirname(__DIR__).'/Support/page_world.php';

// "Say it" on a page after a call. Nobody would hear it in this test, so the right link gets its list of changes to write in.
$say = [];
$links = function (Device $owner) use (&$say): array {
    return CurrentWorkspace::runAs((int) $owner->workspace_id, function () use ($owner, &$say): array {
        $w = pageWorld(user: $owner->user()->firstOrFail());
        $made = ['right' => pageLink($w)];
        $link = ClientAgreementLink::acrossPeople()->where('token_hash', hash('sha256', $made['right']))->sole();
        $say = ['do' => 'say:', 'code' => app(AgreementLinks::class)->code($link), 'fingerprint' => $w['door']->page($w['page'])->fingerprint(), 'changes' => '', 'picks' => '[]'];
        foreach (['ended' => ['ends_at' => now()->subSecond()], 'taken back' => ['withdrawn_at' => now()]] as $which => $state) {
            $made[$which] = pageLink(pageWorld(user: $owner->user()->firstOrFail()));
            ClientAgreementLink::acrossPeople()->where('token_hash', hash('sha256', $made[$which]))->sole()->update($state);
        }

        return $made;
    }, (int) $owner->user_id);
};
$page = ['flag' => PageSwitch::FLAG, 'answer' => 200, 'links' => $links];

return [
    'public.madad.agreement.voice' => ['method' => 'POST', 'body' => &$say, ...$page],
    'public.madad.agreement.voice.show' => ['method' => 'GET', ...$page],
];
