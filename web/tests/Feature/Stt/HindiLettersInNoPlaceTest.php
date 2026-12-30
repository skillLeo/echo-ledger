<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Support\CommandPalette;
use App\Jobs\MakeAutoTitleJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Services\AiExport\AiExportBuilder;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Screens\MeetingPack;
use App\Services\ShareLinks;
use App\Services\TranscriptEditor;
use App\Services\TranscriptExporter;
use App\Services\TranscriptStore;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use Filament\Facades\Filament;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../Facts/Support/private_doors.php';
require_once __DIR__.'/../Connector/Support/connector_helpers.php';

/*
 * Every place where a customer reads, searches, copies, exports or shares a transcript, and every request that takes one out of
 * the server, for a recording that engines and captions wrote in Hindi letters. Each shows the line in Urdu letters, no Hindi
 * sign, and no word of it without its mark. How the letters are changed where they come in stands in HindiLettersNeverShownTest.
 */

uses(ApiClient::class);

/** A line as an engine wrote it, and the word of it that each place is searched for: it stands nowhere else in Bob's account. */
const HINDI_PLANTED = 'यह वेबसाइट पाँच हज़ार रियाल की है';
const HINDI_PLANTED_SHOWN = 'ویبسائٹ';

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Http::preventStrayRequests();
});
afterEach(function () {
    PrivateDoorsWire::stop();
    Fx::cleanupDisks();
});

/**
 * Bob with everything a person can have, and his recording in Hindi letters wherever they can come in: from the engine that
 * wrote the transcript, from the one that heard it first, from one it was compared with and from the captions of the call. He
 * has corrected one of the lines since.
 *
 * @return array<string, mixed>
 */
function hindiWorld(): array
{
    $b = privateDoorsWorld();
    $line = static fn (int $channel, int $at, string $text): Segment => new Segment($channel, $channel === 1 ? 'Me' : 'Client', $at, $at + 3000, $text,
        array_map(static fn (string $word, int $n): Word => new Word($word, $at + 300 * $n, $at + 300 * $n + 250, 0.95), $words = explode(' ', $text), array_keys($words)));
    $answer = new NormalizedTranscript('', [$line(1, 0, HINDI_PLANTED), $line(2, 4000, 'ہم کل आएंगे اور १५,००० ریال لائیں گے'), $line(1, 8000, 'मैं कल नहीं आऊँगा')], 'hi');
    unscoped(function () use ($b, $answer): void {
        $second = ['forced_language' => 'ur', 'forced_reason' => 'devanagari', 'first_run' => ['provider' => 'soniox', 'channels' => ['1' => HINDI_PLANTED]]];
        $b['transcript']->forceFill(['status' => TranscriptStatus::Processing, 'language' => 'ur', 'meta' => $second])->save();
        $store = app(TranscriptStore::class);
        $store->complete($b['transcript'], $answer);
        foreach ([TranscriptKind::Live, TranscriptKind::Trial] as $kind) {
            $store->complete($b['session']->transcripts()->create(['kind' => $kind, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => 'ur', 'meta' => $second]), $answer);
        }
        app(TranscriptEditor::class)->edit($b['transcript']->fresh(), [2 => 'میں کل نہیں آؤں گا'], 'Bob');
        $b['transcript'] = $b['transcript']->fresh();
    });
    app('auth')->forgetGuards();

    return $b;
}

/** [$body] as a person reads it: the files in a ZIP, the words of a PDF, letters that JSON (\u0928) or an address (%E0%A4%A8) writes as codes. Nothing of a picture or a sound. */
function hindiRead(string $body): string
{
    if (str_starts_with($body, "PK\x03\x04")) {
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $body);
        $zip = new ZipArchive;
        $read = '';
        if ($zip->open($path) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $read .= "\n".$zip->getNameIndex($i)."\n".hindiRead((string) $zip->getFromIndex($i));
            }
            $zip->close();
        }
        unlink($path);

        return $read;
    }
    if (str_starts_with($body, '%PDF')) {
        return (string) Normalizer::normalize(privateDoorsPdf($body), Normalizer::FORM_KC); // It draws joined letters: here they are the plain ones.
    }
    if (! mb_check_encoding($body, 'UTF-8')) {
        return '';
    }
    $read = (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', static fn (array $code): string => (string) mb_chr((int) hexdec($code[1])), html_entity_decode($body));

    return (string) preg_replace_callback('/(?:%[0-9a-f]{2})+/i', static fn (array $code): string => mb_check_encoding($letters = rawurldecode($code[0]), 'UTF-8') ? $letters : $code[0], $read);
}

/** The Hindi signs in [$read], the two old blocks and the full stops too. */
function hindiFound(string $read): string
{
    preg_match_all('/[\x{0900}-\x{097F}\x{1CD0}-\x{1CFF}\x{A8E0}-\x{A8FF}]+/u', $read, $found);

    return implode(' ', $found[0]);
}

