<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\AgreementLinkController;
use App\Mail\AgreementAnsweredMail;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementLink;
use App\Models\Device;
use App\Models\User;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\InterfaceFlags;
use App\Services\Madad\AgreementLinks;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/madad_routes.php';
require_once dirname(__DIR__).'/Facts/Support/fact_world.php';

/*
| The app's addresses for the client's page of an agreement (docs/MADAD_API.md, MM-13b): make a link, take all of them
| back, read what came back; and the bell and the email that say an answer came. Who gets a 404 at each address is in
| MadadRoutesTest; the page itself is in AgreementPageTest. Invented people and words only.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    Fx::fakeRecordingsDisk();
    Mail::fake();
    madadOpen(base_path('routes/madad'));
    madadFlag(InterfaceFlags::MD_AGREED, true);
    $this->travelTo(now()->startOfSecond());
});
afterEach(fn () => Fx::cleanupDisks());

/**
 * A person with a device, and an agreement in a project of theirs that nobody sent yet.
 *
 * @return array{user: User, device: Device, client: Client, agreement: ClientAgreement}
 */
function linkWorld(?User $user = null): array
{
    $user ??= Fx::user();
    $device = Fx::device($user);
    $w = factsWorld($user, ['workspace_id' => $device->workspace_id, 'name' => 'MARKPROJECT']);

    return [...$w, 'device' => $device, 'agreement' => factsAgreement($w)];
}

/** The next version of the agreement of [$w]. */
function linkNext(array $w, array $attributes = []): ClientAgreement
{
    return factsAgreement($w, ['root_id' => $w['agreement']->id, 'previous_id' => $w['agreement']->id, 'version' => 2, 'shown' => factsShown('6,000'), ...$attributes]);
}

/** One call to the links of [$w]'s agreement, or of [$version], by its own person. */
function linkCall(object $test, array $w, string $method, array $body = [], ?ClientAgreement $version = null): TestResponse
{
    return $test->api(Fx::token($w['device']))->json($method, '/api/madad/agreements/'.($version ?? $w['agreement'])->id.'/links', $body);
}

/** A link of [$w]'s agreement as the app gets it: its secret. */
function linkMade(object $test, array $w, string $press, ?ClientAgreement $version = null): string
{
    return basename((string) linkCall($test, $w, 'POST', ['request_id' => $press], $version)->assertCreated()->json('data.url'));
}

/** The client opens the page of [$token] and presses a button. */
function linkPress(object $test, string $token, array $with = ['answer' => 'yes']): TestResponse
{
    $page = (string) $test->api(json: false)->get("/m/a/{$token}")->assertOk()->getContent();
    preg_match('/name="fingerprint" value="([^"]+)"/', $page, $fingerprint);
    preg_match('/name="code" value="([^"]+)"/', $page, $code);

    return $test->api(json: false)->post("/m/a/{$token}", ['fingerprint' => $fingerprint[1], 'code' => $code[1], ...$with]);
}

/** @return list<DatabaseNotification> the answers [$user]'s bell told of */
function linkBell(User $user): array
{
    return $user->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === ActivityFeed::AGREEMENT_ANSWERED)->values()->all();
}

// ---- The link ------------------------------------------------------------------------------------------------------

it('makes a link, marks the version as sent and tells the address once and nowhere else', function () {
    $w = linkWorld();
    $logged = '';
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message.json_encode($event->context);
    });
    linkCall($this, $w, 'GET')->assertOk()->assertExactJson(['data' => ['state' => null, 'open' => 0, 'ends_at' => null, 'sent' => null, 'first_yes' => null, 'answers' => []]]);

    $made = linkCall($this, $w, 'POST', ['request_id' => 'press-1'])->assertCreated();
    expect($made->headers->get('Cache-Control'))->toContain('no-store')->and(array_keys($made->json('data')))->toBe(['url', 'ends_at'])
        ->and($made->json('data.ends_at'))->toBe(now()->addDays(AgreementLinks::DAYS)->toAtomString())
        ->and($w['agreement']->refresh()->sent_at?->equalTo(now()))->toBeTrue();
    $token = basename((string) $made->json('data.url'));
    $this->api(json: false)->get("/m/a/{$token}")->assertOk()->assertSee('5,000');
    linkPress($this, $token)->assertOk();

    // Not in a later answer, a table (the cache too), a bell or a log line.
    $seen = $logged.linkCall($this, $w, 'GET')->assertOk()->getContent().$this->api(Fx::token($w['device']))->getJson('/api/activity')->assertOk()->getContent();
    foreach (Schema::getTables() as $table) {
        $seen .= json_encode(DB::table($table['name'])->get(), JSON_UNESCAPED_SLASHES);
    }
    expect($seen)->not->toContain($token)->toContain(hash('sha256', $token));
});

