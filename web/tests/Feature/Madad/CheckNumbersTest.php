<?php

declare(strict_types=1);

use App\Models\Device;
use App\Models\MadadCall;
use App\Models\MadadCheckNumber;
use App\Models\UsageLedgerEntry;
use App\Services\Madad\CallNumbers;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What the relay sends about the cards of a call (docs/MADAD_API.md, "MM-07a"): the lists `checks` and `quiet` of a part.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class);

const CHECKS_MARKER = 'QAMARSECRET';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-03-10 09:00:00', 'UTC')); // a Wednesday
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    $this->device = Fx::device();
    callChecksFor($this->device);
    $this->call = checksCall($this->device);
});

/** A call of [$device] whose ticket still runs. */
function checksCall(Device $device): string
{
    $session = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id]);
    MadadCall::query()->create(['capture_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'tickets' => 1,
        'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes(10)]);

    return $session->id;
}

/** @return array<string, mixed> one row as the relay sends it */
function checkRow(int $check, array $counts, string $language = 'ar-AE'): array
{
    return ['language' => $language, 'check' => $check, ...$counts];
}

/** @param  array<string, mixed>  $lists */
function sendChecks(string $call, int $part, array $lists): TestResponse
{
    return callQuestion('POST', '/api/internal/madad/calls/numbers', (string) json_encode(['call' => $call, 'part' => $part, ...$lists]));
}

/** @return array<string, int> */
function checkCounts(int $check, string $language = 'ar-AE'): array
{
    return collect(MadadCheckNumber::query()->where(['check' => $check, 'language' => $language])->sole()->getAttributes())->except(['id', 'week', 'language', 'check'])->map(fn (mixed $count): int => (int) $count)->all();
}

it('counts what people did with the cards, and what held cards back, in the week of the call', function (): void {
    sendChecks($this->call, 1, [
        'checks' => [checkRow(1, ['shown' => 2, 'wrong' => 1, 'answered' => 1]), checkRow(4, ['shown' => 1, 'closed' => 1], 'ur'), checkRow(1, ['shown' => 1, 'expired' => 1])],
        'quiet' => [['language' => 'ar-AE', 'check' => 1, 'rule' => 'part_or_change', 'times' => 3], ['language' => 'ar-AE', 'check' => 0, 'rule' => 'year', 'times' => 2]],
    ])->assertOk()->assertExactJson(['counted' => true]);
    sendChecks($this->call, 2, ['checks' => [checkRow(1, ['not_important' => 1, 'taken_back' => 2])], 'quiet' => [['language' => 'ar-AE', 'check' => 1, 'rule' => 'part_or_change', 'times' => 1]]])->assertOk();

    expect(checkCounts(1))->toBe(['calls' => 1, 'calls_wrong' => 1, 'shown' => 3, 'not_important' => 1, 'wrong' => 1, 'closed' => 0, 'answered' => 1, 'expired' => 1, 'taken_back' => 2])
        ->and(checkCounts(4, 'ur'))->toMatchArray(['calls' => 1, 'calls_wrong' => 0, 'shown' => 1, 'closed' => 1])
        ->and(MadadCheckNumber::query()->pluck('week')->map->toDateString()->unique()->all())->toBe(['2027-03-08'])
        ->and(DB::table('madad_quiet_numbers')->orderBy('check')->get(['week', 'language', 'check', 'rule', 'times'])->map(fn ($r): array => array_values((array) $r))->all())
        ->toEqual([['2027-03-08', 'ar-AE', 0, 'year', 2], ['2027-03-08', 'ar-AE', 1, 'part_or_change', 4]]);
});

it('counts a part once, however often it comes', function (): void {
    $lists = ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])], 'quiet' => [['language' => 'ur', 'check' => 0, 'rule' => 'range', 'times' => 5]]];
    sendChecks($this->call, 1, $lists)->assertExactJson(['counted' => true]);
    sendChecks($this->call, 1, $lists)->assertOk()->assertExactJson(['counted' => false]);

    expect(checkCounts(1))->toMatchArray(['shown' => 1, 'wrong' => 1, 'calls_wrong' => 1])->and((int) DB::table('madad_quiet_numbers')->sole()->times)->toBe(5);
});

