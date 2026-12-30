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
use App\Support\HindiLetters;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';
require_once __DIR__.'/../Assist/Support/assist_helpers.php';

uses(InteractsWithDeviceApi::class);

beforeEach(function (): void {
    checkNumbers();
});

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
        'a count and a price' => [['We need 9 pages.', 'A page is 500 dollars.'], 'For 9 pages at $500 each they pay $4,500.', false],
        'a count is no price said short' => [['Sixteen pages for 24,000 dollars.'], 'They pay 16,000 dollars.', true],
        'a price said short' => [['It is 24,000 dollars, or sixteen without the photos.'], 'They pay 16,000 dollars.', false],
        'two prices are no count' => [['The first one is 90 dollars.', 'The second one is 50 dollars.'], 'They are $90 and $50, so $4,500 in all.', true],
    ]);

    it('believes a sum only next to its parts, not wherever two numbers of a long text add up to it', function (): void {
        $said = [500, 7000, 1500, 12000, 2500, 350, 18000, 4500, 9500, 800, 26000, 3500];
        $check = new SaidNumbers(array_map(fn (int $n): string => 'Part of it costs '.number_format($n).' dollars.', $said), 'en', 'en');
        $parts = implode(' ', array_map(fn (int $n): string => 'One part costs $'.number_format($n).'.', $said));

        // 7,000 and 9,500 stand far apart.
        expect($check->signed($parts.' They pay $16,500 now.'))->toBe($parts.' They pay $16,500 now (verify).')
            ->and($check->without($parts.' You pay $16,500 now.')['left_out'])->toBe(['You pay $16,500 now.'])
            ->and($check->signed('It is $7,000 for the site and $9,500 for the photos. They pay $16,500 in all.'))->toBe('It is $7,000 for the site and $9,500 for the photos. They pay $16,500 in all.')
            ->and($check->without('It is $7,000 for the site and $9,500 for the photos, $16,500 in all.')['left_out'])->toBe([]);
    });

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

    it('leaves out of an email what nobody said, and keeps what somebody said', function (array $lines, ?string $spoken, string $invented, string $said): void {
        $check = SaidNumbers::of($lines, $spoken, $said);

        expect($check->without("Hi Ali. {$invented} Best, Sara."))->toBe(['text' => 'Hi Ali. Best, Sara.', 'left_out' => [$invented]])
            ->and($check->without("Hi Ali. {$said} Best, Sara."))->toBe(['text' => "Hi Ali. {$said} Best, Sara.", 'left_out' => []]);
    })->with([
        'a weekday' => [['I send it on Monday.'], 'en', 'I send it on Friday.', 'I send it on Monday.'],
        'tomorrow' => [['We talk next week.'], 'en', 'We talk tomorrow.', 'We talk next week.'],
        'next week' => [['I call you tomorrow.'], 'en', 'I call you next week.', 'I call you tomorrow.'],
        'a month' => [['We start in March.'], 'en', 'We start in April.', 'We start in March.'],
        'a month said as a number' => [['من شهر 3 لشهر 12.'], 'ar', 'The books are open from April.', 'The books are open from March to December.'],
        'the end of the month' => [['You get it this week.'], 'en', 'You get it by the end of the month.', 'You get it this week.'],
        'a weekday in Urdu, spelled another way' => [['Jummay tak bhej doon gi.'], 'ur', 'I send it by Monday.', 'I send it by Friday.'],
        'an account with letters' => [['The account is PK36 SCBL 0000 0011 2345 6702.'], 'en', 'Please pay to PK36SCBL0000009999999999.', 'Please pay to PK36SCBL0000001123456702.'],
        'a half' => [['A third first, please.'], 'en', 'You pay half of it first.', 'You pay a third of it first.'],
        'a third' => [['Aadha advance, aadha delivery pe.'], 'ur', 'You pay a third of it first.', 'You pay half of it first.'],
        'a gift' => [['You get a double discount.'], 'en', 'The delivery is for free.', 'You get a double discount.'],
        'German' => [['Das kostet 4.500 Euro.'], 'de', 'Das kostet 9.900 Euro.', 'Das kostet 4.500 Euro.'],
        'French' => [['Cela coûte 4 500 euros, donc 4500.'], 'fr', 'Cela coûte 9900 euros.', 'Cela coûte 4500 euros.'],
        'Turkish' => [['Fiyatı 4500 lira.'], 'tr', 'Fiyatı 9900 lira.', 'Fiyatı 4500 lira.'],
        'Hindi' => [['कीमत ४५०० रुपये है।'], 'hi', 'It costs 9,900 rupees.', 'It costs 4,500 rupees.'],
    ]);

    it('has the sign on a number nobody said in a call of any language', function (string $spoken): void {
        expect((new SaidNumbers(['4500 euro.'], $spoken, 'en'))->signed('It is 9,900 euros. It is 4,500 euros.'))->toBe('It is 9,900 euros (verify). It is 4,500 euros.');
    })->with(['de', 'fr', 'tr', 'hi']);

    it('has the sign on a day nobody said, and none on today in our own page', function (): void {
        $check = SaidNumbers::of(['I send it on Monday.'], 'en', 'x');

        expect($check->signed('They send it on Friday. They send it on Monday. They spoke today.'))->toBe('They send it on Friday (verify). They send it on Monday. They spoke today.')
            ->and($check->without('Thank you for the call today. You get it today.'))->toBe(['text' => 'Thank you for the call today.', 'left_out' => ['You get it today.']]);
    });

    it('loses no word of a text with a broken letter', function (): void {
        $check = SaidNumbers::of(['It is 4,500 dollars.'], 'en', 'x');

        expect($check->signed("It is 9,900 dollars. Yes\xC3 and more."))->toContain('It is 9,900 dollars (verify).')->toContain('and more.')
            ->and($check->without("Yes\xC3 and more.")['text'])->toContain('and more.');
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
        ->and($n['right answers'][0])->toBeLessThanOrEqual(3, $said)
        ->and($n['right sentences of a report'][0])->toBeLessThanOrEqual(4, $said);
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

    /** The report of a call whose other side says [$said], where the model writes that we build [$written]; the line is kept as the call keeps it.
     *  [$noted]: the language that the whole call is noted as. */
    $promised = function (string $said, string $written, ?string $noted = null): array {
        $session = ($this->ended)();
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 't9', 'channel' => 'other', 'start_ms' => 90_000, 'end_ms' => 95_000, 'text' => HindiLetters::inUrduMarked($said), 'language' => 'ur']);
        if ($noted !== null) {
            AssistTurn::query()->where('assist_session_id', $session->id)->update(['language' => $noted]);
        }
        fakeAssistReportAi(($this->words)(['summary' => "They want a shop. They need {$written}.", 'mistakes' => [], 'promises' => ["Build {$written}"], 'action_items' => ["Send a draft of {$written}"],
            'follow_up_email' => ['subject' => 'The shop', 'body' => "Thank you for the call. We will build {$written}."]]));

        return array_intersect_key(app(AssistReport::class)->make($session, null), array_flip(['summary', 'promises', 'action_items', 'follow_up_email']));
    };
    $sureAs = fn (string $written): array => ['summary' => "They want a shop. They need {$written}.", 'promises' => ["Build {$written}"], 'action_items' => ["Send a draft of {$written}"],
        'follow_up_email' => ['subject' => 'The shop', 'body' => "Thank you for the call. We will build {$written}."]];
    $signedAs = fn (string $written): array => ['summary' => "They want a shop. They need {$written} (verify).", 'promises' => ["Build {$written} (verify)"], 'action_items' => ["Send a draft of {$written} (verify)"],
        'follow_up_email' => ['subject' => 'The shop', 'body' => 'Thank you for the call.', 'left_out' => ["We will build {$written}."]]];

    it('marks a number that rests only on a word with a mark, whatever is counted, and keeps it out of the email', function () use ($promised, $signedAs): void {
        expect(HindiLetters::inUrduMarked('हमें नो पेज चाहिए'))->toBe('ہمیں [?نو] پیج چاہئے')
            ->and($promised->call($this, 'हमें नो पेज चाहिए', '9 pages'))->toBe($signedAs('9 pages'));

        // What HindiLetters keeps "نو" before: page, piece, screen, item, user, child, people, and the small words.
        $things = ['पेज', 'पेजेज', 'पेजेस', 'पन्ने', 'सफ़े', 'पीस', 'स्क्रीन', 'स्क्रीन्स', 'आइटम', 'आइटम्स', 'यूज़र', 'यूज़र्स', 'बच्चे', 'बच्चों', 'बच्चा', 'लोग', 'बंदे', 'आदमी', 'बार', 'नंबर', 'पॉइंट', 'वाले', 'से', 'तक', 'के', 'पर', 'ही'];
        foreach ($things as $thing) {
            expect($promised->call($this, "हमें नो {$thing} चाहिए", '9 of them'))->toBe($signedAs('9 of them'), $thing);
        }
    });

    it('says a number as sure when the mark stands on a word that is none', function () use ($promised): void {
        $kept = 'ہمیں پانچ پیج کی [?ویبسائٹ] چاہیے';
        expect($promised->call($this, $kept, '5 pages'))->toBe(['summary' => 'They want a shop. They need 5 pages.', 'promises' => ['Build 5 pages'], 'action_items' => ['Send a draft of 5 pages'],
            'follow_up_email' => ['subject' => 'The shop', 'body' => 'Thank you for the call. We will build 5 pages.']]);
    });

    it('marks an unsure number whatever language the call is noted as', function (string $noted, string $said, string $written) use ($promised, $signedAs): void {
        expect($promised->call($this, $said, $written, $noted))->toBe($signedAs($written));
    })->with(['en', 'ar', 'ur'])->with([
        'Arabic' => ['السعر [?تسعة] آلاف ريال', '9,000 riyals'],
        'Urdu' => ['قیمت [?نو] ہزار ریال ہے', '9,000 riyals'],
        'an unsure word that is no number, before a lakh' => ['[?so] lakh rupay', '100,000 rupees'],
        'behind "and"' => ['two hundred and [?fitty] dollars', '200 dollars'],
        'behind "aur"' => ['paanch hazar aur [?panso] rupay', '5,000 rupees'],
        'behind "and a"' => ['five and a [?haf] dollars', '5 dollars'],
        'behind "or"' => ['five or [?sicks] dollars', '5 dollars'],
        'behind "to"' => ['five to [?sicks] dollars', '5 dollars'],
        'behind a number in words' => ['twenty [?fife] dollars', '20 dollars'],
        'behind a number in digits' => ['5 [?luck] rupees', '5 rupees'],
        'behind an invisible sign' => ["five thousand \u{200E} [?draft] dollars", '5,000 dollars'],
        'behind "uh"' => ['five uh [?sicks] dollars', '5 dollars'],
        'behind "matlab"' => ['bees matlab [?panj] rupay', '20 rupees'],
        'behind a filler in Urdu' => ['بیس یعنی [?پانج] روپے', '20 rupees'],
        'behind a filler in Arabic' => ['عشرين يعني [?خمصة] ريال', '20 riyals'],
        'behind "matlab" in Hindi letters' => ['बीस मतलब [?पंज] रुपये', '20 rupees'],
        'behind "yani"' => ['bees yani [?panj] rupay', '20 rupees'],
        'behind "uhh"' => ['five uhh [?sicks] dollars', '5 dollars'],
        'behind "umm"' => ['five umm [?sicks] dollars', '5 dollars'],
        'behind digits with a letter' => ['5k [?sicks] dollars', '5,000 dollars'],
        'behind digits with a letter and "or"' => ['10K or [?xyz] pages', '10,000 pages'],
        'behind digits with a letter for a million' => ['$5m [?xyz]', '5,000,000 dollars'],
        'behind a sign for the direction' => ["five \u{202A} [?sicks] dollars", '5 dollars'],
        'behind a stretched line alone' => ["عشرين \u{0640} [?خمصة] ريال", '20 riyals'],
        'behind another reading in Arabic letters' => ['[?abc|شكرا جزيلا جدا والله] we pay you twenty [?fife] dollars', '20 dollars'],
        'Latin and Urdu letters in one line' => ['بجٹ paanch lac [unclear: xyz] rupay ہے', '100,000 rupees'],
    ]);

    it('says a sure price as sure in a call noted as another language', function (string $noted, string $said, string $written) use ($promised, $sureAs): void {
        expect($promised->call($this, $said, $written, $noted))->toBe($sureAs($written));
    })->with([
        'Arabic in an English call' => ['en', 'السعر تسعة آلاف ريال', '9,000 riyals'], 'Urdu in an English call' => ['en', 'قیمت نو ہزار ریال ہے', '9,000 riyals'],
        '"matlab" in Hindi letters without a mark' => ['ur', 'बीस मतलब पंज रुपये', '20 rupees'], '"yani" without a mark' => ['ur', 'bees yani panj rupay', '20 rupees'],
        '"uhh" without a mark' => ['en', 'five uhh sicks dollars', '5 dollars'], '"umm" without a mark' => ['en', 'five umm sicks dollars', '5 dollars'],
        'Arabic in an Arabic call' => ['ar', 'السعر تسعة آلاف ريال', '9,000 riyals'], 'Roman Urdu in an Arabic call' => ['ar', 'lakh rupay', '100,000 rupees'],
    ]);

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
        expect(AssistRecords::markdown($report, 'UTC'))->toContain('They pay 60% first \\(verify\\)')->toContain('Left out of the email, because nobody said this in the call: “You pay 60% first.”');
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
        $session = ($this->ended)();
        $report = app(AssistReport::class)->make($session, null);
        expect($report['follow_up_email'])->toBeNull()->and($report['email_left_out'])->toBe(['You pay 90% first.'])
            ->and(AssistRecords::markdown($report, 'UTC'))->toContain('Left out of the email, because nobody said this in the call: “You pay 90% first.”');

        // The page says so, and a report made again after its last run of the model still does.
        $session->forceFill(['report' => $report, 'report_status' => 'ready'])->save();
        Filament::setCurrentPanel('app');
        $this->actingAs($this->device->user->fresh(), 'web');
        Livewire::test(AssistReportPage::class, ['session' => $session->id])->assertSee('Left out, because nobody said this in the call:')->assertSee('“You pay 90% first.”');
        config(['assist.report.max_runs' => 1]);
        fakeAssistReportAi(fails: new AssistReportFailed('unavailable'));
        expect(app(AssistReport::class)->make($session->fresh(), $report)['email_left_out'])->toBe(['You pay 90% first.']);
    });

    it('marks what was noted during the call like the rest', function (): void {
        fakeAssistReportAi(($this->words)());
        $session = ($this->ended)();
        $session->forceFill(['summary' => 'The shop costs 5,400 dollars.', 'facts' => ['The shop costs 4,500 dollars', 'The plan comes on 15 March']])->save();
        $report = app(AssistReport::class)->make($session->fresh(), null);

        expect($report['running_summary'])->toBe('The shop costs 5,400 dollars (verify).')
            ->and($report['facts'])->toBe(['The shop costs 4,500 dollars', 'The plan comes on 15 March (verify)']);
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
