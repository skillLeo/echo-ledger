<?php

declare(strict_types=1);

namespace App\Services\Usage;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Middleware;
use App\Services\Madad\CompanyRoom;
use Closure;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use Http\Discovery\Psr18ClientDiscovery;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Makes every client of the AI company's package, so that whatever is asked with it ends, answer or not. The package takes a
 * `timeout` and only carries it along: the limit has to be the transport's. Without one a question that hung never ended, and
 * held its worker. The package sends nothing again by itself (PaidCall says what is), and CompanyRoom hears every answer.
 */
final class AiClient
{
    /** For the connection alone. The jobs' own limits leave time for two that never come, and then a whole question (PaidCall). */
    private const CONNECT_SECONDS = 10.0;

    /**
     * For a question whose answer comes in one piece, within [$seconds]; inside a Deadline within what is left of it, and at
     * least one second.
     */
    public static function within(float $seconds, string $key): Client
    {
        $left = Deadline::left();
        // Never 0: that is no limit at all.
        $seconds = max(0.5, $left === null ? $seconds : min($seconds, max(1.0, $left)));
        // The transport the package finds by itself, with the limit; any other one that was put in its place stays.
        $transport = Psr18ClientDiscovery::find();

        return self::made($transport instanceof Http ? new Http(['timeout' => $seconds, 'connect_timeout' => min(self::CONNECT_SECONDS, $seconds)]) : $transport, $key);
    }

    /** For an answer that is read while it is written: [$transport] ends it (TimedTransport). */
    public static function over(ClientInterface $transport, string $key): Client
    {
        if ($transport instanceof Http) {
            throw new LogicException('Nobody knows whether a Guzzle client has a limit: take '.self::class.'::within(), or a TimedTransport.');
        }

        return self::made($transport, $key);
    }

    /** Laravel would fill in a client for whoever wants one, without any limit. It says instead where they are made. */
    public static function only(Container $app): void
    {
        $app->bind(Client::class, static fn (): never => throw new LogicException('Take the client from '.self::class.': what is asked with it ends at its limit.'));
    }

    private static function made(ClientInterface $transport, string $key): Client
    {
        return new Client(apiKey: $key, requestOptions: ['transporter' => $transport, 'streamingTransporter' => $transport, 'maxRetries' => 0, 'middleware' => [CompanyRoom::listener(), self::ends()]]);
    }

    /** What the package would do otherwise with an answer that is none. */
    private static function ends(): Middleware
    {
        return new class implements Middleware
        {
            public function handle(RequestInterface $request, Closure $callNext): ResponseInterface
            {
                try {
                    $answer = $callNext($request);
                } catch (NetworkTimeoutException|ResponseTimeoutException $e) {
                    // It has a name for an answer that did not come in time, and never says it: to it that is a lost connection.
                    throw new APITimeoutException($request, previous: $e);
                }
                // It would follow up to twenty times, each time with the whole limit again and with our key. The company sends nobody elsewhere.
                $isSentOn = intdiv($answer->getStatusCode(), 100) === 3;

                return $isSentOn ? throw APIStatusException::from(request: $request, response: $answer) : $answer;
            }
        };
    }
}
