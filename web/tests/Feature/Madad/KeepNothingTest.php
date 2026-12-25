<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\AssistSession;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Screen;
use App\Models\UnsavedCall;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\InterfaceFlags;
use App\Services\UnsavedCalls;
use App\Services\Usage\UsageLedger;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

require_once __DIR__.'/../Api/Support/screen_helpers.php';
require_once __DIR__.'/../Assist/Support/assist_helpers.php';

uses(InteractsWithDeviceApi::class);

/*
 * "Read only, keep nothing" (GT-17): the captions of a call run, and after it no audio, no text and no session exists
 * anywhere. The proof looks in every column of every table, not only in the ones this feature knows about.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    app(InterfaceFlags::class)->set(UnsavedCalls::FLAG, true, 0, [], [], 'everyone');
});

/**
 * Every place in the database that holds one of [$needles], as "table: needle". An encrypted value is opened first, so
 * words that stay behind in one are found too.
 *
 * @param  list<string>  $needles
 * @return list<string>
 */
function keepNothingLeftovers(array $needles): array
{
    $found = [];
    foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
        foreach (DB::table($table)->get() as $row) {
            foreach (array_filter((array) $row, is_string(...)) as $value) {
                $text = mb_strtolower($value.' '.rescue(fn (): string => Crypt::decryptString($value), '', false));
                foreach ($needles as $needle) {
                    if (str_contains($text, mb_strtolower($needle))) {
                        $found[] = "{$table}: {$needle}";
                    }
                }
            }
        }
    }

    return array_values(array_unique($found));
}

/** Opens a call that keeps nothing, as the app does at the start of a call. */
function openKeepNothing(object $test, array $overrides = []): string
{
    return (string) $test->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing', ...$overrides])->assertCreated()->json('session.id');
}

describe('opening', function () {
    it('gives the app an id for its captions and stores no recording', function () {
        $this->freezeTime();
        $this->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing', 'language' => 'ar'])->assertCreated()
            ->assertExactJson([
                'session' => ['id' => UnsavedCall::query()->sole()->id, 'client_ref' => 'read-only-1', 'keep' => 'nothing', 'status' => 'recording',
                    'language' => 'ar', 'started_at' => now()->startOfSecond()->toAtomString()],
                'recordings' => [],
                'required_artifacts' => [],
            ]);

        expect(CaptureSession::withTrashed()->count())->toBe(0);
    });

    it('answers a repeated request with the same call', function () {
        $id = openKeepNothing($this);

        $this->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing'])->assertOk()->assertJsonPath('session.id', $id);
        expect(UnsavedCall::query()->count())->toBe(1);
    });

    it('takes nothing that says who or what the call was about', function (string $field, mixed $value) {
        $this->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing', $field => $value])
            ->assertStatus(422)->assertJsonValidationErrors([$field]);

        expect(UnsavedCall::query()->count())->toBe(0)->and(CaptureSession::withTrashed()->count())->toBe(0);
    })->with([
        'a title' => ['title', 'Zephyrine Quillfeather'],
        'a caller' => ['caller', ['name' => 'Zephyrine Quillfeather', 'source' => 'contacts']],
        'a project' => ['client_id', '01ARZ3NDEKTSV4RRFFQ69G5FAV'],
        'a bookmark' => ['markers', [['at_ms' => 1000, 'note' => 'Zephyrine']]],
        'pauses' => ['pauses', [['at_ms' => 1000, 'paused_ms' => 500]]],
        'language marks' => ['language_marks', [['at_ms' => 1000, 'language' => 'ar']]],
        'audio' => ['artifacts', [['role' => 'primary']]],
    ]);

    it('refuses any other choice instead of saving the call', function (mixed $keep) {
        $this->postJson('/api/sessions', Fixtures::openSessionBody(['keep' => $keep]))->assertStatus(422)->assertJsonValidationErrors(['keep']);

        expect(CaptureSession::withTrashed()->count())->toBe(0)->and(UnsavedCall::query()->count())->toBe(0);
    })->with([['everything'], [''], [null], [true], [['nothing']]]);

    it('starts none while the flag is off, saves nothing instead, and still ends one that runs', function () {
        $id = openKeepNothing($this);
        app(InterfaceFlags::class)->set(UnsavedCalls::FLAG, false, 0, [], [], 'off');

        $this->postJson('/api/sessions', ['client_ref' => 'read-only-2', 'keep' => 'nothing'])->assertStatus(403)->assertJsonPath('code', 'turned_off');
        expect(CaptureSession::withTrashed()->count())->toBe(0);
        $this->deleteJson("/api/sessions/{$id}?forever=1")->assertNoContent();
        expect(UnsavedCall::query()->count())->toBe(0);
    });

    it('holds a device to a few open calls', function () {
        foreach (range(1, UnsavedCalls::MAX_OPEN) as $i) {
            openKeepNothing($this, ['client_ref' => "read-only-{$i}"]);
        }

        $this->postJson('/api/sessions', ['client_ref' => 'one-more', 'keep' => 'nothing'])->assertStatus(409)->assertJsonPath('code', 'too_many_open_sessions');
    });

    it('leaves a normal recording as it was', function () {
        openKeepNothing($this);
        $id = $this->openSession(['title' => 'A normal call']);

        expect(CaptureSession::query()->sole()->id)->toBe($id);
        $this->deleteJson("/api/sessions/{$id}")->assertNoContent();
        expect(CaptureSession::onlyTrashed()->sole()->title)->toBe('A normal call');
    });
});

