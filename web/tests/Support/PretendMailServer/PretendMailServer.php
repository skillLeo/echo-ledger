<?php

declare(strict_types=1);

namespace Tests\Support\PretendMailServer;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A mail server played by a small program on this computer (server.php), so that the app's real transport with its real
 * sign-in and its real time limits meets one that goes wrong. No mail leaves this computer.
 */
final class PretendMailServer
{
    /** What stands in each of its refusals: nobody may ever read it in a log or on a page. */
    public const SAYS = 'the-mailbox@pretend.internal is closed, ask the postmaster';

    public const USER = 'the-mailbox@pretend.internal';

    public readonly int $port;

    private Process $server;

    private string $dir;

    public function __construct(string $does = 'takes')
    {
        $this->dir = sys_get_temp_dir().'/pretend-mail-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        touch($this->dir.'/asked');
        $this->does($does);
        $this->server = new Process([PHP_BINARY, __DIR__.'/server.php', $this->dir, self::SAYS], timeout: null);
        $this->server->start();
        for ($until = microtime(true) + 10; ! is_file($this->dir.'/port'); usleep(5_000)) {
            if (microtime(true) > $until || ! $this->server->isRunning()) {
                throw new RuntimeException('The pretended mail server did not start: '.$this->server->getErrorOutput());
            }
        }
        $this->port = (int) file_get_contents($this->dir.'/port');
    }

    /** What it does from now on, in one word (server.php). */
    public function does(string $word): void
    {
        file_put_contents($this->dir.'/does.new', $word);
        rename($this->dir.'/does.new', $this->dir.'/does');
    }

    /** @return list<string> what it was asked so far, one word for each, in order */
    public function asked(): array
    {
        return file($this->dir.'/asked', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    }

    /** How often it was asked [$word]: CONNECT, AUTH, MAIL, RCPT, TAKEN (a whole mail) … */
    public function heard(string $word): int
    {
        return count(array_keys($this->asked(), $word, true));
    }

    public function forget(): void
    {
        file_put_contents($this->dir.'/asked', '');
    }

    public function stop(): void
    {
        $this->server->stop(0);
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }
}