it('leaves a part to the other request when it comes twice at the same moment', function (): void {
    $other = true;
    UsageLedgerEntry::creating(function (UsageLedgerEntry $entry) use (&$other): void {
        if ($other) {
            $other = false;
            $entry->replicate()->saveQuietly();
        }
    });
    sendChecks($this->call, 1, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])]])->assertOk()->assertExactJson(['counted' => false]);

    expect(MadadCheckNumber::query()->count())->toBe(0)->and(DB::table('madad_calls')->value('checks_wrong'))->toEqual(0)
        ->and(DB::table('madad_check_marks')->count())->toBe(0);
});

it('counts a call once for a check, however many parts it has, and another call again', function (): void {
    foreach ([1, 2, 3] as $part) {
        sendChecks($this->call, $part, ['checks' => [checkRow(1, ['shown' => 2, 'wrong' => 1]), checkRow(9, ['shown' => 1])]])->assertOk();
    }
    // Called wrong in a later part than it was shown in, and in another language than the first time.
    sendChecks($this->call, 4, ['checks' => [checkRow(9, ['wrong' => 1]), checkRow(1, ['shown' => 1, 'wrong' => 1], 'ur')]])->assertOk();
    expect(checkCounts(1))->toMatchArray(['calls' => 1, 'calls_wrong' => 1, 'shown' => 6, 'wrong' => 3])
        ->and(checkCounts(1, 'ur'))->toMatchArray(['calls' => 0, 'calls_wrong' => 0, 'shown' => 1, 'wrong' => 1])
        ->and(checkCounts(9))->toMatchArray(['calls' => 1, 'calls_wrong' => 1]);

    sendChecks(checksCall(Fx::device()), 1, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])]])->assertOk();
    expect(checkCounts(1))->toMatchArray(['calls' => 2, 'calls_wrong' => 2]);
});

it('counts a person once a week for a check that they call wrong, whatever number of calls they have', function (): void {
    foreach ([1, 1, 2] as $check) {
        sendChecks(checksCall($this->device), 1, ['checks' => [checkRow($check, ['shown' => 1, 'wrong' => 1])]])->assertOk();
    }
    expect(checkCounts(1))->toMatchArray(['calls' => 2, 'wrong' => 2, 'calls_wrong' => 1])->and(checkCounts(2)['calls_wrong'])->toBe(1);

    $this->travel(7)->days();
    sendChecks(checksCall($this->device), 1, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])]])->assertOk();
    expect(MadadCheckNumber::query()->where('check', 1)->orderBy('week')->pluck('calls_wrong')->all())->toEqual([1, 1]);
});

it('counts a call once that goes on into the next week', function (): void {
    foreach (['2027-03-14 23:59:00', '2027-03-15 00:01:00'] as $at => $time) {
        $this->travelTo(Carbon::parse($time, 'UTC'));
        MadadCall::acrossPeople()->whereKey($this->call)->update(['ticket_ends_at' => now()->addMinutes(10)]);
        sendChecks($this->call, $at + 1, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])]])->assertOk();
    }

    expect(MadadCheckNumber::query()->orderBy('week')->get()->map(fn (MadadCheckNumber $n): array => [$n->calls, $n->wrong, $n->calls_wrong])->all())->toEqual([[1, 1, 1], [0, 1, 0]]);
});

it('remembers who counted as a keyed hash only, until the week is over', function (): void {
    sendChecks($this->call, 1, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])]])->assertOk();
    $mark = DB::table('madad_check_marks')->sole();
    expect(Schema::getColumnListing('madad_check_marks'))->toBe(['mark', 'week'])->and(Schema::getForeignKeys('madad_check_marks'))->toBe([])
        ->and($mark->week)->toBe('2027-03-08')->and($mark->mark)->toMatch('/^[0-9a-f]{64}$/')
        // Without the server's key nobody can try out all people.
        ->and($mark->mark)->not->toBe(hash('sha256', "madad-check|{$this->device->user_id}|1|2027-03-08"));

    $midnight = collect(app(Schedule::class)->events())->sole(fn ($e): bool => $e->description === 'madad-forget-check-marks');
    expect($midnight->expression)->toBe('0 0 * * *');
    $this->travelTo(Carbon::parse('2027-03-14 00:00:00', 'UTC'));
    $midnight->run(app());
    expect(DB::table('madad_check_marks')->count())->toBe(1);
    $this->travelTo(Carbon::parse('2027-03-15 00:00:00', 'UTC'));
    $midnight->run(app());
    expect(DB::table('madad_check_marks')->count())->toBe(0)->and(checkCounts(1)['calls_wrong'])->toBe(1);
});

