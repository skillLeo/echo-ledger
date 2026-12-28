<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\MadadNumber;
use App\Models\MadadScreenNumber;
use App\Models\UsageLedgerEntry;
use App\Services\Madad\CallNumbers;
use App\Services\Madad\CallTicket;
use App\Services\Madad\ExactShare;
use App\Services\Usage\UsageBreakdown;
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
| The weekly numbers of the calls (docs/MADAD_API.md, "MA-13a"): what the relay may send, that it counts once, that the money
| is booked with it, and that nothing but known words and whole numbers gets in.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class);

const NUMBERS_MARKER = 'QAMARSECRET';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-03-10 09:00:00', 'UTC')); // a Wednesday
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    $this->device = Fx::device();
    callChecksFor($this->device);
    $this->call = numbersCall($this->device);
});

/** A call of [$device] whose ticket runs for [$minutes] more minutes. */
function numbersCall(Device $device, int $minutes = 10): string
{
    $session = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id]);
    MadadCall::query()->create(['capture_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'tickets' => 1,
        'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes($minutes)]);

    return $session->id;
}

/** One row as the relay sends it. */
function numbersRow(array $more = []): array
{
    return [...['language' => 'ar-AE', 'engine' => 'mai-2.5', 'job' => 'ear2', 'asked' => 10, 'right' => 8, 'wrong' => 1, 'tries' => 9, 'no_timeout' => 1,
        'within_1200' => 5, 'within_2500' => 7, 'within_6000' => 8, 'sound_ms' => 60_000, 'cost_micro_usd' => 6_000], ...$more];
}

/** @param  array<string, mixed>|string  $body */
function sendNumbers(array|string $body): TestResponse
{
    return callQuestion('POST', '/api/internal/madad/calls/numbers', is_string($body) ? $body : (string) json_encode($body));
}

/** Everything the database holds, as one text. */
function numbersDatabase(): string
{
    return implode("\n", array_map(fn (array $t): string => (string) json_encode(DB::table($t['name'])->get(), JSON_UNESCAPED_UNICODE), Schema::getTables(Schema::getCurrentSchemaListing())));
}

it('counts a part in its week and books its money to the person whose call it is', function (): void {
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [
        numbersRow(), numbersRow(['asked' => 5, 'right' => 5, 'wrong' => 0]), // the same row twice in one part is added up
        numbersRow(['language' => 'ur', 'engine' => 'gemini-3.8-flash', 'job' => 'judge', 'cost_micro_usd' => 1_234]),
        numbersRow(['language' => 'ur', 'engine' => 'soniox-rt-v6', 'job' => 'ear1', 'cost_micro_usd' => 0]),
    ], 'screen' => [['language' => 'ur', 'clear' => 7, 'marked' => 1, 'red_lines' => 2, 'red_gone_6000' => 1, 'speech_ms' => 120_000]]])
        ->assertOk()->assertExactJson(['counted' => true])->assertHeader('Cache-Control', 'no-store, private');
    sendNumbers(['call' => $this->call, 'part' => 2, 'rows' => [numbersRow()]])->assertOk()->assertExactJson(['counted' => true]);

    $emirati = MadadNumber::query()->where('language', 'ar-AE')->sole();
    expect($emirati->week->toDateString())->toBe('2027-03-08')
        ->and([$emirati->asked, $emirati->right, $emirati->wrong, $emirati->tries, $emirati->no_timeout, $emirati->within_1200, $emirati->sound_ms, $emirati->cost_micro_usd])
        ->toBe([25, 21, 2, 27, 3, 15, 180_000, 18_000])
        ->and(MadadNumber::query()->count())->toBe(3)
        ->and(MadadScreenNumber::query()->sole()->only(['language', 'clear', 'marked', 'question', 'red_lines', 'red_gone_6000', 'speech_ms']))
        ->toBe(['language' => 'ur', 'clear' => 7, 'marked' => 1, 'question' => 0, 'red_lines' => 2, 'red_gone_6000' => 1, 'speech_ms' => 120_000]);

    // One row for each company that is paid, none for the one that was free.
    $booked = UsageLedgerEntry::query()->withoutGlobalScopes()->orderBy('report_id')->get();
    expect($booked->map(fn (UsageLedgerEntry $e): array => [$e->report_id, $e->provider, $e->model, (float) $e->cost_usd, $e->duration_ms])->all())->toBe([
        ["checks/{$this->call}/1", 'azure_mai', 'mai-2.5', 0.012, 120_000], ["checks/{$this->call}/1/2", 'gemini', 'gemini-3.8-flash', 0.001234, 60_000],
        ["checks/{$this->call}/2", 'azure_mai', 'mai-2.5', 0.006, 60_000],
    ]);
    foreach ($booked as $entry) {
        expect($entry->only(['user_id', 'workspace_id', 'device_id', 'capture_session_id', 'use_case', 'billed_ms', 'billable']))->toBe(['user_id' => $this->device->user_id,
            'workspace_id' => $this->device->workspace_id, 'device_id' => $this->device->id, 'capture_session_id' => $this->call, 'use_case' => CallTicket::USE_CASE, 'billed_ms' => 0, 'billable' => true]);
    }
});

