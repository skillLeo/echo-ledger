<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallAgreementController;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\MadadCall;
use App\Services\InterfaceFlags;
use App\Services\LibraryOrganiser;
use App\Services\Madad\ProjectFacts;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What the relay writes into a person's file (docs/MADAD_API.md, "MM-12"): an agreement that both sides said yes to in a
| call, whole and once, into the file the server itself has for that call. Invented people and words only.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once dirname(__DIR__).'/Facts/Support/fact_world.php';

uses(ApiClient::class);

const DEAL_URI = '/api/internal/madad/calls/agreement';
const DEAL_MARKER = 'QAMARSECRET';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-01-05 08:20:00', 'UTC')); // a Tuesday
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    $this->device = Fx::device();
    $this->device->user->forceFill(['name' => 'Khalid', 'timezone' => 'Asia/Riyadh'])->save();
    callChecksFor($this->device);
    $this->file = Fx::client($this->device->user, 'Invented Trading');
    $this->call = dealCall($this->device, $this->file);
});

/**
 * A call of [$device] that goes on since 08:00, with [$file] chosen for it.
 *
 * @param  array<string, mixed>  $session
 * @param  array<string, mixed>  $call
 */
function dealCall(Device $device, ?Client $file, array $session = [], array $call = []): string
{
    $recording = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id, 'client_id' => $file?->id, 'status' => 'recording',
        'started_at' => now()->startOfHour(), 'ended_at' => null, ...$session]);
    MadadCall::query()->create(['capture_session_id' => $recording->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'tickets' => 1,
        'rights' => ['checks', 'agreed'], 'client_id' => $file?->id, 'file_version' => $file === null ? 0 : 1, 'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes(10), ...$call]);
    DB::table('capture_sessions')->where('id', $recording->id)->update(['created_at' => $session['created_at'] ?? now()->startOfHour()]);

    return $recording->id;
}

/** One line of this call, as a proof. */
function dealLine(string $side, int $n, int $from, string $quote, string $language = 'en'): array
{
    return ['kind' => 'this_call', 'line_id' => "{$side}-{$n}", 'start_ms' => $from, 'end_ms' => $from + 2000, 'said_by' => $side, 'quote' => $quote, 'quote_lang' => $language];
}

/** The website for [$amount], said by them, read back by our user, and their yes. */
function dealItem(int $amount = 4500, array $more = []): array
{
    $price = number_format($amount);

    return array_replace_recursive(['id' => 'ag-1', 'version' => 1, 'topic' => ['id' => 'website', 'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ']],
        'words' => ['en' => "{$price} SAR", 'ar' => "{$price} ريال", 'ur' => "{$price} ریال"],
        'deal' => ['value' => ['kind' => 'amount', 'value' => $amount, 'unit' => 'SAR'], 'proof' => [
            dealLine('them', 10, 100_000, "Let us say {$price} riyals."), dealLine('me', 11, 110_000, "الموقع بـ{$price} ريال", 'ar'), dealLine('them', 12, 120_000, "Yes, that's right."),
        ]]], $more);
}

/** A second point: half of it before the work starts, our user's yes and theirs by hand. */
function dealDeposit(int $percent = 50): array
{
    return ['topic' => ['id' => 'first-payment', 'names' => ['en' => 'First payment', 'ar' => 'الدفعة الأولى', 'ur' => 'پہلی ادائیگی']],
        'words' => ['en' => "{$percent}%", 'ar' => "{$percent}%", 'ur' => "{$percent}%"],
        'deal' => ['value' => ['kind' => 'percent', 'value' => $percent], 'proof' => [
            dealLine('me', 9, 90_000, "We need {$percent}% first."),
            ['kind' => 'user', 'text' => 'I said it', 'at' => '2027-01-05T11:19:40+03:00', 'said_by' => 'me'],
            ['kind' => 'user', 'text' => 'I heard their yes', 'at' => '2027-01-05T11:19:50+03:00', 'said_by' => 'them'],
        ]]];
}

/** @return array<string, mixed> the message of the relay */
function dealBody(string $call, array $items, string $at = '2027-01-05T11:19:50+03:00', array $more = []): array
{
    return ['call' => $call, 'file_v' => 1, 'langs' => ['en', 'ar'], 'agreed_at' => $at, 'items' => $items, ...$more];
}

