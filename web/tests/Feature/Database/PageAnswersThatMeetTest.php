<?php

declare(strict_types=1);

use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementLink;
use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageRows;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageFiles;
use App\Services\Madad\PageLinks;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/Support/meeting_saves.php';
require_once dirname(__DIR__).'/Madad/Support/page_files.php';

/*
| Two presses on one page after a call in the same second (docs/MADAD_API.md, AG-02): one after the other, whoever comes first.
| The second one sees what the first one did, and nothing is there twice. On MariaDB the second one has a connection of its own;
| the first one's first look at the database is before the second one's press, so its plain reads would show the page of before.
*/

beforeEach(function (): void {
    Livewire::flushState();
    madadOpen(base_path('routes/madad'));
    Storage::fake('recordings');
    saveForEverybody($this);
    // After it, because it takes back what was saved before: the switch is a row, and without it every page is a 404.
    pageSwitch(true);
});

afterEach(fn () => putBackWhatWasThere($this));

/** The first look of a press at the page, before it locks anything. */
const PAGE_FIRST_LOOK = '/^select .*from client_agreements where/';

/** The moment a press holds the page: nobody else gets it until this one is saved. */
const PAGE_IS_HELD = '/from client_agreement_events where .* for update/';

it('takes one of two answers that James gives on two phones in the same second, and tells the other one', function (): void {
    $w = pageWorld();
    $token = pageLink($w);
    [$here, $there] = [pageForm(pageGet($token)), pageForm(pageGet($token))];
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($token, [...$there, 'answer' => 'yes', 'name' => 'James Carter'])->assertOk());

    pagePost($token, [...$here, 'answer' => 'no', 'reason' => 'more time'])->assertStatus(409)->assertSee('Everybody said yes to this page');
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'yes'])->and(PageRows::broken())->toBe([]);
});

it('writes one yes when a slow phone sends the same press twice at the same moment', function (): void {
    $w = pageWorld();
    $token = pageLink($w);
    $press = [...pageForm(pageGet($token)), 'answer' => 'yes', 'name' => 'James Carter'];
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($token, $press)->assertOk());

    pagePost($token, $press)->assertOk()->assertSee('Both of you said yes.');
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'yes']);
});

it('keeps both yes of two people in the same second, and is agreed', function (): void {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];
    [$his, $hers] = [pageForm(pageGet($james)), pageForm(pageGet($helen))];
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($helen, [...$hers, 'answer' => 'yes', 'name' => 'Helen Ward'])->assertOk());

    pagePost($james, [...$his, 'answer' => 'yes', 'name' => 'James Carter'])->assertOk()->assertSee('Everybody said yes');
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'yes', 'yes'])->and($w['door']->page($w['page'])->state())->toBe(State::Agreed)->and(PageRows::broken())->toBe([]);
});

it('takes no yes in the same second in which the owner takes the page back or changes it', function (string $what): void {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token));
    $body = pageBody();
    $body['points'][0]['value']['money'] = 600000;
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => $w['door']->press($w['page'], fn (Page $page, int $at): State => $what === 'back' ? $page->takeBack($at) : $page->sendNewVersion($body, $page->standing(), $at)));

    $answer = pagePost($token, [...$form, 'answer' => 'yes', 'name' => 'James Carter']);
    $what === 'back' ? $answer->assertNotFound() : $answer->assertStatus(409)->assertSee('6,000 SAR');
    expect($met())->toBe(1)->and($w['door']->page($w['page'])->state())->toBe($what === 'back' ? State::TakenBack : State::Sent)->and(pagePresses($w))->not->toContain('yes');
})->with(['back', 'new version']);

