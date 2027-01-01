<?php

declare(strict_types=1);

use App\Mail\PageAfterCallMail;
use App\Mail\SignCodeMail;
use App\Mail\StudentEmailMail;
use App\Mail\SupportMessageMail;
use App\Models\AssistPrep;
use App\Models\User;
use App\Services\Accounts\ErasedPeople;
use App\Services\Accounts\WhoseJob;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Whose a job in the queue is (App\Services\Accounts\WhoseJob), for when an account is erased: said for every class that can
| wait there, by the fields that name an account, never by words. The erased account takes its own jobs along, and nobody
| else's: a message to support that mentions them is still sent.
*/

uses(ApiClient::class);

require_once __DIR__.'/../Assist/Support/prep_helpers.php';

/** Mails whose recipient is not their owner: a customer, our support, somebody who signs, an address that was only typed. */
const WHOSE_JOB_TO_OTHERS = [PageAfterCallMail::class, SupportMessageMail::class, SignCodeMail::class, StudentEmailMail::class];

/** A field with such a name says whose something is. */
const WHOSE_JOB_NAMES = '/^(?:(?:account|user|owner|customer|inviter|sender|member|person)Id|\w*[eE]mail)$/';

beforeEach(function () {
    $this->person = Fx::user(['name' => 'Zainab Qureshi', 'email' => 'zainab@example.test']);
    $this->mate = Fx::user(['name' => 'Bilal Ahmed', 'email' => 'bilal@example.test']);
});

/** @return list<class-string> every class of ours that can wait in the queue, and those of others that our code uses */
function whoseJobQueued(): array
{
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $ours = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen(app_path('/'))));
        preg_match_all('/^use ((?!App\\\\)[\w\\\\]+)(?: as \w+)?;/m', (string) file_get_contents($file->getPathname()), $used);
        foreach ([$ours, ...$used[1]] as $class) {
            if (class_exists($class) && is_a($class, ShouldQueue::class, true) && ! (new ReflectionClass($class))->isAbstract()) {
                $found[$class] = $class;
            }
        }
    }

    return array_values($found);
}

/**
 * One [$class] as our code could make it: [$words] in every text and [$number] in every number, but for the [$fields] named.
 *
 * @param  class-string  $class
 * @param  array<string, mixed>  $fields
 */
function whoseJobMade(string $class, string $words, int $number, array $fields = []): object
{
    $given = [];
    foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $field) {
        $type = (string) $field->getType()?->getName();
        $given[$field->getName()] = $fields[$field->getName()] ?? match ($type) {
            'string' => $words,
            'int' => $number,
            'float' => (float) $number,
            'bool' => true,
            'array' => ['says' => $words],
            default => $type::cases()[0],
        };
    }

    return new $class(...$given);
}

/** [$job] when it has failed for good, as the queue itself writes it. @return int its row in `failed_jobs` */
function whoseJobFailed(object $job, ?string $to = null): int
{
    Queue::connection('database')->push($job instanceof Mailable ? new SendQueuedMailable($job->to($to)) : $job);
    $row = DB::table('jobs')->orderByDesc('id')->first();
    DB::table('jobs')->where('id', $row->id)->delete();
    app('queue.failer')->log('database', 'default', $row->payload, new RuntimeException('Away'));

    return (int) DB::table('failed_jobs')->max('id');
}

it('says of every class that can wait in the queue whose it is', function () {
    $queued = whoseJobQueued();
    // A notification is whose it goes to, whatever it says.
    $missing = array_filter($queued, fn (string $class): bool => ! array_key_exists($class, WhoseJob::FIELDS) && ! is_a($class, Notification::class, true));

    expect(array_values($missing))->toBe([], 'Say whose it is in App\Services\Accounts\WhoseJob::FIELDS: '.implode(', ', $missing)
        .'. A mail to the holder of an account: [\'to\']. One that somebody sends, or that is about somebody: also the field with their address or account number.'
        .' A job that works for an account: the field with its number. A job that carries only the id of a thing, and no words: [].'
        .' Without it, what it carries of an erased account stays in the tables of the queue.')
        ->and(array_values(array_diff(array_keys(WhoseJob::FIELDS), $queued)))->toBe([], 'Nobody queues these any more: take them out of App\Services\Accounts\WhoseJob::FIELDS.')
        ->and(count($queued))->toBeGreaterThan(60);
});

it('takes the jobs of every class along when they are the erased account\'s, and none that only names it in its words', function () {
    $words = 'Zainab Qureshi (zainab@example.test), 03211234567';
    $should = [];
    foreach (array_filter(whoseJobQueued(), fn (string $class): bool => str_starts_with($class, 'App\\')) as $class) {
        $names = array_map(fn (ReflectionParameter $field): string => $field->getName(), (new ReflectionClass($class))->getConstructor()?->getParameters() ?? []);
        $owners = array_values(preg_grep(WHOSE_JOB_NAMES, $names));
        $of = fn (User $user, array $fields): array => array_combine($fields, array_map(fn (string $field): int|string => str_ends_with($field, 'Id') ? $user->id : $user->email, $fields));
        $bilals = $of($this->mate, $owners);
        // Bilal's own, with her in every word of it and her number in every other number; also when he typed nothing but her address.
        $should[whoseJobFailed(whoseJobMade($class, $words, $this->person->id, $bilals), 'bilal@example.test')] = [class_basename($class).' of somebody else that names her', 'stays'];
        $should[whoseJobFailed(whoseJobMade($class, 'zainab@example.test', $this->person->id, $bilals), 'bilal@example.test')] = [class_basename($class).' of somebody else with only her address in its words', 'stays'];
        foreach ($owners as $owner) {
            $should[whoseJobFailed(whoseJobMade($class, $words, $this->mate->id, [...$bilals, ...$of($this->person, [$owner])]), 'bilal@example.test')] = [class_basename($class)." with her as {$owner}", 'goes'];
        }
        if (is_a($class, Mailable::class, true)) {
            $should[whoseJobFailed(whoseJobMade($class, 'Hello', $this->mate->id, $bilals), 'zainab@example.test')]
                = [class_basename($class).' to her address', in_array($class, WHOSE_JOB_TO_OTHERS, true) ? 'stays' : 'goes'];
        }
    }

    app(ErasedPeople::class)->forget($this->person);

    $left = DB::table('failed_jobs')->pluck('id', 'id');
    $wrong = [];
    foreach ($should as $row => [$job, $expected]) {
        if (isset($left[$row]) !== ($expected === 'stays')) {
            $wrong[] = "{$job}: {$expected}";
        }
    }
    expect($wrong)->toBe([], 'App\Services\Accounts\WhoseJob::FIELDS names the wrong fields of these. Each with what should happen to it')
        ->and(count($should))->toBeGreaterThan(170);
});

