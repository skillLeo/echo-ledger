<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Sending\SendPage;
use App\Services\Madad\Window\PagePass;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Support/page_world.php';

// Check and Send of a call in a window of the app: the cases of AG-05, for the one call that the window was opened for.
$check = require __DIR__.'/AG-05.php';
$call = static fn (array $made): string => explode('/', $made['uri'])[3];
$in = static fn (string $name): array => [...array_diff_key($check['madad.calls.page'.$name], ['make' => 0, 'mixes' => 0]), 'make' => function (Device $owner) use ($check, $name, $call): array {
    $made = $check['madad.calls.page'.$name]['make']($owner);

    return [...$made, 'call' => $call($made), 'uri' => str_replace('/madad/', '/madad/window/', $made['uri'])];
}];
// The page that "Next" makes of it, which goes out from Send.
$page = function (Device $owner, string $end, ?Closure $body = null) use ($check, $call): array {
    $made = $check['madad.calls.page.next']['make']($owner);
    [$user, $workspace] = [$owner->user()->firstOrFail(), (int) $owner->workspace_id];
    $id = CheckPage::of($call($made), $user, $workspace)?->next((string) $made['body']['seen']);
    $send = SendPage::of((string) $id, $workspace, $user);

    return ['call' => $call($made), 'uri' => '/madad/window/pages/'.$id.$end, 'body' => $send === null || $body === null ? [] : $body($send)];
};
$flag = ['flag' => $check['madad.calls.page']['flag'], 'answer' => 200];
$other = static fn (Device $owner): string => $call($check['madad.calls.page']['make']($owner));

return [
    'api.madad.calls.page-address' => ['method' => 'POST', 'right' => 'sessions:write', ...$flag, 'make' => fn (Device $owner): array => ['uri' => '/api/madad/calls/'.$other($owner).'/page-address', 'body' => ['proof' => hash('sha256', 'proof')]]],
    'madad.door.show' => ['method' => 'GET', 'anybodys' => true, 'answer' => 200, 'make' => fn (Device $owner): array => ['uri' => '/madad/window']],
    'madad.door.enter' => ['method' => 'POST', ...$flag, 'make' => function (Device $owner) use ($other): array {
        Fx::token($owner);

        return ['uri' => '/madad/window', 'body' => ['secret' => PagePass::give($owner, (int) $owner->tokens()->max('id'), $other($owner), hash('sha256', 'proof')), 'proof' => 'proof']];
    }],
    'madad.window.calls.page' => $in(''),
    'madad.window.calls.page.check' => $in('.check'),
    'madad.window.calls.page.want' => $in('.want'),
    'madad.window.calls.page.change' => [...$in('.change'), 'mixes' => function (Device $owner) use ($check, $other): array {
        $made = $check['madad.calls.page.change']['make']($owner);

        // Another call of the same person, and a line that is not in this one.
        return [['uri' => str_replace('/madad/', '/madad/window/', $made['uri']), 'body' => $made['body']], ['uri' => '/madad/window/calls/'.$other($owner).'/page/change', 'body' => ['do' => 'out', 'id' => 'l2']]];
    }],
    'madad.window.calls.page.next' => $in('.next'),
    'madad.window.calls.page.sound' => ['method' => 'GET', ...$flag, 'make' => function (Device $owner) use ($other): array {
        $id = $other($owner);
        Fx::fakeRecordingsDisk();
        Fx::readyRecording(CaptureSession::query()->withoutGlobalScopes()->findOrFail($id), 'the sound of the call');

        return ['call' => $id, 'uri' => '/madad/window/calls/'.$id.'/page/sound'];
    }],
    'madad.window.pages.send' => ['method' => 'GET', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/send')],
    'madad.window.pages.file' => ['method' => 'GET', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/file/word'), 'mixes' => fn (Device $owner, Device $stranger): array => [$page($stranger, '/file/word'), $page($owner, '/file/word')]],
    'madad.window.pages.send.press' => ['method' => 'POST', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/send', static fn (SendPage $send): array => ['seen' => $send->page->fingerprint(), 'how' => 'link', 'to' => $send->people('en')[0]['id'], 'answers' => [$send->people('en')[0]['id']], 'language' => 'en', 'last4' => [$send->people('en')[0]['id'] => '4711']])],
    'madad.window.pages.pressed' => ['method' => 'POST', ...$flag, 'make' => fn (Device $owner): array => $page($owner, '/pressed', static fn (SendPage $send): array => ['to' => $send->people('en')[0]['id']])],
];
