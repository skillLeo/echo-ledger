<?php

declare(strict_types=1);

use App\Models\AccountExport;
use App\Models\CaptureSession;
use App\Models\ClientAgreementEvent;
use App\Models\ClientAgreementLink;
use App\Models\InterfaceFlag;
use App\Models\User;
use App\Services\Accounts\AccountExporter;
use App\Services\ActivityFeed;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageRows;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageLinks;
use App\Services\Madad\PageSwitch;
use App\Services\Madad\ProjectFacts;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Cookie;

/*
| A page after a call, on the server (docs/MADAD_API.md, AG-02): its versions and presses, one link for each person, the lock and
| the answers. What a press means is counted by Agreed\Page and has its own tests; here is what the database and the address add.
| Two people in the same second are in Database/PageAnswersThatMeetTest. Invented people and words only.
*/

require_once __DIR__.'/Support/page_world.php';

beforeEach(function (): void {
    Livewire::flushState();
    Mail::fake();
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    $this->travelTo(now()->startOfSecond());
});

/** Every row of the database but what counts requests, as one text. */
function pageEveryRow(): string
{
    $rows = [];
    foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
        $rows[$table['name']] = in_array($table['name'], ['cache', 'cache_locks', 'sessions'], true) ? [] : DB::table($table['name'])->get()->all();
    }

    return json_encode($rows, JSON_THROW_ON_ERROR);
}

/** The reason the rules gave for a no. */
function pageRefused(Closure $press): ?Reason
{
    try {
        $press();
    } catch (Refused $refused) {
        return $refused->reason;
    }

    return null;
}

/** The line [$says] stands in the box that says it is not in the price, whole, and nowhere else on the page. */
function pageSaysNotInPrice(TestResponse $page, string $says): void
{
    $html = (string) $page->getContent();
    $box = Str::match('~<section class="group not_included">(.*?)</section>~s', $html);
    foreach (preg_split('/ [|·] /u', $says) ?: [] as $part) {
        expect($box)->toContain($part);
    }
    foreach (['osting', 'استضافة'] as $word) {
        expect(substr_count($html, $word))->toBe(substr_count($box, $word));
    }
    expect($box)->toMatch('/osting|استضافة/u');
}

const PAGE_YES = ['answer' => 'yes', 'name' => 'James Carter'];

// ---- The switch --------------------------------------------------------------------------------------------------------

it('stays shut while its switch is off, also when the agreements of a call are on', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token)->assertOk());
    pageSwitch(false);
    madadFlag(InterfaceFlags::MD_AGREED, true);

    pageGet($token)->assertNotFound()->assertDontSee('Khalid');
    pageGet($token, '/copy')->assertNotFound();
    pagePost($token, [...$form, ...PAGE_YES])->assertNotFound();
    expect(pagePresses($w))->toBe(['sent']);
});

it('is off for everybody until somebody turns it on, and follows the list of switches', function () {
    InterfaceFlag::query()->where('flag', PageSwitch::FLAG)->delete();
    app(InterfaceFlags::class)->forget();
    $w = pageWorld();
    $isOn = fn (): bool => app(PageSwitch::class)->isOn($w['user'], (int) $w['client']->workspace_id);

    expect(InterfaceFlags::all())->toContain(PageSwitch::FLAG)->and(InterfaceFlags::defaultAvailability(PageSwitch::FLAG))->toBe('off')->and($isOn())->toBeFalse();
    foreach ([false, true, false] as $on) {
        madadFlag(PageSwitch::FLAG, $on);
        expect($isOn())->toBe($on);
    }
});

// ---- Reading -----------------------------------------------------------------------------------------------------------

it('shows the page to the person of the link, in its languages, and says who it is for', function () {
    $w = pageWorld();
    $token = pageLink($w);

    expect($token)->toMatch('/\A[A-Za-z0-9]{22}\z/');
    pageGet($token)->assertOk()->assertSee('Khalid Al Amri')->assertSee('James Carter')->assertSee('5,000 SAR')->assertSee('Tuesday 5 January 2027')->assertSee('Thursday 14 January 2027')
        ->assertSee('50%')->assertSeeInOrder(['Still open', 'Logo, 800 SAR. Which day will you pay?'])
        ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Cache-Control', 'no-store, private');
    pageGet($token, '?lang=ar')->assertOk()->assertSee('dir="rtl"', false)->assertSee('خالد العمري')->assertSee('جيمس كارتر')->assertSee('السعر');
    pageGet($token, '/copy')->assertOk()->assertSee('5,000 SAR')->assertHeader('Content-Disposition', 'attachment; filename="agreement-record.html"');
});

it('writes nothing when it is opened, whoever opens it and however', function () {
    $w = pageWorld();
    $open = pageLink($w);
    $seen = substr(pageForm(pageGet($open))['fingerprint'], 0, 16);
    pageGet($open, '?step=yes&seen='.$seen)->assertSee('One last look');
    $before = pageEveryRow();
    foreach (['WhatsApp/2.23.20.0', 'facebookexternalhit/1.1 Facebot Twitterbot/1.0', 'Mozilla/5.0 (compatible; Googlebot/2.1)'] as $agent) {
        foreach (['', '?step=no', '?step=yes', '?step=yes&seen='.$seen, '?step=change&seen='.$seen, '?step=done', '?answer=yes&name=James', '?answer=opened', '?digits=4711&answer=digits', '/copy', '/copy?as=calendar'] as $rest) {
            foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
                $answer = $this->call($method, "/m/a/{$open}{$rest}", server: ['HTTP_USER_AGENT' => $agent]);
                expect($answer->status())->toBe(200)->and($answer->headers->getCookies())->toBe([]);
            }
        }
    }
    // Behind its lock too, and for a link nobody has.
    $this->travel(25)->hours();
    pageGet($open)->assertOk()->assertDontSee('5,000');
    pageGet(str_repeat('a', 22))->assertNotFound();

    expect(pageEveryRow())->toBe($before);
});

it('keeps names, prices and the key out of the address, the title, the headers, the log and every other table', function () {
    $logged = '';
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });
    // The account has a name by chance, and one in some thousands is called "Khalid" too.
    $w = pageWorld(user: User::factory()->create(['name' => 'Somebody Else']));
    $token = pageLink($w);
    $page = pageGet($token);
    // The one line of the card that a chat app draws holds the owner's first name, and only this line: SendPageTest reads the rest.
    $card = '<meta property="og:title" content="Khalid sent you a call summary">';
    $head = Str::between((string) $page->getContent(), '<head>', '</head>');
    expect(substr_count($head, $card))->toBe(1);
    $outside = $page->headers->__toString().str_replace($card, '', $head);
    pagePress($token, ['answer' => 'yes', 'name' => ''])->assertStatus(422);
    pagePress($token, PAGE_YES)->assertOk();
    // A fingerprint is chance: one in a few hundred holds "4711". Only whole ones are left out, never digits alone.
    // So does one in a few hundred ids of a recording or a notification (UUID), and now and then the id of a row (ULID).
    $rows = (string) preg_replace(['/(?<![0-9a-z])(?=[0-9]*[a-f])[0-9a-f]{40,}(?![0-9a-z])/i', '/(?<![0-9a-z-])[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}(?![0-9a-z-])/', '/(?<![0-9a-z])01[0-9a-hjkmnp-tv-z]{24}(?![0-9a-z])/'],
        ['(fingerprint)', '(id)', '(id)'], pageEveryRow());
    $everywhere = $logged.$outside.$rows;

    foreach (['James', 'Khalid', 'Al Amri', 'Harbor', '5,000', '500000', '4711', $token] as $word) {
        expect($everywhere)->not->toContain($word);
    }
});