it('forgets in the call itself what was called wrong, as soon as no part of it can come any more', function (): void {
    // At 10:10 of the next day the last ticket of the one call ended 25 hours ago, that of the other 23 hours ago.
    $other = checksCall(Fx::device());
    MadadCall::acrossPeople()->whereKey($other)->update(['ticket_ends_at' => now()->addMinutes(130)]);
    foreach ([$this->call, $other] as $call) {
        sendChecks($call, 1, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1]), checkRow(4, ['shown' => 1])]])->assertOk();
    }
    $row = fn (string $call): array => (array) DB::table('madad_calls')->where('capture_session_id', $call)->sole(['checks_came', 'checks_wrong', 'updated_at']);
    $counts = fn (): array => DB::table('madad_check_numbers')->orderBy('id')->get()->map(fn (stdClass $n): array => (array) $n)->all();
    [$before, $counted] = [$row($this->call), $counts()];
    expect($before)->toMatchArray(['checks_came' => 9, 'checks_wrong' => 1])->and($row($other))->toMatchArray(['checks_came' => 9, 'checks_wrong' => 1]);

    $this->travelTo(Carbon::parse('2027-03-11 10:10:00', 'UTC'));
    collect(app(Schedule::class)->events())->sole(fn ($e): bool => $e->description === 'madad-forget-check-marks')->run(app());

    expect($row($this->call))->toEqual(['checks_came' => 0, 'checks_wrong' => 0, 'updated_at' => $before['updated_at']])
        ->and($row($other))->toMatchArray(['checks_came' => 9, 'checks_wrong' => 1])->and($counts())->toBe($counted);
    // Nothing is counted twice for it: a part of the first call is refused by now.
    sendChecks($this->call, 2, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])]])->assertNotFound();
    expect($counts())->toBe($counted);
});

it('counts at most three "wrong" of a check in one part, over all its rows', function (): void {
    sendChecks($this->call, 1, ['checks' => [checkRow(1, ['shown' => 9, 'wrong' => 2]), checkRow(1, ['wrong' => 7], 'ur'), checkRow(2, ['shown' => 1, 'wrong' => 1])]])->assertOk();

    expect(checkCounts(1)['wrong'])->toBe(2)->and(checkCounts(1, 'ur')['wrong'])->toBe(1)->and(checkCounts(2)['wrong'])->toBe(1);
});

