<?php

declare(strict_types=1);

use Anthropic\Core\Exceptions\APIStatusException;
use App\Services\Assist\RelayHealth;
use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\DeployPreflight;
use App\Services\Health\ErrorAlerts;
use App\Services\Health\ReservedFileStore;
use App\Services\MailSettings;
use App\Services\SettingsRepository;
use App\Services\Usage\AiRest;
use App\Services\Usage\StreamingStarts;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../../Support/alarm_mails.php';

/*
| One mail for each problem, in three lines: what is broken, what the customer sees, what we do. The same problem is one
| mail, and one more when it is over (App\Services\Health\Alarms). The website also asks the Call Assistant's server every
| minute; three misses in a row are a problem.
*/

beforeEach(function (): void {
    config(['echoledger.alerts.email' => 'owner@example.test']);
    $this->travelTo(now()->startOfMinute());
});

function callServerAnswers(bool $up): void
{
    Http::swap(new HttpFactory);
    Http::fake(['relay.example.com/healthz' => $up ? Http::response(['status' => 'ok', 'version' => '1.0.3']) : Http::response('Bad gateway', 502)]);
}

describe('the texts', function (): void {
    it('has three sentences and a subject for every kind, plain and whole', function (AlarmKind $kind): void {
        $words = $kind->words(['company' => 'A company', 'does' => 'live captions', 'left' => 'US$19.80', 'old' => '', 'percent' => 81, 'language' => 'Urdu', 'lost' => 6, 'sent' => 240, 'wrong' => 1, 'checked' => 40]);

        expect(array_keys($words))->toBe(['subject', 'broken', 'customer', 'we']);
        foreach ($words as $text) {
            expect($text)->not->toBe('')->not->toContain('{')->not->toContain("\n")->not->toMatch('/@|https?:/');
        }
        foreach (['broken', 'customer', 'we'] as $line) {
            expect($words[$line])->toEndWith('.')->and(mb_strlen($words[$line]))->toBeLessThan(230);
        }
    })->with(AlarmKind::cases());

    it('knows what every queued job of the server is for', function (): void {
        foreach (array_keys(DeployPreflight::JOBS) as $job) {
            expect(AlarmKind::ofJob($job))->not->toBe(AlarmKind::Unknown, $job);
        }
        expect(AlarmKind::ofJob('App\\Jobs\\SomethingNewJob'))->toBe(AlarmKind::Unknown);
    });
});