// ---- Yes ---------------------------------------------------------------------------------------------------------------

it('saves one yes with the name, once, also when the same press comes again an hour later', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token));

    pagePost($token, [...$form, 'answer' => 'yes', 'name' => ' . '])->assertStatus(422)->assertSee('Please write your name');
    expect(pagePresses($w))->toBe(['sent']);
    pagePost($token, [...$form, ...PAGE_YES])->assertOk()->assertSee('Both of you said yes.');
    $this->travel(1)->hours();
    pagePost($token, [...$form, ...PAGE_YES])->assertOk()->assertSee('Both of you said yes.');

    $page = $w['door']->page($w['page']);
    expect(pagePresses($w))->toBe(['sent', 'yes'])
        ->and($page->state())->toBe(State::Agreed)
        ->and($page->answerOf('james')['data']['name'])->toBe('James Carter');
    [$version] = pageVersions($w);
    expect([$version->status, $version->client_answer, $version->page_state, $version->last_event_hash])->toBe(['confirmed', 'yes', 'agreed', $page->events()[1]['hash']])
        ->and($w['user']->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === ActivityFeed::AGREEMENT_ANSWERED))->toHaveCount(1);

    // It is agreed: no other answer, and the page says so.
    pagePress($token, ['answer' => 'no', 'reason' => 'more time'])->assertStatus(409)->assertSee('Everybody said yes to this page');
    expect(pagePresses($w))->toBe(['sent', 'yes']);
});

it('refuses other words under a press that was used, a code that is not of this page, and a press from another website', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];
    [$form, $hers] = [pageForm(pageGet($james)), pageForm(pageGet($helen))];

    foreach ([['code' => ''], ['code' => 'x'], ['code' => $hers['code']], ['code' => strrev($form['code'])]] as $wrong) {
        pagePost($james, [...$form, ...PAGE_YES, ...$wrong])->assertStatus(422)->assertSee('Your answer was not saved');
    }
    pagePost($james, [...$form, ...PAGE_YES], headers: ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(422);
    pagePost($james, [...$form, 'answer' => 'yes', 'name' => 'James Carter', 'fingerprint' => ''])->assertStatus(409);
    expect(pagePresses($w))->toBe(['sent']);

    pagePost($james, [...$form, ...PAGE_YES])->assertOk();
    pagePost($james, [...$form, 'answer' => 'no', 'reason' => 'more time'])->assertStatus(422)->assertSee('Your answer was not saved');
    pagePost($james, [...$form, 'answer' => 'yes', 'name' => 'Somebody Else'])->assertStatus(422);
    $old = pageForm(pageGet($james));
    $this->travel(AgreementLinks::CODE_HOURS)->hours();
    pagePost($james, [...$old, 'answer' => 'no', 'reason' => 'more time'])->assertStatus(422);

    expect(pagePresses($w))->toBe(['sent', 'yes']);
});

it('is agreed only when everybody said yes, each on their own link', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];

    pagePress($james, PAGE_YES)->assertOk();
    expect($w['door']->page($w['page'])->state())->not->toBe(State::Agreed);
    // Neither page says what the other one answered.
    pagePress($helen, ['answer' => 'no', 'reason' => 'talk first', 'words' => 'HELENWORDS'])->assertOk();
    pageGet($james)->assertOk()->assertDontSee('HELENWORDS')->assertSee("Your yes is saved with the name \u{2068}James Carter\u{2069}.")->assertDontSee('Everybody said yes');
    pagePress($helen, ['answer' => 'yes', 'name' => 'Helen Ward'])->assertOk()->assertSee('Everybody said yes');

    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed)->and(pagePresses($w))->toBe(['sent', 'yes', 'no', 'yes']);
});

it('refuses a yes to a version that changed meanwhile, and shows the new one', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token));
    $body = pageBody();
    $body['points'][0]['value']['money'] = 600000;
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->sendNewVersion($body, $page->standing(), $at));

    pagePost($token, [...$form, ...PAGE_YES])->assertStatus(409)->assertSee('This has changed since you opened it')->assertSee('6,000 SAR')->assertDontSee('5,000 SAR');
    [$one, $two] = pageVersions($w);
    expect(pagePresses($w))->toBe(['sent', 'changed by owner', 'sent'])
        ->and([$two->version, $two->root_id, $two->previous_id, $two->status])->toBe([2, $one->id, $one->id, 'sent'])
        ->and($two->sent_at?->equalTo(now()))->toBeTrue()->and($one->page_state)->toBe('sent')->and($two->page_state)->toBeNull();
    pagePress($token, PAGE_YES)->assertOk();
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
});

it('takes no yes 30 days after it was sent, and counts a clock that was set back as no time at all', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $phone = pageKept(pagePress($token, ['answer' => 'no', 'reason' => 'more time'])->assertOk());

    // The server's clock is set back by an hour: the next press is not older than the one before.
    $this->travel(-1)->hours();
    pagePress($token, ['answer' => 'back'], $phone)->assertOk();
    expect(pagePresses($w))->toBe(['sent', 'no', 'answer taken back'])->and(array_column($w['door']->page($w['page'])->events(), 'at'))->toBe(array_fill(0, 3, now()->addHour()->getTimestamp()));

    $this->travel(30 * 24 + 2)->hours();
    $phone = pageKept(pagePost($token, ['answer' => 'digits', 'digits' => '4711'])->assertOk());
    pagePress($token, PAGE_YES, $phone)->assertStatus(422)->assertSee('more than 30 days ago');
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeFalse();
});

// ---- No, and changes ---------------------------------------------------------------------------------------------------

it('saves a no with its reason and words, takes it back once, and takes a yes after it', function () {
    $w = pageWorld();
    $token = pageLink($w);
    pageGet($token, '?step=no')->assertOk()->assertSee('Why not?')->assertSee('I need more time');

    pagePress($token, ['answer' => 'no', 'reason' => 'because'])->assertStatus(422)->assertSee('Please choose why');
    pagePress($token, ['answer' => 'no', 'reason' => 'more time', 'words' => str_repeat('a', 501)])->assertStatus(422)->assertSee('at most 500 letters');
    pagePress($token, ['answer' => 'no', 'reason' => 'more time', 'words' => '<b>Next week</b> <script>x</script>'])->assertOk()->assertSee('has your answer')->assertSee('Nothing is agreed.')->assertDontSee('<b>Next', false);
    expect($w['door']->page($w['page'])->answerOf('james')['data'])->toBe(['reason' => 'more time', 'words' => '<b>Next week</b> <script>x</script>'])
        ->and(pageVersions($w)[0]->status)->toBe('different');

    pagePress($token, ['answer' => 'back'])->assertOk();
    pagePress($token, ['answer' => 'back'])->assertOk();
    pagePress($token, PAGE_YES)->assertOk();
    expect(pagePresses($w))->toBe(['sent', 'no', 'answer taken back', 'yes'])->and(pageVersions($w)[0]->status)->toBe('confirmed');
});

