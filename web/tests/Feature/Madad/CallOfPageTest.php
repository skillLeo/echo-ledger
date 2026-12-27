<?php

declare(strict_types=1);

use App\Models\ClientAgreement;
use App\Models\User;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\ProjectFacts;

require_once __DIR__.'/Support/page_world.php';

/*
| ProjectFacts::callOfPage: which call a page after a call is from. For its owner, in its project, and for nobody else.
*/

it('tells the owner which call a page is from', function () {
    $w = pageWorld();
    expect($w['door']->callOfPage($w['page']))->toBe($w['session']->id);

    // Version 2 is the same page, and its own row is no page.
    $w['door']->press($w['page'], function (Page $page, int $at) {
        $body = $page->body();
        $body['points'][0]['value']['money'] = 600000;

        return $page->sendNewVersion($body, $page->standing(), $at);
    });
    $second = ClientAgreement::acrossPeople()->where('root_id', $w['page'])->sole();
    expect($w['door']->callOfPage($w['page']))->toBe($w['session']->id)->and($w['door']->callOfPage($second->id))->toBeNull();
});

it('knows no call of a page of somebody else, of another workspace or of another project', function () {
    $w = pageWorld();
    $other = pageWorld();
    $mine = factsWorld($w['user']);
    $elsewhere = ProjectFacts::of($mine['client']->id, (int) $mine['client']->workspace_id, (int) $w['user']->id);

    expect($other['door']->callOfPage($w['page']))->toBeNull()->and($w['door']->callOfPage($other['page']))->toBeNull()
        ->and($elsewhere->callOfPage($w['page']))->toBeNull()->and($w['door']->callOfPage('01mat01fea7c202d1npgw0s769'))->toBeNull()->and($w['door']->callOfPage(''))->toBeNull();
    // For another workspace, or for somebody else, this door does not even open.
    expect(fn () => ProjectFacts::of($w['client']->id, (int) $other['client']->workspace_id, (int) $w['user']->id))->toThrow(LogicException::class)
        ->and(fn () => ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) User::factory()->create()->id))->toThrow(LogicException::class);
});

it('knows none when the page was made without one, and when the call is somebody else\'s or in another file', function () {
    $w = pageWorld();
    $alone = $w['door']->addPage(pageBody(), 'khalid', ['james']);
    expect($w['door']->callOfPage($alone))->toBeNull();

    // Past the app: a row that names a call it has no right to names none.
    $other = pageWorld();
    ClientAgreement::acrossPeople()->whereKey($w['page'])->toBase()->update(['capture_session_id' => $other['session']->id]);
    expect($w['door']->callOfPage($w['page']))->toBeNull();
    ClientAgreement::acrossPeople()->whereKey($w['page'])->toBase()->update(['capture_session_id' => $w['session']->id]);
    expect($w['door']->callOfPage($w['page']))->toBe($w['session']->id);
    $w['session']->forceFill(['client_id' => factsWorld($w['user'])['client']->id])->saveQuietly();
    expect($w['door']->callOfPage($w['page']))->toBeNull();
});