describe('one mail for each problem', function (): void {
    it('sends three lines when it starts, nothing while it lasts, and three lines when it is over', function (): void {
        ErrorAlerts::problem('backup', 'The backup did not finish', ['The disk of ali@example.com is full.'], AlarmKind::Backup);
        foreach (range(1, 30) as $hour) {
            $this->travel(1)->hours();
            ErrorAlerts::problem('backup', 'The backup did not finish', ['Another reason.'], AlarmKind::Backup);
        }
        expect(alarmMails())->toHaveCount(1);
        $first = alarmMails()[0];
        expectThreeLines($first);
        expect($first['to'])->toBe('owner@example.test')
            ->and($first['subject'])->toMatch('/^\[EchoLedger[^\]]*\] Problem [0-9A-F]{4}: the backup did not finish$/')
            ->and($first['lines'][0])->toBe('What is broken: The backup did not finish.');

        ErrorAlerts::over('backup');
        ErrorAlerts::over('backup');
        expect(alarmMails())->toHaveCount(2);
        $last = alarmMails()[1];
        expectThreeLines($last);
        // The same number, so both mails are seen to be about one thing.
        expect($last['subject'])->toBe(str_replace('Problem', 'Over', $first['subject']))
            ->and($last['lines'][0])->toBe('What is broken: Nothing any more. It was: The backup did not finish.')
            ->and($last['lines'][1])->toBe('What the customer sees: It works again.')
            ->and($last['lines'][2])->toContain('30 hours');
    });

    it('says nothing of a problem that nobody was told of', function (): void {
        ErrorAlerts::over('backup');
        expect(alarmMails())->toBe([]);
    });

    it('says no more than that it was quiet when an error did not come back for a day', function (): void {
        Route::get('/__boom', fn () => throw new RuntimeException('Could not save for ali@example.com'));
        $this->get('/__boom')->assertStatus(500);
        $this->travel(20)->hours();
        $this->get('/__boom')->assertStatus(500);
        $this->travel(20)->hours();
        $this->artisan('echoledger:alarms')->assertSuccessful();
        expect(alarmMails())->toHaveCount(1);
        expectThreeLines(alarmMails()[0]);

        $this->travel(7)->hours();
        $this->artisan('echoledger:alarms')->assertSuccessful();
        $this->artisan('echoledger:alarms')->assertSuccessful();
        expect(alarmMails())->toHaveCount(2)->and(alarmMails()[1]['subject'])->toContain('Quiet')->not->toContain('Over')
            ->and(alarmMails()[1]['lines'][0])->toStartWith('What is broken: It did not happen again for a day. It was: ')
            ->and(alarmMails()[1]['lines'][1])->toBe('What the customer sees: What went wrong then may still be open. Nobody has said that it is repaired.')
            ->and(implode(' ', alarmMails()[1]['lines']))->not->toContain('works again');
        expectThreeLines(alarmMails()[1]);
    });

    it('is closed by whoever repaired it, by the number in the mail, and the next failure is told anew', function (): void {
        ErrorAlerts::failedJob('App\\Jobs\\ProcessFreemiusWebhookJob', new RuntimeException('One customer'));
        $number = array_values(app(Alarms::class)->open())[0]['number'];
        expect(alarmMails()[0]['subject'])->toContain($number);
        $this->artisan('echoledger:alarms --done=ZZZZ')->assertFailed();

        $this->artisan('echoledger:alarms --done='.strtolower($number))->expectsOutputToContain($number.' is closed as repaired.')->assertSuccessful();
        expect(alarmMails())->toHaveCount(2)->and(alarmMails()[1]['subject'])->toContain("Over {$number}")
            ->and(alarmMails()[1]['lines'][2])->toBe('What we do: Nothing more to do. We repaired it.');
        expectThreeLines(alarmMails()[1]);

        $this->travel(20)->hours();
        ErrorAlerts::failedJob('App\\Jobs\\ProcessFreemiusWebhookJob', new RuntimeException('Another customer'));
        expect(alarmMails())->toHaveCount(3)->and(alarmMails()[2]['subject'])->not->toContain($number);
    });

    it('waits an hour before it says again that the same thing is broken, and then says it', function (): void {
        ErrorAlerts::problem('x', 'X', [], AlarmKind::Backup);
        ErrorAlerts::over('x');
        $this->travel(5)->minutes();
        ErrorAlerts::problem('x', 'X', [], AlarmKind::Backup);
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2);

        // Over before anybody was told: both stay unsaid.
        ErrorAlerts::over('x');
        $this->travel(5)->minutes();
        ErrorAlerts::problem('x', 'X', [], AlarmKind::Backup);
        expect(alarmMails())->toHaveCount(2);

        $this->travel(56)->minutes();
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(3)->and(alarmMails()[2]['subject'])->toContain('Problem');
    });

    it('holds back more than the hour\'s count, and sends them when the hour is over', function (): void {
        config(['echoledger.alerts.per_hour' => 2]);
        $this->travelTo(now()->startOfHour());
        foreach (['one', 'two', 'three'] as $key) {
            ErrorAlerts::problem($key, $key, [], AlarmKind::Unknown);
        }
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2);

        $this->travel(61)->minutes();
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(3);
        // Three problems, three numbers.
        expect(array_unique(array_column(alarmMails(), 'subject')))->toHaveCount(3);
    });

    it('tries again when the mail could not go, and says it is over only when somebody heard of it', function (): void {
        $down = true;
        Event::listen(MessageSending::class, function () use (&$down): void {
            if ($down) {
                throw new TransportException('Connection could not be established with host "smtp.example.test:587"');
            }
        });
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        ErrorAlerts::problem('other', 'Other', [], AlarmKind::Unknown);
        $this->travel(5)->minutes();
        ErrorAlerts::over('other');
        $this->travel(6)->minutes();
        $down = false;
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toContain('backup');

        // And the mail that it is over is tried again too.
        $down = true;
        ErrorAlerts::over('backup');
        expect(alarmMails())->toHaveCount(1);
        $down = false;
        $this->travel(11)->minutes();
        $this->artisan('echoledger:alarms');
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2)->and(alarmMails()[1]['subject'])->toContain('Over');
    });

    it('sends the problems of the server to every super admin too, each address one time, and errors only to the address of the alarms', function (): void {
        Fx::superAdmin(['email' => 'Owner@example.test']);
        Fx::superAdmin(['email' => 'second@example.test']);
        Fx::superAdmin(['email' => 'gone@example.test', 'suspended_at' => now()]);
        Fx::user(['email' => 'person@example.test']);

        ErrorAlerts::problem('php', 'PHP', [], AlarmKind::Php);
        expect(array_map('strtolower', array_column(alarmMails(), 'to')))->toEqualCanonicalizing(['owner@example.test', 'second@example.test']);
        ErrorAlerts::problem('some', 'Some', [], AlarmKind::Unknown);
        expect(alarmMails())->toHaveCount(3)->and(alarmMails()[2]['to'])->toBe('owner@example.test');
    });

    it('stays the same problem when a deploy empties the cache', function (): void {
        config(['echoledger.alerts.cache_store' => 'alerts', 'cache.stores.alerts.path' => $folder = sys_get_temp_dir().'/el-alarms-'.bin2hex(random_bytes(6))]);
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        $this->artisan('cache:clear')->assertSuccessful();
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        expect(alarmMails())->toHaveCount(1);
        ErrorAlerts::over('backup');
        expect(alarmMails())->toHaveCount(2);
        File::deleteDirectory($folder);
    });
});