it('takes back only the answer its page showed: a press that comes again later, or from an old page, leaves the newer one', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $no = ['answer' => 'no', 'reason' => 'more time'];
    pagePress($token, $no)->assertOk();
    $back = [...pageForm(pageGet($token)), 'answer' => 'back'];
    pagePost($token, $back)->assertOk();
    pagePost($token, $back)->assertOk();
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first'])->assertOk();
    // A slow phone sends the first press once more: the second no stays.
    pagePost($token, $back)->assertStatus(409)->assertSee('This has changed since you opened it');
    expect(pagePresses($w))->toBe(['sent', 'no', 'answer taken back', 'no'])->and($w['door']->page($w['page'])->answerOf('james')['data']['reason'])->toBe('talk first');

    // From the page of version 1, after a no to version 2.
    $old = [...pageForm(pageGet($token)), 'answer' => 'back'];
    $body = pageBody();
    $body['points'][0]['value']['money'] = 600000;
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->sendNewVersion($body, $page->standing(), $at));
    pagePost($token, $old)->assertStatus(409)->assertSee('6,000 SAR');
    pagePress($token, $no)->assertOk();
    pagePost($token, $old)->assertStatus(409);
    pagePost($token, [...$old, 'fingerprint' => $w['door']->page($w['page'])->fingerprint()])->assertStatus(409);
    pagePost($token, [...$old, 'fingerprint' => $w['door']->page($w['page'])->fingerprint(), 'last' => ''])->assertStatus(409);
    expect($w['door']->page($w['page'])->answerOf('james')['what'])->toBe('no');
    pagePress($token, ['answer' => 'back'])->assertOk();
    expect($w['door']->page($w['page'])->answerOf('james'))->toBeNull();
});

it('always says that something is not in the price, whatever else its line has', function (array $line, string $en, string $ar) {
    $w = pageWorld();
    $body = pageBody();
    $body['points'][] = ['id' => 'hosting', 'group' => 'not_included', ...$line];
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->sendNewVersion($body, $page->standing(), $at));
    $points = fn (string $language): array => array_map(fn (array $point): string => implode(' | ', $point), pageVersions($w)[1]->shown()[$language]['points']);

    expect(array_last($points('en')))->toBe($en)->and(array_last($points('ar')))->toBe($ar);
    pageSaysNotInPrice(pageGet($token = pageLink($w))->assertOk(), $en);
    pageSaysNotInPrice(pageGet($token, '?lang=ar')->assertOk(), $ar);
    pageGet($token, '/copy')->assertOk()->assertSee(explode(' | ', $en)[1])->assertSee(explode(' | ', $ar)[1]);
})->with([
    'a name' => [['label' => ['en' => 'Hosting', 'ar' => 'الاستضافة']], 'Hosting | Not in this price', 'الاستضافة | غير مشمول في السعر'],
    'a name and a price' => [['label' => ['en' => 'Hosting', 'ar' => 'الاستضافة'], 'value' => ['money' => 80000, 'unit' => 'SAR']], 'Hosting | Not in this price · 800 SAR', "الاستضافة | غير مشمول في السعر · \u{2068}800 ريال\u{2069}"],
    'a name and words' => [['label' => ['en' => 'Hosting', 'ar' => 'الاستضافة'], 'text' => ['en' => 'Paid by the year', 'ar' => 'تدفع كل سنة']], 'Hosting | Not in this price · Paid by the year', 'الاستضافة | غير مشمول في السعر · تدفع كل سنة'],
    'a person' => [['who' => 'james', 'text' => ['en' => 'Buys the hosting', 'ar' => 'يشتري الاستضافة']], 'James Carter | Not in this price · Buys the hosting', 'جيمس كارتر | غير مشمول في السعر · يشتري الاستضافة'],
    'only words' => [['text' => ['en' => 'The hosting', 'ar' => 'الاستضافة']], 'Not in this price | The hosting', 'غير مشمول في السعر | الاستضافة'],
]);

it('says it too for a line the other person adds, once both sides agreed', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $changes = json_encode([['id' => 'a', 'kind' => 'add', 'why' => 'said', 'line' => ['id' => 'h', 'group' => 'not_included', 'label' => ['en' => 'Hosting'], 'value' => ['money' => 80000, 'unit' => 'SAR']]]], JSON_THROW_ON_ERROR);
    pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'changes' => $changes])->assertOk();
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->reply([$page->answerOf('james')['data']['changes'][0]['id'] => 'accept'], $page->standing(), $at));

    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed)->and(array_last(pageVersions($w)[1]->shown()['en']['points']))->toBe(['Hosting', 'Not in this price · 800 SAR']);
    pageSaysNotInPrice(pageGet($token)->assertOk(), 'Hosting | Not in this price · 800 SAR');
});

it('takes changes with our own ids, and is agreed at once when the owner accepts all of them', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $changes = json_encode([
        ['id' => 'x', 'kind' => 'change', 'why' => 'want', 'line' => 'price', 'value' => ['money' => 450000, 'unit' => 'SAR'], 'only_if' => ['y']],
        ['id' => 'y', 'kind' => 'change', 'why' => 'said', 'line' => 'live', 'value' => ['date' => '2027-01-20']],
        ['id' => 'x2', 'kind' => 'add', 'why' => 'want', 'line' => ['id' => 'price', 'group' => 'tasks', 'who' => 'khalid', 'topic' => 'INJECTED', 'text' => ['en' => 'Sends the photos']]],
    ], JSON_THROW_ON_ERROR);
    pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'changes' => $changes])->assertOk();

    $asked = $w['door']->page($w['page'])->answerOf('james')['data']['changes'];
    [$price, $live, $new] = $asked;
    expect(array_unique(array_column($asked, 'id')))->toHaveCount(3)->and(array_intersect(array_column($asked, 'id'), ['x', 'y', 'x2']))->toBe([])
        ->and($price['only_if'])->toBe([$live['id']])->and($new['line']['id'])->not->toBe('price')->and($new['line'])->not->toHaveKey('topic');

    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->reply(array_fill_keys(array_column($asked, 'id'), 'accept'), $page->standing(), $at));
    [$one, $two] = pageVersions($w);
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed)
        ->and([$two->status, $two->client_answer, $one->page_state, $one->status])->toBe(['confirmed', 'yes', 'agreed', 'different']);
    pageGet($token)->assertOk()->assertSee('4,500 SAR')->assertSee('Everybody said yes to this page');
});