function sendDeal(array $body): TestResponse
{
    return callQuestion('POST', DEAL_URI, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
}

/** @return list<array<string, mixed>> what the door gives of [$file], the oldest first */
function dealsOf(Client $file): array
{
    return array_reverse(ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->agreements());
}

function dealsSaved(): int
{
    return ClientAgreement::query()->withoutGlobalScopes()->count();
}

it('saves the agreement of a call whole: every point in the languages of the card, with where it was said', function (): void {
    $topic = ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id)->saveTopic('website', 'price', ['en' => 'Website'], 'code');

    $answer = sendDeal(dealBody($this->call, [dealItem(), dealDeposit()]))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    [$deal] = dealsOf($this->file);

    $answer->assertExactJson(['saved' => true, 'agreement' => $deal['id'], 'version' => 1]);
    expect($deal['status'])->toBe('agreed')->and($deal['agreed_at']->toDateTimeString())->toBe('2027-01-05 08:19:50')
        ->and($deal['recording_id'])->toBe($this->call)->and($deal['sent_at'])->toBeNull()->and($deal['root_id'])->toBeNull()
        ->and($deal['shown'])->toBe([
            'en' => ['from' => 'Khalid', 'when' => 'Tuesday 5 January 2027, 11:00 AM', 'points' => [['Website', '4,500 SAR'], ['First payment', '50%']]],
            'ar' => ['from' => 'Khalid', 'when' => 'الثلاثاء 5 يناير 2027، 11:00 ص', 'points' => [['الموقع', '4,500 ريال'], ['الدفعة الأولى', '50%']]],
        ])
        // The file's own topic; one the file does not know is not named.
        ->and($deal['points'])->toBe([['topic' => $topic, 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']], ['topic' => null, 'value' => ['kind' => 'percent', 'value' => 50]]]);

    // Both yes lines and the line with the value, and whose word a yes is that no ear heard.
    [$website, $deposit] = array_column($deal['lines']['points'], 'proof');
    expect($website['value'][0]['quote'])->toBe('Let us say 4,500 riyals.')->and($website['me']['line_id'])->toBe('me-11')->and($website['them'])->toBe(dealLine('them', 12, 120_000, "Yes, that's right."))
        ->and($deposit['them'])->toBe(['kind' => 'user', 'said_by' => 'them', 'at' => '2027-01-05T11:19:50+03:00'])->and($deal['lines']['call'])->toBe($this->call);
});

it('takes person, workspace and file from its own row of the call, never from the message (D-16, D-30)', function (): void {
    $stranger = Fx::device();
    callChecksFor($stranger);
    $theirs = Fx::client($stranger->user, 'Somebody else');
    $other = Fx::client($this->device->user, 'Another of mine');

    foreach (['workspace_id' => $stranger->workspace_id, 'user_id' => $stranger->user_id, 'user' => $stranger->user_id, 'file_id' => $theirs->id, 'client_id' => $other->id, 'state' => 'agreed'] as $name => $value) {
        sendDeal(dealBody($this->call, [dealItem()], more: [$name => $value]))->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
    foreach (['file_id' => $theirs->id, 'user_id' => $stranger->user_id, 'client_id' => $other->id] as $name => $value) {
        sendDeal(dealBody($this->call, [dealItem(more: [$name => $value])]))->assertStatus(422);
    }
    expect(dealsSaved())->toBe(0);

    sendDeal(dealBody($this->call, [dealItem()]))->assertOk();
    $row = DB::table('client_agreements')->sole();
    expect([$row->client_id, (int) $row->workspace_id, (int) $row->user_id])->toBe([$this->file->id, (int) $this->device->workspace_id, (int) $this->device->user_id])
        ->and(dealsOf($other))->toBe([])->and(dealsOf($theirs))->toBe([]);

    // A value from the file counts only when it stands in this very file: not in the person's other one, not in a stranger's.
    $quotation = static fn (Client $file): ClientFile => ClientFile::query()->create(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id,
        'name' => 'Quotation.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1200, 'status' => 'ready', 'pages' => 1, 'text' => 'x']);
    $from = static fn (array $proof): array => ['deal' => ['proof' => [$proof]]];
    $document = static fn (Client $file): array => dealItem(7000, $from(['kind' => 'document', 'file_id' => $quotation($file)->id, 'page' => 1, 'quote' => 'Website 7,000 SAR']));
    $earlier = static fn (Client $file): array => dealItem(8000, $from(['kind' => 'call', 'recording_id' => CaptureSession::factory()->create(['user_id' => $file->user_id,
        'workspace_id' => $file->workspace_id, 'client_id' => $file->id])->id, 'quote' => 'Eight thousand riyals, then.']));
    foreach ([$other, $theirs] as $file) {
        sendDeal(dealBody($this->call, [$document($file)], '2027-01-05T11:20:00+03:00'))->assertStatus(422);
        sendDeal(dealBody($this->call, [$earlier($file)], '2027-01-05T11:20:00+03:00'))->assertStatus(422);
    }
    expect(dealsSaved())->toBe(1);
    sendDeal(dealBody($this->call, [$document($this->file)], '2027-01-05T11:20:00+03:00'))->assertOk()->assertJsonPath('version', 2);
    sendDeal(dealBody($this->call, [$earlier($this->file)], '2027-01-05T11:20:10+03:00'))->assertOk()->assertJsonPath('version', 3);
});

it('is open to the relay alone', function (): void {
    $body = (string) json_encode(dealBody($this->call, [dealItem()]));
    callQuestion('POST', DEAL_URI, $body, str_repeat('t', 40))->assertStatus(401); // signed with another key
    $this->call('POST', DEAL_URI, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.Fx::token($this->device)], $body)->assertStatus(401);

    // The same words, signed for another message.
    $server = [];
    foreach (relayHeaders('POST', DEAL_URI, $body) as $header => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $header))] = $value;
    }
    $this->call('POST', DEAL_URI, [], [], [], $server, str_replace('4500', '1500', $body))->assertStatus(401);
    expect(dealsSaved())->toBe(0);
});

it('takes an agreement while the call is open or ended less than 10 minutes ago, and not after (D-30)', function (array $session, array $call, int $status): void {
    $time = static fn (array $row): array => array_map(static fn (mixed $value): mixed => is_int($value) ? now()->subSeconds($value) : $value, $row);
    $id = dealCall($this->device, $this->file, $time($session), $time($call));

    $answer = sendDeal(dealBody($id, [dealItem()]));
    expect($answer->status())->toBe($status)->and(dealsSaved())->toBe($status === 200 ? 1 : 0);
    if ($status === 409) {
        $answer->assertJsonPath('code', 'call_over');
    }
})->with([
    'it goes on' => [[], [], 200],
    'ended 9 minutes ago' => [['status' => 'processing', 'ended_at' => 540], ['ticket_ends_at' => 300], 200],
    'ended 11 minutes ago, its ticket still runs' => [['status' => 'completed', 'ended_at' => 660], ['ticket_ends_at' => -120], 409],
    'ended an hour ago' => [['status' => 'completed', 'ended_at' => 3600], ['ticket_ends_at' => 3000], 409],
    'over, and nobody knows since when' => [['status' => 'failed'], [], 409],
    'never closed, its last ticket ended 11 minutes ago' => [[], ['ticket_ends_at' => 660], 409],
    'never closed since yesterday' => [['created_at' => 86_400], [], 409],
]);

it('saves one agreement however often the message comes', function (): void {
    $first = dealBody($this->call, [dealItem(5000)]);
    $id = sendDeal($first)->assertOk()->assertJsonPath('saved', true)->json('agreement');
    $again = ['saved' => false, 'agreement' => $id, 'version' => 1];

    sendDeal($first)->assertOk()->assertExactJson($again); // the very same request, inside the signature's minute
    $this->travel(5)->minutes();
    sendDeal($first)->assertOk()->assertExactJson($again); // signed anew, later
    sendDeal([...$first, 'agreed_at' => '2027-01-05T08:19:50Z'])->assertOk()->assertExactJson($again); // the same moment, written another way
    expect(dealsSaved())->toBe(1);

    // After a change the old message comes once more: the old price does not come back.
    $second = dealBody($this->call, [dealItem(4500)], '2027-01-05T11:22:00+03:00');
    sendDeal($second)->assertOk()->assertJsonPath('version', 2);
    sendDeal($first)->assertOk()->assertExactJson($again);
    sendDeal($second)->assertOk()->assertJsonPath('saved', false)->assertJsonPath('version', 2);
    // And one that was never seen but is older than what stands is refused, not put on top.
    sendDeal(dealBody($this->call, [dealItem(5200)], '2027-01-05T11:21:00+03:00'))->assertStatus(409)->assertJsonPath('code', 'older_agreement');
    // A new yes to the same values changes nothing either.
    sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:23:00+03:00'))->assertOk()->assertJsonPath('saved', false)->assertJsonPath('version', 2);
    expect(array_column(dealsOf($this->file), 'version'))->toBe([1, 2]);

    // Taken back by the person: the old message does not bring it to life, and a new yes begins a new agreement.
    ClientAgreement::query()->withoutGlobalScopes()->where('version', 2)->sole()->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
    sendDeal($second)->assertOk()->assertJsonPath('saved', false);
    expect(dealsSaved())->toBe(2);
    sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:24:00+03:00'))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 1);
});

it('makes a changed deal version 2 and leaves version 1 as it was', function (): void {
    sendDeal(dealBody($this->call, [dealItem(5000), dealDeposit()]))->assertOk();
    $first = (array) DB::table('client_agreements')->sole();
    $this->travel(2)->minutes();
    sendDeal(dealBody($this->call, [dealItem(4500), dealDeposit()], '2027-01-05T11:21:50+03:00'))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 2);

    [$one, $two] = dealsOf($this->file);
    expect((array) DB::table('client_agreements')->where('id', $first['id'])->sole())->toBe($first)
        ->and($one['shown']['en']['points'])->toBe([['Website', '5,000 SAR'], ['First payment', '50%']])
        ->and($two['shown']['en']['points'])->toBe([['Website', '4,500 SAR'], ['First payment', '50%']])
        ->and($two['root_id'])->toBe($one['id'])->and(DB::table('client_agreements')->where('version', 2)->value('previous_id'))->toBe($one['id']);

    // Taken out in the same call: it is not agreed any more.
    sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:22:00+03:00'))->assertOk()->assertJsonPath('version', 3);
    expect(dealsOf($this->file)[2]['shown']['en']['points'])->toBe([['Website', '4,500 SAR']])->and(dealsOf($this->file)[2]['root_id'])->toBe($one['id']);
});

