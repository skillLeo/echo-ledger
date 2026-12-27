<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Madad\CallAgreementController;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\MadadCall;
use App\Services\InterfaceFlags;
use App\Services\LibraryOrganiser;
use App\Services\Madad\ProjectFacts;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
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
    return ['id' => 'ag-2', 'version' => 1, 'topic' => ['id' => 'first-payment', 'names' => ['en' => 'First payment', 'ar' => 'الدفعة الأولى', 'ur' => 'پہلی ادائیگی']],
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

    // Taken back by the person: the old message does not bring it to life, and a new yes goes on with the version that stands.
    ClientAgreement::query()->withoutGlobalScopes()->where('version', 2)->sole()->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
    sendDeal($second)->assertOk()->assertJsonPath('saved', false);
    expect(dealsSaved())->toBe(2);
    sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:24:00+03:00'))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 3);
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

it('keeps the time of the yes when a point only goes, or an older value counts again', function (): void {
    $times = fn (): array => array_map(static fn (array $deal): string => $deal['agreed_at']->toTimeString(), dealsOf($this->file));
    sendDeal(dealBody($this->call, [dealItem(5000), dealDeposit()], '2027-01-05T11:10:00+03:00'))->assertJsonPath('version', 1);
    sendDeal(dealBody($this->call, [dealItem(5000)], '2027-01-05T11:12:00+03:00'))->assertJsonPath('version', 2);
    // Counted once more in the app, on the same yes.
    sendDeal(dealBody($this->call, [dealItem(5000, ['version' => 2])], '2027-01-05T11:14:00+03:00'))->assertJsonPath('version', 3);
    expect($times())->toBe(['08:10:00', '08:10:00', '08:10:00']);
    // A new line of theirs, or another price, is a new yes.
    sendDeal(dealBody($this->call, [dealItem(5000, ['version' => 3, 'deal' => ['proof' => [2 => ['line_id' => 'them-31']]]])], '2027-01-05T11:16:00+03:00'))->assertJsonPath('version', 4);
    sendDeal(dealBody($this->call, [dealItem(4500, ['version' => 4, 'deal' => ['proof' => [2 => ['line_id' => 'them-31']]]])], '2027-01-05T11:18:00+03:00'))->assertJsonPath('version', 5);
    expect(array_slice($times(), 3))->toBe(['08:16:00', '08:18:00']);
});

it('saves when they said yes to it, however late the message is, and the app finds it by that time', function (): void {
    $times = fn (): array => array_map(static fn (array $deal): string => $deal['agreed_at']->toTimeString(), dealsOf($this->file));
    $found = fn () => $this->withToken($this->device->createToken('app', ['library:read'])->plainTextToken)->getJson("/api/madad/calls/{$this->call}/agreement")->assertOk()->json('data');
    sendDeal(dealBody($this->call, [dealItem(5000), dealDeposit()], '2027-01-05T11:10:00+03:00'))->assertJsonPath('version', 1);
    expect($found())->toMatchArray(['version' => 1, 'agreed_at' => '2027-01-05T08:10:00.000000Z']);
    // Our user takes a point out.
    sendDeal(dealBody($this->call, [dealItem(5000)], '2027-01-05T11:11:00+03:00', ['yes_at' => '2027-01-05T11:10:00+03:00']))->assertJsonPath('version', 2);
    expect($found())->toMatchArray(['version' => 2, 'agreed_at' => '2027-01-05T08:10:00.000000Z']);
    // Another price, which they take back: the first one counts again.
    sendDeal(dealBody($this->call, [dealItem(4500, ['version' => 2, 'deal' => ['proof' => [2 => ['line_id' => 'them-20']]]])], '2027-01-05T11:12:00+03:00'))->assertJsonPath('version', 3);
    sendDeal(dealBody($this->call, [dealItem(5000, ['version' => 3])], '2027-01-05T11:14:00+03:00', ['yes_at' => '2027-01-05T11:10:00+03:00']))->assertJsonPath('version', 4);
    expect($found())->toMatchArray(['version' => 4, 'agreed_at' => '2027-01-05T08:10:00.000000Z'])
        ->and($times())->toBe(['08:10:00', '08:10:00', '08:12:00', '08:10:00']);
    // A relay that does not say it: what only stays keeps the time that it had.
    sendDeal(dealBody($this->call, [dealItem(5000, ['version' => 4])], '2027-01-05T11:15:00+03:00'))->assertJsonPath('version', 5);
    expect($found())->toMatchArray(['version' => 5, 'agreed_at' => '2027-01-05T08:10:00.000000Z']);
    // Never before the call, and nothing that is no time.
    sendDeal(dealBody($this->call, [dealItem(4000)], '2027-01-05T11:16:00+03:00', ['yes_at' => '2026-01-05T11:10:00+03:00']))->assertJsonPath('version', 6);
    expect($times()[5])->toBe(CaptureSession::acrossPeople()->findOrFail($this->call)->created_at->toTimeString());
    sendDeal(dealBody($this->call, [dealItem(3000)], '2027-01-05T11:17:00+03:00', ['yes_at' => 'today']))->assertStatus(422);
    expect(dealsSaved())->toBe(6);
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

it('goes on with what still stands when the version after it was taken back', function (): void {
    // One call agreed 5,000. This one agrees 4,500, takes it back, and then agrees 4,300.
    $first = sendDeal(dealBody(dealCall($this->device, $this->file), [dealItem(5000), dealDeposit()]))->json('agreement');
    $second = sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:21:00+03:00'))->assertJsonPath('version', 2)->json('agreement');
    sendDeal(dealBody($this->call, [], '2027-01-05T11:22:00+03:00'))->assertOk()->assertJsonPath('agreement', $second);
    $third = sendDeal(dealBody($this->call, [dealItem(4300)], '2027-01-05T11:23:00+03:00'))->assertOk()->assertJsonPath('version', 3)->json('agreement');

    [, , $deal] = dealsOf($this->file);
    expect([$deal['id'], $deal['root_id']])->toBe([$third, $first])->and(DB::table('client_agreements')->where('id', $third)->value('previous_id'))->toBe($first)
        ->and($deal['shown']['en']['points'])->toBe([['Website', '4,300 SAR'], ['First payment', '50%']])->and(dealsSaved())->toBe(3);
});

/** A topic as the relay names it when another relay heard the deal: which one the app has, and never its value. */
function dealKept(string $id = 'website', string $name = 'Website', int $version = 1, string $yes = 'them-12'): array
{
    return ['id' => $id, 'version' => $version, 'yes' => $yes, 'names' => ['en' => $name, 'ar' => $name, 'ur' => $name]];
}

describe('a relay that was started again in the call', function (): void {
    beforeEach(function (): void {
        ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id)->saveTopic('website', 'price', ['en' => 'Website'], 'code');
        $this->first = sendDeal(dealBody($this->call, [dealItem(4500)]))->assertJsonPath('version', 1)->json('agreement');
        $this->shown = fn (): array => dealsOf($this->file)[dealsSaved() - 1]['shown']['en']['points'];
    });

    it('keeps what was agreed before it was there', function (): void {
        $answer = sendDeal(dealBody($this->call, [dealDeposit()], '2027-01-05T11:21:00+03:00', ['keeps' => [dealKept()]]))->assertOk()->assertJsonPath('version', 2);
        expect(($this->shown)())->toBe([['Website', '4,500 SAR'], ['First payment', '50%']]);
        [$before, $after] = dealsOf($this->file);
        expect($after['lines']['points'][0])->toBe($before['lines']['points'][0], 'with where it was said');

        // The same once more, and a new yes to the same: nothing is written.
        foreach (['2027-01-05T11:21:00+03:00', '2027-01-05T11:22:00+03:00'] as $at) {
            sendDeal(dealBody($this->call, [dealDeposit()], $at, ['keeps' => [dealKept()]]))->assertOk()->assertExactJson(['saved' => false, 'agreement' => $answer->json('agreement'), 'version' => 2]);
        }
        // What it agrees again itself has the new value, also when it still names it.
        sendDeal(dealBody($this->call, [dealItem(4300), dealDeposit()], '2027-01-05T11:23:00+03:00', ['keeps' => [dealKept()]]))->assertJsonPath('version', 3);
        expect(($this->shown)())->toBe([['Website', '4,300 SAR'], ['First payment', '50%']]);
        // And without its name it goes, as before.
        sendDeal(dealBody($this->call, [dealDeposit()], '2027-01-05T11:24:00+03:00'))->assertJsonPath('version', 4);
        expect(($this->shown)())->toBe([['First payment', '50%']]);
    });

    it('keeps nothing that the app has in another way', function (int $version, string $yes, array $items, array $left): void {
        // Our user said by hand that both agree to 4,300 while no relay was there, and only the app has it. Or the app never
        // heard of the newest yes, or an older one counts there again. Better nothing agreed there than a wrong number.
        sendDeal(dealBody($this->call, [dealItem(4500, ['version' => 2]), dealDeposit()], '2027-01-05T11:20:00+03:00'))->assertJsonPath('version', 2);
        $kept = ['keeps' => [dealKept(version: $version, yes: $yes), dealKept('first-payment', 'First payment', yes: '2027-01-05T11:19:50+03:00')]];
        sendDeal(dealBody($this->call, $items, '2027-01-05T11:21:00+03:00', $kept))->assertOk();
        $stand = array_values(array_filter(dealsOf($this->file), fn (array $deal): bool => $deal['withdrawn_at'] === null));
        expect(end($stand)['shown']['en']['points'])->toBe($left);
    })->with([
        'the same' => [2, 'them-12', [], [['Website', '4,500 SAR'], ['First payment', '50%']]],
        'a newer one' => [3, '2027-01-05T11:20:30+03:00', [], [['First payment', '50%']]],
        'an older one' => [1, 'them-12', [], [['First payment', '50%']]],
        'the same count, and another yes' => [2, 'them-8', [], [['First payment', '50%']]],
        'a newer one, and something else is agreed' => fn (): array => [3, 'them-20', [dealItem(300, ['topic' => ['id' => 'hosting', 'names' => ['en' => 'Hosting', 'ar' => 'الاستضافة', 'ur' => 'ہوسٹنگ']]])],
            [['First payment', '50%'], ['Hosting', '300 SAR']]],
    ]);

    it('keeps nothing of a name whose version or yes cannot be right, and takes the rest of the message', function (array $bad): void {
        sendDeal(dealBody($this->call, [dealItem(4500), dealDeposit()], '2027-01-05T11:20:00+03:00'))->assertJsonPath('version', 2);
        $kept = [array_filter([...dealKept(), ...$bad], static fn (mixed $value): bool => $value !== null), dealKept('first-payment', 'First payment', yes: '2027-01-05T11:19:50+03:00')];
        sendDeal(dealBody($this->call, [], '2027-01-05T11:21:00+03:00', ['keeps' => $kept]))->assertOk()->assertJsonPath('version', 3);
        expect(($this->shown)())->toBe([['First payment', '50%']]);
        // Also when it is the only one: then all of the call is taken back.
        sendDeal(dealBody($this->call, [], '2027-01-05T11:22:00+03:00', ['keeps' => [$kept[0]]]))->assertOk()->assertJsonPath('saved', false);
        expect(DB::table('client_agreements')->whereNull('withdrawn_at')->count())->toBe(0);
    })->with([
        'no version' => [['version' => null]],
        'version 0' => [['version' => 0]],
        'a version in words' => [['version' => '1']],
        'no yes' => [['yes' => null]],
        'our own line' => [['yes' => 'me-12']],
        'no line and no time' => [['yes' => 'them-12, and more']],
        'a list' => [['yes' => ['them-12']]],
        'far too long' => [['yes' => str_repeat('them-12', 500)]],
    ]);

    it('keeps a value that both said yes to once more', function (int $version, string $yes): void {
        // They named another price in between, and then it was this one again. The app has the newer yes, and so has the server.
        $again = dealItem(4500, ['version' => $version, 'deal' => ['proof' => [2 => ['line_id' => $yes]]]]);
        sendDeal(dealBody($this->call, [$again], '2027-01-05T11:21:00+03:00'))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 2);
        sendDeal(dealBody($this->call, [$again], '2027-01-05T11:21:30+03:00'))->assertOk()->assertJsonPath('saved', false)->assertJsonPath('version', 2);
        sendDeal(dealBody($this->call, [dealDeposit()], '2027-01-05T11:22:00+03:00', ['keeps' => [dealKept(version: $version, yes: $yes)]]))->assertJsonPath('version', 3);
        expect(($this->shown)())->toBe([['Website', '4,500 SAR'], ['First payment', '50%']]);
        // By its older yes it is not known any more.
        sendDeal(dealBody($this->call, [dealDeposit()], '2027-01-05T11:23:00+03:00', ['keeps' => [dealKept()]]))->assertJsonPath('version', 4);
        expect(($this->shown)())->toBe([['First payment', '50%']]);
    })->with(['a newer yes' => [2, 'them-31'], 'the same count, and another line' => [1, 'them-31']]);

    it('lets no older message of the relay before undo what the app has', function (): void {
        $old = dealBody($this->call, [dealItem(4500)], '2027-01-05T11:19:50+03:00');
        sendDeal(dealBody($this->call, [], '2027-01-05T11:21:00+03:00', ['keeps' => [dealKept(version: 2, yes: '2027-01-05T11:20:30+03:00')]]))->assertOk();
        sendDeal($old)->assertOk()->assertJsonPath('saved', false);
        sendDeal(dealBody($this->call, [dealDeposit()], '2027-01-05T11:22:00+03:00'))->assertJsonPath('saved', true);
        sendDeal(dealBody($this->call, [dealItem(5000)], '2027-01-05T11:20:00+03:00'))->assertStatus(409)->assertJsonPath('code', 'older_agreement');
        expect(($this->shown)())->toBe([['First payment', '50%']]);
    });

    it('takes back all of the call when the app has every point in another version', function (): void {
        sendDeal(dealBody($this->call, [], '2027-01-05T11:21:00+03:00', ['keeps' => [dealKept(version: 2)]]))->assertOk()
            ->assertExactJson(['saved' => false, 'agreement' => $this->first, 'version' => 1]);
        expect(DB::table('client_agreements')->whereNull('withdrawn_at')->count())->toBe(0);
        // One that was saved without a version is not kept either.
        $old = sendDeal(dealBody($this->call, [Arr::except(dealItem(4500), 'version')], '2027-01-05T11:22:00+03:00'))->assertJsonPath('saved', true)->json('agreement');
        sendDeal(dealBody($this->call, [], '2027-01-05T11:23:00+03:00', ['keeps' => [dealKept()]]))->assertOk()->assertJsonPath('agreement', $old);
        expect(DB::table('client_agreements')->whereNull('withdrawn_at')->count())->toBe(0);
    });

    it('makes no deal of a name', function (): void {
        $kept = [dealKept('logo', 'Logo'), dealKept(), dealKept('hosting', 'Hosting')];
        sendDeal(dealBody($this->call, [dealDeposit()], '2027-01-05T11:21:00+03:00', ['keeps' => $kept]))->assertJsonPath('version', 2);
        expect(($this->shown)())->toBe([['Website', '4,500 SAR'], ['First payment', '50%']]);

        // Nothing was agreed in this call at all.
        $call = dealCall($this->device, Fx::client($this->device->user, 'Another of mine'));
        sendDeal(dealBody($call, [], '2027-01-05T11:21:00+03:00', ['keeps' => $kept]))->assertOk()->assertExactJson(['saved' => false, 'agreement' => null, 'version' => null]);
        expect(dealsSaved())->toBe(2);
    });

    it('takes out one point and leaves the other', function (): void {
        sendDeal(dealBody($this->call, [dealItem(4500), dealDeposit()], '2027-01-05T11:19:55+03:00'))->assertJsonPath('version', 2);
        $agreed = dealsOf($this->file)[1]['agreed_at'];
        // Our user takes out the deposit: this relay has agreed nothing itself.
        sendDeal(dealBody($this->call, [], '2027-01-05T11:22:00+03:00', ['keeps' => [dealKept()]]))->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 3);
        expect(($this->shown)())->toBe([['Website', '4,500 SAR']])->and(dealsOf($this->file)[2]['agreed_at']->equalTo($agreed))->toBeTrue('nobody said yes to anything then');
        // The other one too: nothing of this call is agreed any more.
        sendDeal(dealBody($this->call, [], '2027-01-05T11:23:00+03:00'))->assertOk()->assertJsonPath('saved', false);
        expect(DB::table('client_agreements')->whereNull('withdrawn_at')->count())->toBe(0);
    });

    it('takes the call\'s part back when only the points of another call are left', function (): void {
        $file = Fx::client($this->device->user, 'Another of mine');
        $earlier = sendDeal(dealBody(dealCall($this->device, $file), [dealItem(5000), dealDeposit()]))->json('agreement');
        $call = dealCall($this->device, $file);
        $here = sendDeal(dealBody($call, [dealItem(4500)], '2027-01-05T11:20:30+03:00'))->assertJsonPath('version', 2)->json('agreement');
        sendDeal(dealBody($call, [], '2027-01-05T11:22:00+03:00', ['keeps' => [dealKept('logo', 'Logo')]]))->assertOk()->assertExactJson(['saved' => false, 'agreement' => $here, 'version' => 2]);
        expect(DB::table('client_agreements')->whereIn('id', [$earlier, $here])->whereNull('withdrawn_at')->pluck('id')->all())->toBe([$earlier]);
    });

    it('takes names only', function (mixed $keeps): void {
        sendDeal(dealBody($this->call, [dealDeposit()], '2027-01-05T11:21:00+03:00', ['keeps' => $keeps]))->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        expect(dealsSaved())->toBe(1);
    })->with([
        'no list' => ['website'],
        'not a topic' => [['website']],
        'with a value' => fn () => [[...dealKept(), 'deal' => dealItem()['deal']]],
        'a name in one language' => [[['id' => 'website', 'version' => 1, 'yes' => 'them-12', 'names' => ['en' => 'Website']]]],
        'too many' => fn () => array_map(static fn (int $n): array => dealKept("t-{$n}", "Point {$n}"), range(1, 65)),
    ]);
});

