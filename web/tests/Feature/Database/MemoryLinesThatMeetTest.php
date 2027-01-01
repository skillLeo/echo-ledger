<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientMemoryItem;
use App\Services\ChunkedUploadService;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Projects\ProjectTree;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/meeting_saves.php';
require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

uses(InteractsWithDeviceApi::class);

/*
 * A person changes a line of a project's memory at the moment when the notes of its call are written again, or these are
 * written twice at once: the person's words stay or they are told that the line is gone, and no point stands there twice.
 * How to run it on a real server: LocksReadTheNewestRowTest.
 */

beforeEach(function () {
    saveForEverybody($this);
    Mail::fake();
    Queue::fake();
    Storage::fake('recordings');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->owner = Fx::user(['name' => 'Sample Owner', 'email' => 'owner@example.test']);
    $this->device = Fx::device($this->owner);
    $this->project = Fx::client($this->owner);
    $this->ai = fakeClientAi();
    $call = clientCall($this, $this->project)->id;
    $this->writes = fn () => app(ClientWorkspace::class)->makeNotes(CaptureSession::query()->withoutGlobalScopes()->findOrFail($call));
    $this->memory = fn (): array => ClientMemoryItem::query()->withoutGlobalScopes()->where('client_id', $this->project->id)->orderBy('kind')->orderBy('id')->pluck('text', 'id')->all();
    ($this->writes)();
    $this->line = ClientMemoryItem::query()->withoutGlobalScopes()->where('kind', 'decision')->sole()->id; // "Launch on November 15"
    $token = Fx::token($this->device); // made here, for a request that comes in the middle of our transaction
    $this->changes = fn (): TestResponse => $this->asToken($token)->patchJson("/api/clients/{$this->project->id}/memory/{$this->line}", ['text' => 'Launch on December 1']);
    $this->removes = fn (): TestResponse => $this->asToken($token)->deleteJson("/api/clients/{$this->project->id}/memory/{$this->line}");
    $this->adds = fn (string $text): TestResponse => $this->asToken($token)->postJson("/api/clients/{$this->project->id}/memory", ['kind' => 'decision', 'text' => $text]);
    // A second run of the same notes: it has its answer, and only its last step is left.
    $this->second = fn () => (new ReflectionMethod(ClientWorkspace::class, 'remember'))->invoke(app(ClientWorkspace::class),
        CallNote::query()->withoutGlobalScopes()->sole(), CaptureSession::query()->withoutGlobalScopes()->findOrFail($call));
});

afterEach(fn () => putBackWhatWasThere($this));

/** Our run holds the workspace (shared) and has not read the lines; it holds the notes and has read them. */
const BEFORE_THE_LINES = '/^select id from workspaces /';
const AFTER_THE_LINES = '/^select line\.\*, call_notes\.sections from call_notes /';

it('keeps what a person changes while the notes are on their way into the memory', function () {
    $happened = meanwhile(BEFORE_THE_LINES, fn () => ($this->changes)()->assertOk());

    ($this->writes)();

    expect($happened())->toBe(1)->and(array_values(($this->memory)()))->toBe(['Added: Dark mode', 'Launch on December 1', 'Hosting plan (verify)'])
        ->and(($this->memory)())->toHaveKey($this->line);
});

it('tells a person that the line is gone when it was made new after their app had found it', function () {
    $happened = meanwhile('/^select .* from client_memory_items /', fn () => ($this->writes)());

    ($this->changes)()->assertNotFound()->assertJsonPath('code', 'memory_not_found');

    expect($happened())->toBe(1)->and(array_values(($this->memory)()))->toBe(['Added: Dark mode', 'Launch on November 15', 'Hosting plan (verify)'])
        ->and(($this->memory)())->not->toHaveKey($this->line);
});