it('takes another point for another deal, also when it has the same value', function (): void {
    sendDeal(dealBody($this->call, [dealItem(5000)]))->assertOk()->assertJsonPath('version', 1);
    $deposit = dealItem(5000, ['topic' => ['id' => 'deposit', 'names' => ['en' => 'Deposit', 'ar' => 'العربون', 'ur' => 'بیعانہ']]]);
    $deposit['deal']['proof'][0]['quote'] = $deposit['deal']['proof'][1]['quote'] = 'As we said.';
    sendDeal(dealBody($this->call, [$deposit], '2027-01-05T11:21:00+03:00'))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 2);
    expect(array_map(static fn (array $deal): array => $deal['shown']['en']['points'], dealsOf($this->file)))->toBe([[['Website', '5,000 SAR']], [['Deposit', '5,000 SAR']]]);

    // Every part of a point counts: its name in another language, the money, what the money is for.
    $changed = [
        ['topic' => ['names' => ['ar' => 'الدفعة المقدمة']]],
        ['topic' => ['names' => ['ar' => 'الدفعة المقدمة']], 'words' => ['en' => '5,000 AED'], 'deal' => ['value' => ['unit' => 'AED']]],
        ['topic' => ['names' => ['ar' => 'الدفعة المقدمة']], 'words' => ['en' => '5,000 AED per month'], 'deal' => ['value' => ['unit' => 'AED', 'per' => 'month']]],
    ];
    foreach ($changed as $n => $change) {
        $body = dealBody($this->call, [array_replace_recursive($deposit, $change)], sprintf('2027-01-05T11:22:%02d+03:00', $n));
        sendDeal($body)->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 3 + $n);
        sendDeal([...$body, 'agreed_at' => sprintf('2027-01-05T11:22:%02d.5+03:00', $n)])->assertOk()->assertJsonPath('saved', false)->assertJsonPath('version', 3 + $n);
    }

    // Two topics of the file with one name are two things: a later call about the second does not go on with the first.
    $door = ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id);
    $payment = static fn (string $slug): array => dealItem(700, ['topic' => ['id' => $slug, 'names' => ['en' => 'Payment', 'ar' => 'دفعة', 'ur' => 'ادائیگی']]]);
    foreach (['logo-payment', 'app-payment'] as $slug) {
        $door->saveTopic($slug, 'payment', ['en' => 'Payment'], 'code');
        sendDeal(dealBody(dealCall($this->device, $this->file), [$payment($slug)]))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 1);
    }
    // And in one call the second one takes the place of the first, although name and value are the same.
    $call = dealCall($this->device, Fx::client($this->device->user, 'Another of mine'));
    $there = Client::query()->withoutGlobalScopes()->findOrFail(MadadCall::acrossPeople()->findOrFail($call)->client_id);
    foreach (['logo-payment', 'app-payment'] as $n => $slug) {
        ProjectFacts::of($there->id, (int) $there->workspace_id, (int) $there->user_id)->saveTopic($slug, 'payment', ['en' => 'Payment'], 'code');
        sendDeal(dealBody($call, [$payment($slug)], "2027-01-05T11:2{$n}:00+03:00"))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', $n + 1);
    }
});

