<?php

declare(strict_types=1);

use App\Models\Device;
use App\Services\Madad\PageSwitch;

require_once dirname(__DIR__).'/Support/answer_world.php';
require_once dirname(__DIR__).'/Support/page_files.php';

// The owner's answer to a page that James does not say yes to yet, and a file he sent with his changes.
$world = static function (Device $owner): array {
    $w = pageWorld(user: $owner->user()->firstOrFail());
    pagePress(pageLink($w), ['answer' => 'no', 'reason' => 'more time']);

    return $w;
};
// Page and file of one person: James sent the file with the change he asks for.
$file = static function (Device $owner): array {
    $w = pageWorld(user: $owner->user()->firstOrFail());
    $token = pageLink($w);
    $list = filePage($token);
    $id = fileSend($token, pageForm(pageGet($token))['code'], 'plan.txt', 'The plan in invented words.');
    pageTap($token, fileAdd($token, $list, $id)->assertOk(), 'answer', 'changes', ['name' => 'James Carter'])->assertOk();

    return [$w['page'], $id];
};
$address = static fn (string $page, string $file): array => ['uri' => "/madad/pages/{$page}/answer/files/{$file}"];
$page = ['flag' => PageSwitch::FLAG, 'answer' => 200];

return [
    'madad.pages.answer' => ['method' => 'GET', ...$page, 'make' => fn (Device $owner) => ['uri' => '/madad/pages/'.$world($owner)['page'].'/answer']],
    'madad.pages.answer.file' => ['method' => 'GET', ...$page, 'make' => fn (Device $owner): array => $address(...$file($owner)),
        'mixes' => function (Device $owner, Device $stranger) use ($file, $address): array {
            [[$mine, $myFile], [$theirs, $theirFile]] = [$file($owner), $file($stranger)];

            return [$address($mine, $theirFile), $address($theirs, $myFile)];
        }],
    // The first step of a change by the owner: it shows the list, and nothing is saved.
    'madad.pages.answer.press' => ['method' => 'POST', ...$page, 'make' => function (Device $owner) use ($world): array {
        $w = $world($owner);

        return ['uri' => "/madad/pages/{$w['page']}/answer", 'body' => ['do' => 'change', 'seen' => $w['door']->page($w['page'])->standing(), 'version' => '1', 'list' => '']];
    }],
];
