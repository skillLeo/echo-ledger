<?php

declare(strict_types=1);

use Anthropic\Client as AnthropicClient;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Client;
use App\Models\ClientMemoryItem;
use App\Services\Assist\AssistAsk;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\AssistReport;
use App\Services\Assist\AssistReportFailed;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientAi;
use App\Services\CredentialVault;
use App\Services\Views\SaidNumbers;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';
require_once __DIR__.'/../Assist/Support/assist_helpers.php';

uses(InteractsWithDeviceApi::class);

/*
| What a model writes about a call for people to read or send: the answer of Ask, the report and the email after a call.
| Every number, price, percent, date, time and code in it was said in the call, or carries "(verify)". In the email such a
| sentence does not stand at all.
*/

describe('a sentence against the lines it names', function (): void {
    it('has the sign only when nobody said its number', function (array $lines, string $text, bool $marked, string $question = ''): void {
        $all = array_keys($lines);
        $out = (new SaidNumbers($lines, 'en', 'en', [], $question))->signed($text, [['start' => 0, 'end' => mb_strlen($text), 'lines' => $all]]);

        expect($out)->toBe($marked ? mb_substr($text, 0, -1).' (verify).' : $text);
    })->with([
        'said' => [['It is 4,500 dollars.'], 'They pay 4,500 dollars.', false],
        'said in words' => [['It is four thousand five hundred dollars.'], 'They pay $4,500.', false],
        'another price' => [['It is 4,500 dollars.'], 'They pay 5,400 dollars.', true],
        'another percent' => [['Forty percent up front.'], 'They pay 30% up front.', true],
        'another day' => [['We start on 5 March.'], 'You start on 15 March.', true],
        'no number at all' => [['It is 4,500 dollars.'], 'They agreed to the price.', false],
        'the price that was taken back' => [['It is 200 dollars... no, 300.'], 'It costs 200 dollars.', true],
        'the price that came in its place' => [['It is 200 dollars... no, 300 dollars.'], 'It costs 300 dollars.', false],
        'both, as a change' => [['It is 200 dollars... no, 300 dollars.'], 'It went from 200 dollars to 300 dollars.', false],
        'the first of two prices' => [['That is 475 a month.', 'I can do 425, last word.'], 'It is 475 a month.', true],
        'the last of two prices' => [['That is 475 a month.', 'I can do 425, last word.'], 'It is 425 a month.', false],
        'the first of two days' => [['The twenty eighth of January.', 'Fine, the twenty fifth.'], 'Delivery is on 28 January.', true],
        'the last of two days' => [['The twenty eighth of January.', 'Fine, the twenty fifth.'], 'Delivery is on 25 January.', false],
        'another weekday' => [['Let us meet on Monday.'], 'You meet on Sunday.', true],
        'the same weekday' => [['Let us meet on Monday.'], 'You meet on Monday.', false],
        'a quarter for a half' => [['Half in advance, the rest on delivery.'], 'A quarter is paid in advance.', true],
        'a number of the question' => [['We never spoke about a discount.'], 'Nobody spoke of a $500 discount.', false, 'Did I promise a $500 discount?'],
        'a sum with its parts' => [['The pages are 2,850 dollars.', 'The setup is 180 dollars.'], 'The pages are $2,850 and the setup is $180, so $3,030 in all.', false],
        'a sum alone' => [['The pages are 2,850 dollars.', 'The setup is 180 dollars.'], 'It is $3,030 in all.', true],
    ]);

    it('takes the answer that stands behind a question, and behind a short one that goes on', function (): void {
        $lines = ['Final numbers by when?', 'The 4th of March.', 'It is 300 dollars for both.', 'And the time?', 'Three months.', 'I live 90 minutes away.'];
        $signed = fn (string $text, array $named): string => (new SaidNumbers($lines, 'en', 'en'))->signed($text, [['start' => 0, 'end' => mb_strlen($text), 'lines' => $named]]);

        expect($signed('You need them by 4 March.', [0]))->toBe('You need them by 4 March.')
            ->and($signed('It takes three months.', [2]))->toBe('It takes three months.')
            ->and($signed('It takes 90 minutes.', [2]))->toBe('It takes 90 minutes (verify).');
    });

    it('is checked against the whole call when it, or a part of it with a number, names no line', function (): void {
        $check = new SaidNumbers(['It is 4,500 dollars.', 'Two people come.', 'We start on 5 March.'], 'en', 'en');
        $text = 'It is 4,500 dollars, from 5 March.';

        expect($check->signed($text))->toBe($text)
            ->and($check->signed($text, [['start' => 0, 'end' => 20, 'lines' => [0]], ['start' => 20, 'end' => 34, 'lines' => []]]))->toBe($text)
            ->and($check->signed($text, [['start' => 0, 'end' => 20, 'lines' => [0]], ['start' => 20, 'end' => 34, 'lines' => [1]]]))->toBe('It is 4,500 dollars, from 5 March (verify).');
    });

    it('puts one sign behind each sentence, in the letters of the text, and none behind one that has it', function (): void {
        $check = SaidNumbers::of(['یہ 4,500 روپے کا ہے۔'], 'ur', 'یہ 5,400 روپے کا ہے۔');

        expect($check->signed("یہ 5,400 روپے کا ہے۔ ٹھیک ہے۔\nوہ 7,000 روپے کا ہے۔"))->toBe("یہ 5,400 روپے کا ہے (تصدیق کریں)۔ ٹھیک ہے۔\nوہ 7,000 روپے کا ہے (تصدیق کریں)۔")
            ->and($check->signed('یہ 5,400 روپے کا ہے (تصدیق کریں)۔'))->toBe('یہ 5,400 روپے کا ہے (تصدیق کریں)۔')
            ->and((new SaidNumbers(['Ok.'], 'en', 'en'))->signed('Pay 700 dollars (verify). Pay 800 dollars.'))->toBe('Pay 700 dollars (verify). Pay 800 dollars (verify).');
    });

    it('takes no number the engine was not sure of, and none with a sign of its own', function (): void {
        $lines = ['It is [?fifteen] thousand dollars.', '- Decision: 7,000 dollars (verify)', 'It is 900 dollars.'];

        expect(SaidNumbers::of($lines, 'en', 'It is 15,000 dollars.')->signed('It is 15,000 dollars.'))->toBe('It is 15,000 dollars (verify).')
            ->and(SaidNumbers::of($lines, 'en', 'x')->signed('It is 7,000 dollars.'))->toBe('It is 7,000 dollars (verify).')
            ->and(SaidNumbers::of($lines, 'en', 'x')->signed('It is 900 dollars.'))->toBe('It is 900 dollars.');
    });

    it('lets advice name the money of a known number only when nobody named another one', function (array $lines, string $text, bool $marked): void {
        expect(SaidNumbers::of($lines, 'en', $text, advice: true)->signed($text) !== $text)->toBe($marked)
            // What tells what was said is not advice: there the money has to be named.
            ->and(SaidNumbers::of($lines, 'en', 'It was 300,000 rupees.')->signed('It was 300,000 rupees.') !== 'It was 300,000 rupees.')->toBe(! in_array('We pay in rupees.', $lines, true));
    })->with([
        'no money named' => [['Give a range: 250,000 to 300,000.'], 'I am looking for 300,000 rupees a month.', false],
        'the same money named' => [['Give a range: 250,000 to 300,000.', 'We pay in rupees.'], 'I am looking for 300,000 rupees a month.', false],
        'another money named' => [['Give a range: 250,000 to 300,000.', 'We pay in riyals.'], 'I am looking for 300,000 rupees a month.', true],
        'another number' => [['Give a range: 250,000 to 300,000.'], 'I am looking for 400,000 rupees a month.', true],
        'a number of another kind' => [['Give a range: 250,000 to 300,000.'], 'I can start in 3 weeks.', true],
        'no number at all' => [['Nothing here.'], 'I am looking for 300,000 rupees a month.', true],
    ]);

    it('marks every sentence with a digit when the check breaks', function (): void {
        // A line that is not there breaks the reader.
        $text = 'It is 4,500 dollars.';
        $check = new SaidNumbers(['It is 4,500 dollars.'], 'en', 'en');

        expect($check->signed($text.' They agreed.', [['start' => 0, 'end' => 40, 'lines' => [7]]]))->toBe('It is 4,500 dollars (verify). They agreed.');
    });
});