it('counts and books a part once, however often it comes', function (): void {
    $part = ['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()]];
    sendNumbers($part)->assertExactJson(['counted' => true]);
    sendNumbers($part)->assertOk()->assertExactJson(['counted' => false]);
    // The same part with other numbers, or with the id in capitals, is still the same part.
    sendNumbers(['call' => strtoupper($this->call), 'part' => 1, 'rows' => [numbersRow(['asked' => 99, 'cost_micro_usd' => 99])]])->assertOk()->assertExactJson(['counted' => false]);

    expect(MadadNumber::query()->sole()->asked)->toBe(10)->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('counts a part without money once too', function (): void {
    $part = ['call' => $this->call, 'part' => 1, 'rows' => [], 'screen' => [['language' => 'ur', 'clear' => 3]]];
    sendNumbers($part)->assertExactJson(['counted' => true]);
    sendNumbers($part)->assertExactJson(['counted' => false]);

    expect(MadadScreenNumber::query()->sole()->clear)->toBe(3)->and((float) UsageLedgerEntry::query()->withoutGlobalScopes()->sole()->cost_usd)->toBe(0.0);
});

it('leaves a part to the other request when it comes twice at the same moment', function (): void {
    // The other request books the part after this one looked and before it wrote.
    $other = true;
    UsageLedgerEntry::creating(function (UsageLedgerEntry $entry) use (&$other): void {
        if ($other) {
            $other = false;
            $entry->replicate()->saveQuietly();
        }
    });
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()]])->assertOk()->assertExactJson(['counted' => false]);

    expect(MadadNumber::query()->count())->toBe(0);
});

it('books nothing when it could not count, so the relay can send the part again', function (): void {
    // The second table cannot be written.
    $away = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$away): void {
        if ($away && str_contains($sql, 'madad_screen_numbers')) {
            throw new RuntimeException('The table is away.');
        }
    });
    $part = ['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()], 'screen' => [['language' => 'ur', 'clear' => 1]]];
    sendNumbers($part)->assertStatus(500);
    expect(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0)->and(MadadNumber::query()->count())->toBe(0);

    $away = false;
    sendNumbers($part)->assertOk()->assertExactJson(['counted' => true]);
});

it('takes the booked money off what the person\'s next ticket may hold', function (): void {
    $before = app(CallTicket::class)->left($this->device->user);
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [numbersRow(['cost_micro_usd' => 400_000]), numbersRow(['engine' => 'sada', 'job' => 'again', 'cost_micro_usd' => 100_000])]])->assertOk();

    expect($before)->toBe(1000)->and(app(CallTicket::class)->left($this->device->user))->toBe(950)
        ->and(app(CallTicket::class)->left(Fx::device()->user))->toBe(300);
});

