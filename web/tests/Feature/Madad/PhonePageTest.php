<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\ClientAgreementLink;
use App\Models\ClientFact;
use App\Models\ClientPageDraft;
use App\Models\Device;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\FactModel;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support/check_world.php';
require_once __DIR__.'/Support/answer_world.php';
require_once __DIR__.'/Support/other_words.php';

/*
| "What now?", "Check", "Send" and the answer on the phone (docs/MADAD_API.md, AG-13): the same page and the same rules as in the
| browser, with every sentence and every button ready to show. Invented people, prices and days only. Nothing is sent to anybody.
*/

beforeEach(function (): void {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    app()->instance(OtherWords::class, new PretendOtherWords);
    Queue::fake();
    Mail::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** One request of the phone of the owner of [$w]. */
function phoneAsks(array $w, string $method, string $rest, array $body = [], string $lang = 'en', array $abilities = Device::ABILITIES): TestResponse
{
    $device = Device::query()->withoutGlobalScopes()->where('user_id', $w['user']->id)->where('workspace_id', $w['client']->workspace_id)->first()
        ?? Device::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id]);
    app('auth')->forgetGuards();

    return test()->withToken($device->createToken('app', $abilities, now()->addDay())->plainTextToken)->json($method, "/api/madad/{$rest}".(str_contains($rest, '?') ? '&' : '?').'lang='.$lang, $body);
}

function phoneNow(array $w, string $lang = 'en'): TestResponse
{
    return phoneAsks($w, 'GET', "calls/{$w['session']->id}/page", lang: $lang);
}

/** James Miller among the contacts of the project. */
function phoneContact(array $w, array $with): void
{
    $w['client']->contacts()->create(['name' => 'James Miller', ...$with]);
}

/** Presses the button [$text] of the one question that is open. */
function phoneTap(array $w, string $text): TestResponse
{
    $question = phoneNow($w)->json('check.question');
    $press = array_find($question['presses'], static fn (array $one): bool => $one['text'] === $text);
    expect($press)->not->toBeNull('There is no button '.$text.' but '.implode(' | ', array_column($question['presses'], 'text')));

    return phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/change", ['do' => $press['do'], 'id' => $press['id'], ...$press['with']]);
}

function phoneGoesOn(array $w): string
{
    return (string) phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/next", ['seen' => phoneNow($w)->json('check.seen')])->assertOk()->json('page');
}

/** The words of the call of [$w] as they are now, one side after the other. */
function phoneSaid(array $w, string $lang, string ...$said): void
{
    $w['session']->finalTranscript()->first()->update(['segments' => array_map(static fn (int $n, string $text): array => ['channel' => 1 + $n % 2, 'speaker' => $n % 2 === 0 ? 'Me' : 'Client', 'start_ms' => $n * 2000, 'end_ms' => $n * 2000 + 1500, 'text' => $text, 'language' => $lang], array_keys($said), $said)]);
}

/** A price in each language, as an ordinary call has one. */
const PHONE_PRICE = ['en' => 'The price of the website is 5000 riyals.', 'ar' => 'سعر الموقع 5000 ريال.', 'ur' => 'ویب سائٹ کی قیمت 5000 ریال ہے۔'];

/** What makes a call private, said by the other side. Invented, as everything here. */
const PHONE_PRIVATE = [
    'health, en' => ['en', 'My mother is in the hospital.'], 'health, ar' => ['ar', 'أمي في المستشفى من أمس.'], 'health, ur' => ['ur', 'امی ہسپتال میں ہیں۔'],
    'court, en' => ['en', 'My lawyer calls you tomorrow.'], 'court, ar' => ['ar', 'المحامي بيكلمك بكرة.'], 'court, ur' => ['ur', 'وکیل کل فون کرے گا۔'],
    'bank code, en' => ['en', 'The code is 4829.'], 'bank code, ar' => ['ar', 'الرمز هو ٤٨٢٩.'], 'bank code, ur' => ['ur', 'کوڈ ہے 4829۔'],
];

// ---- From the end of a call to WhatsApp ---------------------------------------------------------------------------------------

it('goes from the end of a call to WhatsApp', function (): void {
    $w = checkWorld([checkLine('l1'), checkTask('l2')]);
    phoneContact($w, ['phone' => '+966 50 000 4711']);

    $now = phoneNow($w)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($now->json('state'))->toBe('ready')
        ->and($now->json('asks'))->toBeTrue()
        ->and($now->json('marked'))->toBe('confirm')
        ->and($now->json('confirm_text'))->toContain('James Miller')
        ->and($now->json('call.person'))->toBe('James Miller')
        ->and($now->json('heard.0.name'))->toContain('Website')
        ->and($now->json('heard.0.value'))->toContain('5,000 SAR')
        ->and($now->json('check.question'))->toBeNull();

    $page = phoneGoesOn($w);
    $sent = phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp', 'press' => 'one'])->assertOk();
    expect($sent->json('open'))->toStartWith('https://wa.me/966500004711?text=')
        ->and($sent->json('text'))->toContain('/m/a/')
        ->and($sent->json('text'))->not->toContain('5,000')
        ->and(ClientAgreementLink::acrossPeople()->where('agreement_id', $page)->sole()->last4)->toBe('4711')
        ->and(phoneNow($w)->json('state'))->toBe('sent')
        ->and(phoneNow($w)->json('page'))->toBe($page)
        ->and(phoneNow($w)->json('asks'))->toBeFalse();
});