it('takes a point of a moved call out of the agreement of a later call too, and what else that says goes on', function (string $how): void {
    $door = ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id);
    $logo = dealItem(700, ['topic' => ['id' => 'logo', 'names' => ['en' => 'Logo', 'ar' => 'الشعار', 'ur' => 'لوگو']]]);
    $second = dealCall($this->device, $this->file);
    $one = sendDeal(dealBody($this->call, [dealItem(5000), $logo]))->assertJsonPath('version', 1)->json('agreement');
    // The second call agrees a deposit and the logo anew; the website it carries on from the first.
    $deal = dealBody($second, [dealDeposit(), array_replace_recursive($logo, ['words' => ['en' => '800 SAR', 'ar' => '800 ريال', 'ur' => '800 ریال'],
        'deal' => ['value' => ['value' => 800], 'proof' => [['quote' => 'Eight hundred riyals.'], ['quote' => '800 ريال']]]])], '2027-01-05T11:20:30+03:00');
    $two = sendDeal($deal)->assertJsonPath('version', 2)->json('agreement');
    $door->markSent($two);
    $recordings = CaptureSession::query()->withoutGlobalScopes()->findMany([$this->call, $second])->keyBy('id');
    $fact = fn (string $call, string $agreement): ClientFact => factsFact(['client' => $this->file, 'session' => $recordings[$call], 'transcript' => factsTranscript($recordings[$call])],
        ['agreement_id' => $agreement, 'closed_by' => 'read_back']);
    [$gone, $stays] = [$fact($this->call, $two), $fact($second, $two)];
    $before = dealsOf($this->file)[1];

    $take = fn () => $how === 'moved' ? app(LibraryOrganiser::class)->update($recordings[$this->call]->fresh(), ['client_id' => Fx::client($this->device->user, 'Another of mine')->id])
        : sendDeal(dealBody($this->call, [], '2027-01-05T11:23:00+03:00'))->assertOk()->assertExactJson(['saved' => false, 'agreement' => $one, 'version' => 1]);
    $take();

    // Its frozen text without the website, in each language and in the same order, with the same yes; nobody was sent anything.
    $deals = dealsOf($this->file);
    expect(array_column($deals, 'status'))->toBe(['withdrawn', 'withdrawn', 'agreed'])->and(array_column($deals, 'version'))->toBe([1, 2, 3]);
    $next = $deals[2];
    expect($next['shown'])->toBe(array_map(static fn (array $page): array => [...$page, 'points' => array_slice($page['points'], 1)], $before['shown']))
        ->and($next['shown']['en']['points'])->toBe([['Logo', '800 SAR'], ['First payment', '50%']])->and($next['points'])->toBe(array_slice($before['points'], 1))
        ->and($next['lines'])->toBe([...$before['lines'], 'points' => array_slice($before['lines']['points'], 1), 'without' => [$this->call]])
        ->and([$next['root_id'], $next['recording_id'], $next['agreed_at']->toIso8601String(), $next['sent_at']])->toBe([$one, $second, $before['agreed_at']->toIso8601String(), null])
        ->and(DB::table('client_agreements')->where('id', $next['id'])->value('previous_id'))->toBe($two)
        ->and(ProjectFacts::onPage($one, $this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id))->toBeNull()
        ->and([$gone->fresh()->status, $stays->fresh()->status, $stays->fresh()->agreement_id])->toBe(['accepted', 'agreed', $next['id']]);

    // Once: neither the same again nor the second call's own message makes another one, and it can be sent.
    if ($how !== 'moved') {
        $take();
    }
    sendDeal($deal)->assertOk()->assertExactJson(['saved' => false, 'agreement' => $next['id'], 'version' => 3]);
    expect(dealsSaved())->toBe(3)->and($door->markSent($next['id']))->toBeTrue();
})->with(['moved', 'taken back']);