it('takes back what this call agreed, and only that', function (): void {
    $earlier = sendDeal(dealBody(dealCall($this->device, $this->file), [dealDeposit()]))->json('agreement');
    $elsewhere = sendDeal(dealBody(dealCall($this->device, $this->file), [dealItem(700, ['topic' => ['id' => 'logo', 'names' => ['en' => 'Logo']]])]))->json('agreement');
    $second = sendDeal(dealBody($this->call, [dealItem(5000), dealDeposit(40)]))->assertJsonPath('version', 2)->json('agreement');
    $third = sendDeal(dealBody($this->call, [dealItem(4500), dealDeposit(40)], '2027-01-05T11:21:00+03:00'))->assertJsonPath('version', 3)->json('agreement');
    $door = ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id);
    $door->markSent($third);
    $page = fn (): ?object => ProjectFacts::onPage($earlier, $this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id);
    $recording = CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->call);
    $fact = factsFact(['client' => $this->file, 'session' => $recording, 'transcript' => factsTranscript($recording)], ['agreement_id' => $third, 'closed_by' => 'read_back']);
    $status = static fn (): array => DB::table('client_agreements')->pluck('status', 'id')->all();
    $changed = 0; // through the model: a restored backup learns only from it that an agreement was taken back
    Event::listen('eloquent.updated: '.ClientAgreement::class, function () use (&$changed): void {
        $changed++;
    });
    expect($page()?->id)->toBe($third);

    // A moment before the first of them: nothing of it was agreed then.
    sendDeal(dealBody($this->call, [], '2027-01-05T11:10:00+03:00'))->assertOk()->assertExactJson(['saved' => false, 'agreement' => null, 'version' => null]);
    expect($changed)->toBe(0);

    $back = dealBody($this->call, [], '2027-01-05T11:23:00+03:00');
    $answer = ['saved' => false, 'agreement' => $third, 'version' => 3];
    sendDeal($back)->assertOk()->assertExactJson($answer);
    $after = [$earlier => 'agreed', $elsewhere => 'agreed', $second => 'withdrawn', $third => 'withdrawn'];
    expect($status())->toEqual($after)->and($changed)->toBe(2)->and(DB::table('client_agreements')->whereNotNull('withdrawn_at')->count())->toBe(2)
        ->and($page())->toBeNull()->and($fact->fresh()->status)->toBe('accepted')->and($fact->fresh()->closed_by)->toBeNull();

    $this->travel(1)->minutes();
    $rows = DB::table('client_agreements')->orderBy('id')->get()->toArray();
    sendDeal($back)->assertOk()->assertExactJson($answer);
    expect(DB::table('client_agreements')->orderBy('id')->get()->toArray())->toEqual($rows);

    // A new yes later in the call is a new agreement, and the old message does not touch it.
    $new = sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:24:00+03:00'))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 1)->json('agreement');
    sendDeal($back)->assertOk()->assertExactJson($answer);
    expect($status())->toEqual([...$after, $new => 'agreed']);
});

it('takes back in every file what the call agreed, whichever is chosen now', function (): void {
    $other = Fx::client($this->device->user, 'Another of mine');
    $choose = fn (?Client $file, int $version) => MadadCall::acrossPeople()->findOrFail($this->call)->update(['client_id' => $file?->id, 'file_version' => $version]);
    $status = static fn (): array => DB::table('client_agreements')->pluck('status', 'id')->all();
    $first = sendDeal(dealBody($this->call, [dealItem(5000)]))->assertOk()->json('agreement');
    $elsewhere = sendDeal(dealBody(dealCall($this->device, $other), [dealDeposit()]))->assertOk()->json('agreement');
    // Somebody else's agreement whose lines name this call, however they came there: it is not this person's.
    $stranger = Fx::device();
    $theirs = Fx::client($stranger->user, 'Somebody else');
    $notMine = ProjectFacts::of($theirs->id, (int) $theirs->workspace_id, (int) $theirs->user_id)->addAgreement(factsShown(), [], ['status' => 'agreed', 'agreed_at' => now(),
        'lines' => ['call' => $this->call, 'at' => '2027-01-05T08:19:50.000000Z', 'points' => []]]);

    // Both said yes, then it was taken back; before that message is here another person is chosen for the call.
    $choose($other, 2);
    sendDeal(dealBody($this->call, [], '2027-01-05T11:20:30+03:00'))->assertOk()->assertExactJson(['saved' => false, 'agreement' => $first, 'version' => 1]);
    expect($status())->toEqual([$first => 'withdrawn', $elsewhere => 'agreed', $notMine => 'agreed']);

    // One in each file: both go, and the answer names the last one. Also when no file is chosen any more.
    $choose($this->file, 3);
    $again = sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:21:00+03:00', ['file_v' => 3]))->assertJsonPath('saved', true)->json('agreement');
    $choose($other, 4);
    $here = sendDeal(dealBody($this->call, [dealItem(4000)], '2027-01-05T11:22:00+03:00', ['file_v' => 4]))->assertJsonPath('saved', true)->json('agreement');
    $choose(null, 5);
    foreach ([3, 4, 5] as $version) {
        sendDeal(dealBody($this->call, [], '2027-01-05T11:23:00+03:00', ['file_v' => $version]))->assertOk()->assertExactJson(['saved' => false, 'agreement' => $here, 'version' => 1]);
    }
    expect($status())->toEqual([$first => 'withdrawn', $again => 'withdrawn', $here => 'withdrawn', $elsewhere => 'agreed', $notMine => 'agreed']);
});

