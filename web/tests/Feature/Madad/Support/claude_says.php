<?php

declare(strict_types=1);

use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Reading\ClaudeFactModel;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Voice\ClaudeVoiceModel;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
| For the tests of ClaudeFactModel: what the provider sends back, byte by byte, without the provider. What it says is made up.
*/

/**
 * Lets the real class ask, and gives it these answers, one after the other. A question more than that fails the test.
 *
 * @param  list<ResponseInterface|Throwable|Closure>  $answers  a closure gets the question and gives the answer to it
 * @return ArrayObject<int, array{request: RequestInterface}> the questions, as they were sent
 */
function claudeSays(array $answers): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($sent));
    app()->instance(FactModel::class, new ClaudeFactModel(app(CredentialVault::class), app(AiSteps::class), new Http(['handler' => $stack])));

    return $sent;
}

/**
 * The same for the class behind "Say it": the real one with these answers, and what it sent.
 *
 * @param  list<ResponseInterface|Throwable|Closure>  $answers
 * @return array{0: ClaudeVoiceModel, 1: ArrayObject<int, array{request: RequestInterface}>}
 */
function voiceClaude(array $answers): array
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($sent));

    return [new ClaudeVoiceModel(app(CredentialVault::class), app(AiSteps::class), new Http(['handler' => $stack])), $sent];
}

/** @param  array<string, mixed>  $event */
function claudeEvent(array $event): string
{
    return "event: {$event['type']}\ndata: ".json_encode($event, JSON_UNESCAPED_UNICODE)."\n\n";
}

/** The first event of every answer: 1,500 tokens were read. */
function claudeBegins(): string
{
    return claudeEvent(['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1500, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0, 'output_tokens' => 1]]]);
}

/** A whole answer: the model thinks, says [$text] in small pieces, and has used 700 tokens for both. */
function claudeAnswer(string $text, string $stop = 'end_turn'): ResponseInterface
{
    $said = array_map(static fn (string $piece): string => claudeEvent(['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => $piece]]), $text === '' ? [] : mb_str_split($text, 40));

    return claudeStream([
        claudeBegins(),
        claudeEvent(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']]),
        "event: ping\ndata: {\"type\": \"ping\"}\n\n",
        claudeEvent(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'made-up']]),
        claudeEvent(['type' => 'content_block_stop', 'index' => 0]),
        claudeEvent(['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']]),
        ...$said,
        claudeEvent(['type' => 'content_block_stop', 'index' => 1]),
        claudeEvent(['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 700]]),
        claudeEvent(['type' => 'message_stop']),
    ]);
}

/** @param  list<string>  $events  what comes over the line before it ends */
function claudeStream(array $events): ResponseInterface
{
    return new Response(200, ['Content-Type' => 'text/event-stream'], implode('', $events));
}

/** An answer that begins and is never finished: the line stays open, and every now and then it says that it is still there. */
function claudeThinks(): ResponseInterface
{
    $begin = claudeBegins();

    return new Response(200, ['Content-Type' => 'text/event-stream'], new FnStream([
        'read' => static function (int $length) use (&$begin): string {
            if ($begin === '') {
                usleep(20_000);

                return "event: ping\ndata: {\"type\": \"ping\"}\n\n";
            }
            $now = substr($begin, 0, $length);
            $begin = substr($begin, $length);

            return $now;
        },
        'eof' => static fn (): bool => false, 'isReadable' => static fn (): bool => true, 'isSeekable' => static fn (): bool => false, 'close' => static fn () => null, 'getMetadata' => static fn () => null, 'getSize' => static fn () => null,
    ]));
}

/** The provider turns a question away. Its words hold a line of the call, as an error of a real one can. */
function claudeRefuses(int $status, string $type): ResponseInterface
{
    return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => 'Your request said: The website is five thousand riyals.']]));
}

/**
 * The answer in its fixed form: new things by id with their English name (or all three, by language), and facts as [line, quote, kind, thing, yes line, yes quote].
 *
 * @param  list<list<string|null>>  $facts
 * @param  array<string, string|array{en: string, ar: string, ur: string}>  $things
 */
function claudeFacts(array $facts, array $things = ['N1' => 'website', 'N2' => 'app']): string
{
    return (string) json_encode([
        'topics' => array_map(static fn (string $id, string|array $name): array => ['id' => $id, 'is' => 'thing', ...(is_array($name) ? $name : ['en' => $name, 'ar' => $name, 'ur' => $name]), 'said' => array_values(array_unique((array) $name))], array_keys($things), $things),
        'facts' => array_map(static fn (array $fact): array => ['line' => $fact[0], 'quote' => $fact[1], 'kind' => $fact[2], 'topic' => $fact[3], 'use' => 'now', 'status' => 'offered', 'yes_line' => $fact[4] ?? null, 'yes_quote' => $fact[5] ?? null], $facts),
    ], JSON_UNESCAPED_UNICODE);
}
