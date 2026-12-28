<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\User;
use App\Services\Health\ErrorAlerts;
use App\Services\Health\Uptime;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

/*
| QA-H10: the 23-24 November outage went unseen for days, because every alert came from the server that was down.
| Now /healthz answers an outside uptime monitor, the scheduler's heartbeat can ping a dead-man's switch, and errors
| and failed jobs go to a webhook or an email address off the server, rate-limited, and only when one is set.
*/

beforeEach(function () {
    config(['echoledger.alerts.cache_store' => 'array', 'echoledger.backup.status_file' => sys_get_temp_dir().'/el-backup-status-'.bin2hex(random_bytes(6)).'.json']);
    Cache::store('array')->flush();
});

/** The messages the array mailer holds (MAIL_MAILER=array in phpunit.xml). */
function sentRawMails(): array
{
    return iterator_to_array(Mail::mailer('array')->getSymfonyTransport()->messages());
}

describe('/healthz', function () {
    it('says ok with each check named when the scheduler beat recently, and starts no session', function () {
        Cache::put(Uptime::HEARTBEAT, now()->subMinutes(2)->getTimestamp());

        $response = $this->get('/healthz')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', 'ok')->assertJsonPath('checks.cache', 'ok')
            ->assertJsonPath('checks.storage', 'ok')->assertJsonPath('checks.scheduler', 'ok');
        expect($response->headers->getCookies())->toBe([]);
    });

    it('tells a visitor nothing of any account, only each check\'s word', function () {
        Cache::put(Uptime::HEARTBEAT, now()->getTimestamp());
        $owner = User::factory()->create(['email' => 'private.person@example.test', 'name' => 'Private Person']);
        CaptureSession::factory()->create(['user_id' => $owner->id, 'title' => 'Board meeting about the merger']);

        $response = $this->get('/healthz')->assertOk();
        expect(array_keys($response->json()))->toBe(['status', 'checks'])
            ->and(array_unique(array_values($response->json('checks'))))->each->toBeIn(['ok', 'fail', 'off', 'waiting'])
            ->and($response->getContent())->not->toContain('private.person')->not->toContain('merger');
    });

    it('fails (503) when the scheduler has not beaten for 10 minutes', function () {
        $this->get('/healthz')->assertStatus(503)->assertJsonPath('status', 'fail')->assertJsonPath('checks.scheduler', 'fail');

        Cache::put(Uptime::HEARTBEAT, now()->subMinutes(11)->getTimestamp());
        $this->get('/healthz')->assertStatus(503)->assertJsonPath('checks.scheduler', 'fail');
    });

    it('fails when a queued job has waited more than 15 minutes', function () {
        Cache::put(Uptime::HEARTBEAT, now()->getTimestamp());
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(5)->getTimestamp(), 'created_at' => now()->subMinutes(5)->getTimestamp()]);
        $this->get('/healthz')->assertOk()->assertJsonPath('checks.queue', 'ok');

        DB::table('jobs')->update(['available_at' => now()->subMinutes(16)->getTimestamp()]);
        $this->get('/healthz')->assertStatus(503)->assertJsonPath('checks.queue', 'fail');
    });

    it('fails when the last finished backup is older than 36 hours, and waits before the first', function () {
        Cache::put(Uptime::HEARTBEAT, now()->getTimestamp());
        $this->get('/healthz')->assertOk()->assertJsonPath('checks.backup', 'waiting');

        file_put_contents(config('echoledger.backup.status_file'), json_encode(['ok' => true, 'ran_at' => now()->subHours(37)->toIso8601String(), 'last_ok_at' => now()->subHours(37)->toIso8601String()]));
        $this->get('/healthz')->assertStatus(503)->assertJsonPath('checks.backup', 'fail');

        file_put_contents(config('echoledger.backup.status_file'), json_encode(['ok' => true, 'ran_at' => now()->subHours(3)->toIso8601String(), 'last_ok_at' => now()->subHours(3)->toIso8601String()]));
        $this->get('/healthz')->assertOk()->assertJsonPath('checks.backup', 'ok');

        config(['echoledger.backup.local_keep' => 0]);
        $this->get('/healthz')->assertOk()->assertJsonPath('checks.backup', 'off');
    });
});

describe('the scheduler heartbeat', function () {
    it('beats every minute and pings the outside URL at most every 4 minutes, only when one is set', function () {
        Http::fake(['hc-ping.example/*' => Http::response('OK')]);
        $this->artisan('echoledger:heartbeat')->assertSuccessful();
        expect(Cache::get(Uptime::HEARTBEAT))->toBeInt();
        Http::assertNothingSent();

        config(['echoledger.alerts.heartbeat_url' => 'https://hc-ping.example/a-check']);
        $this->artisan('echoledger:heartbeat')->assertSuccessful();
        $this->artisan('echoledger:heartbeat')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(5)->minutes();
        $this->artisan('echoledger:heartbeat')->assertSuccessful();
        Http::assertSentCount(2);
    });

    it('is scheduled every minute', function () {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'echoledger:heartbeat'));
        expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *');
    });
});

