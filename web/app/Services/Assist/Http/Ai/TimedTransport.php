<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Ai;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The transport the Anthropic SDK sends one streamed model call through (the SDK enforces no timeout of its own: it
 * leaves that to the transport). cURL receives while the body is read, and no single wait is longer than LOOKS_EVERY:
 * so each limit of the call's [Deadline] is kept, also the one for the whole head of the answer, in however many pieces
 * it comes (DeadlineStream looks at it in the body).
 *
 * Where the host has switched off a function that this needs, PHP's own HTTP stream does it. There the wait for the head
 * begins anew with each piece of it, and every other limit is kept within one read timeout.
 */
final class TimedTransport implements ClientInterface
{
    /** So often the Deadline is looked at while nothing comes, in seconds. */
    private const LOOKS_EVERY = 0.2;

    /** What PHP needs to read what cURL still receives. A host switches them off one by one. */
    private const NEEDS = ['curl_multi_init', 'curl_multi_add_handle', 'curl_multi_exec', 'curl_multi_select', 'curl_multi_info_read', 'curl_multi_remove_handle', 'curl_multi_close'];

    /** @param  Client|null  $http  replaces the real connection (tests send no request); PHP's stream carries its answer */
    public function __construct(private readonly Deadline $deadline, private readonly ?Client $http = null) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        // No longer for the head than the whole answer may take.
        $first = max(0.5, min($this->deadline->firstSeconds, $this->deadline->allSeconds ?? INF));
        $isReceived = $this->http === null && array_all(self::NEEDS, static fn (string $name): bool => function_exists($name));
        $response = $isReceived ? $this->received($request, $first) : $this->streamed($request, $first);

        return $response->withBody(new DeadlineStream($response->getBody(), $this->deadline));
    }

    private function received(RequestInterface $request, float $first): ResponseInterface
    {
        $curl = new CurlMultiHandler(['select_timeout' => self::LOOKS_EVERY]);
        $bytes = '';
        /** @var ResponseInterface|null $head */
        $head = null;
        /** @var true|Throwable|null $end true: all of it came */
        $end = null;
        $no = ['isSeekable' => static fn (): bool => false, 'getSize' => static fn (): ?int => null, 'getMetadata' => static fn (): mixed => null];
        $answer = new Client(['handler' => HandlerStack::create($curl)])->sendAsync($request, [
            'http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => min(3.0, $first),
            'on_headers' => static function (ResponseInterface $response) use (&$head): void {
                $head = $response;
            },
            'sink' => new FnStream([...$no, 'isReadable' => static fn (): bool => false, 'isWritable' => static fn (): bool => true, 'close' => static fn () => null,
                'write' => static function (string $piece) use (&$bytes): int {
                    $bytes .= $piece;

                    return strlen($piece);
                }]),
        ]);
        $answer->then(static function () use (&$end): void {
            $end = true;
        }, static function (Throwable $e) use (&$end): void {
            $end = $e;
        });
        while ($head === null && $end === null) {
            if ($this->deadline->exceeded()) {
                $answer->cancel();

                throw new NetworkTimeoutException('Timed out while receiving the response headers', $request);
            }
            $curl->tick();
        }
        if ($head === null) {
            throw $end instanceof Throwable ? $end : new NetworkTimeoutException('No response came', $request);
        }

        return $head->withBody(new FnStream([...$no, 'isReadable' => static fn (): bool => true, 'isWritable' => static fn (): bool => false, 'close' => static fn () => $answer->cancel(),
            'eof' => static function () use (&$bytes, &$end): bool {
                return $bytes === '' && $end === true;
            },
            // Nothing within LOOKS_EVERY is an empty piece and not the end.
            'read' => static function (int $length) use (&$bytes, &$end, $curl): string {
                if ($bytes === '' && $end === null) {
                    $curl->tick();
                }
                if ($bytes === '' && $end instanceof Throwable) {
                    throw $end;
                }
                $piece = substr($bytes, 0, $length);
                $bytes = substr($bytes, $length);

                return $piece;
            }]));
    }

    private function streamed(RequestInterface $request, float $first): ResponseInterface
    {
        // `read_timeout` is the transport's idle timeout: it bounds the wait for the response headers and wakes each
        // read that finds nothing, so the Deadline is looked at. No total `timeout`: the stream's own time is the app's.
        return ($this->http ?? new Client)->send($request, [
            'stream' => true, 'http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => min(3.0, $first), 'read_timeout' => $first,
        ]);
    }
}