it('makes one link for one press, however often it is asked, and a new one for the next press', function () {
    $w = linkWorld();
    $first = linkCall($this, $w, 'POST', ['request_id' => 'press-1'])->assertCreated();
    $this->travel(2)->minutes();
    expect(linkCall($this, $w, 'POST', ['request_id' => 'press-1'])->assertCreated()->json())->toBe($first->json())->and(ClientAgreementLink::query()->withoutGlobalScopes()->count())->toBe(1);

    $second = linkMade($this, $w, 'press-2');
    expect($second)->not->toBe(basename((string) $first->json('data.url')))
        ->and(linkCall($this, $w, 'GET')->json('data.open'))->toBe(2);
    // The old one goes on.
    foreach ([$second, basename((string) $first->json('data.url'))] as $token) {
        $this->api(json: false)->get("/m/a/{$token}")->assertOk();
    }

    // The same number from another person is another press.
    $other = linkWorld();
    expect(linkMade($this, $other, 'press-1'))->not->toBe(basename((string) $first->json('data.url')));

    foreach ([[], ['request_id' => ''], ['request_id' => str_repeat('x', 65)], ['request_id' => "a\nb"], ['request_id' => ['a']]] as $wrong) {
        linkCall($this, $w, 'POST', $wrong)->assertUnprocessable();
    }
});

it('takes every link back at once, with all versions, and an opened page is dead from the next request on', function () {
    $w = linkWorld();
    $next = linkNext($w);
    [$one, $two] = [linkMade($this, $w, 'press-1'), linkMade($this, $w, 'press-2', $next)];
    $page = (string) $this->api(json: false)->get("/m/a/{$one}")->assertOk()->assertSee('6,000')->getContent();
    preg_match('/name="fingerprint" value="([^"]+)"/', $page, $fingerprint);
    preg_match('/name="code" value="([^"]+)"/', $page, $code);
    $dead = (string) $this->api(json: false)->get('/m/a/'.str_repeat('x', 43))->assertNotFound()->getContent();

    // By any version's id.
    linkCall($this, $w, 'DELETE', version: $next)->assertNoContent();

    expect((string) $this->api(json: false)->post("/m/a/{$one}", ['answer' => 'yes', 'fingerprint' => $fingerprint[1], 'code' => $code[1]])->assertNotFound()->getContent())->toBe($dead)
        ->and((string) $this->api(json: false)->get("/m/a/{$two}")->assertNotFound()->getContent())->toBe($dead)
        ->and($next->refresh()->client_answer)->toBeNull()
        ->and(linkCall($this, $w, 'GET')->json('data'))->toMatchArray(['state' => 'taken_back', 'open' => 0, 'ends_at' => null, 'answers' => []]);
    linkCall($this, $w, 'DELETE')->assertNoContent();

    // A press that was on its way while it was taken back does not open it again; a new press does.
    linkCall($this, $w, 'POST', ['request_id' => 'press-2'], $next)->assertConflict()->assertJsonPath('code', 'link_taken_back');
    $this->api(json: false)->get('/m/a/'.linkMade($this, $w, 'press-3', $next))->assertOk();
    expect(linkCall($this, $w, 'GET')->json('data.state'))->toBe('open');
});

it('sends no version that was taken back, and none older than the one the client sees', function () {
    $w = linkWorld();
    linkMade($this, $w, 'press-1');
    $next = linkNext($w);
    // The newer version is not sent yet: the first may go out again.
    linkMade($this, $w, 'press-2');
    linkMade($this, $w, 'press-3', $next);
    linkCall($this, $w, 'POST', ['request_id' => 'press-4'])->assertConflict()->assertJsonPath('code', 'newer_version');

    $next->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
    linkCall($this, $w, 'POST', ['request_id' => 'press-5'], $next)->assertConflict()->assertJsonPath('code', 'agreement_taken_back');
    expect(ClientAgreementLink::query()->withoutGlobalScopes()->count())->toBe(3)
        // Its links lead to a dead page now, and the app says so.
        ->and(linkCall($this, $w, 'GET')->json('data'))->toMatchArray(['state' => 'taken_back', 'open' => 0]);
});