describe('error alerts', function () {
    beforeEach(function () {
        Route::get('/__boom', fn () => throw new RuntimeException('Could not save for ali@example.com, card 4242424242424242'));
    });

    it('sends nothing when no webhook or email is set', function () {
        Http::fake();
        $this->get('/__boom')->assertStatus(500);
        ErrorAlerts::failedJob('App\\Jobs\\TranscribeFinalJob', new RuntimeException('down'));

        Http::assertNothingSent();
        expect(sentRawMails())->toBe([]);
    });

    it('posts an error to the webhook one time, without the person\'s data', function () {
        Http::fake(['ntfy.example/*' => Http::response('{}')]);
        config(['echoledger.alerts.webhook_url' => 'https://ntfy.example/echoledger-alerts']);

        $this->get('/__boom')->assertStatus(500);
        $this->get('/__boom')->assertStatus(500);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->body();

            return $request->hasHeader('Title', 'RuntimeException on echoledger.test')
                && str_contains($body, 'RuntimeException: Could not save for [email], card [number]')
                && str_contains($body, 'GET /__boom')
                && ! str_contains($body, 'ali@example.com') && ! str_contains($body, '4242');
        });
    });

    it('takes every quoted name out of the message, however short, and keeps words like can\'t', function () {
        expect(ErrorAlerts::clean("Couldn't save the project 'Ali Khan' for \"Sara\" or “Bilal”"))
            ->toBe("Couldn't save the project '…' for \"…\" or “…”");
    });

    it('takes out a quoted name with an apostrophe in it', function () {
        expect(ErrorAlerts::clean("Could not save 'Ali Khan's project' today, and can't retry"))
            ->toBe("Could not save '…' today, and can't retry");
    });

    it('takes out a quote that never closes, through to the end', function () {
        expect(ErrorAlerts::clean("Could not save 'Ali Khan and the rest"))->toBe("Could not save '…'")
            ->and(ErrorAlerts::clean('Bad name “Sara Bano'))->toBe('Bad name “…”')
            ->and(ErrorAlerts::clean('Project ‘Ali Khan’ and ‘Sara'))->toBe('Project ‘…’ and ‘…’');
    });

    it('takes out a quoted value that runs over several lines', function () {
        expect(ErrorAlerts::clean("Could not save note 'Call Ali Khan\nabout the merger\r\non Monday' for \"Sara\nBano\""))
            ->toBe("Could not save note '…' for \"…\"");
    });

    it('sends Discord and Slack their own shapes, and JSON to any other address', function () {
        Http::fake();
        foreach (['https://discord.com/api/webhooks/1/x', 'https://hooks.slack.com/services/T/B/x', 'https://alerts.example/hook'] as $url) {
            config(['echoledger.alerts.webhook_url' => $url]);
            ErrorAlerts::problem('test:'.$url, 'Backup failed', ['The disk is full.']);
        }

        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'discord.com') && str_starts_with($r['content'], 'Backup failed on echoledger.test'));
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'slack.com') && str_starts_with($r['text'], 'Backup failed on echoledger.test'));
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'alerts.example') && $r['title'] === 'Backup failed on echoledger.test' && $r['lines'][0] === 'The disk is full.');
    });

    it('sends at most the hour\'s count, and what was held back when the hour is over', function () {
        Http::fake();
        $this->travelTo(now()->startOfHour());
        config(['echoledger.alerts.webhook_url' => 'https://alerts.example/hook', 'echoledger.alerts.per_hour' => 2]);
        foreach (['one', 'two', 'three'] as $name) {
            ErrorAlerts::problem($name, "Problem {$name}");
        }
        Http::assertSentCount(2);

        $this->travel(1)->hours();
        $this->artisan('echoledger:alarms')->assertSuccessful();
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r): bool => $r['title'] === 'Problem three on echoledger.test');
    });

    it('tells of a job that failed for good, by email too', function () {
        Http::fake();
        config(['echoledger.alerts.email' => 'owner@example.test']);
        $job = new SyncJob(Container::getInstance(), json_encode(['displayName' => 'App\\Jobs\\TranscribeFinalJob', 'job' => 'x', 'data' => []]), 'sync', 'default');

        event(new JobFailed('sync', $job, new RuntimeException('The engine timed out')));

        $mails = sentRawMails();
        expect($mails)->toHaveCount(1);
        $message = $mails[0]->getOriginalMessage();
        expect($message->getSubject())->toContain('a recording could not be turned into text')
            ->and($message->getTo()[0]->getAddress())->toBe('owner@example.test')
            ->and($message->getTextBody())->toStartWith('What is broken: A recording could not be turned into text.')->not->toContain('TranscribeFinalJob')->not->toContain('RuntimeException');
        // The technical words are in the list of open problems, for whoever repairs it.
        $this->artisan('echoledger:alarms')->expectsOutputToContain('Job: TranscribeFinalJob')->expectsOutputToContain('RuntimeException: The engine timed out')->assertSuccessful();
    });

    it('never breaks the request when the webhook is down', function () {
        Http::fake(['*' => Http::failedConnection()]);
        config(['echoledger.alerts.webhook_url' => 'https://alerts.example/hook']);

        $this->get('/__boom')->assertStatus(500);
        $this->get('/__boom')->assertStatus(500);
    });
});
