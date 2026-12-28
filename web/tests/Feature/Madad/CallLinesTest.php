<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\WorkspaceRole;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Models\AccountExport;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Transcript;
use App\Models\TranscriptLineRecords;
use App\Models\UnsavedCall;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\AccountExporter;
use App\Services\Madad\CallLines;
use App\Services\Projects\ProjectTree;
use App\Services\RetentionPolicy;
use App\Services\Storage\AudioBin;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What stood on the screen of a captioned call stays with its recording (docs/MADAD_API.md, MA-12b): whole, for its person
| alone, and only as long as the live transcript it hangs on.
*/

require_once __DIR__.'/Support/madad_routes.php';

uses(ApiClient::class, AdminTestHelpers::class);

beforeEach(function (): void {
    Fx::fakeRecordingsDisk();
    madadOpen(base_path('routes/madad'));
    madadFlag('md_window', true);
    $this->device = Fx::device();
});

afterEach(fn () => Fx::cleanupDisks());

/** Words nobody would find anywhere else, one for each place of a line that holds what was said. */
const LINE_MARKERS = ['MARKER-HEARD', 'MARKER-SHOWN', 'MARKER-TRANSLATED', 'MARKER-BEFORE', 'MARKER-VALUE', 'MARKER-READING', 'MARKER-QUESTION', 'MARKER-MEANING', 'MARKER-EARTWO'];

/** @return array<string, mixed> a finished line; [$more] stands in place of its fields */
function callLine(int $n = 1, array $more = []): array
{
    return [...['id' => "them-{$n}", 'side' => 'them', 'n' => $n, 'rev' => 4, 'state' => 'clear', 'start_ms' => $n * 1000, 'end_ms' => $n * 1000 + 900, 'lang' => 'en', 'ears' => 2,
        'heard' => ['text' => 'We can do it.', 'conf' => 0.97], 'shown' => ['text' => 'We can do it.', 'from' => 'ear1'],
        'translation' => ['lang' => 'ar', 'text' => 'نقدر نسويها.', 'state' => 'settled'], 'facts' => []], ...$more];
}

/** @return array<string, mixed> a line with a marker in every place that holds words */
function markedLine(): array
{
    return callLine(1, ['state' => 'ask', 'ear2' => ['ms' => 700, 'agrees' => false, 'text' => 'MARKER-EARTWO'], 'heard' => ['text' => 'MARKER-HEARD'],
        'shown' => ['text' => 'MARKER-SHOWN', 'from' => 'ear1'], 'translation' => ['lang' => 'ar', 'text' => 'MARKER-TRANSLATED', 'state' => 'settled', 'was' => 'MARKER-BEFORE'],
        'facts' => [['id' => 'them-1/f1', 'kind' => 'name', 'value' => 'MARKER-VALUE', 'in_heard' => [0, 12], 'in_shown' => [0, 12], 'sound' => [1000, 1900], 'state' => 'ask', 'ears' => 1,
            'readings' => [['value' => 'MARKER-VALUE', 'text' => 'MARKER-READING', 'ears' => 1], ['value' => null, 'text' => 'nothing', 'ears' => 1]], 'tries' => 3,
            'question' => ['lang' => 'en', 'text' => 'MARKER-QUESTION', 'meaning' => ['lang' => 'ar', 'text' => 'MARKER-MEANING']]]]]);
}

/** A recording of [$device] whose live captions are on the server. */
function captionedCall(Device $device, array $attributes = []): CaptureSession
{
    $call = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id, ...$attributes]);
    Fx::transcript($call, 'The captions alone.', TranscriptKind::Live);

    return $call;
}