it('takes the agreement of a call back when the call is moved to another person', function (Closure $move): void {
    $other = Fx::client($this->device->user, 'Another of mine');
    $id = sendDeal(dealBody($this->call, [dealItem()]))->assertOk()->json('agreement');
    $elsewhere = sendDeal(dealBody(dealCall($this->device, $this->file), [dealDeposit()]))->assertOk()->json('agreement');
    ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id)->markSent($id);
    $recording = CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->call);
    $fact = factsFact(['client' => $this->file, 'session' => $recording, 'transcript' => factsTranscript($recording)], ['agreement_id' => $id, 'closed_by' => 'read_back']);
    $recording->update(['status' => 'completed', 'ended_at' => now()]);
    $status = static fn (): array => DB::table('client_agreements')->pluck('status', 'id')->all();
    $this->travel(3)->days();

    // Whatever else changes on it, and where it is already: nothing happens.
    app(LibraryOrganiser::class)->update($recording, ['title' => 'Second call', 'client_id' => $this->file->id]);
    expect($status())->toEqual([$id => 'sent', $elsewhere => 'agreed']);

    // It goes with the move, or stays with it.
    $fails = true;
    CaptureSession::saved(static function () use (&$fails): void {
        if ($fails) {
            throw new RuntimeException('not moved');
        }
    });
    expect(fn () => $move($recording->fresh(), $other))->toThrow(RuntimeException::class)
        ->and($recording->fresh()->client_id)->toBe($this->file->id)->and($status())->toEqual([$id => 'sent', $elsewhere => 'agreed']);
    $fails = false;

    $move($recording->fresh(), $other);
    expect($recording->fresh()->client_id)->not->toBe($this->file->id)->and($status())->toEqual([$id => 'withdrawn', $elsewhere => 'agreed'])
        ->and(DB::table('client_agreements')->where('id', $id)->value('withdrawn_at'))->not->toBeNull()
        ->and($fact->fresh()->status)->toBe('accepted')->and(dealsOf($other))->toBe([])
        ->and(ProjectFacts::onPage($id, $this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id))->toBeNull();

    // Moved back it stays taken back: only a new yes agrees.
    app(LibraryOrganiser::class)->update($recording->fresh(), ['client_id' => $this->file->id]);
    expect($status())->toEqual([$id => 'withdrawn', $elsewhere => 'agreed']);
})->with([
    'one' => fn (CaptureSession $call, Client $to) => app(LibraryOrganiser::class)->update($call, ['client_id' => $to->id]),
    'many' => fn (CaptureSession $call, Client $to) => app(LibraryOrganiser::class)->bulk((int) $call->workspace_id, [$call->id], 'move', $to->id),
    'out of the project' => fn (CaptureSession $call, Client $to) => app(LibraryOrganiser::class)->update($call, ['client_id' => null]),
]);

it('keeps the agreement when the call is filed where it belongs, and when only a rule files it', function (): void {
    [$other, $third] = [Fx::client($this->device->user, 'Another of mine'), Fx::client($this->device->user, 'A third of mine')];
    $agreed = function (?Client $filed = null): array {
        $call = dealCall($this->device, $this->file, ['client_id' => $filed?->id]);
        $id = sendDeal(dealBody($call, [dealItem(random_int(1000, 9000))]))->assertOk()->json('agreement');

        return [CaptureSession::query()->withoutGlobalScopes()->findOrFail($call), $id];
    };
    $status = static fn (string $id): string => DB::table('client_agreements')->where('id', $id)->value('status');

    // The person said in the call whose it is; the recording was still in the Inbox.
    [$call, $id] = $agreed();
    app(LibraryOrganiser::class)->update($call, ['client_id' => $this->file->id]);
    expect($status($id))->toBe('agreed');

    // Filed under another one before the call, and then the person chose in the call whose it is: its end changes nothing.
    [$call, $id] = $agreed($other);
    $call->update(['filed_by' => CaptureSession::FILED_BY_USER]);
    $call->update(['status' => 'completed', 'ended_at' => now()]);
    expect($status($id))->toBe('agreed');

    [$call, $id] = $agreed();
    $call->forceFill(['client_id' => $other->id, 'filed_by' => CaptureSession::FILED_BY_RULE])->save();
    expect($status($id))->toBe('agreed');
    app(LibraryOrganiser::class)->update($call->fresh(), ['client_id' => $third->id]); // now the person says it is somebody else's
    expect($status($id))->toBe('withdrawn');

    // From the Inbox to another one than was said in the call.
    [$call, $id] = $agreed();
    app(LibraryOrganiser::class)->update($call, ['client_id' => $other->id]);
    expect($status($id))->toBe('withdrawn');
});

it('says a quiet yes when there is nothing to take back, and keeps its rules', function (): void {
    $none = ['saved' => false, 'agreement' => null, 'version' => null];
    $back = static fn (string $call, array $more = []): array => array_diff_key(dealBody($call, [], more: $more), ['langs' => 0]);
    sendDeal($back($this->call))->assertOk()->assertExactJson($none);
    sendDeal($back(dealCall($this->device, null), ['file_v' => 0]))->assertOk()->assertExactJson($none);

    // As for an agreement: only while the call is there, only with the flag.
    sendDeal(dealBody($this->call, [dealItem()], '2027-01-05T11:19:00+03:00'))->assertOk();
    $this->travel(21)->minutes();
    sendDeal($back($this->call))->assertStatus(409)->assertJsonPath('code', 'call_over');
    callChecksFor($this->device, []);
    app(InterfaceFlags::class)->forget();
    sendDeal($back($this->call))->assertStatus(404);
    expect(DB::table('client_agreements')->pluck('status')->all())->toBe(['agreed']);
});

