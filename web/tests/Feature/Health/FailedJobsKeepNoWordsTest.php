<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Jobs\MakeAutoTitleJob;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What went wrong with a job that failed for good stays in `failed_jobs`, for good. A database error has in its words what was
| to be written: the title of a call, its first words, an address. It is kept without them: its class, its SQLSTATE, the
| database's own number, the statement with question marks, and where it happened.
*/

/** A job that saves somebody whose address another account has. */
final class JobWithAnAddressInUse implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(private readonly string $email) {}

    public function handle(): void
    {
        $this->save('My sister Zainab Qureshi', $this->email);
    }

    private function save(string $name, string $email): void
    {
        User::query()->forceCreate(['name' => $name, 'email' => $email, 'password' => 'not-used']);
    }
}

/** A job that fails by itself, with words in its hands. */
final class JobThatGivesUp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        $this->read('My sister Zainab Qureshi has the number 03211234567.');
    }

    private function read(string $words): void
    {
        throw new RuntimeException('Nothing could be made of '.strlen($words).' letters.');
    }
}

/** What `failed_jobs` keeps of [$e]. */
function keptOfError(Throwable $e): string
{
    app('queue.failer')->log('database', 'default', (string) json_encode(['uuid' => (string) Str::uuid()]), $e);

    return (string) DB::table('failed_jobs')->orderByDesc('id')->value('exception');
}

/** The one job in `jobs`, done by the real worker until it gives up. @return string what is kept of its error */
function keptByTheWorker(): string
{
    for ($i = 0; $i < 12 && DB::table('jobs')->count() > 0; $i++) {
        test()->travel(20)->minutes();
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--memory' => 4096]);
    }

    return (string) DB::table('failed_jobs')->sole()->exception;
}

beforeEach(function () {
    config(['queue.default' => 'database']);
});

it('keeps nothing of the call whose title could not be saved', function () {
    Fx::fakeRecordingsDisk();
    $call = Fx::session(Fx::user(), null, ['title' => null, 'status' => SessionStatus::Completed]);
    Fx::readyRecording($call);
    Fx::transcript($call, 'My sister Zainab Qureshi has the number 03211234567 and wants the blue one.');
    DB::table('jobs')->delete();
    DB::statement("create trigger the_disk_is_full before update on capture_sessions when new.title is not null begin select raise(abort, 'disk I/O error'); end");
    MakeAutoTitleJob::dispatch($call->id);

    $kept = keptByTheWorker();

    expect($kept)->toContain('SQLSTATE[23000] 19 (Connection: sqlite, SQL: update "capture_sessions" set ')->toContain('"title" = ?')->toContain("Stack trace:\n#0 ")
        ->and(Str::contains($kept, ['sister', 'Zainab', 'Qureshi', '03211234567', $call->id], ignoreCase: true))->toBeFalse($kept);
    Fx::cleanupDisks();
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'MariaDB saves a test\'s rows for good when a trigger is made.');

it('keeps the class, the SQLSTATE, the statement and the place, and not the value the database itself names', function () {
    Fx::user(['email' => 'zainab@example.test']);
    JobWithAnAddressInUse::dispatch('zainab@example.test');

    $kept = keptByTheWorker();

    [$number, $quote] = DB::getDriverName() === 'sqlite' ? [19, '"'] : [1062, '`'];
    expect($kept)->toStartWith("PDOException: SQLSTATE[23000] {$number} in ")
        ->toContain("\n\nNext Illuminate\\Database\\UniqueConstraintViolationException: SQLSTATE[23000] {$number} (Connection: ")
        ->toContain("SQL: insert into {$quote}users{$quote} ({$quote}name{$quote}, {$quote}email{$quote}, ")->toContain(' values (?, ?, ')
        ->toContain("Stack trace:\n#0 ")->toContain(basename(__FILE__))
        ->and(Str::contains($kept, ['sister', 'Zainab', 'example.test', 'not-used'], ignoreCase: true))->toBeFalse($kept);
});

it('keeps no value either when the error was made by hand, or stands in the words of another one', function (Closure $make) {
    $driver = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'zainab@example.test' for key 'users_email_unique'", 23000);
    $driver->errorInfo = ['23000', 1062, "Duplicate entry 'zainab@example.test' for key 'users_email_unique'"];

    $kept = keptOfError($make($driver));

    expect($kept)->toContain('SQLSTATE[23000] 1062')->toContain(basename(__FILE__))->not->toContain('zainab')->not->toContain('My sister');
})->with([
    'the driver\'s alone' => [fn (PDOException $driver) => $driver],
    'with its values in the statement' => [fn (PDOException $driver) => new QueryException('mariadb', 'update `users` set `name` = ?, `email` = ?', ['My sister', 'zainab@example.test'], $driver)],
    'named by another' => [fn (PDOException $driver) => new RuntimeException('Not saved: '.$driver->getMessage(), previous: new QueryException('mariadb', 'select ?', ['My sister'], $driver))],
]);

it('keeps every other error as PHP writes it', function () {
    $e = new RuntimeException("Expected response code \"250\" but got \"550\".\nNo such user.", 550, new LogicException('before it'));

    expect(keptOfError($e))->toBe((string) $e);
});

it('keeps nothing that a function was given', function () {
    JobThatGivesUp::dispatch();

    $kept = keptByTheWorker();

    expect($kept)->toStartWith('RuntimeException: Nothing could be made of 52 letters. in ')->toContain('JobThatGivesUp->read()')->not->toContain('My sister');
});

it('says a statement with question marks in every message, in the log too', function () {
    foreach ((array) config('database.connections') as $name => $connection) {
        expect($connection['mask_bindings_in_exception_messages'] ?? null)->toBeTrue($name);
    }

    expect(fn () => DB::select('select no_such_column from users where name = ?', ['My sister Zainab']))
        ->toThrow(fn (QueryException $e) => expect($e->getMessage())->toContain('select no_such_column from users where name = ?')->not->toContain('My sister'));
});