it('books what a call spent before somebody turned the checks off, and nothing a day after its last ticket', function (): void {
    foreach (CALL_FLAGS as $flag) {
        madadFlag($flag, false);
    }
    $part = fn (int $no): array => ['call' => $this->call, 'part' => $no, 'rows' => [numbersRow()]];
    sendNumbers($part(1))->assertOk()->assertExactJson(['counted' => true]);
    $this->travel(12)->minutes();
    sendNumbers($part(2))->assertNotFound();

    foreach (CALL_FLAGS as $flag) {
        madadFlag($flag, true);
    }
    callChecksFor($this->device);
    sendNumbers($part(2))->assertOk();
    $this->travel(23)->hours();
    sendNumbers($part(3))->assertOk();
    $this->travel(2)->hours();
    sendNumbers($part(4))->assertNotFound();
});

it('books a call whose recording was put in the trash meanwhile', function (): void {
    DB::table('capture_sessions')->where('id', $this->call)->update(['deleted_at' => now()]);
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()]])->assertOk();

    expect(UsageLedgerEntry::query()->withoutGlobalScopes()->sole()->device_id)->toBe($this->device->id);
});

it('books what a running call spent after its recording was erased for good', function (): void {
    $before = app(CallTicket::class)->left($this->device->user);
    $part = fn (int $no): array => ['call' => $this->call, 'part' => $no, 'rows' => [numbersRow(['cost_micro_usd' => 250_000])]];
    sendNumbers($part(1))->assertOk();
    CaptureSession::acrossPeople()->findOrFail($this->call)->forceDelete();
    sendNumbers($part(2))->assertOk()->assertExactJson(['counted' => true]);
    sendNumbers($part(2))->assertOk()->assertExactJson(['counted' => false]);

    $booked = UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', "checks/{$this->call}/2")->sole();
    expect($booked->only(['user_id', 'workspace_id', 'device_id', 'capture_session_id', 'use_case', 'billable']))->toBe(['user_id' => $this->device->user_id,
        'workspace_id' => $this->device->workspace_id, 'device_id' => null, 'capture_session_id' => null, 'use_case' => CallTicket::USE_CASE, 'billable' => true])
        ->and((float) $booked->cost_usd)->toBe(0.25)
        ->and($before)->toBe(1000)->and(app(CallTicket::class)->left($this->device->user))->toBe(950)
        ->and(MadadNumber::query()->sole()->asked)->toBe(20);
});

it('takes the numbers of the jobs that are asked about no facts, and of a language that is not listed', function (string $job): void {
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [['language' => 'other', 'engine' => 'claude-sonnet-5-6', 'job' => $job, 'tries' => 3, 'within_6000' => 2, 'no_timeout' => 1, 'cost_micro_usd' => 9_000]]])
        ->assertOk()->assertExactJson(['counted' => true]);
    sendNumbers(['call' => $this->call, 'part' => 2, 'rows' => [['language' => 'other', 'engine' => 'claude-sonnet-5-6', 'job' => $job.'s', 'tries' => 1]]])->assertUnprocessable();

    $line = CallNumbers::report('2027-03-08')[0];
    expect($line['name'])->toBe('Other languages')->and($line['lines'][0])->job->toBe(config("madad.MA-13a.jobs.{$job}"))->asked->toBe(0)->tries->toBe(3)
        ->and((float) UsageLedgerEntry::query()->withoutGlobalScopes()->sole()->cost_usd)->toBe(0.009);
})->with(['checks', 'answers', 'missed']);