it('refuses changes that are no list, too big, or about something that is not there, and writes nothing', function (string $changes, int $status) {
    $w = pageWorld();
    pagePress(pageLink($w), ['answer' => 'changes', 'name' => 'James Carter', 'changes' => $changes])->assertStatus($status);

    expect(pagePresses($w))->toBe(['sent']);
})->with([
    'nothing' => ['', 422], 'no JSON' => ['{', 422], 'an object' => ['{"a":1}', 422], 'words' => ['["a"]', 422], 'none' => ['[]', 422],
    'a line that is not there' => ['[{"id":"a","kind":"remove","why":"want","line":"nobody"}]', 422],
    'a condition that is not there' => ['[{"id":"a","kind":"remove","why":"want","line":"live","only_if":["b"]}]', 422],
    'a price with a point' => ['[{"id":"a","kind":"change","why":"want","line":"price","value":{"money":4500.5,"unit":"SAR"}}]', 422],
    'words that say another price' => ['[{"id":"a","kind":"change","why":"want","line":"price","text":{"en":"Website for 4,000 SAR"}}]', 422],
    'too big' => ['['.str_repeat(' ', 65_536).']', 422],
]);

/** What James asks for: [$letters] letters in new lines of 500, as the page sends it. */
function pageNewLines(int $letters, string $letter = 'a', int $lines = 12): string
{
    return json_encode(array_map(fn (int $n): array => ['id' => "x{$n}", 'kind' => 'add', 'why' => 'want', 'line' => ['id' => "y{$n}", 'group' => 'tasks', 'who' => 'khalid',
        'text' => ['en' => str_repeat($letter, $n < $lines ? 500 : $letters - 500 * ($lines - 1))]]], range(1, $lines)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

/** James asks for a price, but only if [$others] of his changes are taken too. */
function pageOnlyIf(string ...$others): string
{
    return json_encode([
        ['id' => 'x', 'kind' => 'change', 'why' => 'want', 'line' => 'price', 'value' => ['money' => 450000, 'unit' => 'SAR'], 'only_if' => $others],
        ['id' => 'y', 'kind' => 'change', 'why' => 'said', 'line' => 'live', 'value' => ['date' => '2027-01-20']],
    ], JSON_THROW_ON_ERROR);
}

it('refuses an answer that is too much to keep, says so, and writes nothing', function (string $changes) {
    $w = pageWorld();
    $token = pageLink($w);
    expect(strlen($changes))->toBeLessThan(65_536);
    $before = pageEveryRow();
    pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'changes' => $changes])->assertStatus(422)
        ->assertSee('This is too much for one answer. Please make it shorter.')->assertDontSee('500 letters');

    expect(pagePresses($w))->toBe(['sent'])->and(pageEveryRow())->toBe($before);
})->with([
    'one condition 15,500 times' => [pageOnlyIf(...array_fill(0, 15_500, 'y'))],
    'one condition 21 times' => [pageOnlyIf(...array_fill(0, 21, 'y'))],
    'lines of 500 letters each' => [pageNewLines(10_000, lines: 20)],
    'fewer letters of two bytes each' => [pageNewLines(4_500, 'س', 9)],
]);

it('keeps each condition of a change once', function () {
    $w = pageWorld();
    pagePress(pageLink($w), ['answer' => 'changes', 'name' => 'James Carter', 'changes' => pageOnlyIf(...array_fill(0, 20, 'y'))])->assertOk();

    [$price, $live] = $w['door']->page($w['page'])->answerOf('james')['data']['changes'];
    expect($price['only_if'])->toBe([$live['id']]);
});

/** The bytes of the newest press on the page of [$w], as its exact text. */
function pageBytes(array $w): int
{
    return strlen(Crypt::decryptString((string) DB::table('client_agreement_events')->where('agreement_id', $w['page'])->orderByDesc('n')->value('event')));
}

it('keeps an answer of 8 KB, and none with one letter more', function () {
    $ask = fn (string $token, int $letters): TestResponse => pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'changes' => pageNewLines($letters)]);
    $w = pageWorld();
    $token = pageLink($w);
    $ask($token, 5_501)->assertOk();
    $most = 5_501 + 8_192 - pageBytes($w);
    expect($most)->toBeGreaterThan(5_501)->toBeLessThan(6_000);

    $ask($token, $most + 1)->assertStatus(422);
    $ask($token, $most)->assertOk();
    expect(pageBytes($w))->toBe(8_192)->and(pagePresses($w))->toBe(['sent', 'changes', 'changes']);
});

it('exports 200 of the largest answers in less than 64 MB', function () {
    Storage::fake('recordings');
    $w = pageWorld();
    pagePress(pageLink($w), ['answer' => 'changes', 'name' => 'James Carter', 'changes' => pageNewLines(5_650)])->assertOk();
    expect(pageBytes($w))->toBeGreaterThan(8_000);
    $asked = $w['door']->page($w['page'])->answerOf('james')['data']['changes'];
    foreach (range(2, 200) as $n) {
        $w['door']->press($w['page'], fn (Page $page, int $at) => $page->ask('james', $page->fingerprint(), $asked, 'James Carter', "p{$n}", $at));
    }
    expect(DB::table('client_agreement_events')->where('agreement_id', $w['page'])->where('what', 'changes')->count())->toBe(200);

    $export = AccountExport::query()->create(['user_id' => $w['user']->id, 'status' => 'making']);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    app(AccountExporter::class)->build($export);
    $most = memory_get_peak_usage() - $before;
    if (getenv('SHOW_MEMORY')) {
        fwrite(STDERR, json_encode(['stored' => (int) DB::table('client_agreement_events')->sum(DB::raw('length(event)')), 'export' => $most]).PHP_EOL);
    }
    expect($export->fresh()->status)->toBe('ready')->and($most)->toBeLessThan(64 * 1024 * 1024);
});

// ---- The links ---------------------------------------------------------------------------------------------------------