describe('what kind of problem it is', function (): void {
    it('is one mail when the database is away, however many places meet it, and over when it answers', function (): void {
        foreach (['2002] Connection refused', '1040] Too many connections', '2006] MySQL server has gone away'] as $i => $why) {
            Route::get('/__db'.$i, fn () => throw new QueryException('mariadb', 'select * from users where email = ?', ['ali@example.com'], new PDOException("SQLSTATE[HY000] [{$why}")));
            $this->get('/__db'.$i)->assertStatus(500);
        }
        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toBe('What is broken: The server cannot reach its database.');
        expectThreeLines(alarmMails()[0]);

        // It answers (here it always does), but ten quiet minutes have to pass.
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(1);
        $this->travel(11)->minutes();
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2)->and(alarmMails()[1]['lines'][1])->toBe('What the customer sees: It works again.');
    });

    it('keeps a mistake in one question to the database apart from a database that is away', function (): void {
        Route::get('/__sql', fn () => throw new QueryException('mariadb', 'select nothing', [], new PDOException('SQLSTATE[42S22]: Column not found: 1054 Unknown column')));
        $this->get('/__sql')->assertStatus(500);
        expect(alarmMails()[0]['lines'][0])->toContain('We do not know yet which part');
    });

    it('names a full disk', function (): void {
        Route::get('/__disk', fn () => throw new ErrorException('fwrite(): Write of 8192 bytes failed with errno=28 No space left on device'));
        $this->get('/__disk')->assertStatus(500);
        expect(alarmMails()[0]['lines'][0])->toBe('What is broken: The disk of the server is full.');
        expectThreeLines(alarmMails()[0]);
    });

    it('names the company that refuses, and that only the owner can pay', function (int $status, string $broken, string $we): void {
        Http::swap(new HttpFactory);
        Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'Account of Ali Khan']], $status)]);
        Route::get('/__company', fn () => Http::post('https://api.groq.com/openai/v1/audio/transcriptions')->throw());
        $this->get('/__company')->assertStatus(500);

        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toContain($broken)->and(alarmMails()[0]['lines'][2])->toContain($we)
            ->and(implode(' ', alarmMails()[0]['lines']))->not->toContain('Ali');
        expectThreeLines(alarmMails()[0]);
    })->with([
        'no credit' => [402, 'Groq takes nothing more from us: the credit is used up.', 'Only you can pay'],
        'the key' => [401, 'Groq does not accept our key.', 'key'],
        'no room' => [429, 'Groq has no room for more from us', 'more room'],
    ]);

    it('tells the owner of the monthly budget too: a company answers the same when that is reached', function (): void {
        ErrorAlerts::company('soniox', AlarmKind::NoCredit, 'The text of a recording');
        $this->artisan('echoledger:alarms');
        expect(alarmMails()[0]['lines'][2])->toContain('add credit')->toContain('monthly budget');
    });

    it('says it once when the AI company has no credit for us, and that it is over with the first answer', function (): void {
        AiRest::refused(AiRest::NO_CREDIT);
        AiRest::refused(AiRest::NO_CREDIT);
        // Nobody who waits for an answer waits for the mail: the next run of the minute sends it.
        expect(alarmMails())->toBe([]);
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toBe('What is broken: Anthropic takes nothing more from us: the credit is used up.');
        expectThreeLines(alarmMails()[0]);

        $this->travel(10)->minutes();
        AiRest::answered((int) now()->getTimestampMs());
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2)->and(alarmMails()[1]['subject'])->toContain('Over');
    });

    it('says it once when the AI company does not accept our key, in a question or in a job, and that it is over with the next answer', function (int $status): void {
        $refused = APIStatusException::from(new Psr7Request('POST', 'https://api.anthropic.com/v1/messages'),
            new Psr7Response($status, ['content-type' => 'application/json'], (string) json_encode(['type' => 'error', 'error' => ['type' => $status === 401 ? 'authentication_error' : 'permission_error', 'message' => 'invalid x-api-key']])));
        expect(fn () => AiRest::ask(fn () => throw $refused))->toThrow(APIStatusException::class);
        ErrorAlerts::failedJob('App\\Jobs\\MakeCallNotesJob', $refused);
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toBe('What is broken: Anthropic does not accept our key.');
        expectThreeLines(alarmMails()[0]);

        $this->travel(10)->minutes();
        expect(AiRest::ask(fn () => 'an answer'))->toBe('an answer');
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2)->and(alarmMails()[1]['subject'])->toContain('Over');
    })->with([401, 403]);

    it('is one mail for one account, wherever it is met, and it names all that the company does for us', function (): void {
        ErrorAlerts::company('soniox', AlarmKind::NoCredit, 'A live stream', live: true);
        ErrorAlerts::company('soniox', AlarmKind::NoCredit, 'The text of a recording');
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][1])->toContain('live captions, live translation and the text of some recordings');
        expectThreeLines(alarmMails()[0]);
    });

    it('does not take a key for a live stream as proof of credit when it was the text of a recording that was refused', function (): void {
        $gives = new Response(new Psr7Response(201, [], '{"api_key":"temp"}'));
        ErrorAlerts::company('soniox', AlarmKind::NoCredit, 'The text of a recording');
        ErrorAlerts::company('soniox', AlarmKind::BadKey, 'The text of a recording');
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2);

        $this->travel(11)->minutes();
        ErrorAlerts::liveAnswer('soniox', $gives);
        $this->artisan('echoledger:alarms');
        // The key is known again; the credit is not.
        expect(alarmMails())->toHaveCount(3)->and(alarmMails()[2]['lines'][0])->toContain('does not accept our key');

        // A text that was asked for before the refusal proves nothing, one that was asked for after it does.
        ErrorAlerts::companyWorks('soniox', now()->subMinutes(20)->getTimestamp());
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(3);
        ErrorAlerts::companyWorks('soniox', now()->subMinute()->getTimestamp());
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(4)->and(alarmMails()[3]['lines'][0])->toContain('the credit is used up');
    });

    it('says when live captions have no room, without holding up the person who starts them', function (): void {
        app(SettingsRepository::class)->set(StreamingStarts::SETTING, 2);
        $starts = app(StreamingStarts::class);
        $starts->admit(1, 'device-a', 'assemblyai', 2);
        // The person's own share is no lack of room; the account's limit is.
        expect($starts->admit(1, 'device-a', 'assemblyai', 2))->toBeInt();
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toBe([]);
        expect($starts->admit(2, 'device-b', 'assemblyai', 2))->toBeInt()->and(alarmMails())->toBe([]);
        $this->artisan('echoledger:alarms');
        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toContain('AssemblyAI has no room for more from us');
        expectThreeLines(alarmMails()[0]);
    });

    it('is one mail for a job that failed for good, not one for the job and one for its error', function (): void {
        try {
            dispatch(new FailingAlarmJob);
        } catch (RuntimeException $e) {
            report($e);
        }
        expect(alarmMails())->toHaveCount(1);
        expectThreeLines(alarmMails()[0]);
    });
});