it('takes only one of two answers in the same second when one more fits into the day', function (): void {
    $w = pageWorld();
    $token = pageLink($w);
    foreach (range(1, PageLinks::ANSWERS_A_DAY - 1) as $n) {
        $w['door']->press($w['page'], fn (Page $page, int $at): State => $page->no('james', $page->fingerprint(), 'more time', "p{$n}", $at));
    }
    [$here, $there] = [pageForm(pageGet($token)), pageForm(pageGet($token))];
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($token, [...$there, 'answer' => 'no', 'reason' => 'talk first'])->assertOk());

    pagePost($token, [...$here, 'answer' => 'yes', 'name' => 'James Carter'])->assertStatus(429);
    expect($met())->toBe(1)->and(pagePresses($w))->toHaveCount(1 + PageLinks::ANSWERS_A_DAY)->not->toContain('yes')->and(PageRows::broken())->toBe([]);
});

it('takes no yes through a link that is taken back in the same second', function (): void {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token));
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => app(AgreementLinks::class)->takeBack($w['page'], (int) $w['client']->workspace_id, (int) $w['user']->id));

    pagePost($token, [...$form, 'answer' => 'yes', 'name' => 'James Carter'])->assertNotFound();
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent']);
});

it('makes the second press wait while the first one is being saved', function (): void {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];
    $her = ClientAgreementLink::acrossPeople()->where('person', 'helen')->sole();
    $form = pageForm(pageGet($james));
    $waited = null;
    $met = meanwhile(PAGE_IS_HELD, function () use ($w, &$waited): void {
        $waited = hasToWait(fn () => $w['door']->press($w['page'], fn (Page $page, int $at) => $page->takeBack($at)));
    });

    pagePost($james, [...$form, 'answer' => 'yes', 'name' => 'James Carter'])->assertOk();
    pagePress($helen, ['answer' => 'yes', 'name' => 'Helen Ward'])->assertOk();
    expect($met())->toBe(1)->and($waited)->toBeTrue()->and($her->refresh()->last_answer_at)->not->toBeNull()->and(pagePresses($w))->toBe(['sent', 'yes', 'yes']);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('counts two wrong tries in the same second as two', function (): void {
    $w = pageWorld();
    pageLink($w);
    $this->travel(25)->hours();
    $link = ClientAgreementLink::acrossPeople()->sole();
    $links = app(PageLinks::class);
    $met = meanwhile('/^select .*from client_agreement_links where/', fn () => expect($links->tryDigits($link, '0001'))->toBe(LockState::Ask));
    // Both phones have read the link before either of them tries.
    ClientAgreementLink::acrossPeople()->find($link->id);

    expect($links->tryDigits($link, '0002'))->toBe(LockState::Ask)->and($met())->toBe(1)->and($link->refresh()->wrong)->toBe(2);
});

/** Asks for one other day, as the list of [$token] sends it. */
function meetingAsk(string $token, string $day): array
{
    $page = pageGet($token);
    $line = (string) array_find_key(pageBody('two')['points'], fn (array $line): bool => isset($line['value']['date']) && ! isset($line['value']['money']));
    $sheet = pageTap($token, pageTap($token, $page, 'step', 'change'), 'do', "line:{$line}");
    $list = pageTap($token, $sheet, 'do', "put:{$line}", ['f[date]' => $day, 'f[why]' => 'want'])->assertOk();

    return [...pageForm($list), 'answer' => 'changes', 'picks' => '[]', 'changes' => pageDocument($list)->querySelector('#page input[name="changes"]')->getAttribute('value')];
}

it('keeps what James and Helen each want for the same line in the same second', function (): void {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];
    [$his, $hers] = [meetingAsk($james, '2027-03-01'), meetingAsk($helen, '2027-03-02')];
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($helen, [...$hers, 'name' => 'Helen Ward'])->assertOk());

    pagePost($james, [...$his, 'name' => 'James Carter'])->assertOk();
    $page = $w['door']->page($w['page']);
    [$of, $and] = [$page->answerOf('james')['data']['changes'][0], $page->answerOf('helen')['data']['changes'][0]];
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'changes', 'changes'])->and($page->state())->toBe(State::Changes)
        ->and([$of['value']['date'], $and['value']['date']])->toBe(['2027-03-01', '2027-03-02'])->and($of['line'])->toBe($and['line'])->and($of['id'])->not->toBe($and['id'])->and(PageRows::broken())->toBe([]);
});

