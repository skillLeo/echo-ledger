<?php

declare(strict_types=1);

use Anthropic\Client;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Device;
use App\Services\Assist\AssistAsk;
use App\Services\Assist\AssistAskAi;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistReport;
use App\Services\Assist\AssistReportAi;
use App\Services\Assist\ClaudeAssistAskAi;
use App\Services\Assist\ClaudeAssistReportAi;
use App\Services\Assist\FittingLines;
use App\Services\ClientAi\AnswerCut;
use App\Services\CredentialVault;
use App\Support\LikelyTokens;
use App\Support\NotRead;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/long_call_helpers.php';

uses(ApiClient::class);

/*
 * A long call is read whole: what was said only in its middle is in the report and in an answer about the call. What is
 * still left out is said, with its minutes.
 */

beforeEach(fn () => assistRelaySetUp());

/** All but [$cents] of the live allowance of [$device]'s person is spent. */
function longCallCentsLeft(Device $device, AssistSession $session, int $cents): void
{
    $left = app(AssistPlans::class)->left($device->workspace_id, $device->user_id, false)['cents_left'];
    AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'suggestion_id' => 'spent',
        'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer', 'cost_usd' => ($left - $cents) / 100, 'occurred_at' => now()]);
    expect(app(AssistPlans::class)->left($device->workspace_id, $device->user_id, false)['cents_left'])->toBe($cents);
}

/** [$text] without the marks that keep a number in its place in a line that is written from right to left. */
function longCallPlain(string $text): string
{
    return str_replace(["\u{2068}", "\u{2069}"], '', $text);
}

/** The console of [$device]'s person, in [$language]. */
function longCallConsole(object $test, Device $device, string $language = 'en'): void
{
    Filament::setCurrentPanel('app');
    $device->user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    $test->actingAs($device->user->fresh(), 'web');
    app()->setLocale($language);
}

/**
 * The real writer of [$class] with Anthropic answering [$text] and [$stop] at the HTTP layer; the requests are kept.
 *
 * @param  class-string  $class
 */
function longCallClaude(string $class, string $text, string $stop): object
{
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-long-call-test-0123456789');
    $body = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => $stop, 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 40, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]];
    $answer = static fn (object $ai): Client => new Client(apiKey: 'x', requestOptions: ['middleware' => [function (RequestInterface $request) use ($ai, $body): Response {
        $ai->sent[] = json_decode((string) $request->getBody(), true);

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }]]);

    return $class === ClaudeAssistReportAi::class
        ? new class(app(CredentialVault::class), $answer) extends ClaudeAssistReportAi
        {
            /** @var list<array<string, mixed>> */
            public array $sent = [];

            public function __construct(CredentialVault $vault, private readonly Closure $answer)
            {
                parent::__construct($vault);
            }

            protected function client(string $key): Client
            {
                return ($this->answer)($this);
            }
        }
    : new class(app(CredentialVault::class), $answer) extends ClaudeAssistAskAi
    {
        /** @var list<array<string, mixed>> */
        public array $sent = [];

        public function __construct(CredentialVault $vault, private readonly Closure $answer)
        {
            parent::__construct($vault);
        }

        protected function client(string $key): Client
        {
            return ($this->answer)($this);
        }
    };
}