/**
 * No place of [$shown] has a Hindi sign, and those of [$that] show the line, in Urdu letters: they were really opened. Its word,
 * and the number of the other line, stand in a mark everywhere but in [$asData]: there each word says itself how sure it is.
 *
 * @param  array<string, string>  $shown  place => what it showed
 * @param  list<string>  $that
 * @param  list<string>  $asData
 */
function expectNoHindi(array $shown, array $that, array $asData = []): void
{
    $read = array_map(hindiRead(...), $shown);
    $unmarked = array_map(static fn (string $text): string => (string) preg_replace('/\[\?[^\]"\n]*\]/u', '', $text), array_diff_key($read, array_flip($asData)));

    expect(array_filter(array_map(hindiFound(...), $read)))->toBe([], 'These places show Hindi letters.')
        ->and(array_values(array_filter($that, static fn (string $place): bool => ! str_contains($read[$place] ?? '', HINDI_PLANTED_SHOWN))))
        ->toBe([], 'The line does not stand in these places, so nothing was searched there.')
        ->and(array_keys(array_filter($unmarked, static fn (string $text): bool => preg_match('/'.HINDI_PLANTED_SHOWN.'|(?<!\d)15,000/u', $text) === 1)))
        ->toBe([], 'These places show a word or a number of it without its mark.');
}

it('shows the line in Urdu letters in every answer of the API that the apps read', function () {
    $b = hindiWorld();
    $token = Fx::token($b['device']);
    $asked = [...isoApiCases($b), 'api.search' => ['GET', '/api/search?q='.rawurlencode('ریال')]];
    $shown = [];
    foreach (array_keys(privateDoorsRoutes(fn (RouteDefinition $r): bool => str_starts_with($r->uri(), 'api/') && isset($asked[$r->getName()]))) as $name) {
        $shown[$name] = privateDoorsBody($this->api($token)->getJson($asked[$name][1]));
    }

    expectNoHindi($shown, ['api.library', 'api.search', 'api.sessions.show', 'api.transcripts.show', 'api.transcripts.export', 'api.sessions.pack',
        'api.sessions.screens', 'api.clients.screens'], ['api.transcripts.show']);
});

it('shows it so on the pages of the website that a shared recording or project opens', function () {
    $b = hindiWorld();
    $share = fn (CaptureSession|Client $of): string => app(ShareLinks::class)->make($of, ['audience' => 'public', 'include_audio' => true, 'allow_download' => true, 'expires_at' => null], 'Bob')['url'];
    $this->actingAs($b['bob']->fresh(), 'web');
    [$recording, $project] = [$share($b['session']), $share($b['client'])];
    app('auth')->forgetGuards();
    $shown = array_map(fn (string $page): string => privateDoorsBody($this->get($page)->assertOk()), [
        'the recording' => $recording, 'its download' => "{$recording}/download",
        'the project' => $project, 'the recording in it' => "{$project}/{$b['session']->id}", 'its download there' => "{$project}/{$b['session']->id}/download",
    ]);

    expectNoHindi($shown, ['the recording', 'its download', 'the recording in it', 'its download there']);
});

