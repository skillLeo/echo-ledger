<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Mail\PageAfterCallMail;
use App\Models\Client;
use App\Models\ClientAgreementEvent;
use App\Models\ClientAgreementLink;
use App\Models\ClientContact;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\PageLinks;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Sending\FirstName;
use App\Services\Madad\Sending\GoodTime;
use App\Services\Madad\Sending\Preview;
use App\Services\Madad\Sending\SendPage;
use App\Services\Madad\Sending\SendWords;
use App\Services\Madad\Sending\WaitingPages;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
| "Send" of a page after a call (docs/MADAD_API.md, AG-06): nothing goes out before its owner presses, what goes out says nothing of
| the page, and how WhatsApp, the email, the link, the card in the chat, the lock and the reminders work. Nothing is really sent
| here: the mailer is a fake, and WhatsApp is only an address. Invented people and words only.
*/

require_once __DIR__.'/Support/page_world.php';

beforeEach(function (): void {
    Mail::fake();
    // A mail server that sends; with the fake above nothing goes there.
    app(SettingsRepository::class)->set('mail.host', 'smtp.example.test');
    config(['mail.from' => ['address' => 'pages@example.test', 'name' => 'EchoLedger']]);
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    // Tuesday, 12:00 in Riyadh and 9:00 in London.
    $this->travelTo('2027-01-05 09:00:00');
});

/** What no message, card or email may hold: everything that stands in the lines of the page, its call, and the family names. */
const SEND_PRIVATE = ['5,000', '5000', '٥', 'SAR', 'riyal', 'website', 'Website', 'January', '2027', 'Harbor', 'Al Amri', 'العمري', 'العمری', 'دکان'];

/** A page in Urdu. */
const SEND_URDU = ['people' => [['id' => 'khalid', 'name' => ['ur' => 'خالد العمری']], ['id' => 'james', 'name' => ['ur' => 'جیمز کارٹر']]], 'call' => ['day' => '2027-01-05'],
    'points' => [['id' => 'shop', 'group' => 'price_dates', 'label' => ['ur' => 'آن لائن دکان'], 'value' => ['money' => 500000, 'unit' => 'SAR']]]];

/** @return array{user: User, client: Client, page: string} a page nobody was sent yet */
function sendWorld(string $body = 'website', array $others = ['james'], array $change = []): array
{
    Auth::forgetGuards();
    $w = factsWorld();
    $w['door'] = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $w['page'] = $w['door']->addPage(array_replace_recursive($body === 'urdu' ? SEND_URDU : pageBody($body), $change), 'khalid', $others, recordingId: $w['session']->id);

    return $w;
}

/** The other person answers on a phone where nobody is signed in. */
function sendYes(array $w, string $person = 'james'): void
{
    Auth::forgetGuards();
    pagePress(basename((string) app(PageLinks::class)->address(sendLink($w, $person))), ['answer' => 'yes', 'name' => 'Invented'])->assertOk();
    expect($w['door']->page($w['page'])->answerOf($person)['what'] ?? null)->toBe('yes');
}

function sendGet(array $w, array $query = []): TestResponse
{
    return test()->actingAs($w['user'], 'web')->get('/madad/pages/'.$w['page'].'/send'.($query === [] ? '' : '?'.http_build_query($query)));
}

/** Opens the page and presses, as its form does. */
function sendPress(array $w, array $with = [], array $query = []): TestResponse
{
    $form = sendGet($w, ['again' => ''])->assertOk()->getContent();

    return test()->actingAs($w['user'], 'web')->post('/madad/pages/'.$w['page'].'/send'.($query === [] ? '' : '?'.http_build_query($query)), [
        'seen' => Str::match('/name="seen" value="([0-9a-f]{64})"/', $form), 'press' => Str::match('/name="press" value="([^"]+)"/', $form),
        'how' => 'whatsapp', 'to' => 'james', 'answers' => ['james'], 'language' => 'en', 'message' => '', 'has_lock' => '1', 'locks' => '1', 'phone' => ['james' => '+966 50 123 4711'], ...$with]);
}

function sendLink(array $w, string $person = 'james'): ?ClientAgreementLink
{
    return ClientAgreementLink::acrossPeople()->where(['agreement_id' => $w['page'], 'person' => $person])->whereNull('withdrawn_at')->first();
}

/** @return list<string> what is pressed on the page */
function sendEvents(array $w): array
{
    return ClientAgreementEvent::acrossPeople()->where('agreement_id', $w['page'])->orderBy('n')->pluck('what')->all();
}

/** The text WhatsApp opens with. */
function sendText(TestResponse $answer): string
{
    parse_str((string) parse_url((string) $answer->headers->get('Location'), PHP_URL_QUERY), $query);

    return (string) ($query['text'] ?? '');
}

/** @return list<DatabaseNotification> */
function sendBells(array $w): array
{
    return $w['user']->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === ActivityFeed::PAGE_WAITS)->values()->all();
}

function sendRows(): string
{
    $rows = [];
    foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
        $rows[$table['name']] = in_array($table['name'], ['cache', 'cache_locks', 'sessions'], true) ? [] : DB::table($table['name'])->get()->all();
    }

    return json_encode($rows, JSON_THROW_ON_ERROR);
}

// ---- Nothing before the press ----------------------------------------------------------------------------------------

it('changes nothing and sends nothing when it is opened', function () {
    $w = sendWorld();
    sendGet($w);
    $before = sendRows();
    foreach ([[], ['lang' => 'ar'], ['lang' => 'ur'], ['how' => 'email'], ['again' => 'james'], ['how' => ['x'], 'lang' => ['x'], 'language' => ['x'], 'again' => ['x']]] as $query) {
        sendGet($w, $query)->assertOk();
    }
    expect(sendRows())->toBe($before)->and(sendEvents($w))->toBe([])->and(sendLink($w))->toBeNull();
    Mail::assertNothingOutgoing();
});