/** @param  list<array<string, mixed>>  $lines */
function sendLines(Device $device, CaptureSession|string $call, array $lines, string $contract = '1.3.0'): TestResponse
{
    return sendLinesBody($device, $call, (string) json_encode(['contract' => $contract, 'lines' => $lines], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
}

/** The body as it goes over the wire, so nothing is written another way before the server has it. */
function sendLinesBody(Device $device, CaptureSession|string $call, string $body): TestResponse
{
    app('auth')->forgetGuards();

    return test()->call('PUT', '/api/madad/calls/'.(is_string($call) ? $call : $call->id).'/lines', [], [], [],
        ['HTTP_AUTHORIZATION' => 'Bearer '.Fx::token($device), 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $body);
}

/** @return list<array<string, mixed>> the last record of every line of a story call that was not taken back, in the order of their start */
function storyLines(string $lang): array
{
    $last = [];
    foreach (file(base_path("../tools/madad-pretend-call/calls/story-{$lang}.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $row) {
        $message = json_decode($row, true, flags: JSON_THROW_ON_ERROR);
        if (($message['type'] ?? null) === 'line.gone') {
            unset($last[$message['data']['line_id']]);
        } elseif (isset($message['data']['line']['id'])) {
            $last[$message['data']['line']['id']] = $message['data']['line'];
        }
    }
    usort($last, fn (array $a, array $b): int => [$a['start_ms'], $a['side'], $a['n']] <=> [$b['start_ms'], $b['side'], $b['n']]);

    return $last;
}

function keptRows(): int
{
    return DB::table('transcript_line_records')->count();
}

describe('what comes back', function (): void {
    it('is every line of a story call, record by record, whatever order they came in', function (string $lang): void {
        $lines = storyLines($lang);
        $call = captionedCall($this->device);

        // The keeper gives the newest line first.
        sendLines($this->device, $call, array_reverse($lines))->assertCreated()->assertExactJson(['lines' => count($lines), 'contract' => '1.3.0'])
            ->assertHeader('Cache-Control', 'no-store, private');

        expect($lines)->not->toBeEmpty()->and(app(CallLines::class)->of($call))->toBe($lines);
    })->with(['en', 'ar', 'ur']);

    it('is the newer record of a line that stands there twice, wherever it stands', function (): void {
        [$old, $new] = [callLine(1, ['rev' => 3, 'state' => 'checking']), callLine(1, ['rev' => 7])];
        foreach ([[$old, $new, callLine(2)], [callLine(2), $new, $old], [$new, callLine(2), $new]] as $sent) {
            $call = captionedCall($this->device);
            sendLines($this->device, $call, $sent)->assertCreated()->assertJsonPath('lines', 2);
            expect(app(CallLines::class)->of($call))->toBe([$new, callLine(2)]);
        }
    });

    it('is the text to the last space, an empty translation, and a number as it was written', function (): void {
        $line = callLine(1, ['heard' => ['text' => ' two  spaces ', 'conf' => 1.0], 'shown' => ['text' => ' two  spaces ', 'from' => 'ear2', 'corrected' => false],
            'translation' => ['lang' => 'ar', 'text' => '', 'state' => 'settled', 'doubt' => [['at' => [0, 3]]]],
            'facts' => [['id' => 'them-1/f1', 'kind' => 'amount', 'value' => null, 'state' => 'clear', 'also' => [['kind' => 'date', 'value' => ['day' => 15, 'month' => 'ramadan']]], 'readings' => [['text' => 'five', 'ears' => 1]]]]]);
        $call = captionedCall($this->device);

        sendLines($this->device, $call, [$line])->assertCreated();

        expect(app(CallLines::class)->of($call))->toBe([$line]);
    });

    it('still says what a corrected translation said before, word for word', function (): void {
        $line = callLine(1, ['translation' => ['lang' => 'en', 'text' => 'We pay Omar 500.', 'state' => 'settled', 'was' => ' We pay  Khalid 500. ']]);
        $call = captionedCall($this->device);

        sendLines($this->device, $call, [$line, callLine(2)])->assertCreated();

        expect(app(CallLines::class)->of($call))->toBe([$line, callLine(2)]);
    });

    it('has the fields of the contract and no other', function (): void {
        $line = callLine(1, ['facts' => [['id' => 'them-1/f1', 'kind' => 'time', 'value' => ['min' => 210, 'half' => 'pm', 'said_by' => 'NOT-OURS'], 'state' => 'clear', 'card' => 'NOT-OURS']]]);
        $call = captionedCall($this->device);

        sendLines($this->device, $call, [[...$line, 'meta' => ['engine' => 'NOT-OURS'], 'say' => 'NOT-OURS', 'id*' => 'NOT-OURS']])->assertCreated();

        $line['facts'][0] = ['id' => 'them-1/f1', 'kind' => 'time', 'value' => ['min' => 210, 'half' => 'pm'], 'state' => 'clear'];
        expect(app(CallLines::class)->of($call))->toBe([$line]);
    });

    it('knows every field the contract has: a new one there has to come here too', function (): void {
        $defs = json_decode((string) file_get_contents(base_path('../docs/madad-contract.schema.json')), true, flags: JSON_THROW_ON_ERROR)['$defs'];
        $ours = (new ReflectionClassConstant(CallLines::class, 'LINE'))->getValue();
        $names = fn (array $fields): array => collect(array_keys($fields))->map(fn (string $field): string => rtrim($field, '*'))->sort()->values()->all();
        $values = collect(['time', 'dayOfMonth'])->flatMap(fn (string $kind): array => array_keys($defs[$kind]['properties']['value']['properties']))->sort()->values()->all();
        $fact = $defs['fact']['properties'];

        expect([...$names($ours), 'meta'])->toEqualCanonicalizing($names($defs['line']['properties']))
            ->and($names($ours['ear2']))->toBe($names($defs['line']['properties']['ear2']['properties']))
            ->and($names($ours['heard']))->toBe($names($defs['line']['properties']['heard']['properties']))
            ->and($names($ours['shown*']))->toBe($names($defs['line']['properties']['shown']['properties']))
            ->and($names($ours['translation']))->toBe($names($defs['translation']['properties']))
            ->and($names($ours['translation']['doubt'][0]))->toBe($names($defs['translation']['properties']['doubt']['items']['properties']))
            ->and($names($ours['facts*'][0]))->toBe($names($fact))
            ->and($names($ours['facts*'][0]['range']))->toBe($names($fact['range']['properties']))
            ->and($names($ours['facts*'][0]['readings'][0]))->toBe($names($fact['readings']['items']['properties']))
            ->and($names((new ReflectionClassConstant(CallLines::class, 'VALUE'))->getValue()))->toBe($values);
    });

    it('is nothing for a recording without lines', function (): void {
        expect(app(CallLines::class)->of(captionedCall($this->device)))->toBe([])->and(app(CallLines::class)->of(Fx::session($this->device->user)))->toBe([]);
    });
});

describe('when they are taken', function (): void {
    it('takes the first ones; the same again, or others, change nothing', function (): void {
        $call = captionedCall($this->device);
        sendLines($this->device, $call, [callLine(1), callLine(2)])->assertCreated();
        $row = (array) DB::table('transcript_line_records')->first();
        $this->travel(5)->minutes();

        sendLines($this->device, $call, [callLine(1), callLine(2)])->assertOk()->assertExactJson(['lines' => 2, 'contract' => '1.3.0']);
        sendLines($this->device, $call, [callLine(9)], '1.4.0')->assertOk()->assertExactJson(['lines' => 2, 'contract' => '1.3.0']);

        expect(DB::table('transcript_line_records')->get()->map(fn (object $r): array => (array) $r)->all())->toBe([$row]);
    });

    it('waits for the live captions, and is told to come again', function (): void {
        $call = Fx::session($this->device->user, $this->device, ['workspace_id' => $this->device->workspace_id]);
        Fx::transcript($call);

        sendLines($this->device, $call, [callLine()])->assertConflict()->assertJsonPath('code', 'no_captions_yet');
        Fx::transcript($call, 'Now they are here.', TranscriptKind::Live);
        sendLines($this->device, $call, [callLine()])->assertCreated();
    });

    it('keeps nothing of a recording saved as audio only, also with captions there', function (): void {
        sendLines($this->device, captionedCall($this->device, ['transcribe' => false]), [callLine()])->assertConflict()->assertJsonPath('code', 'audio_only');
        expect(keptRows())->toBe(0);
    });

    it('keeps nothing of a call that is read only', function (): void {
        $id = (string) str()->ulid();
        unscoped(fn () => UnsavedCall::query()->forceCreate(['id' => $id, 'workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'device_id' => $this->device->id,
            'client_ref' => 'read-only', 'started_at' => now()]));

        sendLines($this->device, $id, [callLine()])->assertConflict()->assertJsonPath('code', 'keep_nothing');
        expect(keptRows())->toBe(0);
    });

    it('finds no recording in Trash', function (): void {
        $call = captionedCall($this->device);
        $call->delete();
        sendLines($this->device, $call, [callLine()])->assertNotFound()->assertJsonPath('code', 'session_not_found');
    });

    it('is nobody else\'s: a viewer, a teammate, staff', function (): void {
        $call = captionedCall($this->device);
        $workspace = $this->device->user->currentWorkspace()->firstOrFail();
        $mate = Fx::user();
        app(Workspaces::class)->addMember($workspace, $mate);
        app(Workspaces::class)->switchTo($mate, $workspace);
        $staff = Fx::superAdmin();
        foreach ([$mate, $staff] as $person) {
            sendLines(Fx::device($person->refresh(), ['workspace_id' => $person->is($mate) ? $workspace->id : $person->current_workspace_id]), $call, [callLine()])->assertNotFound();
        }

        app(Workspaces::class)->setRole($workspace, $mate, WorkspaceRole::Viewer);
        sendLines(Fx::device($mate->refresh(), ['workspace_id' => $workspace->id]), $call, [callLine()])->assertForbidden()->assertJsonPath('code', 'not_allowed');
        expect(keptRows())->toBe(0);
    });
});

describe('what is wrong with them', function (): void {
    it('is said by its place alone, and nothing of the call is kept', function (string $body, string $at): void {
        $answer = sendLinesBody($this->device, captionedCall($this->device), $body)->assertUnprocessable()->assertJsonPath('code', 'validation_failed');

        expect(array_keys($answer->json('errors')))->toBe([$at])->and($answer->getContent())->not->toContain('SAID')->and(keptRows())->toBe(0);
    })->with(function (): array {
        $line = fn (array $more, array $without = []): string => (string) json_encode(['contract' => '1.3.0', 'lines' => [callLine(1), array_diff_key(callLine(2, $more), array_flip($without))]]);
        $fact = fn (array $fact): string => $line(['facts' => [['id' => 'them-2/f1', 'kind' => 'name', 'state' => 'clear', ...$fact]]]);

        return [
            'no JSON' => ['{"contract": "1.3.0", "lines": [SAID', 'lines'],
            'no version' => ['{"lines": []}', 'contract'],
            'another main version' => [(string) json_encode(['contract' => '2.0.0', 'lines' => [callLine()]]), 'contract'],
            'no line' => ['{"contract": "1.3.0", "lines": []}', 'lines'],
            'lines by name' => ['{"contract": "1.3.0", "lines": {"SAID": 1}}', 'lines'],
            'a line that is a text' => ['{"contract": "1.3.0", "lines": ["SAID"]}', 'lines.0'],
            'an id that is no line\'s' => [$line(['id' => 'SAID']), 'lines.1.id'],
            'no words shown' => [$line([], ['shown']), 'lines.1.shown'],
            'words that are a number' => [$line(['heard' => ['text' => 7]]), 'lines.1.heard.text'],
            'words without end' => [$line(['heard' => ['text' => str_repeat('SAID ', 5000)]]), 'lines.1.heard.text'],
            'a time before the call' => [$line(['start_ms' => -1]), 'lines.1.start_ms'],
            'a place with one end' => [$fact(['in_shown' => [4]]), 'lines.1.facts.0.in_shown'],
            'a value that is a list' => [$fact(['value' => ['SAID']]), 'lines.1.facts.0.value'],
            'a reading without words' => [$fact(['readings' => [['value' => 'SAID', 'ears' => 1]]]), 'lines.1.facts.0.readings.0.text'],
        ];
    });

    it('is their number or their size: 10,000 lines and 8 MB', function (): void {
        $call = captionedCall($this->device);
        $line = fn (int $n): string => '{"id":"me-'.$n.'","side":"me","n":'.$n.',"rev":1,"state":"clear","start_ms":'.$n.',"ears":1,"shown":{"text":"a","from":"ear1"},"facts":[]}';
        $body = fn (int $lines): string => '{"contract":"1.3.0","lines":['.implode(',', array_map($line, range(1, $lines))).']}';

        expect(array_keys(sendLinesBody($this->device, $call, $body(10_001))->assertUnprocessable()->json('errors')))->toBe(['lines']);
        sendLinesBody($this->device, $call, str_pad($body(1), 8 * 1024 * 1024 + 1))->assertStatus(413)->assertJsonPath('code', 'too_large');
        expect(keptRows())->toBe(0);
        sendLinesBody($this->device, $call, str_pad($body(10_000), 8 * 1024 * 1024))->assertCreated()->assertJsonPath('lines', 10_000);
    });
});

describe('nobody else reads them', function (): void {
    it('holds no readable word in the raw row, and is small', function (): void {
        $call = captionedCall($this->device);
        sendLines($this->device, $call, [markedLine(), ...array_map(callLine(...), range(2, 400))])->assertCreated();

        $raw = (array) DB::table('transcript_line_records')->sole();
        expect(array_keys($raw))->toBe(['id', 'transcript_id', 'contract', 'line_count', 'records', 'created_at', 'updated_at'])
            ->and($raw['line_count'])->toBe(400)->and(strlen($raw['records']))->toBeLessThan(40_000);
        foreach ([...LINE_MARKERS, 'We can', 'them-1', 'shown'] as $word) {
            expect(implode(' ', array_map(strval(...), $raw)))->not->toContain($word)->not->toContain(base64_encode($word));
        }
        // And they are in there, under the seal.
        expect((string) gzdecode(Crypt::decryptString($raw['records'])))->toContain(...LINE_MARKERS)
            ->and(json_encode(TranscriptLineRecords::query()->sole()))->not->toContain('records');
    });

    it('writes no word into a log, also when the database refuses the row', function (): void {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.' '.json_encode(array_map(fn ($c) => $c instanceof Throwable ? (string) $c : $c, $message->context), JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $call = captionedCall($this->device);
        // The refusal comes from the connection, with the whole row in its text as a real one has it. No table is changed: on
        // MariaDB that would end the test's own transaction.
        DB::connection()->beforeExecuting(function (string $sql, array $row): void {
            if (str_starts_with($sql, 'insert into') && str_contains($sql, 'transcript_line_records')) {
                throw new QueryException('refused', $sql, $row, new PDOException('Unknown column'));
            }
        });

        sendLines($this->device, $call, [markedLine()])->assertServerError()->assertDontSee('MARKER');

        expect($logged)->not->toBeEmpty();
        $log = implode("\n", $logged);
        expect($log)->toContain('The lines of a call could not be kept')->not->toContain('insert into')->not->toContain(QueryException::class)->and(strlen($log))->toBeLessThan(40_000);
        foreach (LINE_MARKERS as $word) {
            expect($log)->not->toContain($word);
        }
    });

    it('is read in three places only: the export, and the one page that lays them beside the transcript', function (): void {
        $reads = $names = [];
        foreach ([app_path(), resource_path('views'), base_path('routes')] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                $code = (string) file_get_contents((string) $file);
                $name = str_replace(base_path().'/', '', (string) $file);
                if (str_contains($code, 'TranscriptLineRecords') || str_contains($code, 'transcript_line_records')) {
                    $names[] = $name;
                }
                if (str_contains($code, 'CallLines')) {
                    $reads[] = $name;
                }
            }
        }
        sort($names);
        // The page is its own person's alone (OnTheScreenPageTest). Whoever reads these lines somewhere new adds the file here, in the same branch, so that somebody looks at it.
        expect($names)->toBe(['app/Models/TranscriptLineRecords.php', 'app/Services/Madad/CallLines.php'])
            ->and(array_values(array_diff($reads, ['app/Models/TranscriptLineRecords.php'])))->toEqualCanonicalizing(['app/Http/Controllers/Api/Madad/CallLinesController.php',
                'app/Filament/Pages/Madad/OnTheScreen.php', 'app/Services/Accounts/AccountExporter.php', 'app/Services/Madad/CallLines.php', 'app/Services/Madad/ComparedAfterCall.php', 'app/Services/Madad/ScreenBesideBest.php', 'routes/madad/MA-12b.api.php']);
    });

    it('costs a page of 50 recordings nothing: no list loads them', function (): void {
        $lists = [
            fn () => $this->api(Fx::token($this->device))->getJson('/api/library?per_page=50')->assertOk(),
            function (): void {
                $this->actingAs($this->device->user, 'web');
                $this->panelComponent(ListCaptureSessions::class)->assertOk();
            },
        ];
        for ($i = 0; $i < 50; $i++) {
            captionedCall($this->device);
        }
        $peak = function () use ($lists): array {
            return array_map(function (Closure $list): int {
                app('auth')->forgetGuards();
                gc_collect_cycles();
                memory_reset_peak_usage();
                $before = memory_get_usage();
                $list();

                return memory_get_peak_usage() - $before;
            }, $lists);
        };
        $peak(); // the first look compiles the page's templates
        $without = $peak();
        $two = str_repeat('x', 2 * 1024 * 1024);
        foreach (Transcript::query()->pluck('id') as $id) {
            DB::table('transcript_line_records')->insert(['id' => (string) str()->ulid(), 'transcript_id' => $id, 'contract' => '1.3.0', 'line_count' => 1, 'records' => $two]);
        }
        $asked = [];
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            $asked[] = $query->sql;
        });
        $with = $peak();
        $seen = $asked;

        expect(keptRows())->toBe(50)->and($seen)->not->toBeEmpty()->and(array_filter($seen, fn (string $sql): bool => str_contains($sql, 'line_records')))->toBe([]);
        foreach ($with as $i => $bytes) {
            // Less than one row of the fifty.
            expect($bytes - $without[$i])->toBeLessThan(1024 * 1024);
        }
    });
});

describe('when the recording goes', function (): void {
    beforeEach(function (): void {
        // Somebody else's stay, whatever is deleted.
        $stranger = Fx::device();
        $this->other = captionedCall($stranger);
        sendLines($stranger, $this->other, [callLine()])->assertCreated();
        $this->call = captionedCall($this->device);
        sendLines($this->device, $this->call, [markedLine()])->assertCreated();
        $this->gone = fn (): bool => keptRows() === 1 && app(CallLines::class)->of($this->other) !== [] && app(CallLines::class)->of($this->call) === [];
    });

    it('stays in Trash with it, comes back with it, and goes when Trash is emptied', function (): void {
        $this->call->delete();
        expect(keptRows())->toBe(2);
        app(RetentionPolicy::class)->restore($this->call->refresh());
        expect(app(CallLines::class)->of($this->call))->toBe([markedLine()]);

        $this->call->delete();
        emptyUndoBin();
        // The recording's row stays for the other devices to learn of it. Nothing hangs on that one.
        expect(CaptureSession::withTrashed()->find($this->call->id))->not->toBeNull()->and(($this->gone)())->toBeTrue();
    });

    it('goes by the keeping rules', function (): void {
        CaptureSession::query()->whereKey($this->call->id)->update(['created_at' => now()->subDays(400), 'updated_at' => now()->subDays(400), 'started_at' => now()->subDays(400)]);
        retentionMovesEverything();
        Artisan::call('recordings:retention');
        emptyUndoBin();
        expect(CaptureSession::withTrashed()->find($this->call->id)->media_erased_at)->not->toBeNull()->and(($this->gone)())->toBeTrue();
    });

    it('goes with its project\'s recordings, and stays while only the project goes', function (): void {
        $project = Client::factory()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id]);
        $this->call->forceFill(['client_id' => $project->id])->save();
        app(ProjectTree::class)->delete($project);
        expect(app(CallLines::class)->of($this->call->refresh()))->toBe([markedLine()])->and($this->call->client_id)->toBeNull();

        $this->call->delete();
        app(RetentionPolicy::class)->deleteNow($this->call->refresh());
        expect(($this->gone)())->toBeTrue();
    });

    it('goes with its workspace', function (): void {
        $owner = $this->device->user;
        $team = app(Workspaces::class)->createFor($owner, 'Team');
        $device = Fx::device($owner, ['workspace_id' => $team->id]);
        $call = captionedCall($device);
        sendLines($device, $call, [markedLine()])->assertCreated();
        expect(keptRows())->toBe(3);

        app(WorkspaceEraser::class)->erase($team->refresh(), $owner->refresh());
        expect(keptRows())->toBe(2)->and(app(CallLines::class)->of($this->call))->toBe([markedLine()]);
    });

    it('goes with its account', function (): void {
        app(AccountEraser::class)->erase($this->device->user->fresh());
        expect(keptRows())->toBe(1)->and(app(CallLines::class)->of($this->other))->not->toBe([]);
    });

    it('goes with its transcript alone', function (): void {
        Transcript::query()->where('capture_session_id', $this->call->id)->where('kind', TranscriptKind::Live)->sole()->delete();
        expect(CaptureSession::query()->find($this->call->id))->not->toBeNull()->and(($this->gone)())->toBeTrue();
    });

    it('stays when only the sound goes', function (): void {
        Fx::readyRecording($this->call);
        app(AudioBin::class)->trash($this->call->refresh());
        app(AudioBin::class)->purge($this->call->refresh());
        expect($this->call->recordings()->count())->toBe(0)->and(app(CallLines::class)->of($this->call))->toBe([markedLine()]);
    });
});

it('is in the person\'s own export, beside the live captions', function (): void {
    $call = captionedCall($this->device, ['title' => 'Budget call']);
    $bare = captionedCall($this->device, ['title' => 'No lines']);
    sendLines($this->device, $call, [markedLine()])->assertCreated();
    $export = AccountExport::query()->create(['user_id' => $this->device->user_id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    app(RecordingFiles::class)->decryptToFile((string) $export->fresh()->path, $path, $export->id);
    $zip = new ZipArchive;
    $zip->open($path);
    $folder = fn (CaptureSession $s): string => 'recordings/'.$s->started_at->format('Y-m-d').' '.$s->title;
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);

    expect(json_decode((string) $zip->getFromName($folder($call).'/live-captions-records.json'), true))->toBe([markedLine()])
        ->and($zip->getFromName($folder($call).'/live-captions.json'))->toContain('The captions alone.')
        ->and($zip->getFromName($folder($bare).'/live-captions.json'))->toContain('The captions alone.')
        ->and($zip->locateName($folder($bare).'/live-captions-records.json'))->toBeFalse()
        ->and(collect($manifest['recordings'])->firstWhere('id', $call->id)['files'])->toContain($folder($call).'/live-captions-records.json');
    $zip->close();
    @unlink($path);
});

it('leaves out of the export only what cannot be opened, and says so in its list', function (): void {
    [$broken, $whole] = [captionedCall($this->device, ['title' => 'Broken']), captionedCall($this->device, ['title' => 'Whole'])];
    foreach ([$broken, $whole] as $call) {
        sendLines($this->device, $call, [markedLine()])->assertCreated();
    }
    $live = Transcript::query()->withoutGlobalScopes()->where('capture_session_id', $broken->id)->where('kind', TranscriptKind::Live->value)->value('id');
    expect(DB::table('transcript_line_records')->where('transcript_id', $live)->update(['records' => 'not a sealed text']))->toBe(1);
    $export = AccountExport::query()->create(['user_id' => $this->device->user_id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    app(RecordingFiles::class)->decryptToFile((string) $export->fresh()->path, $path, $export->id);
    $zip = new ZipArchive;
    $zip->open($path);
    $listed = collect(json_decode((string) $zip->getFromName('manifest.json'), true)['recordings'])->keyBy('id');
    $folder = 'recordings/'.$broken->started_at->format('Y-m-d').' Broken';

    expect($export->fresh()->status)->toBe('ready')
        ->and($listed[$broken->id]['could_not_be_opened'])->toBe([$folder.'/live-captions-records.json'])
        ->and($listed[$broken->id]['files'])->toContain($folder.'/live-captions.json')->not->toContain($folder.'/live-captions-records.json')
        ->and($zip->locateName($folder.'/live-captions-records.json'))->toBeFalse()
        ->and($listed[$whole->id])->not->toHaveKey('could_not_be_opened')
        ->and($listed[$whole->id]['files'])->toContain('recordings/'.$whole->started_at->format('Y-m-d').' Whole/live-captions-records.json');
    $zip->close();
    @unlink($path);
});

it('only adds its own table, and takes only that away again', function (): void {
    $columns = fn (): array => collect(Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false))->diff(['transcript_line_records'])->mapWithKeys(fn (string $t): array => [$t => Schema::getColumnListing($t)])->all();
    $before = $columns();
    $migration = require database_path('migrations/2027_03_07_000001_create_transcript_line_records_table.php');

    $migration->down();
    expect(Schema::hasTable('transcript_line_records'))->toBeFalse()->and($columns())->toBe($before);
    $migration->up();
    expect(Schema::hasTable('transcript_line_records'))->toBeTrue()->and($columns())->toBe($before);
});
