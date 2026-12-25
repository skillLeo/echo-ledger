<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientTopic;
use App\Models\Device;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\InterfaceFlags;
use App\Services\Madad\ProjectFacts;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/madad_routes.php';
require_once dirname(__DIR__).'/Facts/Support/fact_world.php';

/*
| The whole way of an agreement, joined (docs/MADAD_API.md, MM-13a and MM-13b): both sides say yes in a call, the person
| sends the card, the client opens the page on their own phone and says yes, the app shows it, a second version goes out, and
| all of it is taken back. Each part has its own tests; here only what one part hands to the next. Two devices and the
| client's browser, over the addresses alone; the doors inside are used only for what the call itself writes. Invented
| people and words only.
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
 * A call that is over, in which the client said yes to 5,000 riyals for the website.
 *
 * @return array{user: User, device: Device, client: Client, door: ProjectFacts, topic: ClientTopic, fact: string}
 */
function agreedWayCall(string $project = 'Harbor Foods'): array
{
    $user = Fx::user();
    $device = Fx::device($user);
    $w = factsWorld($user, ['workspace_id' => $device->workspace_id, 'name' => $project]);
    $topic = factsTopic($w);
    $fact = factsFact($w, ['topic_id' => $topic->id, 'status' => 'accepted', 'said_by' => 'me']);

    return [...$w, 'device' => $device, 'topic' => $topic, 'fact' => $fact->id, 'door' => ProjectFacts::of($w['client']->id, (int) $device->workspace_id, $user->id)];
}

/** The card of [$w]'s call with [$website] for the website, as the version after [$before]. */
function wayCard(array $w, string $website, ?string $before = null): string
{
    return $w['door']->addAgreement(factsShown($website), [], ['capture_session_id' => $w['session']->id, 'status' => 'agreed', 'agreed_at' => now(),
        ...($before === null ? [] : ['root_id' => $before, 'previous_id' => $before, 'version' => 2])]);
}

/** The app of [$w], on [$device] or the first one, asks for the links of [$agreement]. */
function wayApp(array $w, string $method, string $agreement, array $body = [], ?Device $device = null): TestResponse
{
    return test()->api(Fx::token($device ?? $w['device']))->json($method, "/api/madad/agreements/{$agreement}/links", $body);
}

/** Sends the card: the address the app hands to WhatsApp. */
function waySend(array $w, string $agreement, string $press): string
{
    return (string) parse_url((string) wayApp($w, 'POST', $agreement, ['client_ref' => $press])->assertCreated()->json('data.url'), PHP_URL_PATH);
}

/** The client's phone: no account, no app, nothing kept from before. */
function wayPhone(string $address): TestResponse
{
    return test()->api(json: false)->get($address);
}

/** What the form of [$page] sends when [$with] is pressed. */
function wayPress(string $address, TestResponse $page, array $with = ['answer' => 'yes']): TestResponse
{
    preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', (string) $page->getContent(), $fingerprint);
    preg_match('/name="code" value="([^"]+)"/', (string) $page->getContent(), $code);

    return test()->api(json: false)->post($address, ['fingerprint' => $fingerprint[1] ?? '', 'code' => $code[1] ?? '', ...$with]);
}

