<?php

declare(strict_types=1);

/*
| The server of a pretend call: web/ as it is, with two changes. Its files lie in the folder of the run (MADAD_RUN), so
| nobody's own .env, database or logs are read or written. And whatever it asks outside stays on this machine: the relay's
| public name goes to the relay of the run (RELAY_PORT), every other host to the pretend companies (PRETEND_COMPANIES).
| For a machine that an app comes to (MADAD_STANDS) the app is sent there too, with its live words.
*/

use App\Services\Assist\RelayHealth;
use App\Services\Madad\EveryLine;
use App\Services\Usage\SttGrants;
use App\Stt\SonioxFallback;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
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
        // With MADAD_EARS_AS_TODAY it stays as it is: no company may hear a line again, like on the website before one is open.
        if (getenv('MADAD_EARS_AS_TODAY') !== '1') {
            config(['madad.MA-14a.to_do' => []]);
        }
        // One person may start so many streams in the time of one grant. The app of a call with short grants starts them more often by
        // as much as its grants are shorter, and the server knows nothing of that: it gives its usual time.
        $grant = (int) getenv('MADAD_GRANT_S');
        if ($grant > 0) {
            config(['madad.MA-06a.streams_per_person' => intdiv(config('madad.MA-06a.streams_per_person') * SttGrants::MAX_SESSION_SECONDS, $grant)]);
        }
        $real = array_filter(explode(',', (string) getenv('MADAD_REAL')));
        if (! in_array('groq', $real, true)) {
            config(['madad.MA-14a.limits.groq' => ['a_minute' => 400, 'a_day' => 20_000]]);
        } elseif (preg_match('/^([1-9]),([1-9]\d?)$/D', (string) getenv('MADAD_GROQ_ROOM'), $room) === 1) {
            // One person tries it on one machine, and no customer's transcript waits at this account: calls may take so many
            // lines a minute and a day, still less than Groq's real 10 and 100. CompanyRoom gives half of what stands here.
            config(['madad.MA-14a.limits.groq' => ['a_minute' => 2 * (int) $room[1] + 1, 'a_day' => 2 * (int) $room[2] + 1]]);
        } // else its real limits hold: past them it says no to everybody who has this account
        // No customer's sound goes to AssemblyAI or Groq, and none does here: the voices of such a run are a computer's, the
        // database lives as long as the run, and the key it holds is a made-up one (way-out.mjs). A machine that stands is
        // for an app, and there a person may speak: AssemblyAI stays not allowed, unless `start` was told who speaks there.
        $mayHear = getenv('MADAD_STANDS') !== '1' || getenv('MADAD_ASSEMBLYAI_MAY_HEAR') === '1' ? ['assemblyai', 'groq'] : ['groq'];
        // OpenAI hears only in the owner's own trial, whose voice it is, and only when its start says so (machine.mjs).
        if (getenv('MADAD_STANDS') === '1' && getenv('MADAD_OPENAI_MAY_HEAR') === '1') {
            $mayHear[] = 'openai';
        }
        $ears = array_values(array_intersect($mayHear, $real));
        // As if our privacy page named OpenAI for this: only this copy of the list says so.
        $withOpenAi = static function (): string {
            $engines = storage_path('engines.jsonl');
            if (! is_file($engines)) {
                $rows = array_map(static function (string $line): string {
                    $row = json_decode($line, true, 64, JSON_THROW_ON_ERROR);

                    return json_encode($row['id'] === 'gpt-transcribe' ? ['privacy' => ['on_our_page' => true] + $row['privacy']] + $row : $row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                }, array_filter(explode("\n", (string) file_get_contents(config('madad.MA-14a.engines')))));
                file_put_contents($engines, implode("\n", $rows)."\n", LOCK_EX);
            }

            return $engines;
        };
        if ($ears !== []) {
            $rights = 'madad.MA-04d.rights';
            config(['madad.MA-04d.engines_not_allowed' => array_values(array_diff((array) config('madad.MA-04d.engines_not_allowed'), $ears)),
                "{$rights}.ear2.engines" => $ears, "{$rights}.again.engines" => $ears]);
            if (in_array('openai', $ears, true)) {
                config(['madad.MA-14a.engines' => $withOpenAi()]);
            }
        } elseif ($real === []) {
            // OpenAI hears a line again, and AssemblyAI before it in the calls that show every end of a doubt: one company alone
            // cannot outvote the live engine. Groq is let in too, so that only the relay's row keeps it out.
            config(['madad.MA-14a.engines' => $withOpenAi(), 'madad.MA-04d.engines_not_allowed' => array_values(array_diff(config('madad.MA-04d.engines_not_allowed'), ['openai', 'assemblyai', 'groq']))]);
        }
        // The models that translate every finished line (MADAD_TRANSLATES): as if our privacy page named OpenAI, only in this copy.
        if (EveryLine::models() !== []) {
            $rows = array_map(static fn (array $row): array => ['privacy_page' => true] + $row, (array) config('madad.MX-59.models'));
            config(['madad.MX-59.models' => $rows, 'madad.MA-04d.engines_not_allowed' => array_values(array_diff((array) config('madad.MA-04d.engines_not_allowed'), ['openai']))]);
        }
        RelayHealth::$resolveUsing = static fn (): array => ['93.184.215.14']; // it asks only a relay with a public address
        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            $uri = $request->getUri();
            $port = (int) getenv($uri->getHost() === RELAY_HOST ? 'RELAY_PORT' : 'PRETEND_COMPANIES');

            return $request->withUri($uri->withScheme('http')->withHost('127.0.0.1')->withPort($port));
        });
        if (getenv('MADAD_STANDS') === '1') {
            // The made-up person of this machine has no end of a month: what a trial may cost in all, the way out counts (way-out.mjs).
            config(['madad.MA-04d.month_cents_all.pro' => 100_000]);
            // The app opens its live words where the server says. Its key is a made-up one, so only the way out can use it.
            Event::listen(static function (RequestHandled $handled): void {
                $body = $handled->response->getContent();
                $here = 'ws://127.0.0.1:'.getenv('PRETEND_COMPANIES').parse_url(SonioxFallback::WS_URL, PHP_URL_PATH);
                $changed = is_string($body) ? str_replace([SonioxFallback::WS_URL, trim((string) json_encode(SonioxFallback::WS_URL), '"')], $here, $body) : $body;
                if ($changed !== $body) {
                    $handled->response->setContent($changed);
                }
            });
        }
    });

    return $app;
})();