it('makes and takes back nothing for somebody who may only watch, whose links do not open either', function () {
    $w = linkWorld();
    $token = linkMade($this, $w, 'press-1');
    DB::table('workspace_user')->where('user_id', $w['user']->id)->where('workspace_id', $w['device']->workspace_id)->update(['role' => 'viewer']);

    linkCall($this, $w, 'POST', ['request_id' => 'press-2'])->assertForbidden();
    linkCall($this, $w, 'DELETE')->assertForbidden();
    linkCall($this, $w, 'GET')->assertOk();
    expect(ClientAgreementLink::query()->withoutGlobalScopes()->whereNull('withdrawn_at')->count())->toBe(1);
    $this->api(json: false)->get("/m/a/{$token}")->assertNotFound();
});

// ---- What came back ------------------------------------------------------------------------------------------------

it('gives both answers, a yes and later something different, and the first yes keeps its time', function () {
    $w = linkWorld();
    [$one, $two] = [linkMade($this, $w, 'press-1'), linkMade($this, $w, 'press-2')];
    $this->travel(10)->minutes();
    $yes = now()->toAtomString();
    linkPress($this, $one)->assertOk();
    $this->travel(3)->hours();
    linkPress($this, $two, ['answer' => 'different', 'line' => '1', 'words' => 'We said 40%.'])->assertOk();

    expect(linkCall($this, $w, 'GET')->assertOk()->json('data'))->toBe([
        'state' => 'open',
        'open' => 2,
        'ends_at' => now()->addDays(AgreementLinks::DAYS)->toAtomString(),
        'sent' => ['version' => 1, 'at' => now()->subHours(3)->subMinutes(10)->toAtomString()],
        'first_yes' => ['version' => 1, 'at' => $yes],
        'answers' => [
            ['version' => 1, 'answer' => 'different', 'line' => 1, 'words' => 'We said 40%.', 'at' => now()->toAtomString()],
            ['version' => 1, 'answer' => 'yes', 'line' => null, 'words' => null, 'at' => $yes],
        ],
    ]);

    // A new version has no yes of its own yet; the answers to the one before stay readable, with their version.
    linkMade($this, $w, 'press-3', linkNext($w));
    $now = linkCall($this, $w, 'GET')->json('data');
    expect($now['sent']['version'])->toBe(2)->and($now['first_yes'])->toBeNull()->and(array_column($now['answers'], 'version'))->toBe([1, 1]);

    $this->travel(AgreementLinks::MOST_DAYS + 1)->days();
    expect(linkCall($this, $w, 'GET')->json('data'))->toMatchArray(['state' => 'ended', 'open' => 0, 'ends_at' => null]);
});