final class FailingAlarmJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('The engine timed out for ali@example.com');
    }
}

describe('the watch on the Call Assistant\'s server', function (): void {
    beforeEach(function (): void {
        RelayHealth::$resolveUsing = fn (string $host): array => ['93.184.215.14'];
        app(SettingsRepository::class)->set('relay.url', 'wss://relay.example.com/v1/assist');
    });
    afterEach(function (): void {
        RelayHealth::$resolveUsing = null;
    });

    it('sends one mail after three misses in a row, and one when it answers again', function (): void {
        $minute = function (bool $up): int {
            callServerAnswers($up);
            $this->artisan('assist:relay-check')->assertSuccessful();
            $this->travel(1)->minutes();

            return count(alarmMails());
        };
        expect($minute(true))->toBe(0)
            // Two misses and an answer: a blip.
            ->and($minute(false))->toBe(0)->and($minute(false))->toBe(0)->and($minute(true))->toBe(0)
            // An outage of ten minutes.
            ->and($minute(false))->toBe(0)->and($minute(false))->toBe(0)->and($minute(false))->toBe(1);
        foreach (range(1, 7) as $_) {
            expect($minute(false))->toBe(1);
        }
        expectThreeLines(alarmMails()[0]);
        expect(alarmMails()[0]['lines'][0])->toBe('What is broken: The call server does not answer. The Call Assistant runs on it.')
            ->and(alarmMails()[0]['subject'])->toContain('the call server does not answer');

        // It is over when it answers three times in a row.
        expect($minute(true))->toBe(1)->and($minute(false))->toBe(1)->and($minute(true))->toBe(1)->and($minute(true))->toBe(1)->and($minute(true))->toBe(2);
        expectThreeLines(alarmMails()[1]);
        expect(alarmMails()[1]['subject'])->toContain('Over')->and($minute(true))->toBe(2);
    });

    it('forgets the problem when the Call Assistant has no server any more', function (): void {
        callServerAnswers(false);
        foreach (range(1, 3) as $_) {
            $this->artisan('assist:relay-check');
            $this->travel(1)->minutes();
        }
        app(SettingsRepository::class)->set('relay.url', '');
        $this->artisan('assist:relay-check');
        expect(alarmMails())->toHaveCount(2);
    });

    it('asks every minute', function (): void {
        $of = fn (string $command) => collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, $command));
        expect($of('assist:relay-check')->expression)->toBe('* * * * *')->and($of('echoledger:alarms')->expression)->toBe('* * * * *');
    });
});