it('takes a notification that goes to the erased account along, whatever it says, and no other, and leaves a closure', function () {
    config(['queue.default' => 'database']);
    $go = fn (User $to, Notification $notification): SendQueuedNotifications => new SendQueuedNotifications($to, $notification, ['mail']);
    $verify = new VerifyEmail;
    $verify->url = 'https://echoledger.test/app/email-verification/1/zainab@example.test';
    whoseJobFailed($go($this->person, new NoticeOfEmailChangeRequest('zq@example.test', 'https://echoledger.test/block')));
    whoseJobFailed($go($this->person, $verify));
    $id = 'of-a-recording';
    $stay = [
        whoseJobFailed($go($this->mate, new NoticeOfEmailChangeRequest('zainab@example.test', 'https://echoledger.test/block'))),
        whoseJobFailed($go($this->mate, $verify)),
        whoseJobFailed(CallQueuedClosure::create(function () use ($id): void {
            throw new RuntimeException($id);
        })),
    ];

    app(ErasedPeople::class)->forget($this->person);

    expect(DB::table('failed_jobs')->orderBy('id')->pluck('id')->all())->toBe($stay);
});

it('leaves a job alone whose class nobody has said anything about', function () {
    $row = whoseJobFailed((new Mailable)->html('For zainab@example.test'), 'zainab@example.test');

    app(ErasedPeople::class)->forget($this->person);

    expect(DB::table('failed_jobs')->pluck('id')->all())->toBe([$row]);
});

describe('a job that was queued before the update', function () {
    beforeEach(function () {
        config(['queue.default' => 'database']);
        // As the queue of 2.4.0 wrote them: three mails and a job without the number of their account.
        $this->stored = (array) json_decode((string) file_get_contents(base_path('tests/Fixtures/jobs-queued-before-2-4-1.json')), true);
        $this->queue = function (Closure $change): void {
            foreach ($this->stored as $job) {
                $command = $change($job['payload']['data']['command']);
                $job['payload']['data']['command'] = $job['encrypted'] ? Crypt::encrypt($command) : $command;
                DB::table('jobs')->insert(['queue' => $job['queue'], 'payload' => json_encode($job['payload']), 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
            }
        };
    });

    it('is done after it as any other', function () {
        assistRelaySetUp();
        $ai = fakePrepAi();
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'my_name' => 'Ayesha'])->json('id');
        $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods, Faisalabad. About 40 shops on one route.'])->assertCreated();
        config(['queue.default' => 'sync', 'queue.connections.assist-prep.driver' => 'sync']);
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
        config(['queue.default' => 'database']);
        $build = strtolower('01jgq3v3h8x0000000000000bb');
        AssistPrep::query()->withoutGlobalScopes()->whereKey($id)->update(['prep_status' => 'building', 'prep_build_id' => $build]);
        DB::table('jobs')->delete();
        $ai->calls = [];
        ($this->queue)(fn (string $command): string => str_replace('01jgq3v3h8x0000000000000aa', $id, $command));
        expect(DB::table('jobs')->count())->toBe(4);

        for ($i = 0; $i < 8 && DB::table('jobs')->count() > 0; $i++) {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--memory' => 4096]);
        }

        expect(DB::table('failed_jobs')->pluck('exception')->all())->toBe([])->and(DB::table('jobs')->count())->toBe(0);
        $sent = collect(Mail::mailer('array')->getSymfonyTransport()->messages())->map(fn ($sent): array => [$sent->getEnvelope()->getRecipients()[0]->getAddress(), $sent->getOriginalMessage()->getSubject()]);
        expect($sent->all())->toBe([
            ['new@real-looking.io', 'Zainab Qureshi invited you to Zainab Studio on EchoLedger'],
            ['staff@real-looking.io', 'Refund may be due: Pro'],
            ['zainab.new@real-looking.io', 'Your EchoLedger code: 123456'],
        ]);
        expect(collect($ai->calls)->where('call', 'correct')->pluck('input')->all())->toBe(['No, the meeting is with my sister.']);
    });

    it('goes with the account when it is one of our notices to staff about it, and else stays', function () {
        ($this->queue)(fn (string $command): string => $command);

        app(ErasedPeople::class)->forget($this->person);

        $left = DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn (string $payload): string => class_basename(json_decode($payload, true)['displayName']))->all();
        expect($left)->toBe(['InvitationMail', 'EmailCodeMail', 'BuildAssistPrepJob']);
    });
});
