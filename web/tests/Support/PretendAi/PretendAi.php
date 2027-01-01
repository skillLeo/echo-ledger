<?php

declare(strict_types=1);

namespace Tests\Support\PretendAi;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The AI company played by a small server on this computer (router.php, and rude.php), so that every place of the product sends its
 * real request through its real client and gets the company's real answer: an empty account, a reached limit, or an
 * answer. The official client goes where ANTHROPIC_BASE_URL says. No request leaves this computer.
 */
final class PretendAi
{
    /** What no web server would do: rude.php plays these. */
    private const RUDE = ['pieces', 'fades', 'breaks_off', 'elsewhere', 'slow_no'];

    private ?Process $server = null;

    private string $dir = '';

    private string|false $before = false;

    public function start(string $says = 'no_credit'): self
    {
        $this->dir = sys_get_temp_dir().'/pretend-ai-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->says($says);
        touch($this->dir.'/asked');
        for ($try = 0; $try < 5; $try++) {
            $port = random_int(20000, 60000);
            $plays = in_array($says, self::RUDE, true) ? [__DIR__.'/rude.php', (string) $port] : ['-S', "127.0.0.1:{$port}", __DIR__.'/router.php'];
            $server = new Process([PHP_BINARY, ...$plays], $this->dir, ['PRETEND_AI_DIR' => $this->dir]);
            $server->setTimeout(null);
            $server->start();
            for ($wait = 0; $wait < 100 && $server->isRunning(); $wait++) {
                if (@file_get_contents("http://127.0.0.1:{$port}/") === 'ready') {
                    $this->server = $server;
                    $this->before = getenv('ANTHROPIC_BASE_URL');
                    putenv("ANTHROPIC_BASE_URL=http://127.0.0.1:{$port}");

                    return $this;
                }
                usleep(50_000);
            }
            $server->stop(0);
        }

        throw new RuntimeException('The pretend AI did not start.');
    }

    /** What it answers from now on: no_credit, billing, own_limit, tier_limit, bad_request, broken or ok; or nothing (hangs), or half an answer (stops). Or one of RUDE, when it was started so. */
    public function says(string $word): void
    {
        file_put_contents($this->dir.'/says', $word, LOCK_EX);
    }

    /** @return list<string> every request that reached it: the model, and `stream` or `whole` */
    public function asked(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents($this->dir.'/asked'))));
    }

    public function forget(): void
    {
        file_put_contents($this->dir.'/asked', '', LOCK_EX);
    }

    public function stop(): void
    {
        $this->server?->stop(0);
        $this->server = null;
        putenv($this->before === false ? 'ANTHROPIC_BASE_URL' : "ANTHROPIC_BASE_URL={$this->before}");
        foreach (['says', 'asked'] as $file) {
            @unlink($this->dir.'/'.$file);
        }
        @rmdir($this->dir);
    }
}