it('asks for four digits when it knows no phone, and the lock can be off', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $page = phoneGoesOn($w);
    $send = phoneAsks($w, 'GET', "pages/{$page}/send")->assertOk();
    expect($send->json('state'))->toBe('send')->and($send->json('people.0.has_phone'))->toBeFalse();

    phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp'])->assertStatus(422)->assertJson(['code' => 'last4_needed', 'field' => 'last4']);
    expect(ClientAgreementLink::acrossPeople()->count())->toBe(0);
    $sent = phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'link', 'locks' => false])->assertOk();
    expect($sent->json('open'))->toBeNull()->and($sent->json('text'))->toContain($sent->json('address'));
});

it('locks every new press unless the owner turned the lock off, and never sends an old link into another chat', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $page = phoneGoesOn($w);
    $open = phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp', 'locks' => false])->assertOk()->json('address');

    // Without a word about the lock it is on, also when the link before had none. Nothing but a plain "false" turns it off.
    foreach ([[], ['locks' => null], ['locks' => 'false'], ['locks' => 0], ['again' => true]] as $with) {
        phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp', ...$with])->assertStatus(422)->assertJson(['code' => 'last4_needed']);
    }
    $locked = phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp', 'last4' => '4711'])->assertOk()->json('address');
    expect($locked)->not->toBe($open)
        ->and(ClientAgreementLink::acrossPeople()->where('agreement_id', $page)->whereNull('withdrawn_at')->get()->map(fn (ClientAgreementLink $link): array => [(bool) $link->locks, $link->last4])->all())->toBe([[true, '4711']]);
});

it('opens the same message again when the owner says that they did not press Send', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $page = phoneGoesOn($w);
    $first = phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp', 'last4' => '4711'])->assertOk()->json('address');
    $this->travel(25)->hours();
    expect(phoneAsks($w, 'GET', "pages/{$page}/send")->json('people.0.asks'))->toBe('press');
    expect(phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp', 'again' => true])->assertOk()->json('address'))->toBe($first);
    phoneAsks($w, 'POST', "pages/{$page}/pressed", ['to' => 'them'])->assertOk()->assertJsonPath('people.0.asks', null);
});

it('sends the message in the language of the other person and says to the owner what it means', function (): void {
    $w = checkWorld([checkLine('l1', ['label' => ['en' => 'Website', 'ar' => 'الموقع']])], row: ['languages' => 'en,ar']);
    phoneContact($w, ['phone' => '+966500004711', 'language' => 'ar']);
    $page = phoneGoesOn($w);
    $send = phoneAsks($w, 'GET', "pages/{$page}/send")->assertOk();

    expect($send->json('language'))->toBe('ar')->and($send->json('message'))->toContain('مكالمتنا')->and($send->json('means'))->toContain('summary of our call');
});

it('gives the page as a PDF', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $page = phoneGoesOn($w);
    $file = phoneAsks($w, 'GET', "pages/{$page}/file/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect((string) $file->getContent())->toStartWith('%PDF');
});

// ---- What now? ----------------------------------------------------------------------------------------------------------------

