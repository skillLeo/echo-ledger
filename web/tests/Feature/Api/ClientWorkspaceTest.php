<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Jobs\ExtractClientFileJob;
use App\Jobs\MakeCallNotesJob;
use App\Jobs\RefreshClientBriefJob;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ClientAi\PassageSearch;
use App\Services\CredentialVault;
use App\Services\Documents\DocumentText;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\Usage\AskOnce;
use App\Stt\HindiLines;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/client_workspace_helpers.php';

/*
 * Client workspaces (v1.4, P4): call notes after each kept recording of a client, its memory, the brief, files, Ask
 * with citations and "Copy for AI", with Claude replaced by a fake and its spend counted against the AI budget.
 */
beforeEach(function () {
    Storage::fake('recordings');
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->ai = fakeClientAi();
});

/** The transcript of a [clientCall] whose engine wrote the line about the launch in Hindi letters, as it is kept (TranscriptStore). */
function launchInHindiLetters(CaptureSession $session): Transcript
{
    $transcript = Transcript::query()->where('capture_session_id', $session->id)->sole();
    $segments = $transcript->segments;
    $segments[3] = HindiLines::inUrdu([...$segments[3], 'text' => 'लॉन्च १५ नवंबर को है'], true);
    $transcript->update(['language' => 'ur', 'segments' => $segments]);

    return $transcript->refresh();
}