it('shows nothing for a guessed link, an old one, one that was taken back and one that ended', function () {
    $w = pageWorld();
    $first = pageLink($w);
    $form = pageForm(pageGet($first)->assertOk());
    // A new link for the same person ends the one before.
    $second = pageLink($w);
    foreach ([$first, strrev($second), substr($second, 0, 21), $second.'a', str_repeat('0', 22), rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')] as $dead) {
        foreach (['', '/copy', '?step=no'] as $rest) {
            pageGet($dead, $rest)->assertNotFound()->assertDontSee('Khalid')->assertDontSee('5,000');
        }
        pagePost($dead, [...$form, ...PAGE_YES])->assertNotFound();
    }
    pageGet($second)->assertOk();
    app(AgreementLinks::class)->takeBack($w['page'], (int) $w['client']->workspace_id, (int) $w['user']->id);
    pageGet($second)->assertNotFound();

    $third = pageLink($w);
    $this->travel(AgreementLinks::DAYS)->days();
    pageGet($third)->assertNotFound()->assertDontSee('Khalid');
    pagePost($third, ['answer' => 'digits', 'digits' => '4711'])->assertNotFound();
    expect(pagePresses($w))->toBe(['sent']);
});

it('opens no page with a link of another page, and no agreement of a call with one of these', function () {
    [$mine, $theirs] = [pageWorld(), pageWorld()];
    [$here, $there] = [pageLink($mine), pageLink($theirs)];
    $form = pageForm(pageGet($here));
    pagePost($there, [...$form, ...PAGE_YES])->assertStatus(422);
    expect(pagePresses($theirs))->toBe(['sent'])->and(pagePresses($mine))->toBe(['sent'])
        ->and(app(AgreementLinks::class)->open($here))->toBeNull()
        ->and(fn () => app(PageLinks::class)->make($mine['page'], $theirs['client']->id, (int) $theirs['client']->workspace_id, (int) $theirs['user']->id, 'james'))->toThrow(LogicException::class)
        ->and(fn () => app(PageLinks::class)->make($mine['page'], $mine['client']->id, (int) $mine['client']->workspace_id, (int) $mine['user']->id, 'khalid'))->toThrow(LogicException::class)
        ->and(fn () => app(PageLinks::class)->make($mine['page'], $mine['client']->id, (int) $mine['client']->workspace_id, (int) $mine['user']->id, 'helen'))->toThrow(LogicException::class)
        ->and(fn () => $theirs['door']->press($mine['page'], fn (Page $page, int $at) => $page->takeBack($at)))->toThrow(Refused::class)
        ->and($theirs['door']->page($mine['page']))->toBeNull();
});

it('gives a link before the page is sent to nobody, and lets somebody read who does not have to answer', function () {
    $w = factsWorld();
    $w['door'] = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $w['page'] = $w['door']->addPage(pageBody('two'), 'khalid', ['james']);
    expect(fn () => pageLink($w))->toThrow(LogicException::class)->and(pageVersions($w)[0]->status)->toBe('draft');

    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    $token = pageLink($w, 'helen');
    $page = pageGet($token)->assertOk()->assertSee('5,000 SAR')->assertDontSee('value="yes"', false);
    pagePost($token, [...pageForm($page), 'answer' => 'yes', 'name' => 'Helen Ward'])->assertStatus(422)->assertSee('Nobody waits for your answer');
    expect(pagePresses($w))->toBe(['sent'])->and(ClientAgreementLink::acrossPeople()->sole()->must_answer)->toBeFalse();
});

it('keeps the key as a hash and encrypted, and shows its owner the same address again until it is over', function () {
    $w = pageWorld();
    ['link' => $link, 'url' => $url] = app(PageLinks::class)->make($w['page'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id, 'james', '٤٧١١', 'james@example.test', 'ar');
    $stored = json_encode(DB::table('client_agreement_links')->get(), JSON_THROW_ON_ERROR);

    // The four digits as a number of its own: a hash holds them by chance.
    $digits = '/(?<![0-9A-Za-z])4711(?![0-9A-Za-z])/';
    expect($stored)->not->toContain(basename($url))->not->toMatch($digits)->not->toContain('james@example.test')->toContain(hash('sha256', basename($url)))
        ->and(app(PageLinks::class)->address($link->fresh()))->toBe($url)->and($link->fresh()->last4)->toBe('4711')
        ->and(json_encode($link->fresh(), JSON_THROW_ON_ERROR))->not->toContain(basename($url))->not->toMatch($digits);
    app(AgreementLinks::class)->takeBack($w['page'], (int) $w['client']->workspace_id, (int) $w['user']->id);
    expect(app(PageLinks::class)->address($link->fresh()))->toBeNull();
});

it('ends every link with the page: taken back or closed, nobody reads or answers it', function (string $end) {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];
    $form = pageForm(pageGet($james));
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->{$end}($at));

    pagePost($james, [...$form, ...PAGE_YES])->assertNotFound()->assertDontSee('5,000');
    pageGet($helen)->assertNotFound();
    expect(ClientAgreementLink::acrossPeople()->whereNull('withdrawn_at')->count())->toBe(0)
        ->and(pageRefused(fn () => $w['door']->press($w['page'], fn (Page $page, int $at) => $page->takeBack($at))))->toBe($end === 'close' ? Reason::Closed : Reason::TakenBack)
        ->and($w['door']->page($w['page'])->state())->toBe($end === 'close' ? State::Closed : State::TakenBack)
        ->and(pageVersions($w)[0]->status)->toBe('withdrawn');
})->with(['takeBack', 'close']);

it('takes 20 answers a day through a link, then says to write to the owner, and still answers a press that comes again', function () {
    $w = pageWorld();
    $token = pageLink($w);
    foreach (range(1, 10) as $time) {
        $last = pageForm(pageGet($token));
        pagePost($token, [...$last, 'answer' => 'no', 'reason' => 'more time'])->assertOk();
        pagePress($token, ['answer' => 'back'])->assertOk();
        $this->travel(1)->hours();
    }
    $before = pageEveryRow();
    $phone = pageKept(pagePost($token, [...$last, 'answer' => 'no', 'reason' => 'more time'])->assertOk());
    pagePress($token, PAGE_YES, $phone)->assertStatus(429)->assertSee('You have answered this page many times. Please write to')->assertSee('Khalid Al Amri')->assertSee('5,000 SAR');
    expect(pagePresses($w))->toHaveCount(21)->and(pageEveryRow())->toBe($before);
    // A new link of the owner is a new start, and so is the next day.
    pagePress(pageLink($w), ['answer' => 'no', 'reason' => 'more time'])->assertOk();
    $this->travel(24)->hours();
    $token = pageLink($w);
    pagePress($token, PAGE_YES)->assertOk();
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
});

/** [$person] says no and takes it back, [$times] presses in all, written by the same rules without the address. */
function pageManyAnswers(array $w, string $person, int $times): void
{
    foreach (range(1, intdiv($times, 2)) as $n) {
        $w['door']->press($w['page'], function (Page $page, int $at) use ($person): void {
            $page->no($person, $page->fingerprint(), 'more time', 'p'.count($page->events()), $at);
            $page->takeAnswerBack($person, $at);
        });
    }
}

it('takes 60 answers through a link in all, and still answers a press that comes again', function () {
    $w = pageWorld();
    $token = pageLink($w);
    pageManyAnswers($w, 'james', 58);
    $this->travel(2)->days();
    $phone = pageKept(pagePress($token, ['answer' => 'digits', 'digits' => '4711'])->assertOk());
    pagePress($token, ['answer' => 'no', 'reason' => 'more time'], $phone)->assertOk();
    $last = [...pageForm(pageGet($token, cookies: $phone)), 'answer' => 'no', 'reason' => 'talk first'];
    pagePost($token, $last, $phone)->assertOk();

    pagePress($token, PAGE_YES, $phone)->assertStatus(429)->assertSee('You have answered this page many times. Please write to');
    pagePost($token, $last, $phone)->assertOk();
    expect(pagePresses($w))->toHaveCount(61)->and($w['door']->page($w['page'])->state())->toBe(State::No);
    // Its owner makes a new one: a new start.
    pagePress(pageLink($w), PAGE_YES)->assertOk();
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
});

