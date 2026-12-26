<?php

declare(strict_types=1);

use App\Models\Device;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\PageSwitch;

require_once dirname(__DIR__).'/Support/page_world.php';

// "Send" of a page after a call that is out already. The four digits are given, so its link can be made.
$page = function (Device $owner, string $end, array $body = []): array {
    $w = pageWorld(user: $owner->user()->firstOrFail());
    $w['door']->press($w['page'], function (Page $page) use (&$seen): void {
        $seen = $page->fingerprint();
    });

    return ['uri' => '/madad/pages/'.$w['page'].$end, 'body' => $body === [] ? [] : ['seen' => $seen, ...$body]];
};
$flag = ['flag' => PageSwitch::FLAG, 'answer' => 200];

return [
    'madad.pages.send' => ['method' => 'GET', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/send')],
    'madad.pages.send.press' => ['method' => 'POST', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/send', ['how' => 'link', 'to' => 'james', 'language' => 'en', 'last4' => ['james' => '4711']])],
    'madad.pages.pressed' => ['method' => 'POST', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/pressed', ['to' => 'james'])],
    'madad.pages.file' => ['method' => 'GET', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/file/word'),
        'mixes' => fn (Device $owner, Device $stranger): array => [$page($stranger, '/file/word')]],
];