it('finds the wrong numbers of answers and reports it has never seen, and leaves the right ones alone', function (): void {
    $data = json_decode((string) file_get_contents(__DIR__.'/Support/ai_text_numbers.json'), true, flags: JSON_THROW_ON_ERROR);
    $n = ['invented' => [0, 0], 'said about something else' => [0, 0], 'right answers' => [0, 0], 'invented in a report' => [0, 0], 'right sentences of a report' => [0, 0]];
    $add = function (string $what, bool $marked) use (&$n): void {
        $n[$what][0] += (int) $marked;
        $n[$what][1]++;
    };
    foreach ($data['asks'] as $ask) {
        $call = $data['calls'][$ask['call']];
        $check = new SaidNumbers($call['lines'], $call['language'], $ask['written'], $call['speakers'], $ask['question']);
        // Each text with the lines its sentences name; the changed one moves the places behind the change.
        $signs = function (string $text) use ($ask, $check): array {
            $sources = [];
            $at = $change = 0;
            $moved = mb_strlen($text) - mb_strlen($ask['right']);
            while ($change < mb_strlen($ask['right']) && mb_substr($ask['right'], $change, 1) === mb_substr($text, $change, 1)) {
                $change++;
            }
            foreach ($ask['sentences'] as $i => $sentence) {
                $end = $at + mb_strlen($sentence);
                $sources[] = ['start' => $at > $change ? $at + $moved : $at, 'end' => $end > $change ? $end + $moved : $end, 'lines' => $ask['lines_named'][$i]];
                $at = $end + 1;
            }
            $hit = array_find($sources, fn (array $s): bool => $change >= $s['start'] && $change <= $s['end']);
            $out = $check->signed($text, $sources, SaidNumbers::VERIFY);

            return [$out, $hit === null ? '' : rtrim(mb_substr($text, $hit['start'], $hit['end'] - $hit['start']), '.!?؟۔ ').' '.SaidNumbers::VERIFY];
        };
        $add('right answers', str_contains($signs($ask['right'])[0], SaidNumbers::VERIFY));
        foreach ($ask['wrong'] as $wrong) {
            [$out, $marked] = $signs($wrong['text']);
            $add($wrong['elsewhere'] ? 'said about something else' : 'invented', $marked !== '' && str_contains($out, $marked));
        }
    }
    foreach ($data['reports'] as $report) {
        $check = new SaidNumbers($report['lines'], $report['language'], $report['written']);
        foreach ($report['texts'] as $text) {
            foreach (preg_split('/(?<=[.!?؟۔])\s+|\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
                if (preg_match('/\p{L}/u', $sentence) === 1) {
                    $add('right sentences of a report', str_contains($check->signed($sentence, [], SaidNumbers::VERIFY), SaidNumbers::VERIFY));
                }
            }
        }
        foreach (array_filter($report['wrong'], fn (array $w): bool => ! $w['elsewhere']) as $wrong) {
            $add('invented in a report', str_contains($check->signed($wrong['text'], [], SaidNumbers::VERIFY), SaidNumbers::VERIFY));
        }
    }
    $said = implode(', ', array_map(fn (string $what, array $c): string => "{$what} {$c[0]} of {$c[1]}", array_keys($n), $n));

    expect($n['invented'][1])->toBe(36)->and($n['said about something else'][1])->toBe(23)->and($n['right answers'][1])->toBe(24)
        ->and($n['invented in a report'][1])->toBe(50)->and($n['right sentences of a report'][1])->toBe(278)
        ->and($n['invented'][0])->toBeGreaterThanOrEqual(35, $said)
        ->and($n['said about something else'][0])->toBeGreaterThanOrEqual(20, $said)
        ->and($n['invented in a report'][0])->toBe(50, $said)
        // A sign by mistake is a fault too.
        ->and($n['right answers'][0])->toBeLessThanOrEqual(6, $said)
        ->and($n['right sentences of a report'][0])->toBeLessThanOrEqual(12, $said);
});

describe('Ask about a project', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        [$this->device, $this->token] = $this->enroll(platform: 'android');
        $this->asToken($this->token);
        app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
        $this->client = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
        $this->session = clientCall($this, $this->client);
        // The service as it is, with only the network played: the answer comes in parts, each with the blocks it cites.
        $this->answers = function (array $content): void {
            app()->instance(ClientAi::class, new class(app(CredentialVault::class), $content) extends ClaudeClientAi
            {
                public function __construct(CredentialVault $vault, private readonly array $content)
                {
                    parent::__construct($vault);
                }

                protected function client(string $key): AnthropicClient
                {
                    return new AnthropicClient(apiKey: $key, requestOptions: ['middleware' => [fn (): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'content' => $this->content,
                        'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
                    ]))]]);
                }
            });
        };
        $this->part = fn (string $text, ?int $line = null): array => ['type' => 'text', 'text' => $text, 'citations' => $line === null ? null : [
            ['type' => 'content_block_location', 'cited_text' => 'x', 'document_index' => 1, 'document_title' => 'Kick-off', 'start_block_index' => $line, 'end_block_index' => $line + 1, 'file_id' => null],
        ]];
    });

    it('marks the sentence with a number nobody said, and gives the apps the same two fields as before', function (): void {
        ($this->answers)([($this->part)("\n\nThe launch is on "), ($this->part)('November 25', 3), ($this->part)('. You also add '), ($this->part)('dark mode', 2), ($this->part)('.')]);

        $answer = $this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'When do we launch?'])->assertOk()->json('data');

        expect($answer['answer'])->toBe('The launch is on November 25 (verify). You also add dark mode.')
            ->and(array_keys($answer))->toBe(['answer', 'citations'])
            ->and(array_column($answer['citations'], 'at_ms'))->toBe([125_000, 61_000]);
    });

    it('gives an answer whose numbers were said exactly as it came', function (): void {
        ($this->answers)([($this->part)('The launch is on '), ($this->part)('November 15', 3), ($this->part)(".\n\n- A login page\n- Dark mode")]);

        expect($this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'When do we launch?'])->assertOk()->json('data.answer'))->toBe("The launch is on November 15.\n\n- A login page\n- Dark mode");
    });

    it('believes no number of the project\'s memory that carries the sign', function (): void {
        ClientMemoryItem::query()->create(['workspace_id' => $this->client->workspace_id, 'client_id' => $this->client->id, 'kind' => 'decision', 'text' => 'The budget is 7,000 dollars (verify)', 'source_type' => 'user']);
        ClientMemoryItem::query()->create(['workspace_id' => $this->client->workspace_id, 'client_id' => $this->client->id, 'kind' => 'decision', 'text' => 'Support is 300 dollars a month', 'source_type' => 'user']);
        ($this->answers)([($this->part)('The budget is 7,000 dollars. Support is 300 dollars a month.')]);

        expect($this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'What is the budget?'])->assertOk()->json('data.answer'))
            ->toBe('The budget is 7,000 dollars (verify). Support is 300 dollars a month.');
    });
});