describe('a call of two hours', function () {
    it('is read whole for its report: the price, the date and the "not" of the middle are in it', function (string $language) {
        $ai = longCallReportAi($language);
        $session = longCallSession(assistPerson('pro'), $language, 120);

        $report = app(AssistReport::class)->make($session, null);

        expect($report['ai']['status'])->toBe('ready')
            ->and($ai->inputs[0]['transcript'])->toHaveCount(1500)
            ->and($report)->not->toHaveKey('not_read');
        foreach (LONG_CALL_MIDDLE[$language] as $said) {
            expect($report['summary'])->toContain($said);
        }
    })->with(['English' => 'en', 'Urdu' => 'ur', 'Arabic' => 'ar']);

    it('is read whole for a question about it: the answer names the moments in the middle', function (string $language) {
        $ai = longCallAskAi($language);
        $device = assistPerson('pro');
        $session = longCallSession($device, $language, 120);

        $answer = $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$session->id}/ask", ['question' => 'Did we agree on a price?'])->assertOk()->json();

        expect($ai->inputs[0]['lines'])->toHaveCount(1500)
            // The shape that the apps read: nothing more when nothing was left out.
            ->and(array_keys($answer))->toBe(['answer', 'citations'])
            ->and(array_column($answer['citations'], 'text'))->toBe(LONG_CALL_MIDDLE[$language])
            ->and(array_column($answer['citations'], 'at_ms'))->toBe([3_600_000, 3_609_600, 3_619_200]);
        foreach (LONG_CALL_MIDDLE[$language] as $said) {
            expect($answer['answer'])->toContain($said);
        }
    })->with(['English' => 'en', 'Urdu' => 'ur', 'Arabic' => 'ar']);
});