it('makes no new agreement when nothing of it is left, when an older one says the rest, or when it was agreed anew', function (): void {
    $status = fn (Client $file): array => array_map(static fn (array $deal): string => $deal['version'].' '.$deal['status'], dealsOf($file));
    $move = fn (string $call) => app(LibraryOrganiser::class)->update(CaptureSession::query()->withoutGlobalScopes()->findOrFail($call), ['client_id' => Fx::client($this->device->user, "Moved {$call}")->id]);

    // The website and the deposit; the second call changes the website and carries the deposit on. Moved: the first one stands again.
    $second = dealCall($this->device, $this->file);
    sendDeal(dealBody($this->call, [dealItem(5000), dealDeposit()]))->assertOk();
    sendDeal(dealBody($second, [dealItem(4500)], '2027-01-05T11:20:30+03:00'))->assertJsonPath('version', 2);
    $move($second);
    expect($status($this->file))->toBe(['1 agreed', '2 withdrawn'])->and(dealsOf($this->file)[1]['recording_id'])->toBeNull()
        ->and(dealsOf($this->file)[0]['recording_id'])->toBe($this->call);

    // What a later call agreed again itself is its own: only the first one goes.
    $file = Fx::client($this->device->user, 'Another of mine');
    [$first, $second] = [dealCall($this->device, $file), dealCall($this->device, $file)];
    sendDeal(dealBody($first, [dealItem(5000)]))->assertOk();
    sendDeal(dealBody($second, [dealItem(4500)], '2027-01-05T11:20:30+03:00'))->assertJsonPath('version', 2);
    $move($first);
    expect($status($file))->toBe(['1 withdrawn', '2 agreed']);

    // Two calls gone, one after the other: each is named, and the last one leaves nothing.
    $file = Fx::client($this->device->user, 'A third of mine');
    $calls = array_map(fn (): string => dealCall($this->device, $file), [1, 2, 3]);
    $logo = dealItem(700, ['topic' => ['id' => 'logo', 'names' => ['en' => 'Logo']]]);
    foreach ([dealItem(5000), dealDeposit(), $logo] as $n => $item) {
        sendDeal(dealBody($calls[$n], $n === 0 ? [$item] : [$item, ...($n === 1 ? [dealItem(5100)] : [dealItem(5200)])], "2027-01-05T11:2{$n}:30+03:00"))->assertJsonPath('version', $n + 1);
    }
    $move($calls[1]);
    expect($status($file))->toBe(['1 agreed', '2 withdrawn', '3 withdrawn', '4 agreed'])->and(dealsOf($file)[3]['lines']['without'])->toBe([$calls[1]])
        ->and(array_column(dealsOf($file)[3]['lines']['points'], 'call'))->toBe([$calls[2], $calls[2]]);
    $move($calls[2]);
    expect($status($file))->toBe(['1 agreed', '2 withdrawn', '3 withdrawn', '4 withdrawn']);
});