describe('while the call runs', function () {
    it('refuses every request that would keep something of it', function () {
        $id = openKeepNothing($this);
        // What each route asks for before it looks for the recording; a new route without a line here is sent empty.
        $bodies = [
            'api.sessions.screens.store' => ['at_ms' => 1000, 'trigger' => 'manual', 'width' => 1280, 'height' => 720, 'sha256' => hash('sha256', 'x')],
            'api.sessions.ask' => ['question' => 'What was agreed?'],
            'api.sessions.update' => ['title' => 'Zephyrine Quillfeather'],
            'api.sessions.speakers' => ['names' => ['Client' => 'Zephyrine']],
            'api.sessions.send' => ['to' => ['teammate@example.com'], 'emails' => ['teammate@example.com'], 'email' => 'teammate@example.com'],
            'api.assist.sessions.store' => ['platform' => 'desktop', 'recording_session_id' => $id],
        ];
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RouteDefinition $r): bool => ! in_array('GET', $r->methods(), true)
            && (str_starts_with($r->uri(), 'api/sessions/{id}') || $r->getName() === 'api.assist.sessions.store')
            && $r->getName() !== 'api.sessions.destroy');
        expect($routes->count())->toBeGreaterThan(20);

        $kept = [];
        foreach ($routes as $route) {
            $uri = str_replace(['{id}', '{marker}', '{screen}', '{transcript}'], [$id, '1', '01ARZ3NDEKTSV4RRFFQ69G5FAV', '01ARZ3NDEKTSV4RRFFQ69G5FAV'], $route->uri());
            $answer = $this->json($route->methods()[0], '/'.$uri, $bodies[(string) $route->getName()] ?? []);
            if ($answer->status() !== 409 || $answer->json('code') !== UnsavedCalls::CODE) {
                $kept[] = $route->getName().' answered '.$answer->status().' '.$answer->getContent();
            }
        }

        expect($kept)->toBe([])
            ->and(CaptureSession::withTrashed()->count())->toBe(0)
            ->and(AssistSession::query()->withoutGlobalScopes()->withTrashed()->count())->toBe(0)
            ->and(keepNothingLeftovers(['Zephyrine', 'What was agreed']))->toBe([]);
    });

    it('refuses the call\'s audio from an app that recovers after a crash, also long after the call', function (string $when) {
        $id = openKeepNothing($this);
        match ($when) {
            'while it runs' => null,
            'after its end' => $this->deleteJson("/api/sessions/{$id}")->assertNoContent(),
            'weeks after nobody ended it' => [$this->travel(UnsavedCalls::REMEMBER_DAYS)->days(), Artisan::call('sessions:sweep-open')],
            'after a deploy emptied the cache' => [$this->deleteJson("/api/sessions/{$id}")->assertNoContent(), Cache::flush()],
            'after a new sign-in' => [$this->device->delete(), $this->asToken($this->enroll($this->device->user, platform: 'windows')[1])],
        };

        $this->createSession(Fixtures::audio(3000), ['client_ref' => 'read-only-1', 'title' => 'Zephyrine Quillfeather'])
            ->assertStatus(409)->assertJsonPath('code', UnsavedCalls::CODE);
        $this->postJson('/api/sessions', Fixtures::openSessionBody(['client_ref' => 'read-only-1']))->assertStatus(409)->assertJsonPath('code', UnsavedCalls::CODE);

        expect(CaptureSession::withTrashed()->count())->toBe(0)->and(keepNothingLeftovers(['Zephyrine']))->toBe([])
            ->and(Storage::disk('recordings')->allFiles())->toBe([]);
    })->with(['while it runs', 'after its end', 'weeks after nobody ended it', 'after a deploy emptied the cache', 'after a new sign-in']);

    it('lets neither the call nor the Call Assistant begin while the other one is starting', function () {
        assistRelaySetUp();
        $device = assistPerson();
        $this->asToken($device->createToken('device', Device::ABILITIES)->plainTextToken);
        Sleep::fake(syncWithCarbon: true);
        $between = [];
        // In the middle of the assistant's start, after every check of its own.
        AssistSession::creating(function () use (&$between, $device): void {
            $between[] = rescue(fn () => app(UnsavedCalls::class)->open($device, ['client_ref' => 'read-only-1']), fn (Throwable $e): string => $e::class, false);
        });

        $this->postJson('/api/assist/sessions', ['platform' => 'desktop'])->assertCreated();

        expect($between)->toBe([ThrottleRequestsException::class])->and(unscoped(fn (): int => UnsavedCall::query()->count()))->toBe(0);

        AssistSession::query()->withoutGlobalScopes()->forceDelete();
        app(UnsavedCalls::class)->alone($device, function (): void {
            $this->postJson('/api/assist/sessions', ['platform' => 'desktop'])->assertStatus(429)->assertHeader('Retry-After', '2');
        });
        expect(AssistSession::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('keeps the Call Assistant off, which would keep what it hears, but not beside a normal recording or as Practice', function () {
        openKeepNothing($this);
        $start = fn (array $body) => $this->postJson('/api/assist/sessions', ['platform' => 'desktop', ...$body])->json('code');

        // A body the server does not take would prove nothing.
        $refused = [UnsavedCalls::CODE, 'validation_failed'];

        expect($start([]))->toBe(UnsavedCalls::CODE)
            ->and($start(['practice' => true]))->not->toBeIn($refused)
            ->and($start(['recording_session_id' => $this->openSession()]))->not->toBeIn($refused);
        [, $other] = $this->enroll($this->device->user);
        $this->asToken($other);
        expect($start([]))->not->toBeIn($refused);
    });

    it('does not begin while the Call Assistant is on and keeps what it hears', function () {
        $assist = AssistSession::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'device_id' => $this->device->id,
            'mode' => 'fast', 'plan' => 'pro', 'practice' => false, 'platform' => 'desktop', 'transport' => 'http', 'status' => 'active', 'started_at' => now()]);

        $this->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing'])->assertStatus(409)
            ->assertJsonPath('code', 'session_active')->assertJsonPath('session_id', $assist->id);
        expect(UnsavedCall::query()->count())->toBe(0)->and(CaptureSession::withTrashed()->count())->toBe(0);

        $assist->forceFill(['status' => 'ended'])->save();
        openKeepNothing($this);
    });

    it('shows it nowhere: not in the Library, not in Trash, not by its id', function () {
        $id = openKeepNothing($this);

        expect($this->getJson('/api/library?since=2026-01-01T00:00:00Z')->assertOk()->json('data'))->toBe([])
            ->and($this->getJson('/api/library?status=recording')->assertOk()->json('data'))->toBe([])
            ->and($this->getJson('/api/bin')->assertOk()->getContent())->not->toContain($id);
        $this->getJson("/api/sessions/{$id}")->assertNotFound();
    });

    it('is nobody else\'s to see or end', function () {
        $id = openKeepNothing($this);
        [, $other] = $this->enroll();
        $this->asToken($other);

        $this->deleteJson("/api/sessions/{$id}?forever=1")->assertNotFound();
        $this->postJson("/api/sessions/{$id}/opened")->assertNotFound()->assertJsonMissing(['code' => UnsavedCalls::CODE]);

        expect(unscoped(fn (): int => UnsavedCall::query()->count()))->toBe(1);
    });
});

