<?php

declare(strict_types=1);

use App\Models\ClientPageDraft;
use App\Services\InterfaceFlags;
use App\Services\Madad\Checking\CheckWords;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/check_world.php';

uses(ApiClient::class);

/*
| A call about health, a court case or bank codes (AG-17): "What now?" marks "Keep it for me" and never a summary, on the web and, through
| the answer for the app, in the call window. The person can still choose the summary. Which words count is Unit/…/PrivateSubjectTest.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE, InterfaceFlags::MD_WINDOW], true);
    $this->travelTo('2027-01-05 10:00:00');
});

/** The call of [$w] with other words in it. */
function privateSaid(array $w, string ...$texts): void
{
    $w['session']->finalTranscript()->first()->update(['segments' => array_map(static fn (int $n, string $text): array => ['channel' => 1 + $n % 2, 'speaker' => $n % 2 === 0 ? 'Me' : 'Client', 'start_ms' => $n * 2000, 'end_ms' => $n * 2000 + 1500, 'text' => $text, 'language' => 'en'], array_keys($texts), $texts)]);
}

/** @return list<string> the ways of "What now?" that carry the mark */
function privateMarked(string $html): array
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
    $marked = [];
    foreach ((new DOMXPath($dom))->query('//*[contains(concat(" ", @class, " "), " opt ")][.//em]') ?: [] as $way) {
        $marked[] = trim((string) $way->getElementsByTagName('b')->item(0)?->textContent);
    }

    return $marked;
}

it('marks "Keep it for me" for a private call, says why, and leaves the summary to the person', function (string $lang) {
    $w = checkWorld([checkLine('l1'), checkTask('l2')]);
    $open = fn (): string => (string) $this->actingAs($w['user'])->get($w['at'].'?lang='.$lang)->assertOk()->getContent();
    expect(privateMarked($open()))->toBe([CheckWords::say($lang, 'confirm')]);

    // Its words can be corrected after the page was made: what counts is what the call says now.
    privateSaid($w, 'The website is 5,000 riyals.', 'Fine. My doctor says I need surgery, so I pay on Thursday.');
    $html = $open();
    expect(privateMarked($html))->toBe([CheckWords::say($lang, 'keep')])
        ->and($html)->toContain(CheckWords::say($lang, 'why_private_subject'))->not->toContain(CheckWords::say($lang, 'why_price'))
        ->toContain('href="'.$w['at'].'/check?lang='.$lang.'"');
    $this->get($w['at'].'/check')->assertOk();
})->with(['en', 'ar', 'ur']);

it('still asks about every line when only one side of a private call was recorded', function () {
    $w = checkWorld([checkLine('l1')], ['now' => ['look', 'only one side was recorded']]);
    privateSaid($w, 'My lawyer wants 5,000 riyals.');

    expect(privateMarked((string) $this->actingAs($w['user'])->get($w['at'])->assertOk()->getContent()))->toBe([CheckWords::say('en', 'keep')]);
    $this->get($w['at'].'/check')->assertOk()->assertSee(CheckWords::say('en', 'ask_look'));
    expect(ClientPageDraft::query()->withoutGlobalScopes()->first()->body['now'][0])->toBe('look');
});

it('marks no way while the words of the call are being written down again', function () {
    $w = checkWorld([checkLine('l1')]);
    privateSaid($w, 'The doctor found something.');
    $w['session']->finalTranscript()->first()->update(['status' => 'processing']);

    expect(privateMarked((string) $this->actingAs($w['user'])->get($w['at'])->assertOk()->getContent()))->toBe([]);
});

it('tells the app whether the call is private, and that nobody knows before its words are there', function () {
    $w = checkWorld([checkLine('l1')]);
    $token = Fx::token(Fx::device($w['user'], ['workspace_id' => $w['client']->workspace_id]));
    $says = fn (): mixed => $this->api($token)->getJson('/api/madad/calls/'.$w['session']->id.'/after')->assertOk()->json('private');
    expect($says())->toBeFalse();
    privateSaid($w, 'The code is 482915.', 'Thank you.');
    expect($says())->toBeTrue();
    $w['session']->finalTranscript()->first()->update(['status' => 'processing']);
    expect($says())->toBeNull();
    // With the pages after a call off, the answer is what it was before.
    madadFlag(InterfaceFlags::MD_PAGE, false);
    expect($this->api($token)->getJson('/api/madad/calls/'.$w['session']->id.'/after')->assertOk()->json())->not->toHaveKey('private');
});