it('lists the open problems for whoever repairs them, with the technical words that the mail leaves out', function (): void {
    $this->artisan('echoledger:alarms')->expectsOutputToContain('No open problem')->assertSuccessful();
    ErrorAlerts::problem('backup', 'The backup did not finish', ['The bucket did not answer.'], AlarmKind::Backup);
    $this->artisan('echoledger:alarms')->expectsOutputToContain('The backup did not finish on echoledger.test')->expectsOutputToContain('The bucket did not answer.')->assertSuccessful();
});

describe('the memory of the alarms', function (): void {
    beforeEach(function (): void {
        $this->folder = sys_get_temp_dir().'/el-alarms-'.bin2hex(random_bytes(6));
        config(['echoledger.alerts.cache_store' => 'alerts', 'cache.stores.alerts.path' => $this->folder]);
    });

    afterEach(fn () => File::deleteDirectory($this->folder));

    it('takes its room on the disk with the first run and never asks for more, so a full disk stops no mail', function (): void {
        $this->artisan('echoledger:alarms')->assertSuccessful();
        $room = function (): array {
            clearstatcache();

            return array_map(static fn (string $file): array => array_intersect_key(stat($file), ['ino' => 0, 'size' => 0, 'blocks' => 0]), glob($this->folder.'/*'));
        };
        $before = $room();
        expect(array_sum(array_column($before, 'blocks')) * 512)->toBeGreaterThanOrEqual(2 * ReservedFileStore::HALF);

        config(['echoledger.alerts.per_hour' => 500]);
        foreach (range(1, 210) as $i) {
            ErrorAlerts::problem("some-{$i}", str_repeat('A long title ', 12), [str_repeat('x', 240), str_repeat('y', 240)], AlarmKind::Unknown, now: $i <= 3);
        }
        expect(alarmMails())->toHaveCount(3)->and(app(Alarms::class)->open())->toHaveCount(200);
        ErrorAlerts::over('some-1');
        expect(alarmMails())->toHaveCount(4)->and($room())->toBe($before);
    });

    it('still knows what was there when a write broke off', function (): void {
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        $store = Cache::store('alerts');
        $store->forever('one', 1);
        $store->forever('two', 2);

        // The newest half is spoilt: the one before is whole.
        $text = (string) file_get_contents($this->folder.'/open-problems');
        file_put_contents($this->folder.'/open-problems', str_replace('"two"', '"tw?"', $text));
        expect($store->get('two'))->toBeNull()->and($store->get('one'))->toBe(1);
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        expect(alarmMails())->toHaveCount(1);
    });

    it('keeps each thing as long as it was told to, and forgets it when asked', function (): void {
        $store = Cache::store('alerts');
        $store->put('row', ['ok' => false, 'times' => 2], 60);
        $store->forever('kept', 'yes');
        expect($store->get('row'))->toBe(['ok' => false, 'times' => 2])->and($store->increment('count'))->toBe(1)->and($store->increment('count', 2))->toBe(3);
        $this->travel(61)->seconds();
        expect($store->get('row'))->toBeNull()->and($store->get('kept'))->toBe('yes');
        $store->forget('kept');
        expect($store->get('kept'))->toBeNull()->and($store->get('count'))->toBe(3);
        $store->flush();
        expect($store->get('count'))->toBeNull();
    });

    it('lets one at a time change it', function (): void {
        $first = Cache::store('alerts')->lock('alarms', 10);
        $second = Cache::store('alerts')->lock('alarms', 10);
        expect($first->get())->toBeTrue()->and($second->get())->toBeFalse();
        $first->release();
        expect($second->get())->toBeTrue();
        $second->release();
    });

    it('mails each full hour when nothing can be kept at all', function (): void {
        config(['cache.stores.alerts.path' => '/dev/null/alarms']);
        $this->travelTo(now()->setTime(10, 59));
        // Whoever meets a problem then does not wait for a file that cannot be made.
        $began = hrtime(true);
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        expect((hrtime(true) - $began) / 1e9)->toBeLessThan(1.0);
        $this->artisan('echoledger:alarms')->assertFailed();
        expect(alarmMails())->toBe([]);

        foreach (range(1, 61) as $_) {
            $this->travel(1)->minutes();
            $this->artisan('echoledger:alarms')->assertFailed();
        }
        expect(alarmMails())->toHaveCount(2);
        expectThreeLines(alarmMails()[0]);
    });
});