it('refuses anything but known words and whole numbers, and then counts nothing', function (array $change): void {
    sendNumbers(array_replace_recursive(['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()], 'screen' => [['language' => 'ur']]], $change))->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

    expect(MadadNumber::query()->count() + MadadScreenNumber::query()->count() + UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'a language not on the list' => [['rows' => [['language' => 'xx']]]],
    'an engine not on the list' => [['rows' => [['engine' => 'whisper-9']]]],
    'a job not on the list' => [['rows' => [['job' => 'ear3']]]],
    'a number as text' => [['rows' => [['asked' => '10']]]],
    'a fraction' => [['rows' => [['asked' => 10.5]]]],
    'yes' => [['rows' => [['asked' => true]]]],
    'less than nothing' => [['rows' => [['cost_micro_usd' => -1]]]],
    'too much money' => [['rows' => [['cost_micro_usd' => 5_000_001]]]],
    'a list where a number belongs' => [['rows' => [['asked' => [1]]]]],
    'more right than asked' => [['rows' => [['right' => 10]]]],
    'more answers than tries' => [['rows' => [['within_6000' => 9]]]],
    'more within 1.2 s than within 2.5 s' => [['rows' => [['within_1200' => 8]]]],
    'more wrong than checked' => [['screen' => [['clear_wrong' => 1]]]],
    'more red lines gone than there were' => [['screen' => [['red_gone_6000' => 1]]]],
    'the server\'s own count' => [['rows' => [['final_same' => 1]]]],
    'part 0' => [['part' => 0]],
    'a part as text' => [['part' => '1']],
    'a call that is no id' => [['call' => 'x']],
    'one more field' => [['who' => 'me']],
]);

it('refuses a body that is no list of rows', function (string $body): void {
    sendNumbers($body)->assertUnprocessable();
})->with(['nothing' => '', 'a text' => '"x"', 'broken' => '{"call":', 'an empty list' => '[]', 'too deep' => str_repeat('[', 20).str_repeat(']', 20)]);

it('refuses more rows than a part may have, and a part with nothing in it', function (): void {
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => array_fill(0, CallNumbers::MAX_ROWS + 1, numbersRow())])->assertUnprocessable();
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [], 'screen' => []])->assertUnprocessable();
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => array_fill(0, CallNumbers::MAX_ROWS, numbersRow())])->assertOk();
});

it('lets no word through, wherever it stands: not into a table, a log, an answer or an error report (D-14)', function (): void {
    Exceptions::fake();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.json_encode($e->context);
    });
    $good = ['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()], 'screen' => [['language' => 'ur', 'clear' => 1]]];
    $tried = 0;
    $try = function (array $body) use (&$tried): void {
        $answer = sendNumbers($body);
        expect($answer->status())->toBe(422)->and($answer->getContent())->not->toContain(NUMBERS_MARKER);
        $tried++;
    };
    foreach (array_keys($good) as $field) {
        $try([...$good, $field => NUMBERS_MARKER]);
    }
    foreach (['rows' => ['language', 'engine', 'job', ...array_keys(CallNumbers::COUNTS)], 'screen' => ['language', ...array_keys(CallNumbers::SCREEN)]] as $list => $fields) {
        foreach ($fields as $field) {
            $try(array_replace_recursive($good, [$list => [[$field => NUMBERS_MARKER]]]));
        }
        // As the name of a field, and one level deeper.
        $try(array_replace_recursive($good, [$list => [[NUMBERS_MARKER => 1]]]));
        $try([...$good, $list => [NUMBERS_MARKER]]);
        $try([...$good, $list => [NUMBERS_MARKER => $good[$list][0]]]);
    }
    $try([...$good, NUMBERS_MARKER => 1]);

    expect($tried)->toBe(4 + 3 + count(CallNumbers::COUNTS) + 1 + count(CallNumbers::SCREEN) + 6 + 1)
        ->and(numbersDatabase())->not->toContain(NUMBERS_MARKER)->and(implode("\n", $logged))->not->toContain(NUMBERS_MARKER);
    Exceptions::assertNothingReported();
    sendNumbers($good)->assertOk()->assertExactJson(['counted' => true]);
});

it('has no column that leads to a person, a workspace, a device or a call, and none that says when', function (): void {
    expect(Schema::getColumnListing('madad_numbers'))->toBe(['id', 'week', 'language', 'engine', 'job', ...array_diff(array_keys(CallNumbers::COUNTS), []), 'final_checked', 'final_same'])
        ->and(Schema::getColumnListing('madad_screen_numbers'))->toBe(['id', 'week', 'language', ...array_keys(CallNumbers::SCREEN)])
        ->and(Schema::getForeignKeys('madad_numbers'))->toBe([])->and(Schema::getForeignKeys('madad_screen_numbers'))->toBe([]);

    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()], 'screen' => [['language' => 'ur', 'clear' => 1]]])->assertOk();
    $kept = (string) json_encode([DB::table('madad_numbers')->get(), DB::table('madad_screen_numbers')->get()]);
    expect(strtolower($kept))->not->toContain($this->call)->not->toContain(strtolower((string) $this->device->id))->not->toContain('09:00');
});