it('goes on with the agreement of an earlier call of the same file, and with no other', function (): void {
    $other = Fx::client($this->device->user, 'Another of mine');
    $elsewhere = sendDeal(dealBody(dealCall($this->device, $other), [dealItem(9000)]))->assertOk()->json('agreement');
    $first = sendDeal(dealBody($this->call, [dealItem(5000), dealDeposit()]))->assertOk()->json('agreement');
    $this->travel(3)->days();

    // Next call: only the website is new. What was agreed before stays in the deal, with its own proof.
    $next = dealCall($this->device, $this->file);
    sendDeal(dealBody($next, [dealItem(4500)], now()->toAtomString(), ['langs' => ['ur', 'en']]))->assertOk()->assertJsonPath('version', 2);
    $two = dealsOf($this->file)[1];
    expect($two['root_id'])->toBe($first)->and($two['shown']['ur']['points'])->toBe([['ویب سائٹ', '4,500 ریال'], ['پہلی ادائیگی', '50%']])
        ->and($two['shown']['ur']['when'])->toContain('8 جنوری 2027')->and(array_column($two['lines']['points'], 'call'))->toBe([$next, $this->call]);

    // A deal about something else in that file is an agreement of its own.
    $app = dealItem(3000, ['topic' => ['id' => 'app', 'names' => ['en' => 'App', 'ar' => 'التطبيق', 'ur' => 'ایپ']]]);
    sendDeal(dealBody(dealCall($this->device, $this->file), [$app], now()->toAtomString()))->assertOk()->assertJsonPath('version', 1);
    expect(dealsOf($other))->toHaveCount(1)->and(dealsOf($other)[0]['id'])->toBe($elsewhere);
});

it('saves nothing without both yes and the line with the value', function (Closure $change): void {
    $answer = sendDeal(dealBody($this->call, [dealDeposit(), $change(dealItem())]));
    expect($answer->status())->toBe(422)->and($answer->json('code'))->toBe('validation_failed')->and(dealsSaved())->toBe(0);
})->with(function (): array {
    $proof = static fn (Closure $change): Closure => static function (array $item) use ($change): array {
        $item['deal']['proof'] = $change($item['deal']['proof']);

        return $item;
    };
    $them = static fn (string $quote, string $language = 'en'): Closure => $proof(static fn (array $p): array => [$p[0], $p[1], dealLine('them', 12, 120_000, $quote, $language)]);

    return [
        'no proof' => [$proof(static fn (): array => [])],
        'no line with the value' => [$proof(static fn (array $p): array => [$p[1], $p[2]])],
        'without our yes' => [$proof(static fn (array $p): array => [$p[0], $p[2]])],
        'without our yes, two of theirs' => [$proof(static fn (array $p): array => [$p[0], $p[2], $p[2]])],
        'our yes said by them' => [$proof(static fn (array $p): array => [$p[0], dealLine('them', 11, 110_000, 'So 4,500 riyals for the website.'), $p[2]])],
        'our yes from an old call' => [$proof(static fn (array $p): array => [$p[0], [...$p[1], 'kind' => 'call', 'recording_id' => Fx::MISSING_ID], $p[2]])],
        'without their yes' => [$proof(static fn (array $p): array => [$p[0], $p[1]])],
        'their yes said by us' => [$proof(static fn (array $p): array => [$p[0], $p[1], dealLine('me', 12, 120_000, 'Yes, that is right.')])],
        'a line of theirs that names us' => [$proof(static fn (array $p): array => [$p[0], $p[1], [...$p[2], 'line_id' => 'me-12']])],
        'a line of both sides' => [$proof(static fn (array $p): array => [$p[0], $p[1], [...$p[2], 'line_id' => 'both-12', 'said_by' => 'both']])],
        'only by hand, no line' => [$proof(static fn (array $p): array => [['kind' => 'user', 'at' => '2027-01-05T11:19:40+03:00', 'said_by' => 'me'], $p[1], $p[2]])],
        'by hand, and nobody says whose yes' => [$proof(static fn (array $p): array => [$p[0], $p[1], ['kind' => 'user', 'text' => 'You heard the yes', 'at' => '2027-01-05T11:19:40+03:00']])],
        'their yes from an old call' => [$proof(static fn (array $p): array => [$p[0], $p[1], [...$p[2], 'kind' => 'call', 'recording_id' => Fx::MISSING_ID]])],
        'a value from a rule of the person' => [$proof(static fn (array $p): array => [['kind' => 'rule', 'rule_id' => Fx::MISSING_ID, 'text' => 'x'], $p[1], $p[2]])],
        'their yes before it was read back' => [$proof(static fn (array $p): array => [$p[0], $p[1], dealLine('them', 12, 111_000, 'Yes, that is right.')])],
        'a line without words' => [$proof(static fn (array $p): array => [$p[0], $p[1], [...$p[2], 'quote' => ' ']])],
        'yes, but' => [$them('Yes, but the logo must be in it.')],
        'inshallah' => [$them('إن شاء الله', 'ar')],
        'no' => [$them('No, not for that.')],
        'the line says another price' => [$proof(static fn (array $p): array => [dealLine('them', 10, 100_000, 'Let us say five thousand riyals.'), $p[1], $p[2]])],
        'our user read another price' => [$proof(static fn (array $p): array => [$p[0], dealLine('me', 11, 110_000, 'So 5,400 riyals.'), $p[2]])],
        'one side still offers something else' => [static fn (array $item): array => [...$item, 'offer' => ['value' => $item['deal']['value'], 'by' => 'them', 'state' => 'proposed', 'proof' => []]]],
        'the same topic twice' => [static fn (array $item): array => [...$item, 'topic' => dealDeposit()['topic']]],
        'a card with another price' => [static fn (array $item): array => array_replace_recursive($item, ['words' => ['ar' => '5,400 ريال']])],
        'a card with a second price' => [static fn (array $item): array => array_replace_recursive($item, ['words' => ['en' => '4,500 SAR, later 5,000 SAR']])],
        'a card with other money' => [static fn (array $item): array => array_replace_recursive($item, ['words' => ['en' => '4,500 USD']])],
        'a card without one of its languages' => [static fn (array $item): array => array_replace_recursive($item, ['words' => ['ur' => '']])],
        'words that turn round' => [static fn (array $item): array => array_replace_recursive($item, ['topic' => ['names' => ['en' => "Web\u{202E}site"]]])],
        'no value' => [static fn (array $item): array => array_replace_recursive($item, ['deal' => ['value' => ['value' => null]]])],
    ];
});