it('never breaks what it is told by', function (): void {
    config(['echoledger.alerts.cache_store' => 'no-such-store']);
    ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
    ErrorAlerts::over('backup');
    $starts = app(StreamingStarts::class);
    expect($starts->admit(1, 'device-a', 'assemblyai', 2))->not->toBeInt()->and(app(Alarms::class))->toBeInstanceOf(Alarms::class);
    expect(Cache::get('nothing'))->toBeNull();
});

describe('the test mail', function (): void {
    beforeEach(function (): void {
        // The mail account of the .env, and another one in Settings → Email, as on the live server.
        $this->env = fn (string $mailer) => config(['mail.default' => $mailer, 'mail.mailers.smtp' => ['transport' => 'array'], 'mail.from' => ['address' => 'alarms@example.test', 'name' => 'Alarms']]);
        app(SettingsRepository::class)->setMany(['mail.host' => 'smtp.console.example.test', 'mail.port' => 465, 'mail.encryption' => 'ssl', 'mail.from_address' => 'console@example.test']);
        app()->forgetInstance(MailSettings::class);
        app()->forgetInstance('mail.manager');
        Mail::clearResolvedInstances();
        $this->sent = [];
        Event::listen(MessageSent::class, function (MessageSent $event): void {
            $this->sent[] = $event->message;
        });
    });

    it('goes through the account of the .env, which is the one that is left when the database is away', function (): void {
        ($this->env)('smtp');
        $this->artisan('echoledger:alarms', ['--test-mail' => true])->expectsOutputToContain('The test mail was sent')->assertSuccessful();

        $mail = $this->sent[0];
        expect($mail->getFrom()[0]->getAddress())->toBe('alarms@example.test')->and($mail->getTo()[0]->getAddress())->toBe('owner@example.test')
            ->and((string) $mail->getSubject())->toContain('Test')->and($this->sent)->toHaveCount(1);
    });

    it('fails when the .env has no account, or nobody to write to', function (string $mailer, string $to): void {
        ($this->env)($mailer);
        config(['echoledger.alerts.email' => $to]);
        $this->artisan('echoledger:alarms', ['--test-mail' => true])->assertFailed();
    })->with([['log', 'owner@example.test'], ['smtp', '']]);

    it('knows whether the mails to customers have an account of their own, or would go through the alarms\' one', function (array $admin, bool $own): void {
        app(SettingsRepository::class)->setMany($admin);
        $run = $this->artisan('echoledger:alarms', ['--own-account' => true]);
        $own ? $run->assertSuccessful() : $run->expectsOutputToContain('Admin, Settings, Email')->assertFailed();
        $run->run();
        expect($this->sent)->toBe([]);
    })->with([[[], true], [['mail.host' => ''], false], [['mail.from_address' => null], false]]);

    it('does not blame the settings when it is the database that is away', function (): void {
        $before = config('database.default');
        config(['database.connections.away' => ['driver' => 'sqlite', 'database' => '/no/such/folder/db.sqlite'], 'database.default' => 'away']);
        $this->artisan('echoledger:alarms', ['--own-account' => true])->expectsOutputToContain('The database does not answer')->doesntExpectOutputToContain('Admin, Settings, Email')->assertFailed()->run();
        config(['database.default' => $before]);
    });

    it('fails without the password in the answer when the mail server says no', function (): void {
        ($this->env)('smtp');
        Event::listen(MessageSending::class, fn () => throw new TransportException('Failed to authenticate with "Pa55-word" 535'));
        $this->artisan('echoledger:alarms', ['--test-mail' => true])->doesntExpectOutputToContain('Pa55-word')->assertFailed();
    });
});