describe('call notes and memory', function () {
    it('queues notes for a finished transcript of a client with AI notes on, and only then', function () {
        Queue::fake();
        $session = clientCall($this, $this->client);
        $transcript = Transcript::query()->where('capture_session_id', $session->id)->sole();

        app(ClientWorkspace::class)->afterTranscript($transcript);
        Queue::assertPushed(MakeCallNotesJob::class, fn (MakeCallNotesJob $job): bool => $job->sessionId === $session->id);
        expect(CallNote::query()->sole()->status)->toBe('pending');

        $this->client->update(['ai_notes' => false]);
        $other = clientCall($this, $this->client);
        app(ClientWorkspace::class)->afterTranscript(Transcript::query()->where('capture_session_id', $other->id)->sole());
        Queue::assertPushed(MakeCallNotesJob::class, 1);
    });

    it('does nothing without an Anthropic key or without a client', function () {
        Queue::fake();
        $noClient = $this->makeReadySession($this->device, Fixtures::audio(3000), ['status' => 'completed']);
        $transcript = $noClient->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'text' => 'x', 'segments' => []]);
        app(ClientWorkspace::class)->afterTranscript($transcript);

        app(CredentialVault::class)->put('anthropic', 'api_key', '');
        $session = clientCall($this, $this->client);
        app(ClientWorkspace::class)->afterTranscript(Transcript::query()->where('capture_session_id', $session->id)->sole());

        Queue::assertNothingPushed();
    });

    it('writes only items that point at real lines, with their moment, then the memory lines, and counts the spend', function () {
        Queue::fake();
        $session = clientCall($this, $this->client);

        $note = app(ClientWorkspace::class)->makeNotes($session);

        expect($note->status)->toBe('ready')
            ->and($note->sections['to_confirm'])->toHaveCount(1)
            ->and($note->sections['to_confirm'][0])->toMatchArray(['text' => 'Hosting plan', 'verify' => true, 'at_ms' => 61_000])
            ->and($note->sections['changes'][0]['kind'])->toBe('add')
            ->and($this->ai->calls[0][1][0])->toMatchArray(['i' => 0, 't' => '0:00', 'speaker' => 'You', 'text' => 'Hi Ali'])
            ->and($this->ai->calls[0][1][3]['t'])->toBe('2:05');
        $memory = ClientMemoryItem::query()->orderBy('kind')->pluck('text', 'kind')->all();
        expect($memory)->toBe(['change' => 'Added: Dark mode', 'decision' => 'Launch on November 15', 'question' => 'Hosting plan (verify)']);
        expect(ClientMemoryItem::query()->where('kind', 'decision')->sole()->source_id)->toBe($session->id);
        $usage = UsageLedgerEntry::query()->sole();
        expect($usage->use_case)->toBe('client_notes')
            ->and($usage->client_id)->toBe($this->client->id)
            ->and((float) $usage->cost_usd)->toBe(0.03)
            // Since v1.5 the tokens are kept too: the server's usage page reads them.
            ->and($usage->input_tokens)->toBeGreaterThan(0)
            ->and($usage->output_tokens)->toBeGreaterThan(0);
        // No files: the brief grows from the calls.
        Queue::assertPushed(RefreshClientBriefJob::class);

        // Writing the notes again replaces the memory lines of that call, except a pinned one.
        ClientMemoryItem::query()->where('kind', 'decision')->update(['pinned' => true]);
        app(ClientWorkspace::class)->makeNotes($session);
        expect(ClientMemoryItem::query()->count())->toBe(4)
            ->and(ClientMemoryItem::query()->where('kind', 'decision')->count())->toBe(2);
    });

    it('marks a number of the notes that nobody said, in the recording and in the project\'s memory', function (string $name) {
        Queue::fake();
        $this->client->update(['name' => $name]);
        $session = clientCall($this, $this->client);
        $transcript = Transcript::query()->where('capture_session_id', $session->id)->sole();
        $segments = $transcript->segments;
        // The stand-in writes "Launch on November 15" and "Hosting plan" (which the model itself marks).
        $segments[3]['text'] = 'We launch on the fifth of November, November 5';
        $transcript->forceFill(['segments' => $segments])->save();

        app(ClientWorkspace::class)->makeNotes($session);

        $decision = collect($this->getJson("/api/sessions/{$session->id}/notes")->assertOk()->json('data.sections'))->firstWhere('key', 'decisions')['items'][0];
        expect($decision)->toBe(['text' => 'Launch on November 15', 'verify' => true, 'lines' => [3], 'at_ms' => 125_000,
            'check' => [['kind' => 'date', 'shown' => 'November 15', 'heard' => 'fifth of November']]])
            ->and(ClientMemoryItem::query()->where('kind', 'decision')->sole()->text)->toBe('Launch on November 15 (verify)');
    })->with([
        'any project' => 'Acme',
        // Nobody could tell this name from a date of the notes: it is checked like one.
        'a project called by nothing but a date' => 'November 15',
    ]);

    it('marks what the notes take from a line that came in Hindi letters, until a person has corrected that line', function () {
        Queue::fake();
        $session = clientCall($this, $this->client);
        $transcript = launchInHindiLetters($session);

        app(ClientWorkspace::class)->makeNotes($session);

        $items = fn (): array => array_column($this->getJson("/api/sessions/{$session->id}/notes")->assertOk()->json('data.sections'), 'items', 'key');
        // The number itself is right, so nothing but the letters can say that it is to be checked.
        expect($items()['decisions'])->toBe([['text' => 'Launch on November 15', 'verify' => true, 'lines' => [3], 'at_ms' => 125_000]])
            ->and($items()['asked_for'][0]['verify'])->toBeFalse()
            ->and(ClientMemoryItem::query()->where('kind', 'decision')->sole()->text)->toBe('Launch on November 15 (verify)')
            ->and($this->ai->calls[0][1][3]['text'])->toBe('لونچ 15 نومبر کو ہے');

        app(TranscriptEditor::class)->edit($transcript, [3 => 'لانچ 15 نومبر کو ہے'], 'Omar');
        app(ClientWorkspace::class)->makeNotes($session->refresh());

        expect($items()['decisions'][0]['verify'])->toBeFalse()
            ->and(ClientMemoryItem::query()->where('kind', 'decision')->sole()->text)->toBe('Launch on November 15');
    });

    it('leaves the notes unmarked where the number is the project\'s name, or the call is in a language the check does not read', function (string $name, string $language) {
        Queue::fake();
        $this->client->update(['name' => $name]);
        $session = clientCall($this, $this->client);
        $transcript = Transcript::query()->where('capture_session_id', $session->id)->sole();
        $segments = $transcript->segments;
        $segments[3]['text'] = 'We launch on the fifth of November, November 5';
        $transcript->forceFill(['segments' => $segments, 'language' => $language])->save();

        app(ClientWorkspace::class)->makeNotes($session);

        $decision = collect($this->getJson("/api/sessions/{$session->id}/notes")->assertOk()->json('data.sections'))->firstWhere('key', 'decisions')['items'][0];
        expect($decision)->toBe(['text' => 'Launch on November 15', 'verify' => false, 'lines' => [3], 'at_ms' => 125_000]);
    })->with([
        'a project called Launch on November 15' => ['Launch on November 15', 'en'],
        'a call in French' => ['Acme', 'fr'],
    ]);

    it('skips the notes with the reason when the month\'s AI budget is used up', function () {
        app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.01);
        UsageLedgerEntry::query()->create(['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'client_id' => $this->client->id,
            'report_id' => 'x', 'source' => 'server', 'use_case' => 'client_ask', 'provider' => 'claude', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0,
            'unit_price_usd' => 0, 'cost_usd' => 0.02, 'billable' => true, 'occurred_at' => now()]);

        $note = app(ClientWorkspace::class)->makeNotes(clientCall($this, $this->client));

        expect($note->status)->toBe('skipped')
            ->and($note->error)->toContain("This month's AI budget (\$0.01) is used up")
            ->and($this->ai->calls)->toBe([]);
        $this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'When do we launch?'])
            ->assertStatus(403)->assertJsonPath('code', 'ai_budget_reached');
    });

    it('serves a recording\'s notes and writes them again on request, in Roman Urdu if asked', function () {
        Queue::fake();
        $session = clientCall($this, $this->client);
        $this->getJson("/api/sessions/{$session->id}/notes")->assertNotFound()->assertJsonPath('code', 'notes_not_found');

        $this->postJson("/api/sessions/{$session->id}/notes", ['language' => 'roman_urdu'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.language', 'roman_urdu');
        Queue::assertPushed(MakeCallNotesJob::class);
        app(ClientWorkspace::class)->makeNotes($session);

        $this->getJson("/api/sessions/{$session->id}/notes")->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.sections.0.heading', 'Asked for')
            ->assertJsonPath('data.sections.0.items.0.at_ms', 1500)
            ->assertJsonPath('data.session.title', 'Kick-off');

        $loose = $this->makeReadySession($this->device, Fixtures::audio(3000), ['status' => 'completed']);
        $this->postJson("/api/sessions/{$loose->id}/notes")->assertStatus(409)->assertJsonPath('code', 'no_client');
    });
});