it('counts on above versions that were taken back, and names each call that is out', function (): void {
    [$a, $b, $c, $d] = array_map(fn (): string => dealCall($this->device, $this->file), range(1, 4));
    $about = static fn (string $id): array => dealItem(700, ['topic' => ['id' => $id, 'names' => ['en' => ucfirst($id)]]]);
    $move = fn (string $call) => app(LibraryOrganiser::class)->update(CaptureSession::query()->withoutGlobalScopes()->findOrFail($call), ['client_id' => null]);
    $say = fn (string $call, array $items, string $time, int $version) => sendDeal(dealBody($call, $items, "2027-01-05T11:{$time}+03:00"))->assertOk()->assertJsonPath('version', $version);
    $say($a, [dealItem(5000)], '10:00', 1);
    $say($b, [dealDeposit(), dealItem(5000)], '11:00', 2); // the same website once more: this call said yes to it itself
    $say($c, [$about('logo'), dealDeposit(40)], '12:00', 3);
    $say($d, [$about('hosting'), $about('logo')], '13:00', 4);
    $say($d, [], '14:00', 4);
    // The recording of the third one left without telling anybody.
    DB::table('capture_sessions')->where('id', $c)->update(['client_id' => null]);

    $move($b);
    [$next] = array_slice(dealsOf($this->file), -1);
    expect($next['version'])->toBe(5)->and($next['shown']['en']['points'])->toBe([['First payment', '40%'], ['Logo', '700 SAR']])
        ->and($next['lines']['without'])->toBe([$b])->and($next['recording_id'])->toBeNull();
    DB::table('capture_sessions')->where('id', $c)->update(['client_id' => $this->file->id]);

    // The first call's website stands in an older version only. A new price for it goes on with this agreement all the same.
    [$e, $f] = [dealCall($this->device, $this->file), dealCall($this->device, $this->file)];
    $say($e, [dealItem(4300)], '15:00', 6);
    $say($f, [$about('logo'), $about('design')], '16:00', 7);
    $move($c);
    [$next] = array_slice(dealsOf($this->file), -1);
    expect($next['version'])->toBe(8)->and($next['shown']['en']['points'])->toBe([['Logo', '700 SAR'], ['Website', '4,300 SAR'], ['Design', '700 SAR']])->and($next['lines']['without'])->toBe([$c]);
    $move($e);
    [$next] = array_slice(dealsOf($this->file), -1);
    expect($next['version'])->toBe(9)->and($next['shown']['en']['points'])->toBe([['Logo', '700 SAR'], ['Design', '700 SAR']])->and($next['lines']['without'])->toBe([$c, $e]);
    expect(array_column(array_filter(dealsOf($this->file), static fn (array $deal): bool => $deal['status'] === 'agreed'), 'version'))->toBe([1, 9]);
});