it('says what the call is best for before a page is made, without a model and without a cost', function (): void {
    $w = draftCall(call: ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    $before = phoneNow($w)->assertOk();
    expect($before->json('state'))->toBe('none')->and($before->json('asks'))->toBeFalse('nobody read the call yet');

    phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/want")->assertOk()->assertJson(['state' => 'waiting']);
    draftRun();
    expect(phoneNow($w)->json('state'))->toBe('ready');

    ClientPageDraft::query()->withoutGlobalScopes()->delete();
    $read = phoneNow($w);
    expect($read->json('state'))->toBe('none')->and($read->json('asks'))->toBeTrue()->and($read->json('marked'))->toBe('confirm')
        ->and(ClientPageDraft::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('marks nothing and asks about each line when only one side was recorded', function (): void {
    $w = checkWorld([checkLine('l1'), checkTask('l2')], ['now' => ['look', 'only one side was recorded']]);
    $now = phoneNow($w)->assertOk();
    $rows = array_merge(...array_column($now->json('check.groups'), 'rows'));

    expect($now->json('marked'))->toBeNull()
        ->and($now->json('note'))->toBe('Only one side was recorded. Please look at each line yourself.')
        ->and($now->json('check.each'))->toBeTrue()
        ->and(array_column($rows, 'ready'))->toBe([false, false])
        ->and(array_column($rows, 'tick'))->each->toBeArray()
        ->and($now->json('check.seen'))->toBeNull()
        ->and($now->json('heard.0.value'))->toBe('', 'no sure number before the owner looked');

    foreach ($rows as $row) {
        $tick = array_find(array_merge(...array_column(phoneNow($w)->json('check.groups'), 'rows')), static fn (array $one): bool => $one['id'] === $row['id'])['tick'];
        phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/change", ['do' => $tick['do'], 'id' => $tick['id'], ...$tick['with']])->assertOk();
    }
    expect(phoneNow($w)->json('check.seen'))->toMatch('/^[0-9a-f]{64}$/')->and(phoneNow($w)->json('check.question'))->toBeNull();
});

it('asks on the phone about a gift with the same words as the website', function (): void {
    $w = checkWorld([checkLine('l0', ['label' => ['en' => 'App']]), checkLine('l1', ['label' => ['en' => 'Delivery'], 'text' => ['en' => ''], 'value' => [], 'gift' => true, 'only_you' => ['“The delivery is free.”'], 'asks' => ['ask what else was said with it']])]);

    expect(phoneNow($w)->json('check.question.title'))->toBe('Only the name goes on the page. Is it right like this?');
});

it('gives the phone the name of a gift, what was said for our user alone, and one press that says it is in the price', function (): void {
    $said = ['“The delivery is free.”', '“But my boss says no.”'];
    $w = checkWorld([checkLine('l0', ['label' => ['en' => 'App']]), checkLine('l1', ['label' => ['en' => 'Delivery'], 'text' => ['en' => ''], 'value' => [], 'gift' => true, 'only_you' => $said])]);
    $row = static fn (): array => array_column(array_merge(...array_column(phoneNow($w)->assertOk()->json('check.groups'), 'rows')), null, 'id')['l1'];
    $tap = static fn (array $press) => phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/change", ['do' => $press['do'], 'id' => $press['id'], ...$press['with']])->assertOk();

    expect($row())->toMatchArray(['about' => '', 'says' => 'Delivery', 'only_you' => $said, 'ready' => true])->and($row()['gift']['text'])->toBe('It is in the price')
        ->and(phoneNow($w)->json('check.question'))->toBeNull()->and(array_column(phoneNow($w)->json('heard'), 'value'))->toContain('Delivery')
        ->and(json_encode(phoneNow($w)->json('check.send'), JSON_UNESCAPED_UNICODE))->not->toContain('But my boss')->not->toContain('delivery is free')->toContain('message');
    $tap($row()['gift']);
    expect($row())->toMatchArray(['about' => 'Delivery', 'says' => 'in the price', 'only_you' => $said])->and($row()['gift']['text'])->toBe('Undo');
    $tap($row()['gift']);
    expect($row()['says'])->toBe('Delivery')
        ->and(array_column(array_merge(...array_column(phoneNow($w)->json('check.groups'), 'rows')), 'gift', 'id')['l0'])->toBeNull();
});

it('never says that a side is missing when nobody knows yet whose the two voices are', function (): void {
    $w = draftCall([['A', 'The website is five thousand riyals.'], ['B', 'Okay, agreed.']], ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/want")->assertOk();
    draftRun();
    $who = phoneNow($w);
    expect($who->json('state'))->toBe('who')->and($who->json('voices'))->toHaveCount(2)->and($who->json('note'))->not->toContain('one side')
        ->and($who->json('marked'))->toBe('confirm')->and($who->json('asks'))->toBeTrue();

    ClientPageDraft::query()->withoutGlobalScopes()->delete();
    $before = phoneNow($w);
    expect($before->json('state'))->toBe('none')->and($before->json('note'))->toBe('')->and($before->json('marked'))->toBe('confirm')
        ->and($before->json('asks'))->toBeTrue()->and($before->json('has_price'))->toBeTrue();
});

it('asks about a file that was brought in when an amount or a date is in its words, and no model reads it for that', function (string $said, bool $asks): void {
    $w = draftCall([['A', $said], ['B', 'Okay, agreed.']], ['origin' => CaptureSession::ORIGIN_IMPORTED]);
    $now = phoneNow($w)->assertOk();
    expect($now->json('state'))->toBe('none')->and($now->json('asks'))->toBe($asks)->and($now->json('has_price'))->toBe($asks)->and($now->json('marked'))->toBe($asks ? 'confirm' : null)
        ->and($now->json('later'))->toBeFalse('nobody reads it by itself, so the phone does not ask again')
        ->and($now->json('heard'))->toBe([], 'no number is shown that nobody read')
        ->and($now->json('note'))->toBe('')
        ->and(app(FactModel::class)->asked)->toBe(0);

    phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/want")->assertOk()->assertJson(['state' => 'waiting']);
})->with([['The website is five thousand riyals.', true], ['We deliver on 14 January.', true], ['How are you, my friend?', false]]);

/** A call that was read, with no page: two prices nobody has looked at, and a third one that two ears heard in two ways. */
function phoneHeard(): array
{
    $w = draftCall(call: ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    draftWanted($w);
    draftRun();
    ClientPageDraft::query()->withoutGlobalScopes()->delete();
    ClientFact::acrossPeople()->where('capture_session_id', $w['session']->id)->delete();
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $heard = [];
    foreach (['website' => ['The website is five thousand riyals', 5000, []], 'logo' => ['The logo is one thousand riyals', 1000, []], 'shop' => ['The shop is six hundred riyals', 600, ['second' => ['900']]]] as $slug => [$quote, $sum, $more]) {
        $heard[$slug] = factsFact($w, ['quote' => $quote, 'status' => 'offered', 'value' => ['kind' => 'amount', 'value' => $sum, 'unit' => 'SAR'], 'topic_id' => factsTopic($w, 'heard-'.$slug, name: ucfirst($slug))->id,
            'start_ms' => 1000 + 1000 * count($heard), ...$more])->id;
    }

    return [...$w, 'door' => $door, 'heard' => $heard];
}

it('shows a price that nobody has looked at only in the words it was said in, and says so', function (string $lang, string $before, string $after): void {
    $w = phoneHeard();
    $now = phoneNow($w, $lang)->assertOk();
    $said = [['name' => '', 'value' => "{$before}The website is five thousand riyals{$after}"], ['name' => '', 'value' => "{$before}The logo is one thousand riyals{$after}"]];
    expect($now->json('state'))->toBe('none')->and($now->json('has_price'))->toBeTrue()
        ->and($now->json('heard'))->toBe($said, 'no value of ours, and nothing of the price that is in doubt')
        ->and($now->json('heard_note'))->toBe(CheckWords::say($lang, 'heard_unchecked'));
    // Nowhere else in the answer either: it says that there is a price, and never which one.
    expect($now->getContent())->not->toContain('5,000')->not->toContain('1,000')->not->toContain('six hundred')->not->toContain('SAR');

    // One of the two is right: the other one has still not been looked at.
    $w['door']->confirm($w['heard']['website']);
    expect(phoneNow($w, $lang)->json('heard_note'))->toBe(CheckWords::say($lang, 'heard_unchecked'));
    $w['door']->confirm($w['heard']['logo']);
    expect(phoneNow($w, $lang)->json('heard_note'))->toBe('')->and(phoneNow($w, $lang)->json('heard'))->toBe($said);
})->with([['en', '“', '”'], ['ar', '«', '»'], ['ur', '“', '”']]);

it('says nothing about looking where nothing was heard, or where the page itself asks', function (): void {
    $empty = draftCall(call: ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    expect(phoneNow($empty)->json('heard'))->toBe([])->and(phoneNow($empty)->json('heard_note'))->toBe('');
    $page = checkWorld([checkLine('l1', ['asks' => ['ask which money was meant'], 'options' => [['money' => 500000, 'unit' => 'SAR'], ['money' => 500000, 'unit' => 'AED']]])]);
    expect(phoneNow($page)->json('heard.0.value'))->toBe('', 'the question stands there, and no number')->and(phoneNow($page)->json('heard_note'))->toBe('');
});

it('is worth asking again only while the words or their reading are still to come', function (): void {
    $w = draftCall(call: ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    expect(phoneNow($w)->json('later'))->toBeTrue()->and(phoneNow($w)->json('asks'))->toBeFalse();
    draftWanted($w);
    draftRun();
    ClientPageDraft::query()->withoutGlobalScopes()->delete();
    expect(phoneNow($w)->json('later'))->toBeFalse()->and(phoneNow($w)->json('asks'))->toBeTrue();
});

it('says whether there is a price or a day in it by what is in it, not by why something is best', function (): void {
    $task = checkWorld([checkTask('l1')], ['now' => ['look', 'only one side was recorded']]);
    expect(phoneNow($task)->json('has_price'))->toBeFalse()->and(phoneNow($task)->json('asks'))->toBeTrue();
});

it('knows a price on the page also when it is best to sign', function (): void {
    $price = checkWorld([checkLine('l1'), checkTask('l2')], ['now' => ['agreement', 'you talked about signing']]);
    expect(phoneNow($price)->json('has_price'))->toBeTrue();
});

it('says "big amount" only of a price that is sure, and never of one that is in doubt, replaced or waits for its second reading', function (array $with, string $why): void {
    $w = draftCall([DRAFT_CALL[0], DRAFT_CALL[1]], ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    $w['user']->forceFill(['timezone' => 'Asia/Riyadh'])->save();
    draftWanted($w);
    draftRun();
    ClientPageDraft::query()->withoutGlobalScopes()->delete();
    $price = ClientFact::query()->withoutGlobalScopes()->where(['capture_session_id' => $w['session']->id, 'kind' => 'price'])->sole();
    $price->update(['value' => [...$price->value, 'value' => 600000, 'unit' => 'SAR'], ...$with]);
    app()->forgetScopedInstances();
    $now = phoneNow($w)->assertOk();

    expect($now->json('state'))->toBe('none')->and($now->json('because'))->toBe(CheckWords::say('en', $why))
        ->and($now->json('has_price'))->toBeTrue('it is a price, only not a sure one');
})->with([
    'sure' => [[], 'why_big'],
    'in doubt' => [['proof_state' => 'changed'], 'why_price'],
    'replaced' => [['replaced_at' => '2027-01-05 09:00:00'], 'why_price'],
    'an open second' => [['second' => [60000]], 'why_price'],
]);

it('says "big amount" of neither of two prices for one thing while nobody chose, whichever came first', function (int $first, int $second): void {
    $w = draftCall([DRAFT_CALL[0], DRAFT_CALL[1]], ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    $w['user']->forceFill(['timezone' => 'Asia/Riyadh'])->save();
    draftWanted($w);
    draftRun();
    ClientPageDraft::query()->withoutGlobalScopes()->delete();
    $prices = static fn () => ClientFact::query()->withoutGlobalScopes()->where(['capture_session_id' => $w['session']->id, 'kind' => 'price']);
    $price = $prices()->sole();
    $price->update(['value' => [...$price->value, 'value' => $first, 'unit' => 'SAR']]);
    // The second one comes through the door that the readers use: only that one is marked as in doubt.
    $door = ProjectFacts::of($price->client_id, (int) $price->workspace_id, (int) $w['user']->id);
    $door->addRead([...$price->only(['topic_id', 'kind', 'said_by', 'speaker', 'source_type', 'capture_session_id', 'transcript_id', 'start_ms', 'end_ms', 'language', 'happened_at', 'made_by']),
        'status' => 'offered', 'segment_index' => $price->segment_index + 1, 'quote' => 'Another price for it.', 'value' => [...$price->value, 'value' => $second, 'unit' => 'SAR']]);
    app()->forgetScopedInstances();

    expect($prices()->orderBy('segment_index')->pluck('proof_state')->all())->toBe(['ok', 'changed'])
        ->and(phoneNow($w)->assertOk()->json('because'))->toBe(CheckWords::say('en', 'why_price'))->and(phoneNow($w)->json('has_price'))->toBeTrue();
})->with(['the big one first' => [600000, 60000], 'the big one second' => [60000, 600000]]);

it('does not ask when no page is left this month, for the button would lead nowhere', function (): void {
    $w = draftCall(call: ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    draftWanted($w);
    draftRun();
    ClientPageDraft::query()->withoutGlobalScopes()->delete();
    expect(phoneNow($w)->json('asks'))->toBeTrue()->and(phoneNow($w)->json('can_want'))->toBeTrue();

    DB::table('madad_pages_made')->delete();
    Plan::query()->whereKey(Workspace::query()->whereKey($w['client']->workspace_id)->value('plan_id'))->update(['pages_a_month' => 0]);
    app()->forgetScopedInstances();
    expect(phoneNow($w)->json('can_want'))->toBeFalse()->and(phoneNow($w)->json('asks'))->toBeFalse();
});

it('never asks to send something private', function (string $which, string $why): void {
    $w = checkWorld([checkLine('l1')], ['now' => [$which, $why]]);
    expect(phoneNow($w)->json('asks'))->toBeFalse()->and(phoneNow($w)->json('marked'))->toBe('keep');
})->with([['keep', 'private call'], ['keep', 'private subject']]);

it('marks "Keep it for me" for a call about health, a court case or a bank code, whatever its page says, and leaves the summary to the owner', function (string $lang, string $private): void {
    $w = checkWorld([checkLine('l1')]);
    phoneSaid($w, $lang, PHONE_PRICE[$lang], $private);
    $now = phoneNow($w, $lang)->assertOk();

    expect($now->json('state'))->toBe('ready')->and($now->json('marked'))->toBe('keep')
        ->and($now->json('because'))->toBe(CheckWords::say($lang, 'why_private_subject'))
        ->and($now->json('asks'))->toBeFalse('no notice, so nothing of it stands on a lock screen')->and($now->json('later'))->toBeFalse()
        ->and($now->json('check.send.message'))->toBeString('the owner can still choose the summary');
})->with(PHONE_PRIVATE);

it('marks "Keep it for me" for such a call before a page is made, also in a file that was brought in', function (string $lang, string $private): void {
    foreach ([['caller_name' => 'James Miller', 'caller_source' => 'phone'], ['origin' => CaptureSession::ORIGIN_IMPORTED]] as $call) {
        $w = draftCall(call: $call);
        phoneSaid($w, $lang, PHONE_PRICE[$lang], $private);
        $now = phoneNow($w, $lang)->assertOk();

        expect($now->json('state'))->toBe('none')->and($now->json('marked'))->toBe('keep')
            ->and($now->json('because'))->toBe(CheckWords::say($lang, 'why_private_subject'))
            ->and($now->json('asks'))->toBeFalse()->and($now->json('later'))->toBeFalse('its reading can change nothing, so the phone does not look again')
            ->and($now->json('can_want'))->toBeTrue('the owner can still choose the summary');
    }
    expect(app(FactModel::class)->asked)->toBe(0);
})->with(PHONE_PRIVATE);

it('marks the summary of an ordinary call about a price as before', function (string $lang): void {
    $page = checkWorld([checkLine('l1')]);
    $file = draftCall(call: ['origin' => CaptureSession::ORIGIN_IMPORTED]);
    foreach ([$page, $file] as $w) {
        phoneSaid($w, $lang, PHONE_PRICE[$lang], PHONE_PRICE[$lang]);
        expect(phoneNow($w, $lang)->json('marked'))->toBe('confirm')->and(phoneNow($w, $lang)->json('asks'))->toBeTrue();
    }
})->with(['en', 'ar', 'ur']);

it('still wants a tick for every line when only one side of a private call was recorded', function (): void {
    $w = checkWorld([checkLine('l1')], ['now' => ['look', 'only one side was recorded']]);
    phoneSaid($w, 'en', 'My lawyer wants 5,000 riyals.');
    expect(phoneNow($w)->json('marked'))->toBe('keep')->and(phoneNow($w)->json('check.each'))->toBeTrue();
});

it('marks no way and does not ask while the words of a call are written down again', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $w['session']->finalTranscript()->first()->update(['status' => 'processing']);
    expect(phoneNow($w)->json('marked'))->toBeNull()->and(phoneNow($w)->json('because'))->toBe('')->and(phoneNow($w)->json('asks'))->toBeFalse();
});

it('lets the owner say which voice is theirs', function (): void {
    $w = checkWorld([], row: ['state' => 'waiting', 'reason' => 'who', 'body' => null]);
    expect(phoneNow($w)->json('state'))->toBe('who')->and(phoneNow($w)->json('voices'))->toBeArray();
});

// ---- Check --------------------------------------------------------------------------------------------------------------------

it('asks one question at a time, with an answer on every button', function (): void {
    $w = checkWorld([
        checkLine('l1', ['asks' => ['ask which money was meant'], 'options' => [['money' => 500000, 'unit' => 'SAR'], ['money' => 500000, 'unit' => 'AED']]]),
        checkTask('l2', ['asks' => ['ask who does it']]),
    ]);
    $first = phoneNow($w)->json('check.question');
    expect([$first['n'], $first['of']])->toBe([1, 2])->and($first['title'])->toBe('Which money did you mean?')
        ->and(array_column($first['presses'], 'text'))->toBe(['5,000 SAR', '5,000 AED', 'Leave it out'])
        ->and($first['edit'])->toBeTrue();

    phoneTap($w, '5,000 AED')->assertOk();
    $second = phoneNow($w)->json('check.question');
    expect([$second['n'], $second['of']])->toBe([2, 2])->and(array_column($second['presses'], 'text'))->toBe(['Me', 'James Miller', 'Leave it out']);
    phoneTap($w, 'James Miller')->assertOk()->assertJsonPath('check.question', null);
    expect(array_column(checkDid($w)['lines'], 'who'))->toBe(['them']);
});

it('changes the words, the amount and the name, and says what is wrong in the language of the app', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $change = fn (array $with, string $lang = 'en'): TestResponse => phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/change", $with, $lang);
    $row = phoneNow($w)->json('check.groups.0.rows.0');
    expect($row['edit']['money'])->toBe('5,000')->and($row['edit']['unit'])->toBe('SAR')->and($row['edit']['label'])->toBe(['en' => 'Website']);

    $change(['do' => 'edit', 'id' => 'l1', 'label' => ['en' => 'Website'], 'money' => 'many', 'unit' => 'SAR', 'why' => 'said'], 'ur')
        ->assertStatus(422)->assertJson(['code' => 'bad_amount', 'field' => 'money'])->assertJsonPath('message', fn (string $says): bool => preg_match('/\p{Arabic}/u', $says) === 1);
    $change(['do' => 'edit', 'id' => 'l1', 'label' => ['en' => 'Website'], 'money' => '4,500', 'unit' => 'SAR', 'why' => 'said'])->assertOk()
        ->assertJsonPath('check.groups.0.rows.0.edit.money', '4,500');
    $change(['do' => 'person', 'name' => 'James Carter'])->assertOk()->assertJsonPath('check.them', 'James Carter');
});

it('goes on only with the page that was on the screen', function (): void {
    $w = checkWorld([checkLine('l1')]);
    phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/next", ['seen' => str_repeat('0', 64)])->assertStatus(422)->assertJson(['code' => 'changed']);
    expect(checkPages())->toBe(0);
});

// ---- The answer ---------------------------------------------------------------------------------------------------------------

/** James asks for another price of the website: 4,500 instead of 5,000. */
function phoneAnswered(): array
{
    test()->travelTo('2027-01-05 08:16:00');
    $w = pageWorld();
    answerAsks(pageLink($w), pageBody(), ['picks' => [], 'name' => 'James Carter', 'changes' => [['id' => 'c1', 'line' => pageBody()['points'][0]['id'], 'kind' => 'change', 'value' => ['money' => 450000, 'unit' => 'SAR'], 'why' => 'want']]])->assertOk();

    return $w;
}

it('shows one change, red and green, and accepts it with one press', function (): void {
    $w = phoneAnswered();
    $answer = phoneAsks($w, 'GET', "pages/{$w['page']}/answer")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $change = $answer->json('changes.0');
    expect($answer->json('screen'))->toBe('changes')->and($answer->json('title'))->toContain('1 change')
        ->and($change['old'])->toContain('5,000 SAR')->and($change['new'])->toContain('4,500 SAR')
        ->and(array_column($change['ways'], 'do'))->toBe(['accept', 'keep', 'offer'])
        ->and($answer->json('at_once'))->toBeTrue();

    $after = phoneAsks($w, 'POST', "pages/{$w['page']}/answer", ['do' => 'reply', 'a' => [$change['id'] => 'accept'], 'seen' => $answer->json('seen'), 'version' => $answer->json('version')])->assertOk();
    expect($after->json('screen'))->toBe('agreed')->and($w['door']->page($w['page'])->state()->isAgreed())->toBeTrue();
});

it('writes the fair answer before it goes, and sends what the owner read', function (): void {
    $w = phoneAnswered();
    $answer = phoneAsks($w, 'GET', "pages/{$w['page']}/answer")->json();
    $id = $answer['changes'][0]['id'];
    $with = ['a' => [$id => 'offer'], 'o' => [$id => ['money' => '4,800']], 'seen' => $answer['seen'], 'version' => $answer['version']];

    $look = phoneAsks($w, 'POST', "pages/{$w['page']}/answer", ['do' => 'look', ...$with])->assertOk();
    expect($look->json('note'))->toContain('4,800 SAR')->and($w['door']->page($w['page'])->version())->toBe(1, 'a look sends nothing');

    $after = phoneAsks($w, 'POST', "pages/{$w['page']}/answer", ['do' => 'reply', 'note' => $look->json('note'), ...$with])->assertOk();
    expect($after->json('screen'))->toBe('waiting')->and($w['door']->page($w['page'])->version())->toBe(2);
    // The same press once more is no second version.
    phoneAsks($w, 'POST', "pages/{$w['page']}/answer", ['do' => 'reply', 'note' => $look->json('note'), ...$with])->assertOk()->assertJson(['screen' => 'waiting']);
    expect($w['door']->page($w['page'])->version())->toBe(2);
});

it('says what is not clear, and sends nothing', function (): void {
    $w = phoneAnswered();
    $answer = phoneAsks($w, 'GET', "pages/{$w['page']}/answer")->json();
    $id = $answer['changes'][0]['id'];
    phoneAsks($w, 'POST', "pages/{$w['page']}/answer", ['do' => 'reply', 'a' => [$id => 'offer'], 'o' => [$id => ['money' => 'x']], 'seen' => $answer['seen'], 'version' => $answer['version']])
        ->assertStatus(422)->assertJson(['code' => 'bad_amount', 'change' => $id]);
    phoneAsks($w, 'POST', "pages/{$w['page']}/answer", ['do' => 'reply', 'a' => [$id => 'accept'], 'seen' => 'other', 'version' => $answer['version']])->assertStatus(409)->assertJson(['code' => 'changed']);
    expect($w['door']->page($w['page'])->version())->toBe(1);
});

it('shows a no with its reason, and the page can be closed', function (): void {
    $w = pageWorld();
    pagePress(pageLink($w), ['answer' => 'no', 'reason' => 'more time']);
    $answer = phoneAsks($w, 'GET', "pages/{$w['page']}/answer")->assertOk();
    expect($answer->json('screen'))->toBe('no')->and($answer->json('title'))->toContain('needs more time');
    phoneAsks($w, 'POST', "pages/{$w['page']}/answer", ['do' => 'close', 'seen' => $answer->json('seen'), 'version' => $answer->json('version')])->assertOk()->assertJson(['screen' => 'ended']);
});

// ---- For nobody else ----------------------------------------------------------------------------------------------------------

it('is there only for the person whose call and page it is', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $page = phoneGoesOn($w);
    $other = User::factory()->create();
    app(Workspaces::class)->addMember($w['client']->workspace, $other, WorkspaceRole::Admin);
    $theirs = [...$w, 'user' => $other];

    foreach ([['GET', "calls/{$w['session']->id}/page"], ['POST', "calls/{$w['session']->id}/page/want"], ['GET', "pages/{$page}/send"], ['POST', "pages/{$page}/send"], ['GET', "pages/{$page}/answer"], ['GET', "pages/{$page}/file/pdf"]] as [$method, $where]) {
        phoneAsks($theirs, $method, $where)->assertNotFound();
    }
    phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/want", abilities: ['library:read'])->assertForbidden();
});

it('looks without changing anything', function (): void {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask who does it']])]);
    $device = Device::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id]);
    $this->withToken($device->createToken('app', Device::ABILITIES, now()->addDay())->plainTextToken);
    $written = [];
    DB::listen(function ($query) use (&$written): void {
        preg_match('/^\s*(insert|update|delete)\b(?!.*(personal_access_tokens|"devices"|"cache))/i', $query->sql) === 1 ? $written[] = $query->sql : null;
    });
    foreach (['en', 'ar', 'ur'] as $lang) {
        $this->getJson("/api/madad/calls/{$w['session']->id}/page?lang={$lang}")->assertOk();
    }
    expect($written)->toBe([]);
});

it('tells the other person no secret of the owner in what goes out', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $page = phoneGoesOn($w);
    $sent = phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'whatsapp', 'locks' => false])->assertOk();
    foreach (CHECK_SECRETS as $secret) {
        expect((string) $sent->getContent())->not->toContain($secret);
    }
});

it('has every word of its screens in three languages', function (): void {
    $all = require resource_path('views/madad/phone/words.php');
    $w = checkWorld([checkLine('l1')]);
    foreach (['en', 'ar', 'ur'] as $lang) {
        expect(array_keys($all[$lang]))->toBe(array_keys($all['en']));
        $words = phoneNow($w, $lang)->assertOk()->json('words');
        expect(array_filter($words, static fn (string $word): bool => trim($word) === ''))->toBe([])->and($words['send_open_whatsapp'])->toContain($lang === 'en' ? 'WhatsApp' : ($lang === 'ur' ? 'واٹس ایپ' : 'واتساب'));
    }
    // The browser never says these two, so neither does the phone.
    expect(json_encode($all, JSON_UNESCAPED_UNICODE))->not->toMatch('/binding|delivered/i');
});

it('shows the message as it goes out before the press that opens WhatsApp', function (): void {
    $w = checkWorld([checkLine('l1')]);
    $now = phoneNow($w);
    $before = $now->json('check.send');
    $next = phoneAsks($w, 'POST', "calls/{$w['session']->id}/page/next", ['seen' => $now->json('check.seen')])->assertOk();

    expect($before['message'])->not->toBe('')->toBe($next->json('message'))
        ->and($before['means'])->toBe($next->json('means'))
        ->and($before['lock_text'])->toBe($next->json('people.0.lock_text'));
});

it('gives what goes with a press as names, also when there is nothing', function (): void {
    $w = checkWorld([checkLine('l1', ['asks' => ['not in the words']])]);
    $question = json_decode((string) phoneNow($w)->getContent())->check->question;

    expect(array_filter($question->presses, static fn (object $press): bool => ! $press->with instanceof stdClass))->toBe([]);
});

it('says who is waited for, and whether it was a call at all', function (): void {
    $w = checkWorld([checkLine('l1')]);
    expect(phoneNow($w)->json('call.is_call'))->toBeTrue();
    $page = phoneGoesOn($w);
    expect(phoneAsks($w, 'GET', "pages/{$page}/send")->json('title'))->toBe("Send it to \u{2068}James\u{2069}");
    phoneAsks($w, 'POST', "pages/{$page}/send", ['how' => 'link', 'last4' => '1234', 'press' => 'p1'])->assertOk();
    $now = phoneAsks($w, 'GET', "pages/{$page}/send");
    expect($now->json('title'))->toBe("Waiting for \u{2068}James\u{2069}")->and($now->json('text'))->toBe('Nothing is agreed yet. Madad tells you when an answer is here.');

    $w['session']->forceFill(['origin' => 'imported'])->save();
    expect(phoneNow($w)->json('call.is_call'))->toBeFalse();
});