describe('the workspace, brief and memory', function () {
    it('shows brief, memory, notes, files and the AI budget, and hides another workspace\'s client', function () {
        Queue::fake();
        app(ClientWorkspace::class)->makeNotes(clientCall($this, $this->client));

        $this->getJson("/api/clients/{$this->client->id}/workspace")->assertOk()
            ->assertJsonPath('data.client.ai_notes', true)
            ->assertJsonPath('data.ai.configured', true)
            ->assertJsonPath('data.ai.budget_usd', fn ($usd): bool => (float) $usd === 5.0)
            ->assertJsonPath('data.ai.client_spent_usd', 0.03)
            ->assertJsonPath('data.brief.sections.goal', '')
            ->assertJsonCount(3, 'data.memory')
            ->assertJsonCount(1, 'data.notes')
            ->assertJsonPath('data.files', []);

        $stranger = Client::factory()->create(['name' => 'Elsewhere']);
        $this->getJson("/api/clients/{$stranger->id}/workspace")->assertNotFound()->assertJsonPath('code', 'client_not_found');
    });

    it('makes the brief from the calls when there are no files, keeps a person\'s edit, and makes it again when asked', function () {
        Queue::fake();
        app(ClientWorkspace::class)->makeNotes(clientCall($this, $this->client));
        $brief = app(ClientWorkspace::class)->refreshBrief($this->client);
        expect($brief->sections['goal'])->toBe('An online shop')
            ->and($brief->sections['scope'])->toBe(['Login'])
            ->and($this->ai->calls[1][1]['notes'][0])->toContain('### Kick-off')->toContain('Decisions:');

        $this->putJson("/api/clients/{$this->client->id}/brief", ['sections' => ['goal' => 'A shop for shoes', 'scope' => ['Login', 'Cart']]])
            ->assertOk()->assertJsonPath('data.edited', true)->assertJsonPath('data.sections.scope', ['Login', 'Cart']);
        app(ClientWorkspace::class)->refreshBrief($this->client->refresh());
        expect(ClientBrief::query()->sole()->sections['goal'])->toBe('A shop for shoes');

        $this->postJson("/api/clients/{$this->client->id}/brief/refresh")->assertStatus(202)->assertJsonPath('data.status', 'working');
        Queue::assertPushed(RefreshClientBriefJob::class, fn (RefreshClientBriefJob $job): bool => $job->force);
    });

    it('lets a person add, edit, pin and remove memory lines', function () {
        $id = $this->postJson("/api/clients/{$this->client->id}/memory", ['kind' => 'decision', 'text' => ' Use Stripe '])
            ->assertCreated()->assertJsonPath('data.text', 'Use Stripe')->assertJsonPath('data.source.type', 'user')->json('data.id');
        $this->patchJson("/api/clients/{$this->client->id}/memory/{$id}", ['text' => 'Use Stripe Checkout', 'pinned' => true])
            ->assertOk()->assertJsonPath('data.pinned', true)->assertJsonPath('data.text', 'Use Stripe Checkout');
        $this->postJson("/api/clients/{$this->client->id}/memory", ['kind' => 'opinion', 'text' => 'x'])->assertUnprocessable();
        $this->deleteJson("/api/clients/{$this->client->id}/memory/{$id}")->assertNoContent();
        $this->deleteJson("/api/clients/{$this->client->id}/memory/{$id}")->assertNotFound()->assertJsonPath('code', 'memory_not_found');
    });

    it('switches AI notes off for a client', function () {
        $this->patchJson("/api/clients/{$this->client->id}", ['ai_notes' => false])->assertOk()->assertJsonPath('data.ai_notes', false);
        expect($this->client->refresh()->ai_notes)->toBeFalse();
    });
});