it('takes 200 answers for a page in all, but the first five of each link always: nobody uses up the answers of another person', function () {
    $w = pageWorld('two', ['james', 'helen']);
    $helen = pageLink($w, 'helen');
    $james = pageLink($w);
    pageManyAnswers($w, 'james', 200);
    $this->travel(2)->days();
    $phones = array_map(fn (string $token): array => pageKept(pagePress($token, ['answer' => 'digits', 'digits' => '4711'])->assertOk()), ['james' => $james, 'helen' => $helen]);
    pagePress($james, PAGE_YES, $phones['james'])->assertStatus(429)->assertSee('Please write to');

    foreach (['no', 'back', 'no', 'back'] as $answer) {
        pagePress($helen, ['answer' => $answer, 'reason' => 'more time'], $phones['helen'])->assertOk();
    }
    pagePress($helen, ['answer' => 'yes', 'name' => 'Helen Brooks'], $phones['helen'])->assertOk();
    pagePress($helen, ['answer' => 'no', 'reason' => 'more time'], $phones['helen'])->assertStatus(429)->assertSee('Please write to');
    expect(pagePresses($w))->toHaveCount(206)->and($w['door']->page($w['page'])->answerOf('helen')['what'])->toBe('yes');

    // The owner can still change it, and with a new link everybody can answer that.
    $body = pageBody('two');
    $body['points'][0]['value']['money'] = 600000;
    expect($w['door']->press($w['page'], fn (Page $page, int $at) => $page->sendNewVersion($body, $page->standing(), $at))->version())->toBe(2);
    pagePress($helen, ['answer' => 'yes', 'name' => 'Helen Brooks'], $phones['helen'])->assertStatus(429);
    $this->travel(1)->minutes();
    pagePress(pageLink($w, 'helen'), ['answer' => 'yes', 'name' => 'Helen Brooks'])->assertOk();
    pagePress(pageLink($w), PAGE_YES)->assertOk();
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed)->and(PageRows::broken())->toBe([]);
});

/** As much as one answer can hold: twenty new lines with 500 letters in two languages. */
function pageBigChanges(string $of): array
{
    return array_map(fn (int $n): array => ['id' => "{$of}-{$n}", 'kind' => 'add', 'why' => 'want', 'line' => ['id' => "l-{$of}-{$n}", 'group' => 'tasks', 'who' => 'khalid',
        'text' => ['en' => str_repeat('Send it. ', 55), 'ar' => str_repeat('أرسلها. ', 60)]]], range(1, 20));
}

it('opens only the answers that count: a look at a page with many big old ones takes no more memory than one with few', function () {
    $look = function (int $answers): array {
        $w = pageWorld();
        foreach (range(1, $answers) as $n) {
            $w['door']->press($w['page'], fn (Page $page, int $at) => $page->ask('james', $page->fingerprint(), pageBigChanges("a{$n}"), 'James Carter', "p{$n}", $at));
        }
        $this->travel(1)->minutes();
        $token = pageLink($w);
        $stored = (int) DB::table('client_agreement_events')->where('agreement_id', $w['page'])->sum(DB::raw('length(event)'));
        $most = 0;
        foreach (['look' => fn () => pageGet($token)->assertOk(), 'copy' => fn () => pageGet($token, '/copy')->assertOk(), 'press' => fn () => pagePress($token, ['answer' => 'no', 'reason' => 'more time'])->assertOk(), 'night' => fn () => expect(PageRows::broken())->toBe([])] as $what) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $what();
            $most = max($most, memory_get_peak_usage() - $before);
        }

        return [$stored, $most];
    };
    $look(1); // What is loaded once is loaded now.
    [$little, $few] = $look(2);
    [$much, $many] = $look(110);

    if (getenv('SHOW_MEMORY')) {
        fwrite(STDERR, json_encode(['stored' => [$little, $much], 'memory' => [$few, $many]]).PHP_EOL);
    }
    // Fifty times as much is stored, and one look needs hardly a megabyte more.
    expect($much)->toBeGreaterThan(5_000_000)->toBeGreaterThan(20 * $little)->and($many - $few)->toBeLessThan(1_000_000);
});

it('shows a page whose old press was changed past our code, because it counts no more, and finds it that night', function (int $n, ?string $words) {
    $w = pageWorld();
    $token = pageLink($w);
    pagePress($token, ['answer' => 'no', 'reason' => 'more time'])->assertOk();
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first'])->assertOk();
    $row = DB::table('client_agreement_events')->where(['agreement_id' => $w['page'], 'n' => $n]);
    $row->update(['event' => $words === null ? 'x' : Crypt::encryptString(str_replace('more time', $words, Crypt::decryptString($row->value('event'))))]);

    pageGet($token)->assertOk()->assertSee('5,000 SAR');
    expect(PageRows::broken())->toBe([$w['page']]);
})->with(['other words in an old answer' => [2, 'do not want'], 'an old answer that cannot be read' => [2, null], 'the sending that cannot be read' => [1, null]]);

// ---- The lock ----------------------------------------------------------------------------------------------------------

it('opens by itself for 24 hours, then asks for four digits and shows nothing until they are right', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $this->travel(24)->hours();
    $form = pageForm(pageGet($token)->assertOk()->assertSee('5,000 SAR'));
    $this->travel(1)->seconds();
    foreach (['', '/copy', '?step=no', '?lang=ar'] as $rest) {
        pageGet($token, $rest)->assertOk()->assertDontSee('5,000')->assertDontSee('James')->assertDontSee('name="code"', false)->assertSee('name="digits"', false);
    }
    pageGet($token)->assertSee('Only for you')->assertSee('Khalid Al Amri');
    // An answer from a page that was opened before the lock closed needs the digits too.
    pagePost($token, [...$form, ...PAGE_YES])->assertStatus(422)->assertSee('Only for you');
    pagePost($token, ['answer' => 'opened', 'code' => $form['code']])->assertStatus(422);
    foreach (['471', '', '47111', 'abcd'] as $noTry) {
        pagePost($token, ['answer' => 'digits', 'digits' => $noTry])->assertStatus(422)->assertDontSee('not the right digits');
    }
    expect(ClientAgreementLink::acrossPeople()->sole()->wrong)->toBe(0);
    pagePost($token, ['answer' => 'digits', 'digits' => '4712'])->assertStatus(422)->assertSee('not the right digits')->assertDontSee('5,000');

    $right = pagePost($token, ['answer' => 'digits', 'digits' => '٤٧١١'])->assertOk()->assertSee('5,000 SAR');
    [$cookie] = $right->headers->getCookies();
    expect([$cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getPath(), $cookie->getExpiresTime()])
        ->toBe([true, true, Cookie::SAMESITE_LAX, '/m/a', now()->addDays(30)->getTimestamp()])
        ->and($cookie->getName().$cookie->getValue())->not->toContain($token)->not->toContain($w['page']);
    pagePress($token, PAGE_YES, pageKept($right))->assertOk();
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
});