describe('a call that is longer than what can be read', function () {
    it('costs at most 30 cents for its report, and the report says which minutes were not read', function (string $language, int $minutes) {
        $ai = longCallReportAi($language);
        $session = longCallSession(assistPerson('personal'), $language, $minutes);

        $report = app(AssistReport::class)->make($session, null);

        // What it reads at $2 a million tokens, and a usual answer of 4,000 tokens at $10.
        $read = LikelyTokens::of($ai->promptText($ai->inputs[0]), $language) + 2500;
        expect(($read * 2 + 4000 * 10) / 10_000)->toBeLessThanOrEqual(30.0)->toBeGreaterThan(28.0);
        [$part] = $report['not_read']['parts'];
        $kept = array_values(array_filter($ai->inputs[0]['transcript'], fn (string $line): bool => str_starts_with($line, '[') && ! str_contains($line, 'left out')));
        expect($report['not_read']['parts'])->toHaveCount(1)
            ->and($report['not_read']['of_ms'])->toBe((int) ($minutes * 12.5 - 1) * 4800 + 4600)
            ->and($report['not_read']['ms'])->toBe($part['to_ms'] - $part['from_ms'])
            // Exactly the lines that are missing between the two ends.
            ->and(count($kept) + ($part['to_ms'] - $part['from_ms'] + 200) / 4800)->toEqual($minutes * 12.5)
            ->and($ai->inputs[0]['not_read'])->toBe('Minutes '.intdiv($part['from_ms'], 60_000).' to '.intdiv($part['to_ms'], 60_000).' were not read.')
            ->and($report['summary'])->toBe('No price was agreed.');
    })->with(['three hours in Urdu' => ['ur', 180], 'five hours in English' => ['en', 300], 'five hours in Arabic' => ['ar', 300]]);

    it('never reads less than a report always read, however long the call is', function () {
        // Six hours in Urdu: the questions with their answers alone fill what a report may read.
        $ai = longCallReportAi('ur');
        $session = longCallSession(assistPerson('personal'), 'ur', 360);

        $report = app(AssistReport::class)->make($session, null);

        $letters = mb_strlen(implode("\n", $ai->inputs[0]['transcript']));
        expect($letters)->toBeGreaterThan(59_000)->toBeLessThan(60_200)
            ->and(intdiv($report['not_read']['parts'][0]['from_ms'], 60_000))->toBeGreaterThan(30)
            ->and(intdiv($report['not_read']['parts'][0]['to_ms'], 60_000))->toBeLessThan(330);
    });

    it('shows the minutes on the report\'s page, in English and in Urdu, and in the download', function () {
        longCallReportAi('en');
        $device = assistPerson('pro');
        $session = longCallSession($device, 'en', 120);
        config(['assist.report.transcript_chars' => 60000]);
        $report = app(AssistReport::class)->make($session, null);
        $session->forceFill(['report' => $report, 'report_status' => 'ready'])->save();
        [$from, $to] = [intdiv($report['not_read']['parts'][0]['from_ms'], 60_000), intdiv($report['not_read']['parts'][0]['to_ms'], 60_000)];
        expect($from)->toBeBetween(25, 33)->and($to)->toBeBetween(87, 95);

        longCallConsole($this, $device);
        $page = Livewire::test(AssistReportPage::class, ['session' => $session->id])->assertSee("Minutes {$from} to {$to} were not read.")->assertSee('What was said there can be missing from this report.');
        $file = $page->callAction('download')->assertFileDownloaded()->effects['download']['content'];
        expect(base64_decode($file))->toContain("**Minutes {$from} to {$to} were not read.** What was said there can be missing from this report.");

        longCallConsole($this, $device, 'ur');
        expect(longCallPlain(Livewire::test(AssistReportPage::class, ['session' => $session->id])->html()))->toContain("منٹ {$from} سے {$to} تک نہیں پڑھے گئے۔")
            ->toContain('وہاں جو کہا گیا، ممکن ہے وہ اس رپورٹ میں نہ ہو۔')->not->toContain('were not read')->not->toContain('What was said there');
    });

    it('says nothing of it for a call that was read whole, and for a report that was made before', function () {
        longCallReportAi('en');
        $device = assistPerson('pro');
        $session = longCallSession($device, 'en', 30);
        $report = app(AssistReport::class)->make($session, null);
        $session->forceFill(['report' => $report, 'report_status' => 'ready'])->save();
        longCallConsole($this, $device);

        expect($report)->not->toHaveKey('not_read');
        Livewire::test(AssistReportPage::class, ['session' => $session->id])->assertDontSee('not read')->assertDontSeeHtml('data-not-read');
    });

    it('keeps the minutes when the report is made again without a new answer', function () {
        longCallReportAi('en');
        $session = longCallSession(assistPerson('pro'), 'en', 120);
        config(['assist.report.transcript_chars' => 60000]);
        $first = app(AssistReport::class)->make($session, null);
        config(['assist.report.max_runs' => 1]);

        $again = app(AssistReport::class)->make($session->fresh(), $first);
        expect($again['summary'])->toBe($first['summary'])->and($again['not_read'])->toBe($first['not_read']);
    });

    it('says the minutes in an answer: as a field, in the text that the apps show, and on the page', function () {
        $ai = longCallAskAi('en');
        $device = assistPerson('pro');
        $session = longCallSession($device, 'en', 120);
        config(['assist.ask.transcript_chars' => 40000]);

        $answer = $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$session->id}/ask", ['question' => 'Did we agree on a price?'])->assertOk()->json();

        [$from, $to] = [intdiv($answer['not_read']['parts'][0]['from_ms'], 60_000), intdiv($answer['not_read']['parts'][0]['to_ms'], 60_000)];
        expect($from)->toBeBetween(15, 20)->and($to)->toBeBetween(100, 104)
            ->and(array_keys($answer))->toBe(['answer', 'citations', 'not_read'])
            ->and($answer['answer'])->toBe("No, you did not.\n\nMinutes {$from} to {$to} were not read.")
            ->and($ai->inputs[0]['not_read'])->toBe("Minutes {$from} to {$to} were not read.");

        longCallConsole($this, $device, 'ur');
        $page = Livewire::test(AssistReportPage::class, ['session' => $session->id])->callAction('ask', ['question' => 'Did we agree on a date?'])->assertHasNoActionErrors();
        expect(longCallPlain($page->html()))->toContain("منٹ {$from} سے {$to} تک نہیں پڑھے گئے۔")->not->toContain('were not read')
            ->and(substr_count($page->html(), 'data-not-read'))->toBe(1);
    });
});