it('leaves a new yes alone when the old taking back comes once more, also where a later call carries it on', function (): void {
    sendDeal(dealBody($this->call, [dealItem(5000)], '2027-01-05T11:10:00+03:00'))->assertOk();
    $back = dealBody($this->call, [], '2027-01-05T11:11:00+03:00');
    sendDeal($back)->assertOk();
    $logo = static fn (int $price): array => dealItem($price, ['topic' => ['id' => 'logo', 'names' => ['en' => 'Logo']]]);
    sendDeal(dealBody($this->call, [dealItem(4800), $logo(700)], '2027-01-05T11:12:00+03:00'))->assertJsonPath('saved', true)->assertJsonPath('version', 1);
    sendDeal(dealBody(dealCall($this->device, $this->file), [$logo(800)], '2027-01-05T11:13:00+03:00'))->assertJsonPath('version', 2);
    $rows = DB::table('client_agreements')->orderBy('id')->get()->toArray();
    sendDeal($back)->assertOk()->assertJsonPath('saved', false);
    expect(DB::table('client_agreements')->orderBy('id')->get()->toArray())->toEqual($rows);
});

it('goes on with what an earlier call agreed when it was taken back and agreed again', function (): void {
    $earlier = sendDeal(dealBody(dealCall($this->device, $this->file), [dealItem(5000)]))->assertJsonPath('version', 1)->json('agreement');
    sendDeal(dealBody($this->call, [dealItem(4500)]))->assertJsonPath('version', 2);
    sendDeal(dealBody($this->call, [], '2027-01-05T11:20:30+03:00'))->assertOk();
    // The same as before is what stands already.
    sendDeal(dealBody($this->call, [dealItem(5000)], '2027-01-05T11:21:00+03:00'))->assertOk()->assertExactJson(['saved' => false, 'agreement' => $earlier, 'version' => 1]);

    $body = dealBody($this->call, [dealItem(4300)], '2027-01-05T11:22:00+03:00');
    $again = sendDeal($body)->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 3)->json('agreement');
    sendDeal($body)->assertOk()->assertExactJson(['saved' => false, 'agreement' => $again, 'version' => 3]);
    $rows = DB::table('client_agreements')->orderBy('version')->get(['root_id', 'previous_id', 'version', 'status'])->map(fn (object $row): array => array_values((array) $row))->all();
    expect($rows)->toBe([[null, null, 1, 'agreed'], [$earlier, $earlier, 2, 'withdrawn'], [$earlier, $earlier, 3, 'agreed']]);
});