it('lets the last of two lists stand that James sends on two phones, and writes both down', function (): void {
    $w = pageWorld('two', ['james', 'helen']);
    $token = pageLink($w);
    [$here, $there] = [meetingAsk($token, '2027-03-01'), meetingAsk($token, '2027-03-02')];
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($token, [...$there, 'name' => 'James Carter'])->assertOk());

    pagePost($token, [...$here, 'name' => 'James Carter'])->assertOk();
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'changes', 'changes'])->and($w['door']->page($w['page'])->answerOf('james')['data']['changes'][0]['value']['date'])->toBe('2027-03-01')
        ->and(PageRows::broken())->toBe([]);
});

it('saves a list with its file once when the same press comes twice at the same moment', function (): void {
    $w = pageWorld('two', ['james', 'helen']);
    $token = pageLink($w);
    $ask = meetingAsk($token, '2027-03-01');
    $id = fileSend($token, $ask['code'], 'Plan.pdf', FILE_PDF);
    $press = [...$ask, 'files' => $id, 'name' => 'James Carter'];
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($token, $press)->assertOk());

    pagePost($token, $press)->assertOk();
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent', 'changes'])->and(fileRow($id)->press)->toBe($w['door']->page($w['page'])->answerOf('james')['press']);
});

it('saves nothing when the file is taken out in the same second in which the list is sent', function (): void {
    $w = pageWorld('two', ['james', 'helen']);
    $token = pageLink($w);
    $ask = meetingAsk($token, '2027-03-01');
    $id = fileSend($token, $ask['code'], 'Plan.pdf', FILE_PDF);
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => pagePost($token, [...$ask, 'files' => $id, 'answer' => '', 'do' => "nofile:{$id}"])->assertOk());

    pagePost($token, [...$ask, 'files' => $id, 'name' => 'James Carter'])->assertUnprocessable()->assertSee('A file is not there any more.');
    expect($met())->toBe(1)->and(pagePresses($w))->toBe(['sent'])->and(fileRow($id))->toBeNull()->and(filesKept())->toBe([]);
});

it('takes only one of two files in the same second when one more is allowed', function (): void {
    $token = pageLink(pageWorld());
    $code = pageForm(pageGet($token))['code'];
    foreach (range(1, 8) as $n) {
        fileStart($token, $code, "Plan {$n}.pdf", FILE_PDF.$n)->assertOk();
    }
    $met = meanwhile(PAGE_FIRST_LOOK, fn () => fileStart($token, $code, 'Plan 9.pdf', FILE_PDF.'9')->assertOk());

    fileStart($token, $code, 'Plan 10.pdf', FILE_PDF.'10')->assertUnprocessable()->assertJson(['note' => 'file_full']);
    expect($met())->toBe(1)->and(ClientAgreementFile::acrossPeople()->count())->toBe(9);
});

it('leaves nothing of a file that is taken out in the moment it becomes whole', function (): void {
    $token = pageLink(pageWorld());
    $code = pageForm(pageGet($token))['code'];
    $id = fileStart($token, $code, 'Plan.pdf', FILE_PDF)->assertOk()->json('id');
    // The last look at it before its parts are put together.
    $met = meanwhile('/^select .* from client_agreement_files where id = \\? limit 1$/', function () use ($id): void {
        app(PageFiles::class)->erase(ClientAgreementFile::acrossPeople()->findOrFail($id));
        Storage::disk('recordings')->put("page-file-parts/{$id}/0.part", FILE_PDF);
    });

    filePart($token, $code, $id, 0, FILE_PDF)->assertUnprocessable();
    expect($met())->toBe(1)->and(fileRow($id))->toBeNull()->and(Storage::disk('recordings')->allFiles('page-files'))->toBe([]);
});
