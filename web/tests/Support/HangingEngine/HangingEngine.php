<?php

declare(strict_types=1);

namespace Tests\Support\HangingEngine;

use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A speech company that hangs, played by a small server on this computer (server.php), so that the app's real client with
 * its real time limits meets it. The requests to [$host] go there; no request leaves this computer.
 */
final class HangingEngine
{
    private Process $server;

    private string $dir;

    /** @param  array<string, mixed>  $answer  its whole answer */
    public function __construct(string $host, string $does, array $answer = [], float $dripSeconds = 30)
    {
        $this->dir = sys_get_temp_dir().'/hanging-engine-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        touch($this->dir.'/asked');
        file_put_contents($this->dir.'/answer', json_encode($answer, JSON_THROW_ON_ERROR));
        $this->does($does);
        $this->server = new Process([PHP_BINARY, __DIR__.'/server.php', $this->dir, (string) $dripSeconds], timeout: null);
        $this->server->start();
        for ($until = microtime(true) + 10; ! is_file($this->dir.'/port'); usleep(10_000)) {
            if (microtime(true) > $until || ! $this->server->isRunning()) {
                throw new RuntimeException('The pretended engine did not start: '.$this->server->getErrorOutput());
            }
        }
        $port = (int) file_get_contents($this->dir.'/port');
        Http::allowStrayRequests(['http://127.0.0.1:'.$port.'/*']); // this one address; the tests let no other request out
        Http::globalRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->getUri()->getHost() === $host
            ? $request->withUri((new Uri((string) $request->getUri()))->withScheme('http')->withHost('127.0.0.1')->withPort($port)) : $request);
    }

    /** What it does from now on, one word for each request (server.php). */
    public function does(string $words): void
    {
        file_put_contents($this->dir.'/does', $words);
    }

    /** How many requests came. */
    public function asked(): int
    {
        return count(file($this->dir.'/asked') ?: []);
    }

    public function stop(): void
    {
        touch($this->dir.'/hung-up');
        $this->server->stop(0);
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }
}