it('refuses what comes late for the old file when the call was moved', function (?string $to): void {
    $other = Fx::client($this->device->user, 'Another of mine');
    $row = fn (): array => array_values(MadadCall::acrossPeople()->findOrFail($this->call)->only(['client_id', 'file_version']));
    $move = fn (?Client $file) => app(LibraryOrganiser::class)->update(CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->call), ['client_id' => $file?->id]);
    sendDeal(dealBody($this->call, [dealItem(5000)]))->assertOk();

    // Filed where it is already, or only renamed: the choice stays the same one.
    $move($this->file);
    expect($row())->toBe([$this->file->id, 1]);

    $move($to === null ? null : $other);
    expect($row())->toBe([$to === null ? null : $other->id, 2]);
    // The same message once more, and a new yes on its way: for the old file, which the call has left.
    foreach ([dealBody($this->call, [dealItem(5000)]), dealBody($this->call, [dealItem(4500)], '2027-01-05T11:20:30+03:00')] as $late) {
        sendDeal($late)->assertStatus(409)->assertJsonPath('code', $to === null ? 'call_without_file' : 'file_changed');
    }
    expect(array_column(dealsOf($this->file), 'status'))->toBe(['withdrawn'])->and(dealsOf($other))->toBe([]);

    // A yes under the new choice goes where the call is now, and what is taken back needs no choice.
    if ($to !== null) {
        sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:20:40+03:00', ['file_v' => 2]))->assertOk()->assertJsonPath('version', 1);
        expect(array_column(dealsOf($other), 'status'))->toBe(['agreed'])->and(dealsOf($other)[0]['recording_id'])->toBe($this->call);
        sendDeal(dealBody($this->call, [], '2027-01-05T11:20:50+03:00'))->assertOk();
        expect(array_column(dealsOf($other), 'status'))->toBe(['withdrawn']);
    }
})->with(['to another person' => 'other', 'out of the project' => null]);

