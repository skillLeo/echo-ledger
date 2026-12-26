<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\PageSwitch;

require_once dirname(__DIR__).'/Support/agreed_world.php';

// A page both sides said yes to, and another price in a later call that its owner called right.
$world = static function (Device $owner): array {
    $user = $owner->user()->firstOrFail();
    $file = Client::factory()->create(['user_id' => $user->id, 'name' => 'James']);
    $website = packTopic($file, 'website', 'price', ['en' => 'Website']);
    $page = agreedYesPage($file, null, [agreedLine('price', $website, agreedMoney(5000))], '2026-12-02 10:00');
    $fact = packDeal(packCall($file, '2026-12-10 10:00'), $website, 60_000, 'Okay, then 4,500.', 4500);

    return ['uri' => "/madad/pages/{$page}/only-change", 'body' => ['fact' => $fact->id]];
};

return [
    'madad.pages.only-change' => ['method' => 'POST', 'flag' => PageSwitch::FLAG, 'answer' => 200, 'make' => $world,
        'mixes' => function (Device $owner, Device $stranger) use ($world): array {
            [$mine, $theirs] = [$world($owner), $world($stranger)];

            return [['uri' => $theirs['uri'], 'body' => $mine['body']]];
        }],
];
