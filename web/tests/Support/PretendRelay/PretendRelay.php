<?php

declare(strict_types=1);

namespace Tests\Support\PretendRelay;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A relay that stays silent, answers late or answers wrongly, played by a small server on this computer (server.php), so
 * that the health check's real client meets it with its real time limits, connections and certificate check. The requests
 * to HOST go there; no request leaves this computer.
 */
final class PretendRelay
{
    public const HOST = 'relay.example.com';

    private Process $server;

    private string $dir;

    /** @param  string  $does  one word for each connection (server.php) */
    public function __construct(string $does)
    {
        $this->dir = sys_get_temp_dir().'/pretend-relay-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        touch($this->dir.'/came');
        file_put_contents($this->dir.'/does', $does);
        // Both are trusted, so that at the wrong one only the name is wrong.
        file_put_contents($this->dir.'/trusted.pem', $this->certificate(self::HOST, 'relay.pem').$this->certificate('another.example.com', 'another.pem'));
        $this->server = new Process([PHP_BINARY, __DIR__.'/server.php', $this->dir], timeout: null);
        $this->server->start();
        for ($until = microtime(true) + 10; ! is_file($this->dir.'/port'); usleep(10_000)) {
            if (microtime(true) > $until || ! $this->server->isRunning()) {
                throw new RuntimeException('The pretended relay did not start: '.$this->server->getErrorOutput());
            }
        }
        Http::preventStrayRequests();
        Http::allowStrayRequests(['https://'.self::HOST.'/*']); // this one host; the tests let no other request out
        Http::globalOptions($this->options());
    }

    /**
     * What leads a client here: every connection goes to this server, whatever address was looked up, and its certificates
     * are trusted.
     *
     * @return array{verify: string, curl: array<int, list<string>>}
     */
    public function options(): array
    {
        return ['verify' => $this->dir.'/trusted.pem', 'curl' => [CURLOPT_CONNECT_TO => ['::127.0.0.1:'.file_get_contents($this->dir.'/port')]]];
    }

    /** @return list<string> the words of the connections that came, the first one first */
    public function did(): array
    {
        return array_map(fn (string $line): string => explode(' ', $line)[0], file($this->dir.'/came', FILE_IGNORE_NEW_LINES) ?: []);
    }

    /** @return list<int> the ports they were asked from: a connection used again would have the same one */
    public function ports(): array
    {
        return array_map(fn (string $line): int => (int) explode(' ', $line)[1], file($this->dir.'/came', FILE_IGNORE_NEW_LINES) ?: []);
    }

    public function stop(): void
    {
        $this->server->stop(0);
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /** Makes a certificate of [$host], signed by itself, and keeps it with its key in [$file]. Returns the certificate. */
    private function certificate(string $host, string $file): string
    {
        file_put_contents($this->dir.'/openssl.cnf', "[req]\ndefault_bits = 2048\ndistinguished_name = whose\n[whose]\n[names]\nsubjectAltName = DNS:{$host}\n");
        $how = ['config' => $this->dir.'/openssl.cnf', 'x509_extensions' => 'names', 'digest_alg' => 'sha256',
            'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $key = openssl_pkey_new($how);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $host], $key, $how), null, $key, 1, $how), $certificate);
        openssl_pkey_export($key, $secret, null, $how);
        file_put_contents($this->dir.'/'.$file, $certificate.$secret);

        return $certificate;
    }
}