it('takes nothing back in silence with half a recording', function (): void {
    sendDeal(dealBody($this->call, [dealItem()]))->assertOk();
    $columns = ['id', 'workspace_id', 'user_id', 'client_id', 'created_at'];
    foreach ($columns as $missing) {
        $half = CaptureSession::query()->withoutGlobalScopes()->whereKey($this->call)->first(array_values(array_diff($columns, [$missing])));
        expect(fn () => ProjectFacts::takeBackOfCall($half))->toThrow(LogicException::class);
    }
    expect(dealsOf($this->file)[0]['status'])->toBe('agreed');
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
    // It is no other choice, so a yes that is still on its way is saved.
    sendDeal(dealBody($call->id, [dealItem(500)], '2027-01-05T11:20:30+03:00'))->assertOk()->assertJsonPath('saved', true);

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
        'agreed no time at all' => [static fn (array $item): array => [...$item, 'version' => 0]],
        'agreed a number of times in words' => [static fn (array $item): array => [...$item, 'version' => '1']],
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
    $fields = array_keys(array_diff_key(Arr::dot($good), ['items.0.id' => 0])); // this one is not read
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

describe('one deal about points of two agreements', function (): void {
    beforeEach(function (): void {
        $logo = static fn (int $price): array => dealItem($price, ['topic' => ['id' => 'logo', 'names' => ['en' => 'Logo', 'ar' => 'الشعار', 'ur' => 'لوگو']]]);
        [$this->one, $this->two] = [dealCall($this->device, $this->file), dealCall($this->device, $this->file)];
        $this->website = sendDeal(dealBody($this->one, [dealItem(5000), dealDeposit()], '2027-01-05T11:10:00+03:00'))->assertJsonPath('version', 1)->json('agreement');
        $this->logo = sendDeal(dealBody($this->two, [$logo(900)], '2027-01-05T11:11:00+03:00'))->assertJsonPath('version', 1)->json('agreement');
        $this->say = fn (int $website, ?int $price, string $time, array $more = []) => sendDeal(dealBody($this->call, [dealItem($website), ...$price === null ? [] : [$logo($price)]], "2027-01-05T11:{$time}+03:00", $more));
        // By agreement what stands: the version that counts and its points.
        $this->stands = function (): array {
            $stands = [];
            foreach (dealsOf($this->file) as $deal) {
                if ($deal['withdrawn_at'] === null) {
                    $stands[($deal['root_id'] ?? $deal['id']) === $this->website ? 'website' : 'logo'] = [$deal['version'], ...array_column($deal['shown']['en']['points'], 1, 0)];
                }
            }

            return $stands;
        };
        expect($this->website)->not->toBe($this->logo)->and(($this->stands)())->toBe(['website' => [1, 'Website' => '5,000 SAR', 'First payment' => '50%'], 'logo' => [1, 'Logo' => '900 SAR']]);
    });

    it('gives each its next version, and the same message again writes nothing', function (): void {
        $new = ($this->say)(4500, 700, '12:00')->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 2)->json('agreement');
        $now = ['website' => [2, 'Website' => '4,500 SAR', 'First payment' => '50%'], 'logo' => [2, 'Logo' => '700 SAR']];
        expect(($this->stands)())->toBe($now)->and(dealsSaved())->toBe(4)
            ->and(DB::table('client_agreements')->where('version', 2)->orderBy('previous_id')->pluck('previous_id')->all())->toEqualCanonicalizing([$this->website, $this->logo])
            ->and(collect(dealsOf($this->file))->where('version', 2)->pluck('lines.call')->unique()->all())->toBe([$this->call]);
        ($this->say)(4500, 700, '12:00')->assertOk()->assertExactJson(['saved' => false, 'agreement' => $new, 'version' => 2]);
        ($this->say)(4500, 700, '12:30')->assertOk()->assertJsonPath('saved', false);
        expect(dealsSaved())->toBe(4);

        // One of the two changes: the other one stays the version it is.
        ($this->say)(4400, 700, '13:00')->assertOk()->assertJsonPath('saved', true)->assertJsonPath('version', 3);
        expect(($this->stands)())->toBe([...$now, 'website' => [3, 'Website' => '4,400 SAR', 'First payment' => '50%']])->and(dealsSaved())->toBe(5);
    });

    it('changes both or none', function (): void {
        $rows = fn (): array => DB::table('client_agreements')->orderBy('id')->get()->toArray();
        $before = $rows();
        $written = 0;
        Event::listen('eloquent.created: '.ClientAgreement::class, function () use (&$written): void {
            throw_if(++$written === 2, new RuntimeException('The second one breaks off.'));
        });
        Exceptions::fake();
        ($this->say)(4500, 700, '12:00')->assertServerError();
        expect($written)->toBe(2)->and($rows())->toEqual($before);
        ($this->say)(4500, 700, '12:00')->assertOk()->assertJsonPath('saved', true);
        expect(($this->stands)()['website'][0])->toBe(2)->and(($this->stands)()['logo'][0])->toBe(2);
    });

    it('takes out of each what this call does not agree any more', function (): void {
        ($this->say)(4500, 700, '12:00')->assertJsonPath('saved', true);
        // The logo is not agreed any more: what the call before said about it counts again. The website is as it was.
        $answer = ($this->say)(4500, null, '13:00')->assertOk()->assertJsonPath('saved', false)->assertJsonPath('version', 2)->json('agreement');
        expect(($this->stands)())->toBe(['website' => [2, 'Website' => '4,500 SAR', 'First payment' => '50%'], 'logo' => [1, 'Logo' => '900 SAR']])
            ->and(collect(dealsOf($this->file))->firstWhere('id', $answer)['root_id'])->toBe($this->website);
        // A relay that was started again keeps the other one by its name.
        ($this->say)(4500, 650, '14:00')->assertJsonPath('version', 3);
        ($this->say)(4300, null, '15:00', ['keeps' => [dealKept('logo', 'Logo')]])->assertOk()->assertJsonPath('saved', true);
        expect(($this->stands)())->toBe(['website' => [3, 'Website' => '4,300 SAR', 'First payment' => '50%'], 'logo' => [3, 'Logo' => '650 SAR']]);
        // Nothing of the call is left: both earlier ones count again.
        sendDeal(dealBody($this->call, [], '2027-01-05T11:16:00+03:00'))->assertOk()->assertJsonPath('saved', false);
        expect(($this->stands)())->toBe(['website' => [1, 'Website' => '5,000 SAR', 'First payment' => '50%'], 'logo' => [1, 'Logo' => '900 SAR']]);
    });

    it('leaves no old value beside the new one, and puts what is new into one of them', function (): void {
        // Both say something about the logo by now, and nobody has said a word about hosting.
        DB::table('client_agreements')->where('id', $this->logo)->update(['withdrawn_at' => now()]);
        sendDeal(dealBody($this->two, [dealItem(4900), dealItem(800, ['topic' => ['id' => 'logo', 'names' => ['en' => 'Logo', 'ar' => 'الشعار', 'ur' => 'لوگو']]])], '2027-01-05T11:12:00+03:00'))->assertJsonPath('version', 2);
        DB::table('client_agreements')->where('id', $this->logo)->update(['withdrawn_at' => null]);
        $hosting = dealItem(300, ['topic' => ['id' => 'hosting', 'names' => ['en' => 'Hosting', 'ar' => 'الاستضافة', 'ur' => 'ہوسٹنگ']]]);
        $logo = dealItem(700, ['topic' => ['id' => 'logo', 'names' => ['en' => 'Logo', 'ar' => 'الشعار', 'ur' => 'لوگو']]]);
        sendDeal(dealBody($this->call, [$logo, $hosting], '2027-01-05T11:13:00+03:00'))->assertOk()->assertJsonPath('saved', true);
        $stands = ($this->stands)();
        expect([$stands['website']['Logo'], $stands['logo']['Logo']])->toBe(['700 SAR', '700 SAR'])->and($stands['website']['Website'])->toBe('4,900 SAR')
            ->and(array_filter($stands, static fn (array $points): bool => isset($points['Hosting'])))->toHaveCount(1);
    });

    it('starts again from the top when what it kept is taken back on the website in between', function (): void {
        ($this->say)(4500, 700, '12:00')->assertJsonPath('saved', true);
        [$turns, $outside] = [0, DB::transactionLevel()];
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $done) use (&$turns, $outside): void {
            // The steps inside a turn say it too.
            if ($done->connection->transactionLevel() === $outside && ++$turns === 1) {
                DB::table('client_agreements')->where(['root_id' => $this->website, 'version' => 2])->update(['withdrawn_at' => now()]);
            }
        });
        // The logo goes and the website stays, so it asks for the locks first; then the website is gone too.
        sendDeal(dealBody($this->call, [], '2027-01-05T11:13:00+03:00', ['keeps' => [dealKept('website', 'Website')]]))
            ->assertOk()->assertJsonPath('saved', false)->assertJsonPath('version', 2);
        expect($turns)->toBe(3)
            ->and(($this->stands)())->toBe(['website' => [1, 'Website' => '5,000 SAR', 'First payment' => '50%'], 'logo' => [1, 'Logo' => '900 SAR']]);
    });

    it('locks the recordings of the other calls before the file, also when a point goes', function (): void {
        ($this->say)(4500, 700, '12:00')->assertJsonPath('saved', true);
        $locks = []; // [table, the ids it asks for], in order
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (preg_match('/^select .*? from [`"](capture_sessions|madad_calls)[`"] .*(shared \*\/|update \*\/|lock in share mode|for share|for update)$/', $query->sql, $found) === 1) {
                $locks[] = [$found[1], array_values(array_filter($query->bindings, static fn (mixed $value): bool => is_string($value) && strlen($value) === 26))];
            }
        });
        dealAsks(fn () => ($this->say)(4500, null, '13:00')->assertOk());
        // Twice from the top: the recordings, then the row of the call, then the file. Only the second time a point goes.
        expect(array_column($locks, 0))->toBe(['capture_sessions', 'madad_calls', 'capture_sessions', 'madad_calls', 'capture_sessions']);
        [[, $first], , [, $again], , [, $inside]] = $locks;
        expect($first)->toBe([$this->call])->and($again)->toEqualCanonicalizing([$this->call, $this->one, $this->two])
            ->and($inside)->not->toBe([])->and(array_diff($inside, $again))->toBe([]);
    });
});