it('keeps a phone open for 30 days that used the link, that phone and that link only', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen', '1234')];
    $phone = pageKept(pagePress($james, ['answer' => 'no', 'reason' => 'more time'])->assertOk());

    $this->travel(29)->days();
    pageGet($james, cookies: $phone)->assertOk()->assertSee('5,000 SAR');
    pageGet($james)->assertOk()->assertDontSee('5,000');
    pageGet($helen, cookies: $phone)->assertOk()->assertDontSee('5,000');
    [$name, $value] = [array_key_first($phone), current($phone)];
    [$until, $seal] = explode('.', $value);
    pageGet($james, cookies: [$name => ((int) $until + 9_999).'.'.$seal])->assertDontSee('5,000');
    // What the phone keeps for his link, under the name of hers.
    $hers = array_key_first(pageKept(pagePost($helen, ['answer' => 'digits', 'digits' => '1234'])->assertOk()));
    expect($hers)->not->toBe($name);
    pageGet($helen, cookies: [$hers => $value])->assertOk()->assertDontSee('5,000');
    $this->travel(1)->days();
    pageGet($james, cookies: $phone)->assertOk()->assertDontSee('5,000');
});

it('pauses for an hour after five wrong tries and stops for everybody after fifteen', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $phone = pageKept(pagePress($token, ['answer' => 'no', 'reason' => 'more time'])->assertOk());
    $this->travel(2)->days();
    $try = fn (string $digits) => pagePost($token, ['answer' => 'digits', 'digits' => $digits]);
    foreach ([1, 2, 3] as $round) {
        foreach (range(1, 4) as $n) {
            $try("000{$n}")->assertStatus(422)->assertSee('not the right digits');
        }
        $try('0005')->assertStatus(422)->assertDontSee('name="digits"', false);
        if ($round < 3) {
            // While it waits the right ones do not open it either, and a phone that knows the link is open all the time.
            $try('4711')->assertStatus(422)->assertSee('try again in one hour')->assertDontSee('5,000');
            pageGet($token, cookies: $phone)->assertOk()->assertSee('5,000 SAR');
            $this->travel(1)->hours();
        }
    }
    $this->travel(2)->hours();
    $try('4711')->assertStatus(422)->assertSee('This link is closed');
    pageGet($token, cookies: $phone)->assertOk()->assertSee('This link is closed')->assertDontSee('5,000');

    // The owner makes a new one.
    pageGet(pageLink($w))->assertOk()->assertSee('5,000 SAR');
});

it('says what to do when nobody knows the phone number', function () {
    $w = pageWorld();
    $token = pageLink($w, last4: null);
    pageGet($token)->assertOk()->assertSee('5,000 SAR');
    $this->travel(25)->hours();

    pageGet($token)->assertOk()->assertSee('to send it again')->assertDontSee('name="digits"', false)->assertDontSee('5,000');
    app(AgreementLinks::class)->sentAgain(ClientAgreementLink::acrossPeople()->sole());
    pageGet($token)->assertOk()->assertSee('5,000 SAR');
});

// ---- Opened ------------------------------------------------------------------------------------------------------------

it('knows it was opened from the page itself, once, and keeps the link of a page that is used', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token));
    pagePost($token, ['answer' => 'opened'])->assertNoContent();
    pagePost($token, ['answer' => 'opened', 'code' => $form['code']], headers: ['Sec-Fetch-Site' => 'cross-site'])->assertNoContent();
    expect(pagePresses($w))->toBe(['sent']);

    $phone = pageKept(pagePost($token, ['answer' => 'opened', 'code' => $form['code']])->assertNoContent());
    pagePost($token, ['answer' => 'opened', 'code' => $form['code']])->assertNoContent();
    expect(pagePresses($w))->toBe(['sent', 'opened'])->and($phone)->toHaveCount(1)->and($w['door']->page($w['page'])->state())->toBe(State::Opened);
    // It is no yes, and it does not use up the press.
    pagePost($token, [...$form, ...PAGE_YES], $phone)->assertOk();

    // Read again on day 29, it stays open for 90 days from then.
    $this->travel(29)->days();
    pagePost($token, ['answer' => 'opened', 'code' => pageForm(pageGet($token, cookies: $phone))['code']], $phone)->assertNoContent();
    expect(ClientAgreementLink::acrossPeople()->sole()->ends_at->equalTo(now()->addDays(90)))->toBeTrue()->and(pagePresses($w))->toBe(['sent', 'opened', 'yes']);
});

it('does not count its owner, signed in here, as somebody who opened or answered it', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token));
    $guard = Auth::guard('web');
    $session = [$guard->getRecallerName() => Crypt::encrypt(CookieValuePrefix::create($guard->getRecallerName(), Crypt::getKey()).$w['user']->id.'|x|y', false)];

    pagePost($token, ['answer' => 'opened', 'code' => $form['code']], $session)->assertNoContent();
    pagePost($token, [...$form, ...PAGE_YES], $session)->assertStatus(422)->assertSee('You are signed in as the person who sent this');
    expect(pagePresses($w))->toBe(['sent']);
});

// ---- What was saved ----------------------------------------------------------------------------------------------------

it('never changes or deletes a press, and never changes a version', function () {
    $w = pageWorld();
    $press = ClientAgreementEvent::acrossPeople()->sole();
    expect(fn () => $press->update(['what' => 'yes']))->toThrow(LogicException::class)
        ->and(fn () => $press->delete())->toThrow(LogicException::class)
        ->and(fn () => pageVersions($w)[0]->update(['kind' => 'agreement']))->toThrow(LogicException::class)
        ->and(fn () => pageVersions($w)[0]->update(['kind' => null]))->toThrow(LogicException::class);
});