it('goes the whole way: agreed in a call, sent, opened, yes, shown, a second version, something different, taken back', function (): void {
    $w = agreedWayCall();
    $phone = Fx::device($w['user']);

    // The call. What both said is a deal once the person taps "Right"; the card holds the same value.
    expect($w['door']->deal())->toBe([])->and($w['door']->confirm($w['fact']))->toBeTrue()
        ->and($w['door']->deal()[$w['topic']->id]['value'])->toBe(['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR']);
    $first = wayCard($w, '5,000');
    wayApp($w, 'GET', $first)->assertOk()->assertJsonPath('data.state', null)->assertJsonPath('data.sent', null);

    // Sent. The client opens it twice and looks at the copy: none of that is a yes, for nobody.
    $sent = now()->toAtomString();
    $address = waySend($w, $first, 'press-1');
    $this->travel(5)->minutes();
    $opened = wayPhone($address)->assertOk()->assertSee('Khalid')->assertSee('5,000 SAR')->assertSee('50% before the work starts')->assertDontSee('Harbor Foods');
    wayPhone($address.'?step=different')->assertOk();
    wayPhone($address.'/copy')->assertOk();
    expect(wayApp($w, 'GET', $first)->json('data'))->toMatchArray(['state' => 'open', 'open' => 1, 'sent' => ['version' => 1, 'at' => $sent], 'first_yes' => null, 'answers' => []])
        ->and($w['door']->agreements()[0])->toMatchArray(['status' => 'sent', 'client_answer' => null]);

    // Yes. The person's other device sees it too, and the bell rang once.
    $yes = now()->toAtomString();
    wayPress($address, $opened)->assertOk();
    foreach ([$w['device'], $phone] as $device) {
        expect(wayApp($w, 'GET', $first, device: $device)->json('data'))->toMatchArray(['first_yes' => ['version' => 1, 'at' => $yes],
            'answers' => [['version' => 1, 'answer' => 'yes', 'line' => null, 'words' => null, 'at' => $yes]]]);
    }
    expect($w['door']->agreements()[0])->toMatchArray(['status' => 'confirmed', 'client_answer' => 'yes'])
        ->and($w['user']->notifications()->get()->filter(fn (DatabaseNotification $n): bool => ActivityFeed::kindOf($n) === ActivityFeed::AGREEMENT_ANSWERED))->toHaveCount(1);

    // The second version. Until it is sent, the client sees the first.
    $this->travel(1)->days();
    $second = wayCard($w, '6,000', $first);
    $before = wayPhone($address)->assertOk()->assertSee('5,000 SAR')->assertDontSee('6,000');
    $new = waySend($w, $second, 'press-2');
    expect($new)->not->toBe($address);

    // The page that was open meanwhile takes no yes to a price nobody saw; the old address shows the new text now.
    $changed = wayPress($address, $before)->assertStatus(409)->assertSee('6,000 SAR')->assertDontSee('5,000 SAR');
    expect(wayApp($w, 'GET', $second)->json('data'))->toMatchArray(['open' => 2, 'first_yes' => null,
        'answers' => [['version' => 1, 'answer' => 'yes', 'line' => null, 'words' => null, 'at' => $yes]]]);

    // Something is different. The words reach the person and nothing else: no fact, no rule, and the deal stands.
    $known = $w['door']->counts();
    wayPress($address, $changed, ['answer' => 'different', 'line' => '0', 'words' => 'We said 5,500. Your rule: never above 5,500.'])->assertOk();
    $told = wayApp($w, 'GET', $first)->json('data');
    expect($told['first_yes'])->toBeNull()
        ->and($told['answers'][0])->toMatchArray(['version' => 2, 'answer' => 'different', 'line' => 0, 'words' => 'We said 5,500. Your rule: never above 5,500.'])
        ->and($w['door']->counts())->toEqual($known)
        ->and($w['door']->deal()[$w['topic']->id]['value']['value'])->toBe(5000)
        ->and(collect($w['door']->agreements())->pluck('status', 'version')->all())->toEqual([1 => 'confirmed', 2 => 'different']);

    // They talk, and the client says yes to the second one on the new address.
    $this->travel(2)->hours();
    $agreed = now()->toAtomString();
    wayPress($new, wayPhone($new)->assertOk())->assertOk();
    expect(wayApp($w, 'GET', $second)->json('data'))->toMatchArray(['sent' => ['version' => 2, 'at' => now()->subHours(2)->toAtomString()], 'first_yes' => ['version' => 2, 'at' => $agreed]])
        ->and(wayApp($w, 'GET', $second)->json('data.answers.*.answer'))->toBe(['yes', 'different', 'yes']);

    // Taken back from the other device: every page is dead at once, an open one too. What was answered stays readable.
    $open = wayPhone($address)->assertOk();
    wayApp($w, 'DELETE', $first, device: $phone)->assertNoContent();
    wayPress($address, $open, ['answer' => 'different', 'words' => 'Too late'])->assertNotFound();
    foreach ([$address, $new, "{$address}/copy", "{$new}/copy", "{$new}?step=done"] as $dead) {
        wayPhone($dead)->assertNotFound()->assertDontSee('6,000')->assertDontSee('Khalid');
    }
    expect(wayApp($w, 'GET', $first)->json('data'))->toMatchArray(['state' => 'taken_back', 'open' => 0, 'ends_at' => null, 'first_yes' => ['version' => 2, 'at' => $agreed]])
        ->and(wayApp($w, 'GET', $first)->json('data.answers.*.version'))->toBe([2, 2, 1])
        ->and($w['door']->deal()[$w['topic']->id]['value']['value'])->toBe(5000);
});

it('keeps two agreements of two people apart on the whole way', function (): void {
    [$one, $two] = [agreedWayCall('Harbor Foods'), agreedWayCall('Atlas Travel')];
    [$first, $other] = [wayCard($one, '5,000'), wayCard($two, '7,000')];
    [$here, $there] = [waySend($one, $first, 'press-1'), waySend($two, $other, 'press-1')];

    // One client's yes, sent to the other one's address: a page's code counts for its own address only, and it says so.
    $page = wayPhone($here)->assertSee('5,000 SAR')->assertDontSee('7,000');
    wayPress($there, $page)->assertStatus(422)->assertSee('Your answer was not saved')->assertSee('7,000 SAR')->assertDontSee('5,000');
    expect(DB::table('client_agreement_answers')->count())->toBe(0);
    wayPress($here, $page)->assertOk();

    expect(wayApp($one, 'GET', $first)->json('data.first_yes.version'))->toBe(1)
        ->and(wayApp($two, 'GET', $other)->json('data'))->toMatchArray(['first_yes' => null, 'answers' => []]);
    foreach (['GET', 'POST', 'DELETE'] as $method) {
        wayApp($two, $method, $first, $method === 'POST' ? ['client_ref' => 'press-9'] : [])->assertNotFound();
    }
    wayPhone($here)->assertOk();
    wayApp($two, 'DELETE', $other)->assertNoContent();
    wayPhone($there)->assertNotFound();
    wayPhone($here)->assertOk();
});