it('lets a person who changes a line wait while it is decided which ones stay', function () {
    $waits = null;
    $happened = meanwhile(AFTER_THE_LINES, function () use (&$waits): void {
        $this->withoutExceptionHandling();
        $waits = hasToWait($this->changes);
        $this->withExceptionHandling();
    });
    ($this->writes)();

    expect($happened())->toBe(1)->and($waits)->toBeTrue()->and(array_values(($this->memory)()))->toBe(['Added: Dark mode', 'Launch on November 15', 'Hosting plan (verify)']);
    ($this->changes)()->assertNotFound();
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('keeps a person\'s words when the notes come while they are being saved', function () {
    $waits = null;
    $happened = meanwhile('/^select .* from client_memory_items .* for update$/', function () use (&$waits): void {
        $waits = hasToWait($this->second);
    });

    ($this->changes)()->assertOk()->assertJsonPath('data.text', 'Launch on December 1');
    ($this->second)();

    expect($happened())->toBe(1)->and($waits)->toBeTrue()->and(array_values(($this->memory)()))->toBe(['Added: Dark mode', 'Launch on December 1', 'Hosting plan (verify)'])
        ->and(($this->memory)())->toHaveKey($this->line);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets whoever deletes a project of the workspace wait before they hold anything that the notes need', function () {
    $waits = null;
    $happened = meanwhile(AFTER_THE_LINES, function () use (&$waits): void {
        $waits = hasToWait(fn () => DB::transaction(fn () => ProjectTree::lock($this->project->workspace_id)));
    });
    ($this->writes)();

    expect($happened())->toBe(1)->and($waits)->toBeTrue();
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets nobody else wait: not a person who adds a line, nor a recording that starts in the project', function () {
    $waits = [];
    $happened = meanwhile(AFTER_THE_LINES, function () use (&$waits): void {
        $this->withoutExceptionHandling();
        $waits['a line'] = hasToWait(fn () => ($this->adds)('By hand')->assertCreated());
        $waits['a start'] = hasToWait(fn () => DB::transaction(function (): void {
            ChunkedUploadService::holdStarts($this->project->workspace_id, $this->owner->id);
            Fx::session($this->owner, null, ['client_id' => $this->project->id]);
        }));
        $this->withExceptionHandling();
    });
    ($this->writes)();
    $waits['a line'] && ($this->adds)('By hand')->assertCreated();

    // With REPEATABLE READ, which the live server has not, the gaps between the rows are locked too.
    expect($happened())->toBe(1)->and($waits)->toBe(['a line' => locksRows() && DB::connection()->getConfig('isolation_level') === 'REPEATABLE READ', 'a start' => false])
        ->and(array_values(($this->memory)()))->toEqualCanonicalizing(['Added: Dark mode', 'Launch on November 15', 'By hand', 'Hosting plan (verify)']);
});

it('takes a line away all the same when the database stops that for the notes of its call', function (Closure $remove) {
    $stops = 1;
    DB::listen(function (QueryExecuted $event) use (&$stops): void {
        if ($stops > 0 && str_starts_with(plainSql($event->sql), 'delete from client_memory_items')) {
            $stops--;
            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    $remove->call($this);

    expect($stops)->toBe(0)->and(array_values(($this->memory)()))->toBe(['Added: Dark mode', 'Hosting plan (verify)']);
})->with([
    'in an app' => [fn () => ($this->removes)()->assertNoContent()],
    'on the page' => [function (): void {
        Filament::setCurrentPanel('app');
        Livewire::actingAs($this->owner->fresh(), 'web')->test(ViewClient::class, ['record' => $this->project->id])->call('removeMemory', $this->line)->assertOk();
    }],
])->skip(fn () => ! locksRows(), 'Only outside the transaction that a test on SQLite runs in does one begin again.');

it('puts each point there once when a second run of the same notes is done before the first one has looked', function () {
    $happened = meanwhile(BEFORE_THE_LINES, $this->second);
    ($this->writes)();

    expect($happened())->toBe(1)->and(array_values(($this->memory)()))->toBe(['Added: Dark mode', 'Launch on November 15', 'Hosting plan (verify)']);
});

it('lets a second run of the same notes wait when the first one has looked, also while no line is there that could be locked', function () {
    ClientMemoryItem::query()->withoutGlobalScopes()->delete(); // as with the first notes of a call
    $waits = null;
    $happened = meanwhile(AFTER_THE_LINES, function () use (&$waits): void {
        $waits = hasToWait($this->second);
    });
    ($this->writes)();
    ($this->second)();

    expect($happened())->toBe(1)->and($waits)->toBeTrue()->and(array_values(($this->memory)()))->toBe(['Added: Dark mode', 'Launch on November 15', 'Hosting plan (verify)']);
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('puts into the memory what stands in the notes, also when another run of them is done after ours has saved its own', function () {
    $says = fn (string $words) => $this->ai->sections = ['decisions' => [['text' => $words, 'lines' => [3], 'verify' => false]]];
    $happened = meanwhile('/^update call_notes /', function () use ($says): void {
        $says('Launch without music');
        ($this->writes)();
    });
    $says('Launch with music');
    ($this->writes)();

    $notes = CallNote::query()->withoutGlobalScopes()->sole()->sections['decisions'];
    expect($happened())->toBe(1)->and(array_column($notes, 'text'))->toBe(['Launch without music'])->and(array_values(($this->memory)()))->toBe(['Launch without music']);
});

it('leaves the memory of a project alone when the call has notes of another project by now', function () {
    $left = ($this->memory)();
    $other = Fx::client($this->owner, 'Second');
    $happened = meanwhile('/^update call_notes /', function () use ($other): void {
        CaptureSession::query()->withoutGlobalScopes()->update(['client_id' => $other->id]);
        ($this->writes)();
    });
    $this->ai->sections = ['decisions' => [['text' => 'Launch with music', 'lines' => [3], 'verify' => false]]];
    ($this->writes)();

    expect($happened())->toBe(1)->and(($this->memory)())->toBe($left)
        ->and(ClientMemoryItem::query()->withoutGlobalScopes()->where('client_id', $other->id)->pluck('text')->all())->toBe(['Launch with music']);
});

it('writes nothing into a memory that was deleted with its project while the notes were written', function () {
    $happened = meanwhile('/^update usage_ledger /', fn () => app(ProjectTree::class)->delete(Client::query()->withoutGlobalScopes()->findOrFail($this->project->id)));
    ($this->writes)();

    expect($happened())->toBe(1)->and(($this->memory)())->toBe([])->and(CallNote::query()->withoutGlobalScopes()->count())->toBe(0);
});