it('shuts a page that somebody changed past our code, and tells the admins that night, once', function (Closure $change) {
    Exceptions::fake();
    $admin = User::factory()->create(['is_super_admin' => true]);
    $w = pageWorld();
    $token = pageLink($w);
    pagePress($token, PAGE_YES)->assertOk();
    $whole = pageWorld();
    expect(PageRows::broken())->toBe([]);
    $change($w['page']);

    pageGet($token)->assertNotFound();
    expect(PageRows::broken())->toBe([$w['page']])->and($w['door']->page($w['page']))->toBeNull()->and($whole['door']->page($whole['page']))->not->toBeNull();
    foreach ([1, 2] as $night) {
        pageNightly()->run(app());
    }
    $told = $admin->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === ActivityFeed::SERVER_PROBLEM);
    expect($told)->toHaveCount(1)->and(json_encode($told->first()->data, JSON_THROW_ON_ERROR))->toContain($w['page'])->not->toContain('James')->not->toContain('5,000');
})->with([
    'a press taken out' => [fn (string $page) => DB::table('client_agreement_events')->where(['agreement_id' => $page, 'n' => 2])->delete()],
    'a press that says something else' => [fn (string $page) => DB::table('client_agreement_events')->where(['agreement_id' => $page, 'n' => 2])->update(['what' => 'no'])],
    'words of a press' => [function (string $page): void {
        $row = DB::table('client_agreement_events')->where(['agreement_id' => $page, 'n' => 2]);
        $row->update(['event' => Crypt::encryptString(str_replace('James', 'Janes', Crypt::decryptString($row->value('event'))))]);
    }],
    'an answer that cannot be read' => [fn (string $page) => DB::table('client_agreement_events')->where(['agreement_id' => $page, 'n' => 2])->update(['event' => 'x'])],
    'the head of a press that cannot be read' => [fn (string $page) => DB::table('client_agreement_events')->where(['agreement_id' => $page, 'n' => 1])->update(['head' => 'x'])],
    'the head of another page' => [function (string $page): void {
        $other = DB::table('client_agreement_events')->where('agreement_id', '!=', $page)->where('n', 1)->first();
        DB::table('client_agreement_events')->where(['agreement_id' => $page, 'n' => 1])->update(['head' => $other->head, 'hash' => $other->hash]);
    }],
    'a press that says it was another kind' => [fn (string $page) => DB::table('client_agreement_events')->where(['agreement_id' => $page, 'n' => 2])->update(['what' => 'opened'])],
    'every press taken out' => [fn (string $page) => DB::table('client_agreement_events')->where('agreement_id', $page)->delete()],
    'a price' => [function (string $page): void {
        $row = DB::table('client_agreements')->where('id', $page);
        $row->update(['text' => Crypt::encryptString(str_replace('500000', '400000', Crypt::decryptString($row->value('text'))))]);
    }],
    'no page any more' => [fn (string $page) => DB::table('client_agreements')->where('id', $page)->update(['kind' => null])],
]);

it('tells the admins that a page with a changed old answer may still be open, because people can still answer it', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);
    $w = pageWorld();
    $token = pageLink($w);
    pagePress($token, ['answer' => 'no', 'reason' => 'more time'])->assertOk();
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first'])->assertOk();
    DB::table('client_agreement_events')->where(['agreement_id' => $w['page'], 'n' => 2])->update(['event' => 'x']);
    pageNightly()->run(app());

    $told = $admin->notifications()->get()->sole(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === ActivityFeed::SERVER_PROBLEM);
    expect(json_encode($told->data, JSON_THROW_ON_ERROR))->toContain($w['page'])->toContain('It may still be open and take answers.')->not->toContain('shut')->not->toContain('nobody');
    pagePress($token, PAGE_YES)->assertOk();
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
});

it('finds a copy of the state that somebody wrote by hand', function () {
    $w = pageWorld();
    DB::table('client_agreements')->where('id', $w['page'])->update(['page_state' => 'agreed']);

    expect(PageRows::broken())->toBe([$w['page']]);
});

it('checks every night, and only where the doors are open', function () {
    expect(pageNightly()->expression)->toBe('10 4 * * *');
    config(['madad.open' => false]);
    expect(fn () => pageNightly())->toThrow(ItemNotFoundException::class);
});

/** The check of each night, as the server runs it. */
function pageNightly(): ScheduledEvent
{
    // Made anew: the doors were opened after the application started.
    app()->forgetInstance(Schedule::class);

    return collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'madad-pages-are-whole');
}

it('stays shut after a restored backup in which it was not taken back yet', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $form = pageForm(pageGet($token));
    // As the list of deletions writes it: the version is taken back, and the backup has no press that says so.
    pageVersions($w)[0]->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now(), 'page_state' => 'taken back'])->save();

    pageGet($token)->assertNotFound();
    pagePost($token, [...$form, ...PAGE_YES])->assertNotFound();
    expect(pageRefused(fn () => $w['door']->press($w['page'], fn (Page $page, int $at) => $page->sendNewVersion(pageBody('two'), $page->standing(), $at))))->toBe(Reason::TakenBack)
        ->and(PageRows::broken())->toBe([]);
});

it('touches no recording, and makes a call that runs read its pack again only after the last yes', function () {
    $w = pageWorld('two', ['james', 'helen']);
    $rows = fn (): array => [(array) DB::table('clients')->where('id', $w['client']->id)->first(), (array) DB::table('capture_sessions')->where('id', $w['session']->id)->first()];
    $before = $rows();
    // Opened, and the first of two yes: nothing is agreed.
    $this->travel(1)->minutes();
    pageGet($first = pageLink($w))->assertOk();
    pagePress($first, PAGE_YES)->assertOk();
    expect($rows())->toEqual($before);

    // The last yes: what both sides said yes to is in the pack (AG-12), so a call that runs reads it again. Nothing else changes.
    $this->travel(1)->minutes();
    pagePress(pageLink($w, 'helen'), PAGE_YES)->assertOk();
    [$client, $recording] = $rows();
    expect($recording)->toEqual($before[1])->and(array_diff_key($client, ['facts_saved_ms' => 0]))->toEqual(array_diff_key($before[0], ['facts_saved_ms' => 0]))
        ->and($client['facts_saved_ms'])->toBe((int) now()->getTimestampMs());
});

it('is none of the agreements of a call: they do not show, send or take back a page', function () {
    $w = pageWorld();

    expect($w['door']->agreements())->toBe([])
        ->and(fn () => $w['door']->markSent($w['page']))->toThrow(LogicException::class)
        ->and(fn () => $w['door']->takeBack($w['page']))->toThrow(LogicException::class)
        ->and(ProjectFacts::onPage($w['page'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id))->toBeNull();
});

it('names a call no more that is filed under somebody else', function () {
    $w = pageWorld();
    $other = factsWorld($w['user'], ['workspace_id' => $w['client']->workspace_id]);
    CaptureSession::query()->withoutGlobalScopes()->findOrFail($w['session']->id)->update(['client_id' => $other['client']->id]);
    ProjectFacts::takeBackOfCall(CaptureSession::query()->withoutGlobalScopes()->findOrFail($w['session']->id));

    expect(pageVersions($w)[0]->capture_session_id)->toBeNull()->and($w['door']->page($w['page'])->state())->toBe(State::Sent);
});

it('shows nobody the next version of an agreement before its owner signed it', function () {
    $w = factsWorld();
    $w['door'] = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $w['page'] = $w['door']->addPage(pageBody(), 'khalid', ['james'], Kind::Agreement);
    $w['door']->press($w['page'], function (Page $page, int $at): void {
        $page->sign('khalid', $page->fingerprint(), 'Khalid Al Amri', 'press-1', $at, codeOk: true);
        $page->send($page->fingerprint(), $at);
    });
    $token = pageLink($w);
    pageGet($token)->assertOk()->assertSee('5,000 SAR');
    // A yes is no signature.
    pagePress($token, PAGE_YES)->assertStatus(422);
    $body = pageBody();
    $body['points'][0]['value']['money'] = 600000;
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->sendNewVersion($body, $page->standing(), $at));

    pageGet($token)->assertNotFound()->assertDontSee('6,000');
    expect(pagePresses($w))->toBe(['signed', 'sent', 'changed by owner']);
});
