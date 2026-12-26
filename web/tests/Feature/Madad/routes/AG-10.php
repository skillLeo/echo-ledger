<?php

declare(strict_types=1);

use App\Models\Device;
use App\Services\Madad\PageLinks;
use App\Services\Madad\PageSwitch;

require_once dirname(__DIR__).'/Support/page_world.php';

// A page after a call that nobody answered yet: its files are the text as it stands, and asking for its PDF makes nothing.
$links = function (Device $owner): array {
    $w = pageWorld(user: $owner->user()->firstOrFail());
    $made = [];
    foreach (['ended' => ['ends_at' => now()->subSecond()], 'taken back' => ['withdrawn_at' => now()], 'right' => []] as $which => $state) {
        ['link' => $link, 'url' => $url] = app(PageLinks::class)->make($w['page'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id, 'james', '4711');
        $link->update($state);
        $made[$which] = basename($url);
    }

    return $made;
};
$page = ['flag' => PageSwitch::FLAG, 'answer' => 200, 'links' => $links];

return [
    'public.madad.paper.pdf' => ['method' => 'GET', ...$page],
    'public.madad.paper.make' => ['method' => 'POST', ...$page],
    'public.madad.paper.word' => ['method' => 'GET', ...$page],
];
