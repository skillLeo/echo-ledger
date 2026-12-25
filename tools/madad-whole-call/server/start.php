<?php

declare(strict_types=1);

/*
| The server of a pretend call: web/ as it is, with two changes. Its files lie in the folder of the run (MADAD_RUN), so
| nobody's own .env, database or logs are read or written. And whatever it asks outside stays on this machine: the relay's
| public name goes to the relay of the run (RELAY_PORT), every other host to the pretend companies (PRETEND_COMPANIES).
*/

use App\Services\Assist\RelayHealth;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/** The relay's name in the server's settings. It has to be a public one, so it cannot be 127.0.0.1. */
const RELAY_HOST = 'relay.example.com';

return (static function (): Application {
    $web = dirname(__DIR__, 3).'/web';
    $run = (string) getenv('MADAD_RUN');
    $_ENV['LARAVEL_STORAGE_PATH'] = $run.'/server';
    require $web.'/vendor/autoload.php';
    /** @var Application $app */
    $app = require $web.'/bootstrap/app.php';
    $app->useEnvironmentPath($run);
    // The other scripts of this folder write into the same file beside the server: they wait for each other. A connection
    // keeps what it was opened with, and the app opens its first one before it has booted.
    $app->afterBootstrapping(LoadConfiguration::class, static function (): void {
        config(['database.connections.sqlite' => ['busy_timeout' => 10_000, 'journal_mode' => 'wal', 'transaction_mode' => 'IMMEDIATE'] + config('database.connections.sqlite')]);
    });
    $app->booted(static function (): void {
        // As if all that is still to do at these companies were done, with a paid plan at each: what is done today stands in
        // config/madad.php, and with it no engine is open or only a few lines a minute are heard again.
        config(['madad.MA-14a.to_do' => [], 'madad.MA-14a.limits.groq' => ['a_minute' => 400, 'a_day' => 20_000]]);
        if (getenv('MADAD_REAL') === '1') {
            // No customer's sound goes to AssemblyAI, and none does here: the voices of such a run are a computer's, the
            // database lives as long as the run, and the key it holds is a made-up one (way-out.mjs).
            $rights = 'madad.MA-04d.rights';
            config(['madad.MA-04d.engines_not_allowed' => array_values(array_diff((array) config('madad.MA-04d.engines_not_allowed'), ['assemblyai'])),
                "{$rights}.ear2.engines" => ['assemblyai'], "{$rights}.again.engines" => ['assemblyai']]);
        }
        RelayHealth::$resolveUsing = static fn (): array => ['93.184.215.14']; // it asks only a relay with a public address
        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            $uri = $request->getUri();
            $port = (int) getenv($uri->getHost() === RELAY_HOST ? 'RELAY_PORT' : 'PRETEND_COMPANIES');

            return $request->withUri($uri->withScheme('http')->withHost('127.0.0.1')->withPort($port));
        });
    });

    return $app;
})();