it('writes every kind of value as the card has it', function (array $value, array $words, bool $taken = true): void {
    $item = dealItem();
    $item['words'] = array_combine(['en', 'ar', 'ur'], $words);
    $item['deal']['value'] = $value;
    $item['deal']['proof'][0]['quote'] = $item['deal']['proof'][1]['quote'] = 'As we said.';
    sendDeal(dealBody($this->call, [$item]))->assertStatus($taken ? 200 : 422);
    if ($taken) {
        expect(dealsOf($this->file)[0]['points'][0]['value'])->toBe($value);
    }
})->with([
    'money each month' => [['kind' => 'amount', 'value' => 4500.5, 'unit' => 'riyal', 'per' => 'month'], ['4,500.50 riyals per month', '4,500.50 ريال في الشهر', '4,500.50 ریال فی مہینہ']],
    'two weeks, a word in Arabic' => [['kind' => 'duration', 'value' => 2, 'unit' => 'week'], ['2 weeks', 'أسبوعان', '2 ہفتے']],
    'a day' => [['kind' => 'date', 'value' => ['day' => 15, 'month' => 1, 'year' => 2027]], ['15 January 2027', '15 يناير 2027', '15 جنوری 2027']],
    'the 15th' => [['kind' => 'date', 'value' => ['day' => 15]], ['the 15th', 'يوم 15', '15 تاریخ']],
    'another day' => [['kind' => 'date', 'value' => ['day' => 15]], ['the 16th', 'يوم 15', '15 تاریخ'], false],
    'half past three' => [['kind' => 'time', 'value' => ['min' => 210, 'half' => 'pm']], ['3:30 PM', '3:30 م', 'سہ پہر 3:30']],
    'a quarter' => [['kind' => 'event', 'value' => 'q3', 'unit' => 'after'], ['after Q3', 'بعد الربع الثالث', 'تیسری سہ ماہی کے بعد']],
    'words' => [['kind' => 'text', 'names' => ['en' => 'Included', 'ar' => 'مشمول', 'ur' => 'شامل']], ['Included', 'مشمول', 'شامل']],
    'other words' => [['kind' => 'text', 'names' => ['en' => 'Included', 'ar' => 'مشمول', 'ur' => 'شامل']], ['Included', 'غير مشمول', 'شامل'], false],
    'a yes is no value' => [['kind' => 'yesno', 'value' => 'yes'], ['yes', 'نعم', 'ہاں'], false],
]);

it('refuses a call without a file with a key of its own, and one whose file changed', function (): void {
    sendDeal(dealBody(dealCall($this->device, null), [dealItem()], more: ['file_v' => 0]))->assertStatus(409)->assertJsonPath('code', 'call_without_file');

    // Another file was chosen since: this deal is not put into it.
    $other = Fx::client($this->device->user, 'Another of mine');
    MadadCall::query()->withoutGlobalScopes()->whereKey($this->call)->update(['client_id' => $other->id, 'file_version' => 2]);
    sendDeal(dealBody($this->call, [dealItem()]))->assertStatus(409)->assertJsonPath('code', 'file_changed');
    expect(dealsSaved())->toBe(0);

    // The recording itself is filed elsewhere: the deal goes where the call belongs, and still only once.
    $deal = dealBody($this->call, [dealItem()], more: ['file_v' => 2]);
    sendDeal($deal)->assertOk()->assertJsonPath('saved', true);
    sendDeal($deal)->assertOk()->assertJsonPath('saved', false);
    expect(dealsOf($other))->toHaveCount(1)->and(dealsOf($other)[0]['recording_id'])->toBeNull()->and(dealsOf($this->file))->toBe([]);

    // The project is deleted during the call.
    $other->delete();
    sendDeal(dealBody($this->call, [dealItem(4000)], '2027-01-05T11:21:00+03:00', ['file_v' => 2]))->assertStatus(409)->assertJsonPath('code', 'call_without_file');
});

it('saves nothing for somebody who may not have agreements', function (Closure $lose): void {
    $lose($this->device, $this->call);
    app(InterfaceFlags::class)->forget();
    sendDeal(dealBody($this->call, [dealItem()]))->assertStatus(404)->assertJsonPath('code', 'session_not_found');
    expect(dealsSaved())->toBe(0);
})->with([
    'the flag is off' => [static fn (Device $device) => callChecksFor($device, array_diff(CALL_FLAGS, ['md_agreed']))],
    'the ticket did not allow it' => [static fn (Device $device, string $call) => MadadCall::query()->withoutGlobalScopes()->whereKey($call)->update(['rights' => json_encode(['checks'])])],
    'the account is blocked' => [static fn (Device $device) => $device->user->forceFill(['suspended_at' => now()])->save()],
    'only watches in the workspace now' => [static fn (Device $device) => DB::table('workspace_user')->where(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id])->update(['role' => 'viewer'])],
    'not in the workspace any more' => [static fn (Device $device) => DB::table('workspace_user')->where(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id])->delete()],
    'the recording is in the Trash' => [static fn (Device $device, string $call) => CaptureSession::query()->withoutGlobalScopes()->findOrFail($call)->delete()],
]);