it('sets aside for a question what it really costs, also above the price for long requests', function (string $language, int $minutes, int $atLeast) {
    $held = null;
    app()->instance(AssistAskAi::class, new class($held) implements AssistAskAi
    {
        public function __construct(private mixed &$held) {}

        public function promptText(array $input): string
        {
            return (string) json_encode($input, JSON_UNESCAPED_UNICODE);
        }

        public function ask(array $input): array
        {
            $this->held = [100 * (float) AssistUsage::query()->where('kind', 'ask')->sole()->cost_usd, LikelyTokens::of($this->promptText($input))];

            return ['data' => ['answer' => 'Yes.', 'lines' => []], 'model' => 'claude-haiku-5-5', 'tokens' => ['input' => 1, 'cached' => 0, 'written' => 0, 'output' => 1]];
        }
    });
    app(AssistAsk::class)->ask(longCallSession(assistPerson('personal'), $language, $minutes), 'What did we agree on?');

    [$cents, $tokens] = $held;
    // $0.10 a million tokens, and five times as much above 100,000; and an answer of 400.
    $real = $tokens > 100_000 ? ($tokens * 0.5 + 400 * 2.5) / 10_000 : ($tokens * 0.1 + 400 * 0.5) / 10_000;
    expect($cents)->toBeGreaterThanOrEqual($real)->toBeGreaterThanOrEqual($atLeast);
})->with(['three hours in English' => ['en', 180, 1], '3 h 20 in English' => ['en', 200, 6], 'four hours in English' => ['en', 240, 7], 'two hours in Urdu' => ['ur', 120, 1]]);

describe('the room for the answer of a report', function () {
    it('grows with a call of more than an hour, as far as the 30 cents go', function () {
        $ai = longCallReportAi('en');
        $session = longCallSession(assistPerson('pro'), 'en', 120);

        app(AssistReport::class)->make($session, null);

        $read = LikelyTokens::of($ai->promptText($ai->inputs[0]), 'en') + 2600;
        expect($ai->inputs[0]['answer_room'])->toBe(12_000)->and(($read * 2 + 12_000 * 10) / 10_000)->toBeLessThan(30.0)
            ->and($ai->inputs[0])->not->toHaveKey('short_form');
    });

    it('stays as it was where the reading leaves no more, and then a shorter form is asked for', function () {
        $ai = longCallReportAi('ur');
        $session = longCallSession(assistPerson('pro'), 'ur', 120);

        app(AssistReport::class)->make($session, null);
        expect($ai->inputs[0]['answer_room'])->toBe(6000)->and($ai->inputs[0]['short_form'])->toBeTrue();
    });

    it('changes nothing for a call of up to an hour', function () {
        $ai = longCallReportAi('ur');
        app(AssistReport::class)->make(longCallSession(assistPerson('pro'), 'ur', 60), null);

        expect($ai->inputs[0])->not->toHaveKey('answer_room')->not->toHaveKey('short_form');
    });

    it('is what the AI may write, and what is set aside for it', function () {
        $ai = longCallClaude(ClaudeAssistReportAi::class, '{"summary":"ok"}', 'end_turn');
        $ai->write(['questions' => []]);
        $ai->write(['questions' => [], 'answer_room' => 9000, 'short_form' => true]);

        [$usual, $long] = $ai->sent;
        expect($usual['max_tokens'])->toBe(6000)->and($long['max_tokens'])->toBe(9000)
            ->and($usual['system'][0]['text'])->not->toContain('little room')->and($long['system'][0]['text'])->toStartWith($usual['system'][0]['text'])->toContain('little room')
            // Ours alone: the AI reads the call, not our sums.
            ->and($long['messages'])->toBe($usual['messages']);

        $session = longCallSession(assistPerson('pro'), 'en', 120);
        $held = null;
        app()->instance(AssistReportAi::class, new class($held) implements AssistReportAi
        {
            public function __construct(private mixed &$held) {}

            public function promptText(array $input): string
            {
                return (string) json_encode($input, JSON_UNESCAPED_UNICODE);
            }

            public function write(array $input): array
            {
                $this->held = [(float) AssistUsage::query()->where('kind', 'report')->sole()->cost_usd, AssistReport::worstCaseCentsOf('claude-sonnet-5-5', 12_000, $this->promptText($input))];

                return ['data' => ['summary' => 'ok'], 'model' => 'claude-sonnet-5-5', 'tokens' => ['input' => 1, 'cached' => 0, 'written' => 0, 'output' => 1]];
            }
        });
        app(AssistReport::class)->make($session, null);
        expect($held[0])->toBe($held[1] / 100);
    });
});

