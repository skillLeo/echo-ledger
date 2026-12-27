<?php

declare(strict_types=1);

use App\Models\Device;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Signing\SignSwitch;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Mail;

require_once dirname(__DIR__).'/Support/sign_world.php';

// A page that James said yes to; and an agreement to sign from it that Khalid signed and sent. Both switches are on: the door shuts
// for each of them alone (SignPageTest).
$world = static function (Device $owner): array {
    Mail::fake();
    app(SettingsRepository::class)->set('mail.host', 'smtp.example.test');
    pageSwitch(true);

    return signWorld(user: $owner->user()->firstOrFail());
};
$read = '';
$links = static function (Device $owner) use ($world, &$read): array {
    madadFlag(SignSwitch::FLAG, true);
    $w = $world($owner);
    $id = signMade($w);
    $w['door']->press($id, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    $read = $w['door']->page($id)->fingerprint();
    auth()->forgetGuards();
    $made = [];
    foreach (['ended' => ['ends_at' => now()->subSecond()], 'taken back' => ['withdrawn_at' => now()], 'right' => []] as $which => $state) {
        ['link' => $link, 'url' => $url] = app(PageLinks::class)->make($id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id, 'james', '4711');
        $link->update($state);
        $made[$which] = basename($url);
    }

    return $made;
};
$page = ['flag' => SignSwitch::FLAG, 'answer' => 200];

return [
    'madad.pages.sign' => ['method' => 'GET', ...$page, 'make' => fn (Device $owner): array => ['uri' => '/madad/pages/'.$world($owner)['page'].'/sign']],
    // The step before the signature: it shows the paper, and nothing is saved.
    'madad.pages.sign.press' => ['method' => 'POST', ...$page, 'make' => fn (Device $owner): array => ['uri' => '/madad/pages/'.$world($owner)['page'].'/sign', 'body' => ['do' => 'read', ...signTyped()]]],
    'public.madad.sign' => ['method' => 'GET', ...$page, 'links' => $links],
    // The step before the signature: it asks for the code, for the text that was read. It goes to the address that the owner gave.
    'public.madad.sign.press' => ['method' => 'POST', ...$page, 'body' => static function () use (&$read): array {
        return ['do' => 'code', 'fingerprint' => $read];
    }, 'links' => $links],
];