it('opens for nobody but its owner, and not while the switch is off', function () {
    $w = sendWorld();
    $other = sendWorld();
    $address = '/madad/pages/'.$w['page'];
    foreach (['/send', '/file/pdf', '/file/word'] as $end) {
        $this->actingAs($other['user'], 'web')->get($address.$end)->assertNotFound();
    }
    foreach (['/send', '/pressed'] as $end) {
        $this->actingAs($other['user'], 'web')->post($address.$end, ['to' => 'james', 'how' => 'link'])->assertNotFound();
    }
    pageSwitch(false);
    foreach (['/send', '/file/pdf'] as $end) {
        $this->actingAs($w['user'], 'web')->get($address.$end)->assertNotFound();
    }
    $this->actingAs($w['user'], 'web')->post($address.'/send', ['to' => 'james', 'how' => 'link'])->assertNotFound();
    expect(sendEvents($w))->toBe([])->and(ClientAgreementLink::acrossPeople()->count())->toBe(0);
});

// ---- WhatsApp --------------------------------------------------------------------------------------------------------

it('opens WhatsApp with the number, the message and the link, and sends the page with that press', function () {
    $w = sendWorld();
    $answer = sendPress($w)->assertStatus(303);
    $link = sendLink($w);

    expect((string) $answer->headers->get('Location'))->toStartWith('https://wa.me/966501234711?text=')
        ->and(sendText($answer))->toBe("Hello, this is Khalid. Here is the summary of our call. Please check it and say yes, or change what is not right.\n".app(PageLinks::class)->address($link))
        ->and(sendEvents($w))->toBe(['sent'])
        ->and($link->only(['person', 'must_answer', 'language', 'last4', 'locks', 'reminders']))->toBe(['person' => 'james', 'must_answer' => true, 'language' => 'en', 'last4' => '4711', 'locks' => true, 'reminders' => 0])
        ->and($link->sent_by->value)->toBe('whatsapp')
        // The whole number stands nowhere.
        ->and(sendRows())->not->toContain('501234711');
    sendGet($w)->assertOk()->assertSee('You opened WhatsApp')->assertSee('Not opened yet')->assertDontSee('elivered')->assertDontSee('You sent');
    pageGet(basename((string) app(PageLinks::class)->address($link)))->assertOk();
    Mail::assertNothingOutgoing();
});

it('gives a script the same answer as JSON', function () {
    $w = sendWorld();
    $seen = $w['door']->page($w['page'])->fingerprint();
    $press = fn (array $with): TestResponse => $this->actingAs($w['user'], 'web')->postJson('/madad/pages/'.$w['page'].'/send', ['seen' => $seen, 'to' => 'james', 'answers' => ['james'], 'language' => 'en', ...$with]);
    $press(['how' => 'whatsapp'])->assertStatus(422)->assertJson(['code' => 'last4_needed', 'field' => 'last4']);
    expect((string) $press(['how' => 'whatsapp', 'phone' => ['james' => '+966501234711']])->assertOk()->json('open'))->toStartWith('https://wa.me/966501234711?text=');
    $press(['how' => 'link'])->assertOk()->assertExactJson(['open' => null]);
    $press(['how' => 'fax'])->assertNotFound();
});

it('says in its ready message nothing but the name, one line and the link', function (string $language, string $name) {
    $w = sendWorld($language === 'ur' ? 'urdu' : 'website');
    [$words, $link] = explode("\n", sendText(sendPress($w, ['language' => $language])->assertStatus(303)));

    expect($words)->toContain($name)->not->toMatch('/\p{Nd}/u')->and(mb_strlen($words))->toBeLessThan(200)->and($link)->toBe(app(PageLinks::class)->address(sendLink($w)));
    foreach (SEND_PRIVATE as $private) {
        expect($words)->not->toContain($private);
    }
})->with([['en', 'Khalid'], ['ar', 'خالد'], ['ur', 'خالد']]);

it('keeps the owner\'s own words, and the link whole at their end', function () {
    $w = sendWorld();
    $answer = sendPress($w, ['message' => "Hi,\r\nplease look: 50% & more?\u{202E}"])->assertStatus(303);
    expect(sendText($answer))->toBe("Hi,\nplease look: 50% & more?\n".app(PageLinks::class)->address(sendLink($w)));

    foreach ([str_repeat('a', 501), str_repeat('م', 400)] as $long) {
        sendPress(sendWorld(), ['message' => $long])->assertStatus(422)->assertSee('too long');
    }
});

it('opens WhatsApp without a number, and asks for the country of one that has none', function (string $phone, ?string $says) {
    $w = sendWorld();
    $answer = sendPress($w, ['phone' => ['james' => $phone], 'last4' => ['james' => '٤٧١١']]);
    if ($says === null) {
        expect((string) $answer->assertStatus(303)->headers->get('Location'))->toStartWith('https://wa.me/?text=')->and(sendLink($w)->last4)->toBe('4711');
    } else {
        $answer->assertStatus(422)->assertSee($says);
        expect(sendEvents($w))->toBe([])->and(sendLink($w))->toBeNull();
    }
})->with([['', null], ['050 123 4711', 'with its country in front'], ['12', 'not a phone number'], ['call me', 'not a phone number'], ['+966501234711 +966501234712', 'not a phone number']]);

// ---- Who answers -----------------------------------------------------------------------------------------------------

