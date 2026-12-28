<?php

declare(strict_types=1);

use Anthropic\Client as Company;
use App\Services\CredentialVault;
use App\Services\Madad\Agreed\Draft\ClaudeOtherWords;
use App\Services\Madad\Agreed\Draft\ClaudePageWriter;
use App\Services\Madad\Agreed\Draft\HeOrShe;
use App\Services\Madad\Agreed\Draft\OwnerWords;
use App\Services\Madad\Agreed\Draft\PageQuestion;
use App\Services\Madad\AiSteps;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__.'/Support/reading_on.php';

/*
| The question for the other language of a line that the owner typed, as it leaves for Claude (App\Services\Madad\Agreed\Draft\ClaudeOtherWords),
| and what a bad answer becomes. The provider is a stand-in that keeps what it gets. All words are invented.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    readingOn();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->sent = [];
    $this->does = [];
    $this->paid = 0;
    $question = new class(app(CredentialVault::class), app(AiSteps::class), $this) extends PageQuestion
    {
        public function __construct(CredentialVault $vault, AiSteps $steps, private readonly object $test)
        {
            parent::__construct($vault, $steps);
        }

        protected function client(string $key): Company
        {
            return new Company(apiKey: $key, requestOptions: ['transporter' => new class($this->test) implements ClientInterface
            {
                public function __construct(private readonly object $test) {}

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    $this->test->sent[] = json_decode((string) $request->getBody(), true);

                    return array_shift($this->test->does);
                }
            }]);
        }
    };
    $this->write = fn (array $typed, array $was = [], ?string $form = null): array => (new OwnerWords(new ClaudeOtherWords($question)))->inBoth($typed, $was, ['en', 'ar'], [['en' => 'Khalid', 'ar' => 'خالد']], $form, function (array $worst, Closure $send): array {
        $this->paid++;

        return $send(60_000);
    });
});

/** @param  array<string, mixed>|string  $says */
function otherWordsAnswer(array|string $says, string $stop = 'end_turn', int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($status === 200 ? [
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'stop_reason' => $stop, 'stop_sequence' => null, 'content' => [['type' => 'text', 'text' => is_string($says) ? $says : json_encode($says)]],
        'usage' => ['input_tokens' => 700, 'output_tokens' => 90, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ] : ['type' => 'error', 'error' => ['type' => 'x', 'message' => 'Sends 12 photos']]));
}

it('sends the typed words and nothing else, and says at the second question what was different', function () {
    $this->does = [otherWordsAnswer(['text' => 'إرسال 13 صورة']), otherWordsAnswer(['text' => 'إرسال 12 صورة'])];

    expect(($this->write)(['text' => ['en' => 'Sends 12 photos', 'ar' => ''], 'label' => ['en' => 'Our photos', 'ar' => 'صورنا']], ['label' => ['en' => 'Our photos', 'ar' => 'صورنا']]))
        ->toBe(['text' => ['en' => 'Sends 12 photos', 'ar' => 'إرسال 12 صورة']])->and($this->paid)->toBe(2);
    [$first, $second] = array_map(fn (array $body): array => json_decode($body['messages'][0]['content'], true), $this->sent);
    expect(array_keys($first))->toBe(['from', 'to', 'words'])->and($first['words'])->toBe(['text' => 'Sends 12 photos'])
        ->and($second['words'])->toBe(['text' => 'Sends 12 photos'])->and($second['again'])->toBe(['text' => ['number']]);
    expect($this->sent[0]['model'])->toBe(ClaudePageWriter::MODEL)->and($this->sent[0]['output_config']['effort'])->toBe('low')->and($this->sent[0]['max_tokens'])->toBe(1500)
        // Nothing that was typed is an instruction.
        ->and($this->sent[0]['system'][0]['text'])->toBe(ClaudeOtherWords::INSTRUCTION)->not->toContain('photos');
});

it('says how to speak to the person only when the owner said it', function () {
    $this->does = [otherWordsAnswer(['text' => 'ترسلين الشعار']), otherWordsAnswer(['text' => 'ترسلين الشعار']), otherWordsAnswer(['text' => 'ترسلين الشعار'])];

    expect(($this->write)(['text' => ['en' => 'You send the logo', 'ar' => '']], form: HeOrShe::HER))->toBe(['text' => ['en' => 'You send the logo', 'ar' => 'ترسلين الشعار']]);
    expect($this->sent[0]['messages'][0]['content'])->toContain('is a woman');
    // Nobody said it: a form for a woman alone is written once more, and then not taken.
    expect(($this->write)(['text' => ['en' => 'You send the logo', 'ar' => '']]))->toBe([])->and($this->sent)->toHaveCount(3)
        ->and($this->sent[1]['messages'][0]['content'])->not->toContain('woman')->and($this->sent[2]['messages'][0]['content'])->toContain('fits only a man or only a woman');
});

it('leaves the owner\'s words alone after a bad answer, and asks no second time when nobody answered', function (Closure $bad) {
    $this->does = [$bad()];

    expect(($this->write)(['text' => ['en' => 'Sends 12 photos', 'ar' => '']]))->toBe([])->and($this->sent)->toHaveCount(1);
})->with([
    'it refuses' => [fn () => otherWordsAnswer('', 'refusal')],
    'it stops in the middle' => [fn () => otherWordsAnswer('{"text":"إرسال', 'max_tokens')],
    'it is no list' => [fn () => otherWordsAnswer('I cannot do this.')],
    'it breaks' => [fn () => otherWordsAnswer('', status: 500)],
    'it knows no key' => [fn () => otherWordsAnswer('', status: 401)],
]);