describe('after the call', function () {
    it('leaves no session, no text and no audio anywhere, only the minutes it used', function () {
        $id = openKeepNothing($this, ['client_ref' => 'zephyrine-ref', 'language' => 'ar']);
        UsageLedger::rememberStreamingModel('assemblyai', $id, 'wss://streaming.example.test/v3/ws?speech_model=u3-rt-pro');
        $report = fn (string $ref) => $this->postJson('/api/usage', ['report_id' => $ref, 'use_case' => 'live_captions', 'provider' => 'assemblyai',
            'session_id' => $id, 'streamed_ms' => 60000, 'channels' => 2, 'ended_at' => now()->toIso8601String()])->assertSuccessful();
        $report('0191d5b2-0000-7000-8000-000000000001');

        $this->deleteJson("/api/sessions/{$id}?forever=1")->assertNoContent();
        $report('0191d5b2-0000-7000-8000-000000000002');

        expect(keepNothingLeftovers([$id, 'zephyrine']))->toBe([])
            ->and(Cache::has('stt-granted-model:'.$id))->toBeFalse()
            ->and(Storage::disk('recordings')->allFiles())->toBe([])
            ->and(UsageLedgerEntry::query()->pluck('capture_session_id', 'report_id')->all())->toBe(['0191d5b2-0000-7000-8000-000000000001' => null, '0191d5b2-0000-7000-8000-000000000002' => null]);
        $this->deleteJson("/api/sessions/{$id}?forever=1")->assertNotFound();
    });

    it('ends it without forever too: such a call never goes to Trash', function () {
        $id = openKeepNothing($this);

        $this->deleteJson("/api/sessions/{$id}")->assertNoContent();

        expect(keepNothingLeftovers([$id, 'read-only-1']))->toBe([]);
    });

    it('opens no ended call again, and is only this person\'s', function () {
        $id = openKeepNothing($this);
        $this->deleteJson("/api/sessions/{$id}")->assertNoContent();

        $this->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing'])->assertStatus(409)->assertJsonPath('code', UnsavedCalls::CODE);
        expect(UnsavedCall::query()->count())->toBe(0);
        [, $other] = $this->enroll();
        $this->asToken($other);
        $this->postJson('/api/sessions', Fixtures::openSessionBody(['client_ref' => 'read-only-1']))->assertCreated();
    });

    it('remembers for 30 days only that it is not to be stored, and then nothing', function () {
        $id = openKeepNothing($this);
        $this->deleteJson("/api/sessions/{$id}")->assertNoContent();
        $mark = (array) DB::table('unsaved_call_marks')->sole();
        expect($mark['mark'])->toMatch('/^[0-9a-f]{64}$/')->not->toBe(hash('sha256', $this->device->user_id.'|read-only-1'))
            ->and($mark['forget_on'])->toStartWith(now()->addDays(31)->toDateString());

        $this->travel(UnsavedCalls::REMEMBER_DAYS)->days();
        Artisan::call('sessions:sweep-open');
        expect(DB::table('unsaved_call_marks')->count())->toBe(1);
        $this->travel(1)->days();
        Artisan::call('sessions:sweep-open');
        expect(DB::table('unsaved_call_marks')->count())->toBe(0);
    });

    it('still remembers it after the app\'s key was changed', function () {
        $id = openKeepNothing($this);
        $this->deleteJson("/api/sessions/{$id}")->assertNoContent();
        [$old, $new] = [(string) config('app.key'), 'base64:'.base64_encode(str_repeat('n', 32))];
        $calls = app(UnsavedCalls::class);

        config(['app.key' => $new, 'app.previous_keys' => []]);
        expect($calls->remembers($this->device, 'read-only-1'))->toBeFalse('the test looks at the key');
        config(['app.previous_keys' => ['base64:an-older-one', $old]]);
        expect($calls->remembers($this->device, 'read-only-1'))->toBeTrue()
            ->and($calls->remembers($this->device, 'read-only-2'))->toBeFalse();
    });

    it('removes a call whose app never came back, four hours after its start', function () {
        $this->freezeTime();
        $id = openKeepNothing($this);
        $this->travel(UnsavedCalls::MAX_HOURS * 60 - 1)->minutes();
        Artisan::call('sessions:sweep-open');
        expect(UnsavedCall::query()->count())->toBe(1);

        $this->travel(1)->minutes();
        Artisan::call('sessions:sweep-open');

        expect(keepNothingLeftovers([$id, 'read-only-1']))->toBe([]);
    });

    it('goes with its device and its person', function (string $gone) {
        $id = openKeepNothing($this);

        $gone === 'device' ? $this->device->delete() : DB::table('users')->where('id', $this->device->user_id)->delete();

        expect(DB::table('unsaved_calls')->where('id', $id)->exists())->toBeFalse();
    })->with(['device', 'person']);
});

