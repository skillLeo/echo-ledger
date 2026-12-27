<?php

declare(strict_types=1);

use Anthropic\Client;
use App\Services\CredentialVault;
use App\Services\Documents\PopplerTool;
use App\Services\Madad\Reading\PageNumbers;
use App\Services\Madad\Reading\PageWords;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

require_once __DIR__.'/page_pdf.php';

/* The provider that looks at pictures of pages, with its answers given by the test. */

/** The provider's answers are given here, one after the other: the rows of the pages, or a status it refuses with, or a function that gives one of them; `sent` keeps what it was asked. */
trait AnswersForPages
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function __construct(PopplerTool $poppler, CredentialVault $vault, private readonly array $answers, private readonly string $stop)
    {
        parent::__construct($poppler, $vault);
    }

    protected function client(string $key): Client
    {
        return new Client(apiKey: $key, requestOptions: ['maxRetries' => 0, 'middleware' => [function (RequestInterface $request): Response {
            $this->sent[] = json_decode((string) $request->getBody(), true);
            $answer = value($this->answers[count($this->sent) - 1]);
            if (is_int($answer)) {
                return new Response($answer, ['Content-Type' => 'application/json'], '{"type": "error", "error": {"type": "api_error", "message": "Offer for Ahmed"}}');
            }

            return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => $this->stop, 'stop_sequence' => null,
                'content' => [['type' => 'text', 'text' => json_encode(['pages' => $answer], JSON_UNESCAPED_UNICODE)]],
                'usage' => ['input_tokens' => 2300, 'output_tokens' => 40, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
            ], JSON_UNESCAPED_UNICODE));
        }]]);
    }
}

/** The real second reader with those answers. */
function pageReader(array $answers, string $stop = 'end_turn'): PageNumbers
{
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');

    return new class(app(PopplerTool::class), app(CredentialVault::class), $answers, $stop) extends PageNumbers
    {
        use AnswersForPages;
    };
}

/** The same for the reader of the words of a page. */
function wordReader(array $answers, string $stop = 'end_turn'): PageWords
{
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');

    return new class(app(PopplerTool::class), app(CredentialVault::class), $answers, $stop) extends PageWords
    {
        use AnswersForPages;
    };
}

/** @return array<string, mixed> */
function wordsOfPage(int $page, string $text, bool $orders = false): array
{
    return ['page' => $page, 'text' => $text, 'orders' => $orders];
}

/** @param  list<string>  $numbers */
function seenPage(int $page, array $numbers, bool $orders = false): array
{
    return ['page' => $page, 'numbers' => $numbers, 'orders' => $orders];
}

/** Pays without a ledger and remembers what each question was booked at. */
function payInto(array &$booked): Closure
{
    return static function (array $worst, Closure $call) use (&$booked): array {
        $booked[] = $worst;

        return $call();
    };
}

/** A folder of programs in which every page has a picture. */
function everyPageHasAPicture(): void
{
    pretendPoppler(['pdftoppm' => "printf '\\211PNG a page'"]);
}
