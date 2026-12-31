<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Services\Assist\AssistRecords;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/../Database/Support/meeting_saves.php';

uses(ApiClient::class);

/*
 * A Call Assistant session is ended by its app, by a delete, by the person's next start or by the job of every 5 minutes, and
 * two of them can come at the same moment. It has one end and one report all the same. And one whose app shows at that very
 * moment that it is there stays on. On MariaDB the second one has a connection of its own (Database/Support/meeting_saves.php).
 */

beforeEach(function () {
    saveForEverybody($this);
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    assistRelaySetUp();
    Queue::fake();
    $this->device = assistPerson('pro');
    $this->begin = fn (): string => (string) $this->api(Fx::token($this->device))
        ->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
    $this->id = ($this->begin)();
    $this->session = fn (): AssistSession => AssistSession::query()->withoutGlobalScopes()->findOrFail($this->id);
    $this->send = fn (string $what, array $with = []): TestResponse => $this->api(Fx::token($this->device))->postJson("/api/assist/sessions/{$this->id}/{$what}", $with);
    // How often its report was asked for.
    $this->reports = fn (): int => Queue::pushed(MakeAssistReportJob::class, fn (MakeAssistReportJob $job): bool => $job->sessionId === $this->id)->count();
    // Its app shows that it is there: with a new token, in HTTP mode also with a line.
    $this->shows = fn (AssistSession $session): mixed => $session->transport === 'http'
        ? AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'm-1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Good morning.'])
        : AssistRecords::signOfLife($session);
    // The statement at which somebody else has to wait for a row our transaction holds, null when there is none.
    $this->waitsAt = function (Closure $do): ?string {
        try {
            asSomebodyElse($do);
        } catch (QueryException $e) {
            return ($e->errorInfo[1] ?? null) === 1205 ? plainSql($e->getSql()) : throw $e;
        }

        return null;
    };
    // Its app has not asked for a token since: the job will take it for gone.
    $this->travel(21)->minutes();
});

afterEach(fn () => putBackWhatWasThere($this));

it('leaves a call on whose app shows that it is there right before the job would end it', function (string $transport, string $what, array $with) {
    ($this->session)()->forceFill(['transport' => $transport])->save();
    // Somebody else's app stays away: the job goes on with that one.
    $person = assistPerson('pro');
    $gone = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $person->workspace_id, 'user_id' => $person->user_id, 'mode' => 'fast', 'practice' => false,
        'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subMinutes(21), 'last_token_at' => now()->subMinutes(21)]);
    // The job has read the call, and has not locked it yet.
    $met = meanwhile('/^select \* from assist_sessions where assist_sessions\.id = \? limit 1$/', fn () => ($this->send)($what, $with)->assertOk());

    Artisan::call('assist:sweep');

    expect($met())->toBe(1)->and(($this->session)()->status)->toBe('active')->and(($this->reports)())->toBe(0)
        ->and($gone->fresh()->status)->toBe('ended')->and($gone->fresh()->seconds_used)->toBe(900);
})->with([
    'it asks for a new token' => ['relay', 'token', []],
    'it sends a line in HTTP mode' => ['http', 'turns', ['turns' => [['client_ref' => 'm-1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Good morning.']]]],
]);

it('ends a session once when two runs of the job meet', function () {
    $met = meanwhile('/^select \* from assist_sessions where assist_sessions\.id = \? limit 1$/', fn () => Artisan::call('assist:sweep'));

    Artisan::call('assist:sweep');

    expect($met())->toBe(1)->and(($this->session)()->status)->toBe('ended')->and(($this->session)()->seconds_used)->toBe(900)->and(($this->reports)())->toBe(1);
});

it('tells an app that the job has just ended its session, and leaves that end as it is', function (string $what) {
    // The app's request has read the session, still on, when the job comes.
    $met = meanwhile('/^select \* from assist_sessions where .*assist_sessions\.id = \?/', fn () => Artisan::call('assist:sweep'));

    ($this->send)($what)->assertStatus(409)->assertJsonPath('code', 'session_ended');

    expect($met())->toBe(1)->and(($this->session)()->seconds_used)->toBe(900)->and(($this->reports)())->toBe(1);
})->with(['it asks for a new token' => ['token'], 'it ends it itself' => ['end']]);

it('ends a session once when its app sends the end twice', function () {
    // The app is there again, so its session ends when it says so: after 26 minutes.
    ($this->send)('token')->assertOk();
    $this->travel(5)->minutes();
    // The second request has read the session, still on, and gets its turn 40 seconds after the first one is done.
    $met = meanwhile('/^select \* from assist_sessions where .*assist_sessions\.id = \?/', function (): void {
        ($this->send)('end')->assertOk();
        $this->travel(40)->seconds();
    });

    ($this->send)('end')->assertStatus(409)->assertJsonPath('code', 'session_ended');

    expect($met())->toBe(1)->and(($this->session)()->seconds_used)->toBe(26 * 60)->and(($this->reports)())->toBe(1);
});