it('shows it so on every page of the console, and in its search', function (bool $allOn, array $that) {
    $b = hindiWorld();
    foreach ($allOn ? InterfaceFlags::all() : [] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    config(['madad.open' => $allOn]);
    $this->actingAs($b['bob']->fresh(), 'web');
    $panel = Filament::getPanel('app');
    Filament::setCurrentPanel($panel);
    $records = [CaptureSession::class => $b['session'], Client::class => $b['client'], Device::class => $b['device']];
    $pages = [];
    foreach ($panel->getPages() as $page) {
        str_contains($page::getSlug(), '{') || $pages[class_basename($page)] = $page::getUrl();
    }
    foreach ($panel->getResources() as $resource) {
        foreach (array_keys($resource::getPages()) as $page) {
            $pages[class_basename($resource)." {$page}"] = $resource::getUrl($page, in_array($page, ['index', 'create'], true) ? [] : ['record' => $records[$resource::getModel()]]);
        }
    }
    foreach (['overview', 'recordings', 'screens', 'files', 'ask', 'rules', 'memory', 'members', 'settings'] as $tab) {
        $pages["project tab {$tab}"] = route('filament.app.resources.clients.view', ['record' => $b['client']->id, 'tab' => $tab]);
    }
    $pages['the recordings that say it'] = '/app/sessions?search='.rawurlencode('ریال');
    foreach (['txt' => 'admin.transcripts.export', 'html' => 'admin.sessions.pack', 'zip' => 'admin.sessions.ai-export'] as $format => $file) {
        $pages[$file] = route($file, [$b[$format === 'txt' ? 'transcript' : 'session']->id, $format]);
    }
    $shown = array_map(fn (string $page): string => privateDoorsBody($this->get($page)), $pages);
    foreach ($panel->getWidgets() as $widget) {
        $shown[class_basename($widget)] = Livewire::test($widget)->html();
    }
    $shown['search'] = (string) json_encode(app(CommandPalette::class)->getResults('ریال')?->getCategories()
        ->map(fn ($found) => collect($found)->map(fn ($r) => [$r->title, $r->url, $r->details])->all())->all());

    expectNoHindi($shown, ['CaptureSessionResource view', 'admin.transcripts.export', 'admin.sessions.pack', 'admin.sessions.ai-export', 'search', ...$that],
        ['CaptureSessionResource view']);
})->with([
    'as the console is today' => [false, []],
    'with every part that can be switched on' => [true, ['CaptureSessionResource index', 'the recordings that say it', 'project tab recordings', 'project tab screens']],
]);

it('writes it so into every file a person can make, the copy of their whole account too', function () {
    $b = hindiWorld();
    $token = Fx::token($b['device']);
    [$s, $t] = [$b['session']->id, $b['transcript']->id];
    $shown = [];
    foreach ([...TranscriptExporter::FORMATS, ...AiExportBuilder::FORMATS] as $format) {
        $shown["transcript as {$format}"] = privateDoorsBody($this->api($token)->get("/api/transcripts/{$t}/export?format={$format}")->assertOk());
    }
    foreach (TranscriptExporter::FORMATS as $format) {
        $shown["recordings as {$format}"] = privateDoorsBody($this->api($token)->postJson('/api/sessions/export', ['ids' => [$s], 'format' => $format])->assertOk());
    }
    foreach (MeetingPack::FORMATS as $format) {
        $shown["meeting pack as {$format}"] = privateDoorsBody($this->api($token)->get("/api/sessions/{$s}/pack?format={$format}")->assertOk());
    }
    $shown['what the files for an AI are made of'] = (string) json_encode(app(AiExportBuilder::class)->package($b['session']->fresh(), $b['transcript']));
    $export = $this->api($token)->postJson('/api/account/export')->assertStatus(202)->json('id');
    $link = (string) $this->api($token)->getJson("/api/account/export/{$export}")->assertOk()->assertJsonPath('status', 'ready')->json('url');
    $shown['the whole account'] = privateDoorsBody($this->actingAs($b['bob']->fresh(), 'web')->get($link)->assertOk());

    // The words of a PDF come back in another order than they stand in it, their marks too.
    expectNoHindi($shown, array_values(array_diff(array_keys($shown), privateDoorsPdfReader() === null ? ['transcript as ai_pdf'] : [])),
        ['transcript as json', 'recordings as json', 'the whole account', 'transcript as ai_pdf']);
});

it('gives it so to an app connected to the account and to a teammate it is sent to', function () {
    connectorKeys();
    $b = hindiWorld();
    $mate = Fx::user(['email' => 'mate@example.test']);
    $app = connectorConnect($this, $b['bob']->fresh())['access'];
    $shown = [];
    foreach (['list_projects' => [], 'list_recent' => [], 'search' => ['query' => 'ریال'], 'get_project_brief' => ['project_id' => $b['client']->id],
        'get_recording' => ['id' => $b['session']->id, 'include_screens' => true]] as $tool => $arguments) {
        $shown[$tool] = connectorTool($this, $app, $tool, $arguments)['text'];
    }
    $this->api(Fx::token($b['device']))->postJson("/api/sessions/{$b['session']->id}/send", ['to' => [$mate->email]])->assertCreated();
    $token = Fx::token(Fx::device($mate));
    $sent = $this->api($token)->getJson('/api/shared-with-me')->assertOk()->json('data.0.id');
    $shown['what was sent'] = privateDoorsBody($this->api($token)->postJson("/api/shared-with-me/{$sent}/save")->assertSuccessful());
    $copy = unscoped(fn (): CaptureSession => CaptureSession::query()->where('user_id', $mate->id)->with('finalTranscript')->sole());
    $shown['the copy'] = privateDoorsBody($this->api($token)->getJson("/api/transcripts/{$copy->finalTranscript?->id}")->assertOk());
    $shown['the emails'] = privateDoorsMails();

    expectNoHindi($shown, ['search', 'get_recording', 'the copy'], ['the copy']);
});

it('asks the writing model with it so: for the notes, the brief, every answer, the views and the title', function () {
    $b = hindiWorld();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    PrivateDoorsWire::listen(['title' => 'Website', 'answer' => 'Yes.', 'goal' => 'A website', ...array_fill_keys(['lines', 'fixes', 'constraints', 'deadlines', 'budget', 'people', 'glossary',
        'asked_for', 'changes', 'new_items', 'decisions', 'to_confirm', 'numbers', 'my_actions'], [])]);
    $token = Fx::token($b['device']);
    $question = ['question' => 'کل کتنے ریال ہیں؟']; // without the word that is looked for
    $ask = fn (string $uri, array $body = []) => $this->api($token)->postJson("/api/{$uri}", $body)->assertSuccessful();
    $shown = [];
    foreach ([
        'the notes' => fn () => $ask("sessions/{$b['session']->id}/notes"),
        'the brief' => fn () => $ask("clients/{$b['client']->id}/brief/refresh"),
        'a question about the project' => fn () => $ask("clients/{$b['client']->id}/ask", $question),
        'a question about the recording' => fn () => $ask("sessions/{$b['session']->id}/ask", $question),
        'a question about everything' => fn () => $ask('ask', $question),
        'the views' => fn () => $ask("transcripts/{$b['transcript']->id}/views"),
        'the title' => fn () => MakeAutoTitleJob::dispatchSync($b['session']->id),
    ] as $asked => $for) {
        unscoped(fn () => $b['session']->fresh()->forceFill(['title' => $asked === 'the title' ? null : 'Website'])->save());
        PrivateDoorsWire::$sent = [];
        $for();
        $shown[$asked] = implode("\n", PrivateDoorsWire::$sent);
    }

    // The brief is written from the notes of the calls, not from their words. A title has no room for a mark: it is made from the
    // line that Bob corrected.
    expect($shown['the brief'])->not->toBe('')
        ->and(array_filter(array_diff_key($shown, ['the brief' => ''])))->toHaveCount(6)
        ->and(hindiRead($shown['the title']))->toContain('میں کل نہیں آؤں گا');
    // The notes and the views are asked for without marks: each note that rests on such a line gets its own sign
    // (ClientWorkspaceTest), and each view its marks once it is written (HindiLettersNeverShownTest).
    expectNoHindi($shown, array_values(array_diff(array_keys($shown), ['the brief', 'the title'])), ['the notes', 'the views']);
});

it('keeps what the engines wrote in two places of the database, for us, and in no other', function () {
    hindiWorld();
    $kept = [];
    foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
        foreach (DB::table($table['name'])->get() as $row) {
            foreach ((array) $row as $column => $value) {
                $value = (string) $value;
                if (hindiFound(hindiRead($value).' '.hindiRead(privateDoorsDecrypted($value))) !== '') {
                    $kept["{$table['name']}.{$column}"][] = json_decode($value, true);
                }
            }
        }
    }
    ksort($kept);
    expect(array_keys($kept))->toBe(['transcript_revisions.segments', 'transcripts.meta', 'transcripts.segments']);

    // In the lines it is `raw_text`, and beside them the first engine's words.
    $lines = array_merge(...$kept['transcripts.segments'], ...$kept['transcript_revisions.segments']);
    expect(hindiFound((string) json_encode(array_column($lines, 'raw_text'), JSON_UNESCAPED_UNICODE)))->not->toBe('')
        ->and(hindiFound((string) json_encode(array_map(fn (array $line): array => array_diff_key($line, ['raw_text' => 1]), $lines), JSON_UNESCAPED_UNICODE)))->toBe('')
        ->and(hindiFound((string) json_encode(array_map(fn (array $meta): array => array_diff_key($meta, ['first_run' => 1]), $kept['transcripts.meta']), JSON_UNESCAPED_UNICODE)))->toBe('');
});

it('finds a Hindi letter in such a place when a line has one: the search itself works', function () {
    $b = hindiWorld();
    $line = ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => HINDI_PLANTED, 'words' => []];
    DB::table('transcripts')->where('id', $b['transcript']->id)->update(['text' => HINDI_PLANTED, 'segments' => json_encode([$line])]);
    $token = Fx::token($b['device']);
    $shown = ['the API' => privateDoorsBody($this->api($token)->getJson("/api/transcripts/{$b['transcript']->id}")->assertOk())];
    foreach (['txt', 'docx'] as $format) {
        $shown[$format] = privateDoorsBody($this->api($token)->get("/api/transcripts/{$b['transcript']->id}/export?format={$format}")->assertOk());
    }
    $this->actingAs($b['bob']->fresh(), 'web');
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $shown['the recording page'] = privateDoorsBody($this->get("/app/sessions/{$b['session']->id}")->assertOk());

    expect(array_map(fn (string $body): bool => str_contains(hindiFound(hindiRead($body)), 'वेबसाइट'), $shown))->each->toBeTrue()
        ->and(hindiFound(hindiRead('https://wa.me/?text='.rawurlencode(HINDI_PLANTED))))->toBe(HINDI_PLANTED);
});