/** @return list<string> what [$do] asks the database, in order: "table lock" for a question, "write table" for a change */
function dealAsks(Closure $do): array
{
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    // SQLite has no locks: here it writes each one as a remark, so the order can be read. MariaDB writes its own.
    if ($connection->getDriverName() === 'sqlite') {
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value): string
            {
                return $value === true ? '/* for update */' : '/* shared */';
            }
        });
    }
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if ($query->connection->transactionLevel() > 1) { // the first one is the test's own
            $sql = (string) preg_replace(['/`/', '/ (?:lock in share mode|for share)$/', '/ for update$/'], ['"', ' /* shared */', ' /* for update */'], $query->sql);
            $asked[] = (string) preg_replace(['/^select .*? from "(\w+)" .*?(?:\/\* (.+) \*\/)?$/', '/^(?:update|insert into) "(\w+)" .*$/'], ['$1 $2', 'write $1'], $sql);
        }
    });
    try {
        $do();
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    return $asked;
}

it('locks from the top down before it reads what decides', function (): void {
    sendDeal(dealBody($this->call, [dealItem(5000)]))->assertOk();
    $asked = dealAsks(fn () => sendDeal(dealBody($this->call, [dealItem(4500)], '2027-01-05T11:21:00+03:00'))->assertOk()->assertJsonPath('version', 2));
    expect(array_slice($asked, 0, 5))->toBe(['workspaces shared', 'users shared', 'capture_sessions shared', 'madad_calls for update', 'clients for update'])
        ->and(array_search('client_agreements ', $asked, true))->toBeGreaterThan(4);

    // A move has no second attempt: the same order, with the call itself and the other calls of the agreement before the file.
    sendDeal(dealBody(dealCall($this->device, $this->file), [dealDeposit()], '2027-01-05T11:21:30+03:00'))->assertOk();
    $library = app(LibraryOrganiser::class);
    $session = CaptureSession::query()->withoutGlobalScopes()->findOrFail($this->call);
    foreach ([fn () => $library->update($session, ['client_id' => null]), fn () => $library->bulk((int) $session->workspace_id, [$session->id], 'move', $this->file->id)] as $n => $move) {
        $locks = array_values(array_unique(array_filter(dealAsks($move), static fn (string $one): bool => preg_match('/ shared$| for update$/', $one) === 1)));
        expect(array_slice($locks, 0, 3))->toBe(['workspaces shared', 'users shared', 'capture_sessions for update']);
        if ($n === 0) {
            expect(array_slice($locks, 3))->toBe(['madad_calls for update', 'capture_sessions shared', 'clients for update', 'client_agreements for update', 'client_facts for update']);
        }
    }
});