it('begins a week on Monday, 00:00 UTC', function (string $moment, string $week): void {
    expect(CallNumbers::week(Carbon::parse($moment)))->toBe($week);
})->with([['2027-03-07 23:59:59 UTC', '2027-03-01'], ['2027-03-08 00:00:00 UTC', '2027-03-08'], ['2027-03-08 03:00:00 +05:00', '2027-03-01'], ['2027-01-01 12:00:00 UTC', '2026-12-28']]);

it('adds what the final hearing after the call said to the same rows', function (): void {
    sendNumbers(['call' => $this->call, 'part' => 1, 'rows' => [numbersRow()], 'screen' => [['language' => 'ar-AE', 'clear' => 9]]])->assertOk();
    CallNumbers::count([['language' => 'ar-AE', 'engine' => 'mai-2.5', 'job' => 'ear2', 'final_checked' => 9, 'final_same' => 8]], [['language' => 'ar-AE', 'clear_checked' => 9, 'clear_wrong' => 1]], now());

    expect(MadadNumber::query()->sole()->only(['asked', 'final_checked', 'final_same']))->toBe(['asked' => 10, 'final_checked' => 9, 'final_same' => 8])
        ->and(MadadScreenNumber::query()->sole()->only(['clear', 'clear_checked', 'clear_wrong']))->toBe(['clear' => 9, 'clear_checked' => 9, 'clear_wrong' => 1]);
});

it('knows every engine with its name and the company that is paid, and the breakdown of costs names the use', function (): void {
    foreach (config('madad.MA-13a.engines') as $id => $engine) {
        expect(strlen($id))->toBeLessThanOrEqual(32)->and($engine)->toHaveKeys(['name', 'provider'])->and($engine['provider'])->toMatch('/^[a-z_]{3,32}$/');
    }
    expect(max(array_map(strlen(...), array_keys(config('madad.MA-13a.languages')))))->toBeLessThanOrEqual(12)
        ->and((new ReflectionClassConstant(UsageBreakdown::class, 'USE_CASE_LABELS'))->getValue())->toHaveKey(CallTicket::USE_CASE, 'Checks during calls')->toHaveKey(CallTicket::TRANSLATOR, 'Translation during calls');
});

it('works out the exact 95% range, as the test bench does', function (int $right, int $all, float $low, float $high): void {
    expect(array_map(fn (float $p): float => round($p, 1), ExactShare::range($right, $all)))->toBe([$low, $high]);
})->with([[297, 300, 97.1, 99.8], [300, 300, 98.8, 100.0], [95, 100, 88.7, 98.4], [792, 800, 98.0, 99.6], [12, 34, 19.7, 53.5], [0, 20, 0.0, 16.8], [1, 1, 2.5, 100.0]]);

it('calls a count proven only when 95% sure that at most 1 in 100 is wrong', function (int $wrong, int $from): void {
    expect(ExactShare::proven($wrong, $from))->toBeTrue()->and(ExactShare::proven($wrong, $from - 1))->toBeFalse()
        // The page's "at most" and the gate say the same on both sides of the line.
        ->and(ExactShare::mostWrong($wrong, $from))->toBeLessThanOrEqual(1.0)->toBeGreaterThan(0.98)->and(ExactShare::mostWrong($wrong, $from - 1))->toBeGreaterThan(1.0);
})->with([[0, 299], [1, 473], [2, 628], [3, 773], [4, 913]]);

it('proves nothing with nothing', function (): void {
    expect(ExactShare::range(0, 0))->toBeNull()->and(ExactShare::mostWrong(0, 0))->toBeNull()->and(ExactShare::mostWrong(5, 5))->toBe(100.0)->and(ExactShare::proven(0, 0))->toBeFalse()->and(ExactShare::proven(5, 5))->toBeFalse()->and(ExactShare::proven(1, 350))->toBeFalse();
});