describe('with little left of the month\'s allowance', function () {
    it('makes the report from the start and the end, and says so, where the whole call does not fit any more', function () {
        $ai = longCallReportAi('ur');
        $device = assistPerson('pro');
        $session = longCallSession($device, 'ur', 120);
        longCallCentsLeft($device, $session, 33);

        $report = app(AssistReport::class)->make($session, null);

        // As many letters as a report read before: nobody loses a report that they got until now.
        expect($report['ai']['status'])->toBe('ready')
            ->and(mb_strlen(implode("\n", $ai->inputs[0]['transcript'])))->toBeLessThan(60_200)->toBeGreaterThan(59_000)
            ->and($report['not_read']['parts'])->toHaveCount(1)
            ->and(AssistUsage::query()->where('kind', 'report')->count())->toBe(1);
    });

    it('gives up the longer answer before it gives up a minute of the call', function () {
        $ai = longCallReportAi('en');
        $device = assistPerson('pro');
        $session = longCallSession($device, 'en', 120);
        app(AssistReport::class)->make($session, null);
        $whole = AssistReport::worstCaseCentsOf('claude-sonnet-5-5', 12_000, $ai->promptText($ai->inputs[0]));
        longCallCentsLeft($device, $session, $whole - 1);

        $report = app(AssistReport::class)->make($session, null);
        expect($ai->inputs[1]['answer_room'])->toBe(6000)->and($ai->inputs[1]['transcript'])->toHaveCount(1500)->and($report)->not->toHaveKey('not_read');
    });

    it('asks nothing when not even that fits', function () {
        $ai = longCallReportAi('ur');
        $device = assistPerson('pro');
        $session = longCallSession($device, 'ur', 120);
        longCallCentsLeft($device, $session, 12);

        expect(app(AssistReport::class)->make($session, null)['ai'])->toBe(['status' => 'skipped', 'reason' => 'budget', 'model' => null, 'runs' => 0])
            ->and($ai->inputs)->toBe([])->and(AssistUsage::query()->where('kind', 'report')->count())->toBe(0);
    });

    it('answers a question from the start and the end, and says so', function () {
        $ai = longCallAskAi('ur');
        $device = assistPerson('pro');
        $session = longCallSession($device, 'ur', 120);
        longCallCentsLeft($device, $session, 1);

        $answer = $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$session->id}/ask", ['question' => 'Did we agree on a price?'])->assertOk()->json();
        expect($ai->inputs)->toHaveCount(1)->and(count($ai->inputs[0]['lines']))->toBeLessThan(600)
            ->and($answer['not_read']['parts'])->toHaveCount(1)->and($answer['answer'])->toContain('were not read.');
    });
});

describe('an answer that stops at its own limit', function () {
    it('is no answer: the person is told that it was not finished, and it is paid', function (string $stop) {
        $device = assistPerson('pro');
        $session = longCallSession($device, 'en', 2);
        // Whole JSON, and still not the end of it.
        app()->instance(AssistAskAi::class, longCallClaude(ClaudeAssistAskAi::class, '{"answer":"You agreed on","lines":[1]}', $stop));

        $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$session->id}/ask", ['question' => 'What did we agree?'])
            ->assertStatus(502)->assertJsonPath('code', 'provider_error')->assertJsonPath('message', AnswerCut::MESSAGE);
        expect(AssistUsage::query()->where('kind', 'ask')->sole()->outcome)->toBe('done');
    })->with(['max_tokens', 'model_context_window_exceeded']);

    it('leaves the report without the AI\'s part, and the page says why', function () {
        $device = assistPerson('pro');
        $session = longCallSession($device, 'en', 2);
        app()->instance(AssistReportAi::class, longCallClaude(ClaudeAssistReportAi::class, '{"summary":"You agreed on"}', 'max_tokens'));

        $report = app(AssistReport::class)->make($session, null);
        expect($report['ai'])->toBe(['status' => 'failed', 'reason' => 'unavailable', 'model' => null, 'runs' => 1, 'cut' => true])->and($report['summary'])->toBeNull();

        $session->forceFill(['report' => $report, 'report_status' => 'ready'])->save();
        longCallConsole($this, $device);
        Livewire::test(AssistReportPage::class, ['session' => $session->id])->assertSee('The AI did not finish its part of this report')->assertDontSee('The AI could not write its part');
    });
});