describe('a recording already open when the person chooses to keep nothing', function () {
    beforeEach(function () {
        $this->id = $this->openSession(['client_ref' => 'normal-1', 'title' => 'Zephyrine Quillfeather', 'caller' => ['name' => 'Zephyrine Quillfeather', 'number' => '+971500000001', 'source' => 'contacts']]);
        $this->call = CaptureSession::query()->findOrFail($this->id);
        // All that a call can gather while it is still open.
        $this->postJson("/api/sessions/{$this->id}/markers", ['at_ms' => 1000, 'note' => 'Zephyrine said yes'])->assertCreated();
        $this->postJson("/api/sessions/{$this->id}/transcripts", ['kind' => 'live', 'provider' => 'assemblyai', 'language' => 'en',
            'segments' => [Fixtures::segment(['text' => 'Zephyrine speaking'])]])->assertSuccessful();
        keepScreen($this->call, screenPicture(), ['window_title' => 'Zephyrine contract']);
        $this->assist = AssistSession::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'device_id' => $this->device->id,
            'capture_session_id' => $this->id, 'mode' => 'fast', 'plan' => 'pro', 'practice' => false, 'platform' => 'desktop', 'transport' => 'http', 'status' => 'active', 'started_at' => now(),
            'summary' => 'Zephyrine agreed', 'facts' => ['client' => 'Zephyrine']]);
        $this->assist->turns()->create(['client_ref' => 'turn-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Zephyrine speaking', 'language' => 'en', 'is_question' => false]);
        $this->assist->suggestions()->create(['suggestion_id' => 'suggestion-1', 'text' => 'Tell Zephyrine yes']);
        $this->person = User::query()->findOrFail($this->device->user_id);
        $this->person->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'item', 'dedupe_key' => 'upload_failed:'.$this->id, 'repeat_count' => 1,
            'data' => ['title' => 'Zephyrine Quillfeather']]);
        app(AuditLog::class)->record('share_created', $this->person->id, $this->call, 'Share link made for Zephyrine Quillfeather', ['title' => 'Zephyrine Quillfeather']);
        // Other people's rows about it: a teammate it was sent to, and support staff who opened it.
        [$teammate, $staff] = User::factory()->count(2)->create();
        $teammate->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'item', 'dedupe_key' => 'shared_with_you:'.$this->id, 'repeat_count' => 1,
            'data' => ['title' => 'Zephyrine Quillfeather']]);
        $teammate->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'item', 'dedupe_key' => 'shared_with_you:another', 'repeat_count' => 1, 'data' => ['title' => 'Another recording']]);
        app(AuditLog::class)->record('support_content_viewed', $staff->id, $this->call, 'Support opened "Zephyrine Quillfeather"', ['customer_id' => $this->person->id]);
        [$this->teammate, $this->staff] = [$teammate, $staff];
        UsageLedgerEntry::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->person->id, 'device_id' => $this->device->id, 'capture_session_id' => $this->id,
            'report_id' => 'usage-1', 'provider' => 'assemblyai', 'use_case' => 'live_captions', 'source' => 'device', 'model' => 'u3-rt-pro', 'duration_ms' => 60000, 'billed_ms' => 60000,
            'channels' => 1, 'unit_price_usd' => 0.01, 'cost_usd' => 0.01, 'billable' => true, 'occurred_at' => now()]);
    });

    it('goes for good, with its words, screens, assistant, activity item and name in the log', function (bool $inTrash) {
        // Before: the search finds the name everywhere it stands, in encrypted words too.
        expect(keepNothingLeftovers([$this->id]))->not->toBe([])->and(Storage::disk('recordings')->allFiles())->not->toBe([])
            ->and(keepNothingLeftovers(['Zephyrine']))->toContain('assist_turns: Zephyrine', 'assist_suggestions: Zephyrine', 'assist_sessions: Zephyrine', 'capture_sessions: Zephyrine', 'transcripts: Zephyrine');
        if ($inTrash) {
            $this->deleteJson("/api/sessions/{$this->id}")->assertNoContent();
            expect(CaptureSession::onlyTrashed()->count())->toBe(1);
        }

        $this->deleteJson("/api/sessions/{$this->id}?forever=1")->assertNoContent();

        expect(keepNothingLeftovers([$this->id, 'Zephyrine', '971500000001', 'normal-1']))->toBe([])
            ->and(Storage::disk('recordings')->allFiles())->toBe([])
            ->and(Screen::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and(DB::table('assist_turns')->count())->toBe(0);
        $assist = AssistSession::query()->withoutGlobalScopes()->withTrashed()->sole();
        expect([$assist->summary, $assist->facts, $assist->report, $assist->capture_session_id, $assist->status])->toBe([null, null, null, null, 'ended']);
        // What it cost stays counted, and the log still says that something was deleted.
        expect(UsageLedgerEntry::query()->sole()->capture_session_id)->toBeNull()
            ->and(DB::table('audit_events')->where('event', 'session_deleted')->pluck('summary')->unique()->all())->toBe(['Recording deleted'])
            ->and($this->teammate->notifications()->pluck('dedupe_key')->all())->toBe(['shared_with_you:another']);
        $opened = AuditEvent::query()->where('event', 'support_content_viewed')->sole();
        expect([$opened->user_id, $opened->summary, $opened->meta, $opened->subject_id])
            ->toBe([$this->staff->id, 'Support opened a recording', ['customer_id' => $this->person->id], null]);
    })->with(['still open' => [false], 'already in Trash' => [true]]);

    it('does not come back when an app that crashed sends its files later', function (string $sent) {
        $this->deleteJson("/api/sessions/{$this->id}?forever=1")->assertNoContent();
        if ($sent === 'signed in again') {
            [, $token] = $this->enroll($this->person, platform: 'windows');
            $this->asToken($token);
        }

        $body = $sent === 'open' ? Fixtures::openSessionBody(['client_ref' => 'normal-1']) : Fixtures::sessionBody(Fixtures::audio(2000), ['client_ref' => 'normal-1', 'title' => 'Zephyrine Quillfeather']);
        $this->postJson('/api/sessions', $body)->assertStatus(409)->assertJsonPath('code', 'keep_nothing');

        expect(CaptureSession::withTrashed()->count())->toBe(0)->and(keepNothingLeftovers([$this->id, 'Zephyrine', 'normal-1']))->toBe([]);
    })->with(['open', 'finished', 'signed in again']);

    it('changes nothing for another person or another recording', function () {
        $this->deleteJson("/api/sessions/{$this->id}?forever=1")->assertNoContent();

        $this->postJson('/api/sessions', Fixtures::openSessionBody(['client_ref' => 'normal-2']))->assertCreated();
        [, $token] = $this->enroll($this->teammate, platform: 'windows');
        $this->asToken($token);
        $this->postJson('/api/sessions', Fixtures::openSessionBody(['client_ref' => 'normal-1']))->assertCreated();
    });

    it('leaves no mark when it was saved, so it can still be sent', function () {
        $session = $this->makeReadySession($this->device, Fixtures::audio(2000), ['client_ref' => 'saved-1']);
        $this->deleteJson("/api/sessions/{$session->id}?forever=1")->assertStatus(409);

        $this->postJson('/api/sessions', Fixtures::sessionBody(Fixtures::audio(2000), ['client_ref' => 'saved-1']))->assertOk()->assertJsonPath('session.id', $session->id);
    });

    it('goes to Trash as before without forever, and answers when it is sent again', function () {
        $this->deleteJson("/api/sessions/{$this->id}")->assertNoContent();

        expect(CaptureSession::onlyTrashed()->sole()->title)->toBe('Zephyrine Quillfeather');
        $this->postJson('/api/sessions', Fixtures::sessionBody(Fixtures::audio(2000), ['client_ref' => 'normal-1']))->assertOk()->assertJsonPath('session.id', $this->id);
    });
});

it('never deletes a saved recording for good this way', function (SessionStatus $status) {
    $session = $this->makeReadySession($this->device, Fixtures::audio(2000), ['status' => $status, 'title' => 'Kept']);

    $this->deleteJson("/api/sessions/{$session->id}?forever=1")->assertStatus(409)->assertJsonPath('code', 'session_saved');

    expect(CaptureSession::query()->sole()->title)->toBe('Kept')->and($session->recordings()->count())->toBe(1);
})->with([SessionStatus::Recording, SessionStatus::Uploading, SessionStatus::Processing, SessionStatus::Completed, SessionStatus::Failed, SessionStatus::AudioOnly]);
