<?php

declare(strict_types=1);

use App\Models\ClientPageDraft;
use App\Models\Device;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\PageSwitch;

require_once dirname(__DIR__).'/Support/page_world.php';

// "What now?" and "Check" of a page after a call that is ready to look at.
$call = function (Device $owner, string $end = '', array $body = []): array {
    $w = factsWorld($owner->user()->firstOrFail());
    $line = ['id' => 'l1', 'group' => 'tasks', 'who' => 'me', 'topic' => null, 'label' => [], 'text' => ['en' => 'Sends the photos'], 'value' => [], 'note' => [], 'asks' => [], 'options' => [], 'proof' => [['s0', 'I send the photos']], 'start_ms' => 0, 'end_ms' => 1000, 'fact' => null];
    ClientPageDraft::query()->forceCreate(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'capture_session_id' => $w['session']->id, 'state' => 'ready', 'languages' => 'en', 'wanted_at' => now(),
        'body' => ['lines' => [$line], 'left_out' => [], 'not_said' => [], 'now' => ['confirm', 'a task'], 'changed' => []]]);

    return ['uri' => '/madad/calls/'.$w['session']->id.'/page'.$end, 'body' => $body];
};
$flag = ['flag' => PageSwitch::FLAG, 'answer' => 200];

return [
    'madad.calls.page' => ['method' => 'GET', ...$flag, 'make' => fn (Device $owner): array => $call($owner)],
    'madad.calls.page.check' => ['method' => 'GET', ...$flag, 'make' => fn (Device $owner): array => $call($owner, '/check')],
    'madad.calls.page.want' => ['method' => 'POST', ...$flag, 'make' => fn (Device $owner): array => $call($owner, '/want')],
    'madad.calls.page.change' => ['method' => 'POST', ...$flag, 'make' => fn (Device $owner): array => $call($owner, '/change', ['do' => 'out', 'id' => 'l1'])],
    'madad.calls.page.next' => ['method' => 'POST', ...$flag, 'make' => function (Device $owner) use ($call): array {
        $made = $call($owner, '/next');
        $check = CheckPage::of(explode('/', $made['uri'])[3], $owner->user()->firstOrFail(), (int) ClientPageDraft::query()->withoutGlobalScopes()->latest('id')->value('workspace_id'));

        return [...$made, 'body' => ['seen' => $check?->page()?->fingerprint()]];
    }],
];