it('refuses anything but known words and whole numbers, and then counts nothing', function (array $lists): void {
    sendChecks($this->call, 1, $lists)->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    expect(MadadCheckNumber::query()->count() + DB::table('madad_quiet_numbers')->count() + UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'check 0' => [['checks' => [checkRow(0, ['shown' => 1])]]],
    'check 10' => [['checks' => [checkRow(10, ['shown' => 1])]]],
    'a check as text' => [['checks' => [['language' => 'ur', 'check' => '1', 'shown' => 1]]]],
    'a check that is true' => [['checks' => [['language' => 'ur', 'check' => true, 'shown' => 1]]]],
    'a language not on the list' => [['checks' => [checkRow(1, ['shown' => 1], 'xx')]]],
    'a number as text' => [['checks' => [checkRow(1, ['shown' => '1'])]]],
    'less than nothing' => [['checks' => [checkRow(1, ['wrong' => -1])]]],
    'more than a part can have' => [['checks' => [checkRow(1, ['shown' => 1_001])]]],
    'the server\'s own count' => [['checks' => [checkRow(1, ['calls_wrong' => 1])]]],
    'a rule not on the list' => [['quiet' => [['language' => 'ur', 'check' => 1, 'rule' => 'because', 'times' => 1]]]],
    'a rule without its check' => [['quiet' => [['language' => 'ur', 'rule' => 'year', 'times' => 1]]]],
    'too many rows' => [['checks' => array_fill(0, CallNumbers::MAX_ROWS + 1, checkRow(1, ['shown' => 1]))]],
    'nothing in it' => [['checks' => [], 'quiet' => []]],
]);

it('lets no word through, wherever it stands: not into a table, a log, an answer or an error report (D-14)', function (): void {
    Exceptions::fake();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.json_encode($e->context);
    });
    $good = ['checks' => [checkRow(1, ['shown' => 1])], 'quiet' => [['language' => 'ur', 'check' => 0, 'rule' => 'year', 'times' => 1]]];
    $fields = ['checks' => ['language', 'check', ...array_keys(CallNumbers::CARDS)], 'quiet' => ['language', 'check', 'rule', ...array_keys(CallNumbers::QUIET)]];
    $tried = [];
    foreach ($fields as $list => $names) {
        foreach ($names as $field) {
            $tried[] = array_replace_recursive($good, [$list => [[$field => CHECKS_MARKER]]]);
        }
        // As the name of a field, as a row, as the name of a row, and instead of the list.
        array_push($tried, array_replace_recursive($good, [$list => [[CHECKS_MARKER => 1]]]), [...$good, $list => [CHECKS_MARKER]], [...$good, $list => [CHECKS_MARKER => $good[$list][0]]], [...$good, $list => CHECKS_MARKER]);
    }
    foreach ($tried as $lists) {
        $answer = sendChecks($this->call, 1, $lists);
        expect($answer->status())->toBe(422)->and($answer->getContent())->not->toContain(CHECKS_MARKER);
    }
    $everything = implode("\n", array_map(fn (array $t): string => (string) json_encode(DB::table($t['name'])->get(), JSON_UNESCAPED_UNICODE), Schema::getTables(Schema::getCurrentSchemaListing())));

    expect($tried)->toHaveCount(9 + 4 + 4 + 4)->and($everything)->not->toContain(CHECKS_MARKER)->and(implode("\n", $logged))->not->toContain(CHECKS_MARKER);
    Exceptions::assertNothingReported();
    sendChecks($this->call, 1, $good)->assertOk()->assertExactJson(['counted' => true]);
});

it('has no column that leads to a person, a workspace, a device or a call, and none that says when', function (): void {
    expect(Schema::getColumnListing('madad_check_numbers'))->toBe(['id', 'week', 'language', 'check', 'calls', 'calls_wrong', ...array_keys(CallNumbers::CARDS)])
        ->and(Schema::getColumnListing('madad_quiet_numbers'))->toBe(['id', 'week', 'language', 'check', 'rule', 'times'])
        ->and(Schema::getForeignKeys('madad_check_numbers'))->toBe([])->and(Schema::getForeignKeys('madad_quiet_numbers'))->toBe([]);

    sendChecks($this->call, 1, ['checks' => [checkRow(1, ['shown' => 1, 'wrong' => 1])], 'quiet' => [['language' => 'ur', 'check' => 1, 'rule' => 'year', 'times' => 1]]])->assertOk();
    $kept = strtolower((string) json_encode([DB::table('madad_check_numbers')->get(), DB::table('madad_quiet_numbers')->get()]));
    expect($kept)->not->toContain($this->call)->not->toContain(strtolower((string) $this->device->id))->not->toContain('09:00');
});

it('takes every rule the checks have today, for one that is missing would cost a part its money', function (): void {
    $rules = ['not_the_whole_value', 'not_now', 'word_of_another_topic', 'not', 'number_of_an_unknown_kind', 'range', 'roughly', 'two_meanings', 'year', 'beside_a_phone_number',
        'part_or_change', 'several_values', 'day_not_meant', 'day_off_only_for_banks', 'day_off_said_by_themselves', 'day_off_is_on_a_card', 'word_told_before'];
    sendChecks($this->call, 1, ['quiet' => array_map(fn (string $rule): array => ['language' => 'ur', 'check' => 0, 'rule' => $rule, 'times' => 1], $rules)])->assertOk()->assertExactJson(['counted' => true]);

    expect(DB::table('madad_quiet_numbers')->pluck('rule')->all())->toEqualCanonicalizing($rules);
});

it('knows every rule and every check by a name for the page, short enough for its column', function (): void {
    expect(array_keys(config('madad.MM-07a.checks')))->toBe(range(1, 9))
        ->and(max(array_map(strlen(...), array_keys(config('madad.MM-07a.rules')))))->toBeLessThanOrEqual(32)
        ->and(array_filter(config('madad.MM-07a.rules'), fn (string $name): bool => trim($name) === ''))->toBe([]);
});