describe('files', function () {
    it('keeps pasted instructions as text and refreshes the brief', function () {
        Queue::fake();
        $this->postJson("/api/clients/{$this->client->id}/files", ['text' => 'Always use the blue logo.', 'name' => 'Rules'])
            ->assertCreated()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.instructions', true)->assertJsonPath('data.name', 'Rules');
        Queue::assertPushed(RefreshClientBriefJob::class);
    });

    it('stores a PDF encrypted, reads its pages through the cheap model, and deletes it with its original', function () {
        Queue::fake();
        $pdf = "%PDF-1.4\nSECRET-SCOPE-TEXT\n%%EOF";
        $id = $this->post("/api/clients/{$this->client->id}/files", ['file' => UploadedFile::fake()->createWithContent('scope.pdf', $pdf)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.status', 'extracting')->json('data.id');
        $file = ClientFile::query()->findOrFail($id);
        expect(Storage::disk('recordings')->get($file->path))->not->toContain('SECRET-SCOPE-TEXT');
        Queue::assertPushed(ExtractClientFileJob::class);

        app(ClientWorkspace::class)->extract($file);
        $file->refresh();
        expect($file->status)->toBe('ready')->and($file->pages)->toBe(2)->and($file->text)->toContain('50% upfront')
            ->and(UsageLedgerEntry::query()->sole()->use_case)->toBe('client_file');

        $this->deleteJson("/api/clients/{$this->client->id}/files/{$id}")->assertNoContent();
        expect(Storage::disk('recordings')->exists($file->path))->toBeFalse();
        $this->deleteJson("/api/clients/{$this->client->id}/files/{$id}")->assertNotFound()->assertJsonPath('code', 'file_not_found');
    });

    it('says so when a stored file cannot be read after every try, and leaves a file that moved on alone', function () {
        Queue::fake();
        $file = app(ClientWorkspace::class)->addFile($this->client, UploadedFile::fake()->createWithContent('notes.txt', 'Some notes'), $this->device->user_id);
        Storage::disk('recordings')->put((string) $file->path, 'damaged');
        $job = new ExtractClientFileJob($file->id);

        expect(fn () => $job->handle(app(ClientWorkspace::class)))->toThrow(RuntimeException::class);
        expect($file->refresh()->status)->toBe('extracting')
            ->and($job->tries)->toBe(3)->and($job->backoff)->toBe([60, 300]);

        $job->failed(new RuntimeException('Not for people'));
        expect($file->refresh())->status->toBe('failed')->error->toBe(ClientWorkspace::UNREADABLE);

        $file->forceFill(['status' => 'ready', 'error' => null])->save();
        $job->failed(null);
        expect($file->refresh())->status->toBe('ready')->error->toBeNull();
    });

    it('does not read a PDF again on another try: its reading, which is billed, never throws out of the job', function () {
        Queue::fake();
        $file = app(ClientWorkspace::class)->addFile($this->client, UploadedFile::fake()->createWithContent('scope.pdf', "%PDF-1.4\nSCOPE\n%%EOF"), $this->device->user_id);
        $job = new ExtractClientFileJob($file->id);

        $job->handle(app(ClientWorkspace::class));
        $job->handle(app(ClientWorkspace::class));

        expect($file->refresh()->status)->toBe('ready')
            ->and(collect($this->ai->calls)->where(0, 'pdf')->count())->toBe(1)
            ->and(UsageLedgerEntry::query()->where('use_case', 'client_file')->count())->toBe(1);
    });

    it('reads Word files here and refuses other kinds', function () {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>Deadline: Nov 15</w:t></w:r></w:p><w:p><w:r><w:t>Budget &amp; scope</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        expect(ClientWorkspace::docxText((string) file_get_contents($path)))->toBe("Deadline: Nov 15\nBudget & scope");
        @unlink($path);

        expect(ClientWorkspace::fileType('application/octet-stream', 'notes.MD'))->toBe('text/markdown')
            ->and(ClientWorkspace::fileType(null, 'brief.docx'))->toBe('application/vnd.openxmlformats-officedocument.wordprocessingml.document')
            ->and(ClientWorkspace::fileType('application/x-msdownload', 'setup.exe'))->toBeNull();
        $this->post("/api/clients/{$this->client->id}/files", ['file' => UploadedFile::fake()->createWithContent('setup.exe', 'MZ')], ['Accept' => 'application/json'])
            ->assertUnprocessable();
    });

    it('keeps a file as what its own bytes are, whatever type the upload says it is', function () {
        $refused = fn (UploadedFile $file) => $this->post("/api/clients/{$this->client->id}/files", ['file' => $file], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors.file.0', ClientWorkspace::NOT_WHAT_IT_SAYS);

        $refused(UploadedFile::fake()->createWithContent('scope.pdf', 'Not a PDF at all'));
        $refused(UploadedFile::fake()->createWithContent('brief.docx', 'Not a Word file'));
        $refused(UploadedFile::fake()->createWithContent('notes.txt', "%PDF-1.4\n\0\xff\xfe"));
        // A file with no extension goes by the type the app declares, and is checked the same way.
        $declared = function (string $bytes): UploadedFile {
            $path = (string) tempnam(sys_get_temp_dir(), 'el-file-');
            file_put_contents($path, $bytes);

            return new UploadedFile($path, 'scope', 'application/pdf', null, true);
        };
        expect(fn () => app(ClientWorkspace::class)->addFile($this->client, $declared('Not a PDF at all'), $this->device->user_id))
            ->toThrow(ApiError::class, ClientWorkspace::NOT_WHAT_IT_SAYS);
        expect(ClientFile::query()->count())->toBe(0);

        Queue::fake();
        $file = app(ClientWorkspace::class)->addFile($this->client, $declared("%PDF-1.4\nSCOPE\n%%EOF"), $this->device->user_id);
        expect($file->mime)->toBe('application/pdf');
    });

    it('leaves images (from request links) out of the brief, which keeps coming from the call notes', function () {
        Queue::fake();
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $path = (string) tempnam(sys_get_temp_dir(), 'el-png-');
        file_put_contents($path, $png);
        app(ClientWorkspace::class)->storeFile($this->client, $path, 'photo.png', 'image/png', strlen($png), $this->device->user_id);
        @unlink($path);

        // New call notes still bring a new brief: a photo is not a document the brief reads.
        app(ClientWorkspace::class)->makeNotes(clientCall($this, $this->client));
        Queue::assertPushed(RefreshClientBriefJob::class);
        app(ClientWorkspace::class)->refreshBrief($this->client, true);
        $brief = collect($this->ai->calls)->last(fn (array $call): bool => $call[0] === 'brief')[1];
        expect($brief['documents'])->toBe([])->and($brief['notes'][0])->toContain('### Kick-off');
    });

    it('refuses a Word file whose body would unpack into too much, and never reads one stored another way', function () {
        Queue::fake();
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>'.str_repeat('a', ClientWorkspace::MAX_WORD_BODY_BYTES).'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);
        expect(strlen($bytes))->toBeLessThan(1024 * 1024);

        expect(fn () => ClientWorkspace::docxText($bytes))->toThrow(RuntimeException::class, ClientWorkspace::WORD_TOO_LARGE);
        // Refused as it comes in, by the app and the console alike (addFile)...
        $this->post("/api/clients/{$this->client->id}/files", ['file' => UploadedFile::fake()->createWithContent('bomb.docx', $bytes)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('errors.file.0', ClientWorkspace::WORD_TOO_LARGE);
        expect(ClientFile::query()->count())->toBe(0);
        // ...and one stored another way is still never read.
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($path, $bytes);
        $file = app(ClientWorkspace::class)->storeFile($this->client, $path, 'bomb.docx', DocumentText::DOCX, strlen($bytes), $this->device->user_id);
        @unlink($path);
        app(ClientWorkspace::class)->extract($file);
        expect($file->refresh())->status->toBe('failed')->error->toBe(ClientWorkspace::WORD_TOO_LARGE);
    });
});

describe('Ask and Copy for AI', function () {
    it('answers from the best passages with citations to the call and its moment', function () {
        Queue::fake();
        $session = clientCall($this, $this->client);

        $this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'When do we launch?', 'language' => 'roman_urdu'])->assertOk()
            ->assertJsonPath('data.answer', 'Launch is on November 15.')
            ->assertJsonPath('data.citations.0.type', 'call')
            ->assertJsonPath('data.citations.0.session_id', $session->id)
            ->assertJsonPath('data.citations.0.at_ms', 125_000)
            ->assertJsonPath('data.citations.0.quote', 'We launch on November 15');
        $asked = $this->ai->calls[0][1];
        expect($asked['language'])->toBe('roman_urdu')
            ->and($asked['passages'][0]['blocks'][3])->toBe('[2:05] You: We launch on November 15');
        expect(UsageLedgerEntry::query()->sole()->use_case)->toBe('client_ask');
        $this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'x'])->assertUnprocessable();
    });

    it('says which words are not sure in a line that came in Hindi letters, so that what is quoted from it says so too, until a person has corrected it', function () {
        Queue::fake();
        $transcript = launchInHindiLetters(clientCall($this, $this->client));
        $asked = function (): array {
            $this->ai->calls = [];
            $this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'When do we launch?'])->assertOk();

            return $this->ai->calls[0][1]['passages'][0]['blocks'];
        };

        expect($asked())->toBe(['[0:00] You: Hi Ali', '[0:01] Client: I need a login page', '[1:01] Client: Also add dark mode', '[2:05] You: [?لونچ 15 نومبر کو ہے]']);

        app(TranscriptEditor::class)->edit($transcript, [3 => 'لانچ 15 نومبر کو ہے'], 'Omar');
        $this->travel(AskOnce::UNKEYED_SECONDS + 1)->seconds(); // Sooner, the same question gets the first answer again.
        expect($asked()[3])->toBe('[2:05] You: لانچ 15 نومبر کو ہے');
    });

    it('finds file paragraphs with their page', function () {
        ClientFile::query()->create(['workspace_id' => $this->client->workspace_id, 'user_id' => $this->device->user_id, 'client_id' => $this->client->id,
            'name' => 'terms.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => "=== Page 1 ===\nScope\n\n=== Page 2 ===\nPayment: 50% upfront"]);

        $passages = (new PassageSearch(app(SettingsRepository::class)))->top($this->client, 'What are the payment terms?', 5);

        expect($passages)->toHaveCount(1)
            ->and($passages[0]['kind'])->toBe('file')
            ->and($passages[0]['where'])->toBe([1, 2])
            ->and($passages[0]['blocks'][1])->toBe('Payment: 50% upfront');
    });

    it('keeps the words of a document whole: Arabic and Urdu lines that end with meem, and one with a broken byte', function (string $text, array $blocks) {
        ClientFile::query()->create(['workspace_id' => $this->client->workspace_id, 'user_id' => $this->device->user_id, 'client_id' => $this->client->id,
            'name' => 'terms.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => $text]);

        $this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'What are the payment terms?'])->assertOk();

        $sent = array_merge(...array_column($this->ai->calls[0][1]['passages'], 'blocks'));
        expect(array_slice($sent, -count($blocks)))->toBe($blocks)
            ->and(json_encode($sent))->not->toBeFalse();
    })->with([
        'Arabic, one line end after meem' => ["=== Page 1 ===\nشروط الدفع payment terms: بعد التسليم\nخمسون بالمئة\n\nالموعد: كل يوم\n\nانتهى",
            ["شروط الدفع payment terms: بعد التسليم\nخمسون بالمئة", 'الموعد: كل يوم', 'انتهى']],
        'Urdu, with the line ends of Windows' => ["payment terms: پہلے آدھی رقم\r\nباقی کام کے بعد\r\n\r\nکل رقم",
            ["payment terms: پہلے آدھی رقم\r\nباقی کام کے بعد", 'کل رقم']],
        'one broken byte, kept from before' => ["=== Page 1 ===\npayment terms: \xE9 50% upfront\n\nشروط الدفع",
            ['payment terms: ? 50% upfront', 'شروط الدفع']],
    ]);

    it('bundles the brief, memory and recent notes for pasting into an AI project', function () {
        Queue::fake();
        app(ClientWorkspace::class)->makeNotes(clientCall($this, $this->client));
        app(ClientWorkspace::class)->refreshBrief($this->client);

        $text = $this->getJson("/api/clients/{$this->client->id}/bundle?notes=3")->assertOk()->json('data.text');

        expect($text)->toStartWith('# Acme: project context')
            ->toContain('Goal: An online shop')
            ->toContain('- Decision (')
            ->toContain('## Recent call notes')
            ->toContain('- Launch on November 15 [2:05]')
            ->toContain('- Hosting plan [1:01] (verify)');
    });
});