it('lets no word of a call out: not into a log, an answer, an error report or an open column (D-14)', function (): void {
    Exceptions::fake();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.json_encode($e->context);
    });
    $database = static fn (): string => implode("\n", array_map(static fn (array $t): string => (string) json_encode(DB::table($t['name'])->get(), JSON_UNESCAPED_UNICODE), Schema::getTables()));
    $good = dealBody($this->call, [dealItem()]);
    $quiet = function (array $body, int $status) use (&$logged): void {
        $answer = sendDeal($body);
        expect($answer->status())->toBe($status)->and($answer->getContent())->not->toContain(DEAL_MARKER)->and(implode("\n", $logged))->not->toContain(DEAL_MARKER);
    };

    // In the place of every field, down to the last one.
    $fields = array_keys(array_diff_key(Arr::dot($good), ['items.0.id' => 0, 'items.0.version' => 0])); // these two are not read
    expect(count($fields))->toBeGreaterThan(35);
    foreach ($fields as $field) {
        $body = $good;
        data_set($body, $field, DEAL_MARKER.'<');
        $answer = sendDeal($body);
        expect($answer->getContent())->not->toContain(DEAL_MARKER)->and($answer->status())->toBeIn([200, 422], $field);
        DB::table('client_agreements')->delete();
    }
    $quiet([...$good, DEAL_MARKER => 1], 422);

    // Saved, and refused after it was read.
    $said = dealItem(4500, ['topic' => ['names' => ['en' => DEAL_MARKER]], 'deal' => ['proof' => [['quote' => DEAL_MARKER.' for 4,500 riyals'], [], ['quote' => 'Yes, '.DEAL_MARKER]]]]);
    $quiet(dealBody($this->call, [$said]), 200);
    expect(dealsOf($this->file)[0]['shown']['en']['points'][0][0])->toBe(DEAL_MARKER)->and($database())->not->toContain(DEAL_MARKER);
    $quiet(dealBody($this->call, [$said], '2027-01-05T11:00:00+03:00'), 409);
    Exceptions::assertNothingReported();
    expect(implode("\n", $logged))->not->toContain(DEAL_MARKER);
});

it('cuts long lines before they are too long for their column, and keeps where they stand', function (): void {
    $long = str_repeat('نتكلم عن الموقع ', 120);
    $items = array_map(static fn (int $n): array => dealItem(4500, ['topic' => ['id' => "t-{$n}", 'names' => ['en' => "Point {$n}"]],
        'deal' => ['proof' => [['quote' => '4,500 ريال '.$long, 'quote_lang' => 'ar'], ['quote' => '4,500 ريال '.$long]]]]), range(1, CallAgreementController::MOST_POINTS));
    sendDeal(dealBody($this->call, $items))->assertOk();

    // 65,535 bytes: what the live database takes in a `text` column. SQLite would take more and say nothing.
    expect(strlen((string) DB::table('client_agreements')->value('lines')))->toBeLessThan(65_535);
    $proof = dealsOf($this->file)[0]['lines']['points'][11]['proof'];
    expect($proof['value'][0]['quote'])->toStartWith('4,500 ريال')->toEndWith('…')->and($proof['value'][0]['start_ms'])->toBe(100_000)->and($proof['them']['quote'])->toBe("Yes, that's right.");

    sendDeal(dealBody($this->call, [...$items, dealDeposit()], '2027-01-05T11:21:00+03:00'))->assertStatus(422);
    expect(dealsSaved())->toBe(1);
});

it('never gives an agreement a time outside its call, whatever the clock of the app says', function (): void {
    sendDeal(dealBody($this->call, [dealItem(5000)], '2026-01-05T11:19:50+03:00'))->assertOk();
    sendDeal(dealBody($this->call, [dealItem(4500)], '2029-01-05T11:19:50+03:00'))->assertOk();
    expect(array_map(static fn (array $deal): string => $deal['agreed_at']->toDateTimeString(), dealsOf($this->file)))->toBe(['2027-01-05 08:00:00', '2027-01-05 08:20:00']);
    foreach (['2027-13-45T11:19:50+03:00', '2027-01-05 11:19', '2027-01-05T11:19:50', 'tomorrow'] as $time) {
        sendDeal(dealBody($this->call, [dealItem()], $time))->assertStatus(422);
    }
});

it('locks from the top down before it reads what decides', function (): void {
    sendDeal(dealBody($this->call, [dealItem(5000)]))->assertOk();
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    // SQLite has no locks: here it writes each one as a remark, so the order can be read.
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value === true ? '/* for update */' : '/* shared */';
        }
    });
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if ($query->connection->transactionLevel() > 1) { // the first one is the test's own
            $asked[] = (string) preg_replace('/^select .*? from "(\w+)" .*?(?:\/\* (.+) \*\/)?$/', '$1 $2', $query->sql);
        }
    });
    try {
        sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:21:00+03:00'))->assertOk()->assertJsonPath('version', 2);
    } finally {
        $connection->setQueryGrammar($grammar);
    }
    expect(array_slice($asked, 0, 5))->toBe(['workspaces shared', 'users shared', 'capture_sessions shared', 'madad_calls for update', 'clients for update'])
        ->and(array_search('client_agreements ', $asked, true))->toBeGreaterThan(4);
});