it('tells the AI to conclude nothing from the minutes it was not given, and only then', function (string $class, array $input) {
    $ai = longCallClaude($class, '{"summary":"ok","answer":"ok","lines":[]}', 'end_turn');
    $send = fn (array $input) => $ai instanceof ClaudeAssistReportAi ? $ai->write($input) : $ai->ask($input);
    $send($input);
    $send([...$input, 'not_read' => 'Minutes 30 to 91 were not read.']);

    [$whole, $cut] = array_column(array_map(fn (array $sent): array => $sent['system'][0], $ai->sent), 'text');
    expect($whole)->not->toContain('not_read')
        ->and($cut)->toStartWith($whole)->toContain('"not_read" says which minutes are missing')->toContain('not agreed')
        ->and($ai->sent[1]['messages'][0]['content'])->toContain('Minutes 30 to 91 were not read.')
        // What is reserved before it is sent counts these words too.
        ->and($ai->promptText([...$input, 'not_read' => 'x']))->toContain('"not_read" says which minutes');
})->with([
    'report' => [ClaudeAssistReportAi::class, ['questions' => [], 'transcript' => []]],
    'question' => [ClaudeAssistAskAi::class, ['question' => 'x', 'lines' => []]],
]);

it('reads all lines while they fit, else the two ends in equal shares, by every measure', function () {
    $ten = array_fill(0, 10, [10, 1]);
    expect(FittingLines::read($ten, [100, 10]))->toBe(array_fill(0, 10, true))
        // Too many letters, and then too many tokens.
        ->and(array_keys(array_filter(FittingLines::read($ten, [60, 10]))))->toBe([0, 1, 2, 7, 8, 9])
        ->and(array_keys(array_filter(FittingLines::read($ten, [100, 4]))))->toBe([0, 1, 8, 9])
        // One line that fills it all: nothing is read, and that is told too.
        ->and(FittingLines::read([[500, 1]], [100, 10]))->toBe([false])
        ->and(FittingLines::read([], [100, 10]))->toBe([]);
});

it('says the other two signs in the language of the answer, and nothing without one', function (array $signs, string $en, string $roman, string $ur) {
    $answer = ['answer' => 'Yes.', 'citations' => [], ...$signs];
    expect(NotRead::said($answer, 'en')['answer'])->toBe("Yes.\n\n{$en}")->and(NotRead::said($answer, 'roman_urdu')['answer'])->toBe("Yes.\n\n{$roman}")
        ->and(longCallPlain(NotRead::said($answer, 'ur')['answer']))->toBe("Yes.\n\n{$ur}")
        ->and(NotRead::said(['answer' => 'Yes.', 'citations' => []], 'en')['answer'])->toBe('Yes.');
})->with([
    'more than one answer has room for' => [['more' => true], 'There may be more about this in the recording than one answer could look at.',
        'Ho sakta hai recording mein is bare mein aur bhi kuch ho jo ek jawab mein nahi dekha ja saka.', 'ہو سکتا ہے ریکارڈنگ میں اس بارے میں اور بھی کچھ ہو جو ایک جواب میں نہیں دیکھا جا سکا۔'],
    'a list' => [['may_be_incomplete' => true], 'This may not be complete, because the recording is very long. To check, ask about one of them, or about a part of the call.',
        'Ho sakta hai ye mukammal na ho, kyunke recording bahut lambi hai. Check karne ke liye kisi ek ke bare mein poochein, ya call ke kisi hisse ke bare mein.',
        'ہو سکتا ہے یہ مکمل نہ ہو، کیونکہ ریکارڈنگ بہت لمبی ہے۔ جانچنے کے لیے ان میں سے کسی ایک کے بارے میں پوچھیں، یا کال کے کسی حصے کے بارے میں۔'],
]);