it('sends the page with those who must say yes as the owner chose them, one link for each', function () {
    $w = sendWorld('two', ['james']);
    sendGet($w)->assertSee('name="answers[]" value="james" checked', false)->assertSee('name="answers[]" value="helen"', false);
    sendPress($w, ['answers' => ['james', 'helen'], 'language' => 'ar'])->assertStatus(303);
    expect($w['door']->page($w['page'])->others)->toBe(['james', 'helen'])->and(sendLink($w, 'helen'))->toBeNull();
    // Helen's is not sent yet; the page says so, and nobody can be added or taken away any more.
    sendGet($w)->assertSee('Nothing sent yet');
    // A wrong number for Helen: the page stays with her, and no button of it goes to James again.
    sendPress($w, ['to' => 'helen', 'answers' => ['helen'], 'phone' => ['helen' => '12']])->assertStatus(422)->assertSee('Send it to')->assertSee('name="phone[helen]"', false)->assertDontSee('name="phone[james]"', false)->assertDontSee('name="to" value="james"', false);
    sendPress($w, ['to' => 'helen', 'answers' => ['helen'], 'phone' => ['helen' => '+44 7700 900123', 'james' => '+966501234711']])->assertSessionHasNoErrors()->assertStatus(303);
    [$james, $helen] = [sendLink($w), sendLink($w, 'helen')];
    expect($w['door']->page($w['page'])->others)->toBe(['james', 'helen'])->and(sendEvents($w))->toBe(['sent'])
        ->and([$james->last4, $helen->last4])->toBe(['4711', '0123'])->and($james->token_hash)->not->toBe($helen->token_hash);

    // Both of them can answer.
    foreach (['james', 'helen'] as $who) {
        sendYes($w, $who);
    }
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeTrue();
    sendGet($w)->assertOk()->assertSee('Everybody said yes');
    $this->actingAs($w['user'], 'web')->post('/madad/pages/'.$w['page'].'/send', ['how' => 'link', 'to' => 'james', 'seen' => $w['door']->page($w['page'])->fingerprint()])->assertStatus(422);
});

it('lets the owner leave somebody out before it is sent', function () {
    $w = sendWorld('two', ['james', 'helen']);
    sendPress($w, ['answers' => ['james']])->assertStatus(303);
    expect($w['door']->page($w['page'])->others)->toBe(['james']);
    sendYes($w);
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeTrue();
});

it('refuses a person who is not chosen, not on the page, or the owner', function (array $with) {
    $w = sendWorld();
    sendPress($w, $with)->assertStatus(422);
    expect(sendEvents($w))->toBe([])->and(sendLink($w))->toBeNull();
    Mail::assertNothingOutgoing();
})->with([[['answers' => []]], [['to' => 'helen']], [['to' => 'khalid', 'answers' => ['khalid']]], [['to' => 'nobody', 'answers' => ['nobody']]], [['answers' => ['james', 'nobody']]]]);

it('sends nothing for a person who may only look at the workspace now', function () {
    $w = sendWorld();
    DB::table('workspace_user')->where(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id])->update(['role' => WorkspaceRole::Viewer->value]);
    app()->forgetInstance(Workspaces::class);
    sendPress($w)->assertForbidden();
    test()->actingAs($w['user'], 'web')->post('/madad/pages/'.$w['page'].'/pressed', ['to' => 'james'])->assertForbidden();
    expect(sendEvents($w))->toBe([])->and(sendLink($w))->toBeNull();
    Mail::assertNothingOutgoing();
});

it('sends no page that changed since its owner looked', function () {
    $w = sendWorld();
    sendPress($w, ['seen' => str_repeat('0', 64)])->assertStatus(422)->assertSee('has changed since you opened it');
    expect(sendEvents($w))->toBe([])->and(sendLink($w))->toBeNull();
});

it('sends nothing of a page that was taken back', function () {
    $w = sendWorld();
    sendPress($w)->assertStatus(303);
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->takeBack($at));
    sendGet($w)->assertOk()->assertSee('taken back or closed');
    $this->actingAs($w['user'], 'web')->post('/madad/pages/'.$w['page'].'/send', ['how' => 'email', 'to' => 'james', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711'], 'seen' => $w['door']->page($w['page'])->fingerprint()])->assertStatus(422);
    Mail::assertNothingOutgoing();
});

// ---- Email -----------------------------------------------------------------------------------------------------------

it('sends one email from our own address in the owner\'s name, and an answer to it goes to the owner', function (string $language, string $from, string $open) {
    $w = sendWorld($language === 'ur' ? 'urdu' : 'website');
    sendPress($w, ['how' => 'email', 'language' => $language, 'email' => ['james' => ' james@example.test '], 'last4' => ['james' => '4711']], ['lang' => 'en'])->assertRedirect('/madad/pages/'.$w['page'].'/send?lang=en');
    $address = (string) app(PageLinks::class)->address(sendLink($w));

    Mail::assertQueuedCount(1);
    Mail::assertQueued(PageAfterCallMail::class, function (PageAfterCallMail $mail) use ($w, $from, $open, $address, $language): bool {
        $mail->assertFrom('pages@example.test', $from)->assertHasReplyTo($w['user']->email)->assertHasTo('james@example.test');
        [$html, $text] = [(string) $mail->render(), sendMailText($mail)];
        // One button, and nothing that says yes: mail programs open links by themselves.
        expect(substr_count($html, $address))->toBe(1)->and($html)->toContain($open)->toContain('dir="'.($language === 'en' ? 'ltr' : 'rtl').'"')
            ->and($text)->toContain($address)->toContain($open)->not->toMatch('~<(a|p|table)\b~')
            ->and($html)->not->toContain('answer=');
        $words = $mail->envelope()->subject.' '.strip_tags((string) preg_replace('~<style.*?</style>~s', '', $html)).' '.$text;
        foreach (array_diff(SEND_PRIVATE, ['Al Amri', 'العمري', 'العمری', '2027']) as $private) {
            expect($words)->not->toContain($private);
        }

        return true;
    });
    expect(sendLink($w)->only(['email', 'last4']))->toBe(['email' => 'james@example.test', 'last4' => '4711'])->and(sendLink($w)->sent_by->value)->toBe('email');
    sendGet($w)->assertSee('You sent the email');
})->with([
    'English' => ['en', 'Khalid Al Amri (via EchoLedger)', 'Open the summary'],
    'Arabic' => ['ar', 'خالد العمري (عبر EchoLedger)', 'فتح الملخص'],
    'Urdu' => ['ur', 'خالد العمری (بذریعہ EchoLedger)', 'خلاصہ کھولیں'],
]);

/** What stands behind /m/a/ in the link of [$person] now. */
function sendToken(array $w, string $person = 'james'): string
{
    return basename((string) app(PageLinks::class)->address(sendLink($w, $person)));
}

/** The text part of [$mail], in its language. */
function sendMailText(PageAfterCallMail $mail): string
{
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);

    return $mail->withLocale($mail->language, fn (): string => (string) $views['text']($mail->buildViewData()));
}