describe('after a Live Assist call', function (): void {
    beforeEach(function (): void {
        assistRelaySetUp();
        $this->device = assistPerson('pro');
        $this->project = Fx::client($this->device->user, 'Acme');
        $this->ended = function (): AssistSession {
            $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'client_id' => $this->project->id,
                'meeting_type' => 'general', 'title' => 'Acme', 'hint_level' => 'outline', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
            $session = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'device_id' => $this->device->id,
                'assist_prep_id' => $prep->id, 'mode' => 'fast', 'plan' => 'pro', 'practice' => false, 'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(5), 'ended_at' => now()]);
            foreach ([['other', 'What does the shop cost?', 'en'], ['me', 'It is 4,500 dollars, and I send the plan on 5 March.', 'en'], ['other', 'Good, I pay forty percent first.', 'en']] as $i => [$channel, $text, $language]) {
                AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => "t{$i}", 'channel' => $channel, 'start_ms' => $i * 10_000, 'end_ms' => $i * 10_000 + 5_000, 'text' => $text, 'language' => $language]);
            }

            return $session->fresh();
        };
        $this->words = fn (array $more = []): array => [...['summary' => 'The shop costs $4,500. They pay 60% first.', 'summary_translation' => '', 'qa' => [],
            'mistakes' => [['said' => 'It is 5,400 dollars', 'fact' => 'It is 4,500 dollars']], 'promises' => ['Send the plan on 5 March', 'Send the plan on 15 March'], 'grammar' => [],
            'action_items' => ['Send the plan on 5 March', 'Send an invoice for 2,700 dollars'],
            'follow_up_email' => ['subject' => 'The shop for $4,500', 'body' => "Hi Ali,\n\nThe shop costs $4,500. You pay 60% first. I send the plan on 5 March.\n\nBest,\nSara"]], ...$more];
    });

    it('marks what nobody said in the report, and keeps the mark in the project\'s memory', function (): void {
        fakeAssistReportAi(($this->words)());
        $report = app(AssistReport::class)->make(($this->ended)(), null);

        expect($report['summary'])->toBe('The shop costs $4,500. They pay 60% first (verify).')
            ->and($report['promises'])->toBe(['Send the plan on 5 March', 'Send the plan on 15 March (verify)'])
            ->and($report['action_items'])->toBe(['Send the plan on 5 March', 'Send an invoice for 2,700 dollars (verify)'])
            ->and($report['mistakes'])->toBe([['said' => 'It is 5,400 dollars (verify)', 'fact' => 'It is 4,500 dollars']])
            ->and(ClientMemoryItem::query()->withoutGlobalScopes()->orderBy('id')->pluck('text')->all())->toEqualCanonicalizing(['My action: Send the plan on 5 March', 'My action: Send an invoice for 2,700 dollars (verify)']);
    });

    it('leaves the sentence out of the email, and says which', function (): void {
        fakeAssistReportAi(($this->words)());
        $session = ($this->ended)();
        $report = app(AssistReport::class)->make($session, null);

        expect($report['follow_up_email'])->toBe(['subject' => 'The shop for $4,500', 'body' => "Hi Ali,\n\nThe shop costs $4,500. I send the plan on 5 March.\n\nBest,\nSara", 'left_out' => ['You pay 60% first.']]);

        $session->forceFill(['report' => $report, 'report_status' => 'ready'])->save();
        Filament::setCurrentPanel('app');
        $this->actingAs($this->device->user->fresh(), 'web');
        Livewire::test(AssistReportPage::class, ['session' => $session->id])
            ->assertSee('Left out, because nobody said this in the call:')->assertSee('“You pay 60% first.”')->assertSee('They pay 60% first (verify).');
        expect(AssistRecords::markdown($report, 'UTC'))->not->toContain('You pay 60% first')->toContain('They pay 60% first \\(verify\\)');
    });

    it('keeps an email with nothing to check as it is, with no line above it', function (): void {
        $email = ['subject' => 'Our call', 'body' => 'The shop costs $4,500. You pay 40% first.'];
        fakeAssistReportAi(($this->words)(['follow_up_email' => $email]));
        $session = ($this->ended)();
        $report = app(AssistReport::class)->make($session, null);

        expect($report['follow_up_email'])->toBe($email);
        $session->forceFill(['report' => $report, 'report_status' => 'ready'])->save();
        Filament::setCurrentPanel('app');
        $this->actingAs($this->device->user->fresh(), 'web');
        Livewire::test(AssistReportPage::class, ['session' => $session->id])->assertSee('You pay 40% first.')->assertDontSee('Left out, because');
    });

    it('sends no subject with a number nobody said, and no email of which nothing is left', function (): void {
        fakeAssistReportAi(($this->words)(['follow_up_email' => ['subject' => 'The shop for $9,900', 'body' => 'You pay 40% first.']]));
        expect(app(AssistReport::class)->make(($this->ended)(), null)['follow_up_email'])->toBe(['subject' => 'Following up on our call', 'body' => 'You pay 40% first.', 'left_out' => ['The shop for $9,900']]);

        fakeAssistReportAi(($this->words)(['follow_up_email' => ['subject' => 'Our call', 'body' => 'You pay 90% first.']]));
        expect(app(AssistReport::class)->make(($this->ended)(), null)['follow_up_email'])->toBeNull();
    });

    it('marks the summary of the call that stands in when the model gives none', function (): void {
        fakeAssistReportAi(fails: new AssistReportFailed('unavailable'));
        $session = ($this->ended)();
        $session->forceFill(['summary' => 'The shop costs 4,500 dollars. The plan comes on 15 March.'])->save();

        expect(app(AssistReport::class)->make($session->fresh(), null)['summary'])->toBe('The shop costs 4,500 dollars. The plan comes on 15 March (verify).');
    });

    it('marks an answer about the call the same way', function (): void {
        $session = ($this->ended)();
        fakeAssistAskAi(['answer' => 'The shop costs $4,500. You send the plan on 15 March.', 'lines' => [2]]);
        $answer = app(AssistAsk::class)->ask($session, 'What did I promise?');

        expect($answer['answer'])->toBe('The shop costs $4,500. You send the plan on 15 March (verify).')->and(array_column($answer['citations'], 'at_ms'))->toBe([10_000]);
    });
});