it('names the lines that were not read, also under a long line that was', function () {
    // The line of 0 to 90 seconds was read, and so was the last one; the two between them were not.
    expect(NotRead::ofLines([[0, 90_000], [10_000, 14_000], [20_000, 24_000], [95_000, 99_000]], [true, false, false, true]))
        ->toBe(['ms' => 14_000, 'of_ms' => 99_000, 'parts' => [['from_ms' => 10_000, 'to_ms' => 24_000]]])
        // Stretches that lie over each other count once.
        ->and(NotRead::ofLines([[0, 90_000], [10_000, 14_000], [20_000, 24_000]], [false, true, false]))->toBe(['ms' => 90_000, 'of_ms' => 90_000, 'parts' => [['from_ms' => 0, 'to_ms' => 90_000]]])
        // Lines without a time are lines all the same.
        ->and(NotRead::ofLines([[0, 0], [0, 0]], [true, false]))->toBe(['ms' => 0, 'of_ms' => 0, 'parts' => [['from_ms' => 0, 'to_ms' => 0]]]);
});

it('says in words what was left out', function (array $left, string $en, string $roman, string $ur) {
    expect(NotRead::sentence($left, 'en'))->toBe($en)->and(NotRead::sentence($left, 'roman_urdu'))->toBe($roman)->and(longCallPlain(NotRead::sentence($left, 'ur')))->toBe($ur)
        ->and(NotRead::said(['answer' => 'Yes.', 'citations' => [], 'not_read' => $left], 'en')['answer'])->toBe("Yes.\n\n{$en}");
})->with(function () {
    $of = fn (array $parts): array => ['ms' => array_sum(array_map(fn (array $p): int => $p[1] - $p[0], $parts)), 'of_ms' => 7_200_000, 'parts' => array_map(fn (array $p): array => ['from_ms' => $p[0], 'to_ms' => $p[1]], $parts)];

    return [
        'one stretch' => [$of([[1_805_000, 5_490_000]]), 'Minutes 30 to 91 were not read.', 'Minute 30 se 91 tak nahi parhe gaye.', 'منٹ 30 سے 91 تک نہیں پڑھے گئے۔'],
        'less than a minute' => [$of([[300_000, 320_000]]), 'A part of minute 5 was not read.', 'Minute 5 ka kuch hissa nahi parha gaya.', 'منٹ 5 کا کچھ حصہ نہیں پڑھا گیا۔'],
        'three stretches' => [$of([[60_000, 300_000], [600_000, 610_000], [1_200_000, 7_200_000]]), 'Minutes 1 to 5, 10, 20 to 120 were not read.', 'Ye minute nahi parhe gaye: 1 se 5, 10, 20 se 120.', 'یہ منٹ نہیں پڑھے گئے: 1 سے 5، 10، 20 سے 120۔'],
        'five stretches' => [$of([[0, 600_000], [900_000, 1_500_000], [1_800_000, 2_400_000], [3_000_000, 3_600_000], [4_200_000, 4_800_000]]), 'About 50 of the 120 minutes were not read.', '120 mein se taqreeban 50 minute nahi parhe gaye.', '120 میں سے تقریباً 50 منٹ نہیں پڑھے گئے۔'],
        'several recordings' => [['ms' => 12_660_000, 'of_ms' => 12_900_000, 'parts' => [], 'recordings' => 14, 'recordings_read' => 3, 'older_recordings' => 23, 'memory_lines' => 35],
            'This answer is made from 3 of 14 recordings, about 4 of 215 minutes. Older recordings that were not searched: 23. Oldest memory lines that were not read: 35.',
            'Ye jawab 14 mein se 3 recordings se bana hai, 215 mein se taqreeban 4 minute. Purani recordings jin mein nahi dhoonda gaya: 23. Memory ki sab se purani lines jo nahi parhi gayin: 35.',
            'یہ جواب 14 میں سے 3 ریکارڈنگز سے بنا ہے، 215 میں سے تقریباً 4 منٹ۔ پرانی ریکارڈنگز جن میں تلاش نہیں ہوئی: 23۔ یادداشت کی سب سے پرانی سطریں جو نہیں پڑھی گئیں: 35۔'],
    ];
});