it('sends the same press twice as one email, and another press as another one', function () {
    $w = sendWorld();
    $press = ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711'], 'press' => 'the-same-press'];
    sendPress($w, $press)->assertRedirect();
    sendPress($w, $press)->assertRedirect();
    Mail::assertQueuedCount(1);
    sendPress($w, ['press' => 'another'] + $press)->assertRedirect();
    Mail::assertQueuedCount(2);
    expect(ClientAgreementLink::acrossPeople()->where('agreement_id', $w['page'])->count())->toBe(1)->and(sendEvents($w))->toBe(['sent']);
});

it('reads no word of the owner as a link, a picture or a tag in the email', function () {
    $w = sendWorld();
    $words = "**bold** <b>tag</b> ![x](y)\n\n# head\n<script>1</script>";
    sendPress($w, ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711'], 'message' => $words])->assertRedirect();
    Mail::assertQueued(PageAfterCallMail::class, function (PageAfterCallMail $mail): bool {
        $html = (string) $mail->render();
        expect($html)->toContain('**bold** &lt;b&gt;tag&lt;/b&gt; ![x](y)')->toContain('# head')->toContain('&lt;script&gt;')->not->toContain('<script>')->not->toContain('<h1');

        return true;
    });
    foreach (['https://bad.example/x', 'www.bad.example', 'look at bad-site.com now', 'bad.example/pay', '[here](//bad.example)'] as $link) {
        sendPress(sendWorld(), ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711'], 'message' => $link])->assertStatus(422)->assertSee('take the link out');
    }
    Mail::assertQueuedCount(1);
});

it('makes no link of anything that looks like an address in the owner\'s words or name', function () {
    $w = sendWorld('website', ['james'], ['people' => [['name' => ['en' => 'evil.example Al Amri']]]]);
    $words = "Hi.Please look, BAD.EXAMPLE or 10.0.0.1 or 08.8.8.8 or bad\u{FF0E}Example or bad\u{3002}Example or bad\u{200D}.\u{200D}Example or ba\u{0301}d\u{0301}.Example, 3.5 or 1.000.000 or 05.01.2027.";
    sendPress($w, ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711'], 'message' => $words])->assertRedirect();
    Mail::assertQueued(PageAfterCallMail::class, function (PageAfterCallMail $mail): bool {
        foreach ([(string) $mail->render(), sendMailText($mail)] as $part) {
            expect($part)->toContain('Hi. Please')->toContain('3.5 or 1.000.000 or 05.01.2027.')->toContain('10. 0. 0. 1 or 08. 8. 8. 8')->not->toMatch('/(?:evil|b\p{M}*a\p{M}*d\p{M}*)\p{Cf}*[.\x{3002}\x{FF0E}]\p{Cf}*example/iu')->not->toContain('10.0.0.1');
        }

        return true;
    });
    foreach (["bad\u{FF0E}com", "https\u{FF1A}//x", 'bad.рф/x', "bad\u{0301}.com", "bad\u{200D}.com", "bad.\u{200D}com"] as $link) {
        sendPress(sendWorld(), ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711'], 'message' => $link])->assertStatus(422)->assertSee('take the link out');
    }
});

it('ends the link that went to a wrong address or phone when the right one gets it', function () {
    $w = sendWorld();
    $email = ['how' => 'email', 'last4' => ['james' => '4711']];
    sendPress($w, [...$email, 'email' => ['james' => 'stranger@example.test']])->assertRedirect();
    $wrong = basename((string) app(PageLinks::class)->address(sendLink($w)));
    pageGet($wrong)->assertOk();
    sendPress($w, [...$email, 'email' => ['james' => 'james@example.test']])->assertRedirect();
    $right = basename((string) app(PageLinks::class)->address(sendLink($w)));
    pageGet($wrong)->assertNotFound();
    pageGet($right)->assertOk();
    // The same address again is the same link.
    sendPress($w, [...$email, 'email' => ['james' => 'James@example.test'], 'message' => 'Once more.'])->assertRedirect();
    expect(sendToken($w))->toBe($right);
    // By another way nobody knows if it is the same person: the address may have been the wrong one, or the number.
    sendPress($w)->assertStatus(303);
    $phone = sendToken($w);
    pageGet($right)->assertNotFound();
    sendGet($w, ['again' => 'james'])->assertSee('the first link stops working')->assertSee("\u{2068}4711\u{2069} is saved");
    sendPress($w, [...$email, 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '']])->assertRedirect();
    pageGet($phone)->assertNotFound();
    pageGet($mail = sendToken($w))->assertOk();
    // Also when it is not known where it goes now: a chat that is picked in WhatsApp, or a link to copy.
    sendPress($w, ['phone' => ['james' => '']])->assertStatus(303);
    pageGet($mail)->assertNotFound();
    pageGet($chat = sendToken($w))->assertOk();
    sendPress($w, ['how' => 'link'])->assertRedirect();
    pageGet($chat)->assertNotFound();
    pageGet(sendToken($w))->assertOk();
});

it('keeps the lines of the message in both parts of the email', function () {
    $w = sendWorld();
    sendPress($w, ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711'], 'message' => "Hello James,\nplease look at it.\n\nKhalid"])->assertRedirect();
    Mail::assertQueued(PageAfterCallMail::class, function (PageAfterCallMail $mail): bool {
        [$html, $text] = [(string) $mail->render(), sendMailText($mail)];
        expect($text)->toMatch('/Hello James,\s*\nplease look at it\.\s*\n\s*Khalid/')->toMatch('/Call summary from .+\n\s*Please say yes/')
            ->and($html)->toMatch('~Hello James,<br>\s*please look at it\.<br>\s*<br>\s*Khalid~');

        return true;
    });
});

it('keeps the digits that are saved when only the address was wrong', function () {
    $w = sendWorld();
    sendPress($w, ['how' => 'email', 'email' => ['james' => 'stranger@example.test'], 'last4' => ['james' => '4711']])->assertRedirect();
    $wrong = sendToken($w);
    sendPress($w, ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '']])->assertRedirect();
    $this->travel(25)->hours();
    pageGet($wrong)->assertNotFound();
    pageGet($right = sendToken($w))->assertSee('name="digits"', false);
    pagePost($right, ['answer' => 'digits', 'digits' => '4711'])->assertOk()->assertSee('name="fingerprint"', false);
});

it('tells one number from another with the lock off too, and keeps none', function () {
    $w = sendWorld();
    $open = ['locks' => '0'];
    sendPress($w, [...$open, 'phone' => ['james' => '+966 50 123 4711']])->assertStatus(303);
    $first = sendToken($w);
    // The same number again, written in another way: the same link. The same last four digits are not the same number.
    sendPress($w, [...$open, 'phone' => ['james' => '00966501234711']])->assertStatus(303);
    expect(sendToken($w))->toBe($first)->and(json_encode(DB::table('client_agreement_links')->get()))->not->toContain('501234711');
    sendPress($w, [...$open, 'phone' => ['james' => '+44 7700 904711']])->assertStatus(303);
    pageGet($first)->assertNotFound();
    // From the page that waits nothing is said about the lock: it stays off.
    sendPress($w, ['has_lock' => null, 'locks' => null, 'phone' => ['james' => '+44 7700 900123']])->assertStatus(303);
    expect(sendLink($w)->locks)->toBeFalse();
    $this->travel(25)->hours();
    pageGet(sendToken($w))->assertOk()->assertDontSee('name="digits"', false);
});

it('offers no other number than the one it went to, and a second message changes neither the link nor its digits', function () {
    $w = sendWorld();
    ClientContact::query()->create(['client_id' => $w['client']->id, 'name' => 'James Carter', 'phone' => '+44 7700 900111']);
    sendPress($w)->assertStatus(303); // typed: another number than the one of the project
    $token = sendToken($w);
    $this->travel(25)->hours();
    $page = sendGet($w)->assertSee('Did you press Send in WhatsApp?')->assertDontSee('900111');
    $again = ['seen' => Str::match('/name="seen" value="([0-9a-f]{64})"/', $page->getContent()), 'press' => 'no', 'how' => 'whatsapp', 'to' => 'james', 'language' => 'en', 'phone' => ['james' => '']];
    $this->actingAs($w['user'], 'web')->post('/madad/pages/'.$w['page'].'/send', $again)->assertStatus(303)->assertRedirectContains('https://wa.me/?text=');
    expect(sendToken($w))->toBe($token)->and(sendLink($w)->last4)->toBe('4711');
    // In the form an empty number is another chat, picked in WhatsApp: what went to the first number ends.
    sendPress($w, ['phone' => ['james' => '']])->assertStatus(303)->assertRedirectContains('https://wa.me/?text=');
    pageGet($token)->assertNotFound();
    pageGet(sendToken($w))->assertOk();
    // The number of the project is offered where it is the one that was used.
    sendPress($w, ['phone' => ['james' => '+44 7700 900111']])->assertStatus(303);
    $this->travel(25)->hours();
    sendGet($w)->assertSee('Did you press Send in WhatsApp?')->assertSee('900111');
});

it('sends no email to an address that is none, without a mail server, or when it is too many', function () {
    $w = sendWorld();
    $press = ['how' => 'email', 'last4' => ['james' => '4711']];
    foreach (['', 'james', "a@b.test\nBcc: c@d.test", 'a@b.test, c@d.test'] as $bad) {
        sendPress($w, [...$press, 'email' => ['james' => $bad]])->assertStatus(422);
    }
    app(SettingsRepository::class)->set('mail.host', '');
    sendPress($w, [...$press, 'email' => ['james' => 'james@example.test']])->assertStatus(422);
    app(SettingsRepository::class)->set('mail.host', 'smtp.example.test');
    expect(sendEvents($w))->toBe([]);
    Mail::assertNothingOutgoing();

    for ($n = 1; $n <= SendPage::MAILS_TO_ONE; $n++) {
        sendPress($w, [...$press, 'email' => ['james' => 'james@example.test'], 'press' => 'p'.$n])->assertRedirect();
    }
    sendPress($w, [...$press, 'email' => ['james' => 'james@example.test'], 'press' => 'one-more'])->assertStatus(422)->assertSee('many emails');
    Mail::assertQueuedCount(SendPage::MAILS_TO_ONE);
});

it('tells the owner when the mail server refused the email', function () {
    $w = sendWorld();
    sendPress($w, ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711']])->assertRedirect();
    Mail::assertQueued(PageAfterCallMail::class, function (PageAfterCallMail $mail): bool {
        $mail->failed(new RuntimeException('550 no such user'));

        return true;
    });
    sendGet($w)->assertSee('The email did not go out')->assertDontSee('You sent the email');
    // The same form with another address is another email.
    sendPress($w, ['how' => 'email', 'email' => ['james' => 'james.right@example.test'], 'last4' => ['james' => '4711']])->assertRedirect();
    sendGet($w)->assertDontSee('did not go out')->assertSee('You sent the email');
    // The mail server says no late, and the owner has sent the same link in WhatsApp since: that one did go out.
    sendPress($w)->assertStatus(303);
    Mail::queued(PageAfterCallMail::class)->last()->failed(new RuntimeException('550 no such user'));
    sendGet($w)->assertSee('You opened WhatsApp')->assertDontSee('did not go out');
});

it('tells the owner too when the address can have no mailbox, so that no email went out', function (string $email, bool $goes) {
    $w = sendWorld();
    sendPress($w, ['how' => 'email', 'email' => ['james' => $email], 'last4' => ['james' => '4711']])->assertRedirect();
    // The queue's worker, with a mail server that takes everything.
    $out = new ArrayTransport;
    config(['mail.default' => 'pretend', 'mail.mailers.pretend' => ['transport' => 'pretend']]);
    Mail::queued(PageAfterCallMail::class)->sole()->mailer('pretend')->send((new MailManager(app()))->extend('pretend', fn (): ArrayTransport => $out));

    expect($out->messages())->toHaveCount($goes ? 1 : 0);
    $goes ? sendGet($w)->assertSee('You sent the email')->assertDontSee('did not go out') : sendGet($w)->assertSee('The email did not go out')->assertDontSee('You sent the email');
})->with([['james@example.com', false], ['james@shop.test', false], ['james@mailbox.internal', true]]);

// ---- The link, the files, the lock -------------------------------------------------------------------------------------

it('gives the link to copy or share, and the same one again', function () {
    $w = sendWorld();
    sendPress($w, ['how' => 'link', 'last4' => ['james' => '4711'], 'message' => 'My own words'])->assertRedirect('/madad/pages/'.$w['page'].'/send');
    $address = (string) app(PageLinks::class)->address(sendLink($w));
    sendGet($w)->assertSee('data-copy="'.$address.'"', false)->assertSee("data-share=\"My own words\n".$address.'"', false)->assertSee('You made the link');
    sendPress($w, ['how' => 'link', 'last4' => ['james' => '4711']])->assertRedirect();
    expect((string) app(PageLinks::class)->address(sendLink($w)))->toBe($address);
});

it('saves the page as PDF and Word, before and after it was sent', function () {
    $w = sendWorld();
    foreach ([['pdf', '%PDF-', 'application/pdf'], ['word', 'PK', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']] as [$type, $begins, $mime]) {
        $file = $this->actingAs($w['user'], 'web')->get('/madad/pages/'.$w['page'].'/file/'.$type)->assertOk()->assertHeader('Content-Type', $mime);
        expect((string) $file->getContent())->toStartWith($begins)->and((string) $file->headers->get('Content-Disposition'))->toMatch('/^attachment; filename="page-v1-[0-9A-Z-]+\.(pdf|docx)"$/');
    }
    expect(sendEvents($w))->toBe([]);
    $this->actingAs($w['user'], 'web')->get('/madad/pages/'.$w['page'].'/file/exe')->assertNotFound();
});

it('needs the four digits for the lock, or no lock', function () {
    $w = sendWorld();
    foreach ([[], ['last4' => ['james' => '12']], ['last4' => ['james' => 'abcd']]] as $digits) {
        sendPress($w, ['how' => 'link', ...$digits])->assertStatus(422)->assertSee('last 4 digits');
    }
    expect(sendEvents($w))->toBe([]);

    // Without a lock the page never asks.
    sendPress($w, ['how' => 'link', 'locks' => null])->assertRedirect();
    $token = basename((string) app(PageLinks::class)->address(sendLink($w)));
    $this->travel(3)->days();
    pageGet($token)->assertOk()->assertDontSee('name="digits"', false)->assertSee('name="fingerprint"', false);

    // Turned on later, with new digits: it asks, and these open it.
    sendPress($w, ['how' => 'link', 'last4' => ['james' => '0042']])->assertRedirect();
    $this->travel(25)->hours();
    expect(basename((string) app(PageLinks::class)->address(sendLink($w))))->toBe($token);
    pageGet($token)->assertSee('name="digits"', false);
    pagePost($token, ['answer' => 'digits', 'digits' => '4711'])->assertDontSee('name="fingerprint"', false);
    pagePost($token, ['answer' => 'digits', 'digits' => '0042'])->assertOk()->assertSee('name="fingerprint"', false);
});

it('makes a new link when the old one is over', function () {
    $w = sendWorld();
    sendPress($w)->assertStatus(303);
    $old = sendLink($w);
    $old->update(['withdrawn_at' => now()]);
    sendPress($w)->assertStatus(303);
    expect(sendLink($w)->id)->not->toBe($old->id)->and(sendEvents($w))->toBe(['sent']);
});

it('offers the number and the address of the one person of the project with this name', function () {
    $w = sendWorld();
    ClientContact::query()->create(['client_id' => $w['client']->id, 'name' => 'James Carter', 'phone' => '+44 7700 900111', 'email' => 'jm@example.test']);
    ClientContact::query()->create(['client_id' => sendWorld()['client']->id, 'name' => 'James', 'phone' => '+44 7700 900999', 'email' => 'wrong@example.test']);
    sendGet($w)->assertSee('+44 7700 900111')->assertSee('jm@example.test')->assertDontSee('900999')->assertDontSee('wrong@');
    // Another James is another person.
    ClientContact::query()->create(['client_id' => $w['client']->id, 'name' => 'James Smith', 'phone' => '+44 7700 900222']);
    sendGet($w)->assertSee('900111')->assertDontSee('900222');
    // Two who can be it: nobody is guessed.
    ClientContact::query()->create(['client_id' => $w['client']->id, 'name' => 'james', 'phone' => '+44 7700 900333']);
    sendGet($w)->assertDontSee('900111')->assertDontSee('900333');
});

// ---- The card in the chat ----------------------------------------------------------------------------------------------

it('shows a card in the chat with the first name, one line and a picture, and nothing of the page', function (string $language, string $title) {
    $w = sendWorld($language === 'ur' ? 'urdu' : 'website');
    sendPress($w, ['language' => $language])->assertStatus(303);
    $token = basename((string) app(PageLinks::class)->address(sendLink($w)));
    foreach ([0, 30] as $hours) { // open, and behind its lock
        $this->travel($hours)->hours();
        $html = (string) pageGet($token)->assertOk()->getContent();
        // A chat app reads only the first part.
        $head = str_replace('<meta property="og:type" content="website">', '', substr($html, 0, (int) strpos($html, '<style')));
        preg_match_all('~<meta (?:property|name)="((?:og|twitter):[^"]+)" content="([^"]*)"~', $head, $tags);
        $tags = array_combine($tags[1], array_map(fn (string $text): string => html_entity_decode($text, ENT_QUOTES), $tags[2]));
        expect($tags['og:title'])->toBe($title)->and($tags['og:description'])->toBe(SendWords::say($language, 'preview_text'))->and(mb_strlen($tags['og:description']))->toBeLessThanOrEqual(80)
            ->and($tags['og:image'])->toBe(url("/images/page-preview-{$language}.png"))->and($tags['og:image:width'].'x'.$tags['og:image:height'])->toBe('1200x630')
            ->and($tags)->not->toHaveKey('og:url')->and($head)->not->toContain($token)->not->toContain('<script');
        foreach (SEND_PRIVATE as $private) {
            expect($head)->not->toContain($private);
        }
    }
})->with([['en', 'Khalid sent you a call summary'], ['ar', 'ملخص مكالمة من خالد'], ['ur', 'خالد کی طرف سے کال کا خلاصہ']]);

it('has one picture for each language, 1200 by 630 and light enough for WhatsApp', function (string $language) {
    $file = public_path("images/page-preview-{$language}.png");
    expect(getimagesize($file))->toMatchArray([0 => Preview::WIDTH, 1 => Preview::HEIGHT, 'mime' => 'image/png'])->and(filesize($file))->toBeLessThan(300_000);
})->with(['en', 'ar', 'ur']);

it('finds a first name, and none in the name of a company', function (string $name, ?string $first) {
    expect(FirstName::of($name))->toBe($first);
})->with([
    ['Khalid Al Amri', 'Khalid'], ['Dr. Khalid Al Amri', 'Khalid'], ['Mr James', 'James'], ['Abdul Rahman Khan', 'Abdul Rahman'], ['عبد الله العمري', 'عبد الله'], ['د. خالد العمري', 'خالد'], ['أبو فهد', 'أبو فهد'], ['M. Ali Raza', 'Ali'],
    ['Harbor Foods', null], ['Harbor Foods LLC', null], ['شركة النور', null], ['Smith & Sons', null], ['khalid@example.test', null], ['Al Amri', null], ['', null], ['Abdul', null], ['+966 50 123', null], ["Kha\u{202E}lid\nBcc", 'Kha'],
]);

// ---- After it went out ---------------------------------------------------------------------------------------------------

it('asks after a day without opened whether Send was pressed in WhatsApp, once', function () {
    $w = sendWorld();
    sendPress($w)->assertStatus(303);
    $this->travel(23)->hours();
    expect(app(WaitingPages::class)->ask())->toBe(0);
    sendGet($w)->assertDontSee('Did you press Send in WhatsApp?');
    $this->travel(1)->hours();
    expect(app(WaitingPages::class)->ask())->toBe(1)->and(app(WaitingPages::class)->ask())->toBe(0);
    $bell = sendBells($w);
    expect($bell)->toHaveCount(1)->and($bell[0]->data['title'])->toContain('Did you press Send in WhatsApp?')
        ->and(json_encode($bell[0]->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->toContain('/madad/pages/'.$w['page'].'/send')->not->toContain('James')->not->toContain('Khalid')->not->toContain('5,000');

    // "No": WhatsApp opens again, and a new day begins.
    sendGet($w)->assertSee('Did you press Send in WhatsApp?')->assertSee('No, open WhatsApp');
    sendPress($w)->assertStatus(303);
    sendGet($w)->assertDontSee('Did you press Send in WhatsApp?');
    $this->travel(24)->hours();
    expect(app(WaitingPages::class)->ask())->toBe(1);
    // "Yes": it is not asked again.
    $this->actingAs($w['user'], 'web')->post('/madad/pages/'.$w['page'].'/pressed', ['to' => 'james'])->assertRedirect();
    sendGet($w)->assertDontSee('Did you press Send in WhatsApp?');
    expect(sendBells($w))->toHaveCount(2);
});

it('does not ask when the page was opened, answered, or sent another way', function (string $how, ?string $does) {
    $w = sendWorld();
    sendPress($w, ['how' => $how, 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711']])->assertRedirect();
    if ($does !== null) {
        $w['door']->press($w['page'], fn (Page $page, int $at) => $does === 'opened' ? $page->opened('james', $at) : $page->no('james', $page->fingerprint(), Page::REASONS[0], bin2hex(random_bytes(16)), $at));
    }
    $this->travel(25)->hours();
    expect(app(WaitingPages::class)->ask())->toBe(0);
    sendGet($w)->assertDontSee('Did you press Send in WhatsApp?');
})->with([['whatsapp', 'opened'], ['email', null], ['link', null]]);

it('offers a friendly reminder after two days without an answer, at most two for a page, and the owner sends it', function () {
    $w = sendWorld();
    $email = ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711']];
    sendPress($w, $email)->assertRedirect();
    $this->travel(47)->hours();
    sendPress($w, [...$email, 'reminder' => '1'])->assertStatus(422);
    $this->travel(1)->hours(); // Thursday, 9:00 in London
    Mail::assertQueuedCount(1);
    expect(app(WaitingPages::class)->ask())->toBe(1)->and(sendBells($w)[0]->data['title'])->toContain('Send a friendly reminder?');
    Mail::assertQueuedCount(1); // the bell sends nothing
    sendGet($w)->assertSee('Send a friendly reminder?')->assertSee('Could you look at the summary of our call');

    sendPress($w, [...$email, 'reminder' => '1', 'press' => 'first'])->assertRedirect();
    sendPress($w, [...$email, 'reminder' => '1', 'press' => 'first'])->assertRedirect();
    expect(sendLink($w)->reminders)->toBe(1);
    Mail::assertQueuedCount(2);
    Mail::assertQueued(PageAfterCallMail::class, fn (PageAfterCallMail $mail): bool => str_starts_with($mail->words, 'Hello, this is Khalid. Could you look'));

    $this->travel(4)->days(); // Monday
    sendPress($w, [...$email, 'reminder' => '1', 'press' => 'second'])->assertRedirect();
    $this->travel(2)->days();
    sendGet($w)->assertSee('That is enough')->assertDontSee('Send a friendly reminder?');
    sendPress($w, [...$email, 'reminder' => '1', 'press' => 'third'])->assertStatus(422);
    // Also not through a new link.
    sendLink($w)->update(['withdrawn_at' => now()]);
    sendPress($w, [...$email, 'press' => 'new-link'])->assertRedirect();
    $this->travel(5)->days();
    sendPress($w, [...$email, 'reminder' => '1', 'press' => 'fourth'])->assertStatus(422);
    Mail::assertQueuedCount(4);
    expect(app(WaitingPages::class)->ask())->toBe(0);
});

it('sends no reminder at night or on the day off where the other person is', function (string $now, string $zone, ?string $why, string $from) {
    $next = GoodTime::next(new DateTimeImmutable($now.' UTC'), new DateTimeZone($zone));
    expect($next['why'])->toBe($why)->and($next['at']->format('D H:i'))->toBe($from);
})->with([
    'Riyadh, day' => ['2027-01-05 07:00', 'Asia/Riyadh', null, 'Tue 10:00'],
    'Riyadh, night' => ['2027-01-05 18:30', 'Asia/Riyadh', 'night', 'Wed 08:00'],
    'Riyadh, before the morning' => ['2027-01-05 02:00', 'Asia/Riyadh', 'night', 'Tue 08:00'],
    'Riyadh, Thursday night' => ['2027-01-07 19:00', 'Asia/Riyadh', 'night', 'Sun 08:00'],
    'Riyadh, Friday' => ['2027-01-08 09:00', 'Asia/Riyadh', 'day_off', 'Sun 08:00'],
    'Riyadh, Sunday' => ['2027-01-10 09:00', 'Asia/Riyadh', null, 'Sun 12:00'],
    'London, Friday' => ['2027-01-08 09:00', 'Europe/London', null, 'Fri 09:00'],
    'London, Saturday' => ['2027-01-09 09:00', 'Europe/London', 'day_off', 'Mon 08:00'],
    'Dubai, Sunday' => ['2027-01-10 09:00', 'Asia/Dubai', 'day_off', 'Mon 08:00'],
    'Karachi, Saturday' => ['2027-01-09 09:00', 'Asia/Karachi', null, 'Sat 14:00'],
    'New York, its night' => ['2027-01-05 07:00', 'America/New_York', 'night', 'Tue 08:00'],
]);

it('refuses a reminder at a bad time, says from when it can go, and lets the bell wait', function () {
    $w = sendWorld('website', ['james'], ['call' => ['other_zone' => 'America/New_York']]);
    $email = ['how' => 'email', 'email' => ['james' => 'james@example.test'], 'last4' => ['james' => '4711']];
    sendPress($w, $email)->assertRedirect();
    $this->travel(48)->hours(); // 04:00 in New York
    expect(app(WaitingPages::class)->ask())->toBe(0);
    sendGet($w)->assertSee('It is night there now')->assertDontSee('Send a friendly reminder?');
    sendPress($w, [...$email, 'reminder' => '1'])->assertStatus(422);
    Mail::assertQueuedCount(1);
    $this->travel(8)->hours();
    expect(app(WaitingPages::class)->ask())->toBe(1);
    sendPress($w, [...$email, 'reminder' => '1'])->assertRedirect();
    Mail::assertQueuedCount(2);
});

it('is silent when the person answered, the page was taken back, the owner left or the switch is off', function (Closure $what) {
    $w = sendWorld();
    sendPress($w)->assertStatus(303);
    $what($w);
    $this->travel(50)->hours();
    expect(app(WaitingPages::class)->ask())->toBe(0)->and(sendBells($w))->toBe([]);
})->with([
    'answered' => [fn (array $w) => sendYes($w)],
    'taken back' => [fn (array $w) => $w['door']->press($w['page'], fn (Page $page, int $at) => $page->takeBack($at))],
    'owner left' => [fn (array $w) => $w['user']->forceFill(['deletes_at' => now()->addDays(7)])->save()],
    'switch off' => [fn (array $w) => pageSwitch(false)],
]);

it('looks once an hour', function () {
    // Made anew: the doors were opened after the application started.
    app()->forgetInstance(Schedule::class);
    expect(collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'madad-pages-that-wait')->expression)->toBe('20 * * * *');
});

// ---- The words -------------------------------------------------------------------------------------------------------

it('has every sentence in three languages with the same values in it, and never says delivered or binding', function () {
    $words = require resource_path('views/madad/send/words.php');
    $names = fn (string $text): array => collect(Str::matchAll('/:[a-z]+/', $text))->sort()->values()->all();
    foreach (['ar', 'ur'] as $language) {
        expect(array_keys($words[$language]))->toBe(array_keys($words['en']));
        foreach ($words[$language] as $key => $text) {
            expect($names($text))->toBe($names($words['en'][$key]), "{$language} {$key}");
        }
    }
    $all = json_encode($words, JSON_UNESCAPED_UNICODE);
    foreach (['delivered', 'binding', 'legal', 'contract', 'ملزم', 'قانوني', 'عقد', 'معاہدہ', 'قانونی', 'پابند'] as $never) {
        expect($all)->not->toContain($never);
    }
});