it('keeps the end the job gave a session that is deleted at that moment, and makes no report of it', function () {
    $met = meanwhile('/^select \* from assist_sessions where .*assist_sessions\.id = \?/', fn () => Artisan::call('assist:sweep'));

    $this->api(Fx::token($this->device))->deleteJson("/api/assist/sessions/{$this->id}")->assertNoContent();
    // The report the job asked for comes after the delete.
    (new MakeAssistReportJob($this->id))->handle();

    expect($met())->toBe(1)->and(($this->session)()->trashed())->toBeTrue()
        ->and(($this->session)())->toMatchArray(['status' => 'ended', 'seconds_used' => 900, 'report_status' => 'none', 'report' => null]);
});

it('keeps the end somebody else gives a session while the next start looks at it', function () {
    // Not where its last token ran out, so it shows who wrote the end.
    $met = meanwhile('/^select \* from assist_sessions where user_id = \? and status = \? and \(last_token_at/', function (): void {
        $session = ($this->session)();
        AssistSessionController::close($session, now()->subMinutes(11));
        MakeAssistReportJob::enqueue($session);
    });

    $next = ($this->begin)();

    expect($met())->toBe(1)->and($next)->not->toBe($this->id)->and(($this->session)()->seconds_used)->toBe(600)->and(($this->reports)())->toBe(1);
});

/*
 * Only a server that locks rows shows the rest. Whoever ends a session looks at it under the lock of its row, so the second one
 * waits before it looks. Waiting only before it saves would be too late: it would save what it decided from an old look.
 */

it('makes the job wait before it looks at a call whose app is just showing that it is there, and leaves it on', function (string $transport) {
    ($this->session)()->forceFill(['transport' => $transport])->save();
    $session = asSomebodyElse($this->session);
    DB::beginTransaction();
    ($this->shows)(($this->session)());

    expect(($this->waitsAt)(fn () => AssistRecords::endIfGone($session)))->toStartWith('select * from assist_sessions')->toEndWith('for update');
    DB::commit();

    expect(asSomebodyElse(fn (): bool => AssistRecords::endIfGone($session)))->toBeFalse()
        ->and(($this->session)()->status)->toBe('active')->and(($this->reports)())->toBe(0);
})->with(['with a new token' => ['relay'], 'with a line in HTTP mode' => ['http']])->skip(fn (): bool => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('gives an app no new token and takes no line of it once the job is ending its session', function (string $transport, string $what, array $with) {
    ($this->session)()->forceFill(['transport' => $transport])->save();
    // The job has looked at the session under its lock, and has not ended it yet. An app that is told yes now would go on
    // in a call that is over.
    $waits = null;
    $met = meanwhile('/^select \* from assist_sessions where assist_sessions\.id = \? limit 1 for update$/', function () use (&$waits): void {
        $waits = hasToWait(fn () => ($this->shows)(($this->session)()));
    });

    Artisan::call('assist:sweep');

    expect($met())->toBe(1)->and($waits)->toBeTrue()->and(($this->session)()->seconds_used)->toBe(900)->and(($this->reports)())->toBe(1);
    ($this->send)($what, $with)->assertStatus(409)->assertJsonPath('code', 'session_ended');
})->with([
    'it asks for a new token' => ['relay', 'token', []],
    'it sends a line in HTTP mode' => ['http', 'turns', ['turns' => [['client_ref' => 'm-1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Good morning.']]]],
])->skip(fn (): bool => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('makes a delete wait before it looks at a session that is just being ended, and keeps that end', function () {
    // Both have read the session, still on: one comes while the end is being saved, one right after it.
    [$during, $after] = asSomebodyElse(fn (): array => [($this->session)(), ($this->session)()]);
    DB::beginTransaction();
    AssistSessionController::close(($this->session)(), now()->subMinutes(5));

    expect(($this->waitsAt)(fn () => AssistRecords::eraseSession($during)))->toStartWith('select * from assist_sessions')->toEndWith('for update');
    DB::commit();
    asSomebodyElse(fn () => AssistRecords::eraseSession($after));

    expect(($this->session)()->trashed())->toBeTrue()->and(($this->session)()->seconds_used)->toBe(16 * 60);
})->skip(fn (): bool => ! locksRows(), 'Only MariaDB and MySQL lock rows.');
