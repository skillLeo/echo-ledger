<?php

declare(strict_types=1);

use App\Models\ClientPageDraft;
use App\Models\Device;
use App\Services\InterfaceFlags;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\PageSwitch;

require_once dirname(__DIR__).'/Support/answer_world.php';

// The page after a call on the phone of its owner: "What now?" and "Check" of a call that is ready to look at.
$call = function (Device $owner, string $end = '', array $body = [], string $id = 'l1'): array {
    $w = factsWorld($owner->user()->firstOrFail());
    $w['session']->forceFill(['caller_name' => 'James Miller', 'caller_source' => 'phone'])->save();
    $line = ['id' => $id, 'group' => 'tasks', 'who' => 'me', 'topic' => null, 'label' => [], 'text' => ['en' => 'Sends the photos'], 'value' => [], 'note' => [], 'asks' => [], 'options' => [], 'proof' => [['s0', 'I send the photos']], 'start_ms' => 1000, 'end_ms' => 2000, 'fact' => null];
    ClientPageDraft::query()->forceCreate(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'capture_session_id' => $w['session']->id, 'state' => 'ready', 'languages' => 'en', 'wanted_at' => now(),
        'body' => ['lines' => [$line], 'left_out' => [], 'not_said' => [], 'now' => ['confirm', 'a task'], 'changed' => []]]);

    return ['uri' => '/api/madad/calls/'.$w['session']->id.'/page'.$end, 'body' => $body];
};
// A page that is out already. The four digits are given, so its link can be made.
$page = function (Device $owner, string $end, array $body = []): array {
    $w = pageWorld(user: $owner->user()->firstOrFail());

    return ['uri' => '/api/madad/pages/'.$w['page'].$end, 'body' => $body];
};
// James needs more time: the page can be closed.
$said = function (Device $owner, bool $isPress): array {
    $w = pageWorld(user: $owner->user()->firstOrFail());
    pagePress(pageLink($w), ['answer' => 'no', 'reason' => 'more time']);

    return ['uri' => '/api/madad/pages/'.$w['page'].'/answer', 'body' => $isPress ? ['do' => 'close', 'seen' => $w['door']->page($w['page'])->standing(), 'version' => 1] : []];
};
$ofCall = ['flag' => [PageSwitch::FLAG, InterfaceFlags::MD_PEOPLE], 'answer' => 200];
$ofPage = ['flag' => PageSwitch::FLAG, 'answer' => 200];
[$look, $press] = [['method' => 'GET', 'right' => 'library:read'], ['method' => 'POST', 'right' => 'sessions:write']];

return [
    'api.madad.phone.call.now' => [...$look, ...$ofCall, 'make' => fn (Device $owner): array => $call($owner)],
    'api.madad.phone.call.want' => [...$press, ...$ofCall, 'make' => fn (Device $owner): array => $call($owner, '/want')],
    'api.madad.phone.call.change' => [...$press, ...$ofCall, 'make' => fn (Device $owner): array => $call($owner, '/change', ['do' => 'out', 'id' => 'l1']),
        // A line of somebody else's call under the owner's own call, and the other way round.
        'mixes' => fn (Device $owner, Device $stranger): array => [
            $call($owner, '/change', ['do' => 'out', 'id' => 'l2']),
            $call($stranger, '/change', ['do' => 'out', 'id' => 'l1'], 'l2'),
        ]],
    'api.madad.phone.call.next' => [...$press, ...$ofCall, 'make' => function (Device $owner) use ($call): array {
        $made = $call($owner, '/next');
        $check = CheckPage::of(explode('/', $made['uri'])[4], $owner->user()->firstOrFail(), (int) ClientPageDraft::query()->withoutGlobalScopes()->latest('id')->value('workspace_id'));

        return [...$made, 'body' => ['seen' => $check?->page()?->fingerprint()]];
    }],
    'api.madad.phone.page.send' => [...$look, ...$ofPage, 'make' => fn (Device $owner): array => $page($owner, '/send')],
    'api.madad.phone.page.send.press' => [...$press, ...$ofPage, 'make' => fn (Device $owner): array => $page($owner, '/send', ['how' => 'link', 'last4' => '4711'])],
    'api.madad.phone.page.pressed' => [...$press, ...$ofPage, 'make' => fn (Device $owner): array => $page($owner, '/pressed', ['to' => 'james'])],
    'api.madad.phone.page.pdf' => [...$look, ...$ofPage, 'make' => fn (Device $owner): array => $page($owner, '/file/pdf')],
    'api.madad.phone.page.answer' => [...$look, ...$ofPage, 'make' => fn (Device $owner): array => $said($owner, false)],
    'api.madad.phone.page.answer.press' => [...$press, ...$ofPage, 'make' => fn (Device $owner): array => $said($owner, true)],
];
