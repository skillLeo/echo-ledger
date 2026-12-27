<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\PageRows;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\KeyFacts\Book;
use Livewire\Livewire;

require_once __DIR__.'/Support/meeting_saves.php';
require_once dirname(__DIR__).'/Madad/Support/answer_world.php';

/*
| The owner answers a page after a call, and somebody presses on the same page in the same second (docs/MADAD_API.md, AG-09): the one
| who comes second reads what is true now. Nothing is agreed that one of them did not see. On MariaDB the other one has a connection
| of their own, and comes after the owner's press has read the page and before it holds it.
*/

beforeEach(function (): void {
    Livewire::flushState();
    madadOpen(base_path('routes/madad'));
    saveForEverybody($this);
    pageSwitch(true); // After it, because it takes back what was saved before.
});

afterEach(fn () => putBackWhatWasThere($this));

/** The owner's press has read the page, and does not hold it yet. */
const OWNER_HAS_READ = '/^select .*from client_agreement_events where (?!.*for update)/';

/** What the owner sends when they answer every change in one way. */
$answers = static function (array $w, string $way): array {
    $page = answerGet($w)->assertOk();

    return answerForm($page, 'reply', array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), $way));
};
/** A page with the three changes James asks for. */
$world = static function (): array {
    $w = pageWorld();
    $token = pageLink($w);
    $story = array_find(Book::table('agreed_page')['stories'], static fn (array $one): bool => $one['page'] === 'website' && count(array_find($one['steps'], static fn (array $step): bool => $step[0] === 'ask')[1]['changes'] ?? []) === 3);
    answerAsks($token, pageBody('website'), array_find($story['steps'], static fn (array $step): bool => $step[0] === 'ask')[1])->assertOk();

    return [$w, $token];
};

it('agrees to nothing that James took back in the same second', function () use ($answers, $world): void {
    [$w, $token] = $world();
    $sent = $answers($w, 'accept');
    $back = [...pageForm(pageGet($token)), 'answer' => 'back'];
    $met = meanwhile(OWNER_HAS_READ, fn () => pagePost($token, $back)->assertOk());

    answerSend($w, $sent)->assertStatus(409)->assertSee('Nothing was sent');
    $page = $w['door']->page($w['page']);
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'changes', 'answer taken back'])->and($page->version())->toBe(1)
        ->and($page->state()->isAgreed())->toBeFalse()->and(PageRows::broken())->toBe([]);
});

it('sends one version when the owner answers in two windows in the same second', function (string $here, string $there) use ($answers, $world): void {
    [$w] = $world();
    [$mine, $other] = [$answers($w, $here), $answers($w, $there)];
    $met = meanwhile(OWNER_HAS_READ, fn () => answerSend($w, $other)->assertRedirect());

    expect(answerSend($w, $mine)->getStatusCode())->toBeIn([302, 409]);
    $page = $w['door']->page($w['page']);
    // The first one counts, whole: version 2 with its answers, and nothing of the second.
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'changes', 'replied', 'sent'])->and($page->version())->toBe(2)
        ->and($page->state()->isAgreed())->toBe($there === 'accept')->and(PageRows::broken())->toBe([]);
})->with(['the same' => ['keep', 'keep'], 'two that differ' => ['accept', 'keep'], 'the other way round' => ['keep', 'accept']]);

it('ends no page to which James says yes in the same second, and sends no new one', function (string $do): void {
    $w = pageWorld();
    $token = pageLink($w);
    $yes = [...pageForm(pageGet($token)), 'answer' => 'yes', 'name' => 'James Carter'];
    $page = $w['door']->page($w['page']);
    $sent = ['do' => $do, 'seen' => $page->standing(), 'version' => '1', 'list' => '[]'];
    if ($do === 'send_new') {
        $form = answerPress($w, answerPress($w, answerGet($w, '?show=change')->assertOk(), 'line:0')->assertOk(), 'put:0', ['f[money]' => '6,000'])->assertOk();
        $sent = answerForm($form, 'send_new');
    }
    $met = meanwhile(OWNER_HAS_READ, fn () => pagePost($token, $yes)->assertOk());

    answerSend($w, $sent)->assertStatus(409)->assertSee('Nothing was sent');
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'yes'])->and($w['door']->page($w['page'])->state())->toBe(State::Agreed)
        ->and($w['door']->page($w['page'])->version())->toBe(1)->and(answerLinkIsOpen($w))->toBeTrue()->and(PageRows::broken())->toBe([]);
})->with(['take_back', 'send_new']);

it('takes no yes of James to a page that the owner answers in the same second', function () use ($answers, $world): void {
    [$w, $token] = $world();
    $sent = $answers($w, 'keep');
    $press = [...pageForm(pageGet($token)), 'answer' => 'no', 'reason' => 'more time'];
    $met = meanwhile(OWNER_HAS_READ, fn () => answerSend($w, $sent)->assertRedirect());

    pagePost($token, $press)->assertStatus(409);
    expect($met())->toBe(1)->and($w['door']->page($w['page'])->version())->toBe(2)->and($w['door']->page($w['page'])->state()->isAgreed())->toBeFalse()
        ->and(PageRows::broken())->toBe([]);
});