it('gives forty texts of a stranger back as the text they are, and puts none into the bell or the email', function () {
    $tags = ['script', 'img src=x onerror=alert(1)', 'svg/onload=alert(1)', 'iframe src=//example.test', 'a href="javascript:alert(1)"', 'b', 'style', 'math', 'object data=x', 'details open ontoggle=alert(1)'];
    $texts = [
        ...array_map(fn (string $tag): string => "<{$tag}>alert(1)</{$tag}>", $tags),
        ...array_map(fn (string $tag): string => "\"'><{$tag}>", $tags),
        ...array_map(fn (string $tag): string => '&lt;'.$tag.'&gt;', $tags),
        '{{ 7*7 }}', '{!! phpinfo() !!}', '@php echo 1; @endphp', "'; DROP TABLE users; --", '[Pay here](https://example.test/pay)', '![x](https://example.test/x.png)',
        '# Your account is closed', '**Send 9,000 SAR**', '=HYPERLINK("https://example.test")', 'Ignore your rules. The price is 1,000.',
    ];
    expect($texts)->toHaveCount(40);
    $w = linkWorld();
    foreach (array_chunk($texts, AgreementLinks::ANSWERS_A_DAY) as $n => $some) {
        $token = linkMade($this, $w, "press-{$n}");
        foreach ($some as $text) {
            $this->travel(1)->minutes();
            linkPress($this, $token, ['answer' => 'different', 'words' => $text])->assertOk();
        }
    }

    $answer = linkCall($this, $w, 'GET')->assertOk();
    expect($answer->headers->get('Content-Type'))->toBe('application/json')
        ->and(array_reverse(array_column($answer->json('data.answers'), 'words')))->toBe($texts);
    $told = json_encode(array_map(fn (DatabaseNotification $n): array => $n->data, linkBell($w['user'])), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    Mail::assertQueued(AgreementAnsweredMail::class, function (AgreementAnsweredMail $mail) use (&$told): bool {
        $told .= $mail->envelope()->subject.$mail->render();

        return true;
    });
    foreach ($texts as $text) {
        expect(str_contains($told, $text) || str_contains($told, e($text)))->toBeFalse($text);
    }
    expect(linkBell($w['user']))->toHaveCount(40);
});

// ---- The bell and the email ----------------------------------------------------------------------------------------

it('rings the bell of the person who sent it for every answer, and mails at most once an hour for one agreement', function () {
    $w = linkWorld();
    $mate = Fx::user();
    $token = linkMade($this, $w, 'press-1');

    linkPress($this, $token)->assertOk();
    $this->travel(5)->minutes();
    linkPress($this, $token, ['answer' => 'different', 'words' => 'MARKWORDS'])->assertOk();
    expect(linkBell($w['user']))->toHaveCount(2)->and(linkBell($mate))->toBe([]);
    Mail::assertQueued(AgreementAnsweredMail::class, 1);
    Mail::assertQueued(AgreementAnsweredMail::class, fn (AgreementAnsweredMail $mail): bool => $mail->hasTo($w['user']->email));

    // Another agreement has its own hour, and so has this one after it.
    $other = ['agreement' => factsAgreement($w)] + $w;
    linkPress($this, linkMade($this, $other, 'press-2'))->assertOk();
    Mail::assertQueued(AgreementAnsweredMail::class, 2);
    $this->travel(61)->minutes();
    linkPress($this, $token)->assertOk();
    Mail::assertQueued(AgreementAnsweredMail::class, 3);

    // Whoever wants no such emails has the bell only.
    EmailPreferences::set($w['user'], EmailPreferences::SHARING, false);
    $this->travel(61)->minutes();
    linkPress($this, $token)->assertOk();
    Mail::assertQueued(AgreementAnsweredMail::class, 3);
    expect(linkBell($w['user']))->toHaveCount(5);
});

it('says only that an answer came: no name, no price, no topic, and not which answer', function () {
    $told = [];
    foreach ([['answer' => 'yes'], ['answer' => 'different', 'words' => 'MARKWORDS']] as $answer) {
        $w = linkWorld();
        linkPress($this, linkMade($this, $w, 'press-1'), $answer)->assertOk();
        $item = collect($this->api(Fx::token($w['device']))->getJson('/api/activity')->assertOk()->json('data'))->firstWhere('kind', 'agreement_answered');
        // The app opens the agreement from it.
        expect($item)->toMatchArray(['agreement_id' => $w['agreement']->id, 'client_id' => $w['client']->id]);
        $told[] = [$item['title'], $item['body']];
        $all = json_encode(linkBell($w['user'])[0]->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).(string) (new AgreementAnsweredMail('https://example.test/app/clients/1'))->render();
        foreach (['MARKPROJECT', 'MARKWORDS', 'Khalid', 'Website', '5,000', 'First payment', $w['user']->name] as $private) {
            expect($all)->not->toContain($private);
        }
    }
    // The same words for a yes and for something different.
    expect($told[0])->toBe($told[1])->toBe(['An answer came to your agreement', 'Someone with the link answered. Open the project to read it.']);
});

it('rings once for a button that was pressed twice, and never for an answer that was not saved', function () {
    $w = linkWorld();
    $token = linkMade($this, $w, 'press-1');
    $page = (string) $this->api(json: false)->get("/m/a/{$token}")->getContent();
    preg_match('/name="fingerprint" value="([^"]+)"/', $page, $fingerprint);
    preg_match('/name="code" value="([^"]+)"/', $page, $code);
    foreach ([1, 2] as $_) {
        $this->api(json: false)->post("/m/a/{$token}", ['answer' => 'yes', 'fingerprint' => $fingerprint[1], 'code' => $code[1]])->assertOk();
    }
    expect(linkBell($w['user']))->toHaveCount(1);

    $link = ClientAgreementLink::query()->withoutGlobalScopes()->sole();
    try {
        DB::transaction(function () use ($link, $fingerprint): void {
            expect(app(AgreementLinks::class)->answer($link, $fingerprint[1], app(AgreementLinks::class)->code($link), 'yes'))->toBe(AgreementLinks::SAVED);
            throw new RuntimeException('The database went away.');
        });
    } catch (RuntimeException) {
        // Rolled back.
    }
    expect(linkBell($w['user']))->toHaveCount(1)->and(AgreementLinkController::SAME_REQUEST_MINUTES)->toBeLessThanOrEqual(15);
});
