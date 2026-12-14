<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\MakeAiExportJob;
use App\Models\AiExport;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Screen;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AiExport\AiExportBuilder;
use App\Services\AiExport\AiExportPdf;
use App\Services\AiExport\AiExports;
use App\Services\Screens\ScreenStore;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/screen_helpers.php';

/*
 * AIX-01, docs/API.md "For AI, with screens": GET /api/transcripts/{id}/export?format=ai_zip|ai_pdf. The transcript and
 * the screens as one package, each screen at the moment it was taken, on the recording's own clock.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->asToken($this->token);
    $this->session = $this->makeReadySession($this->device, Fixtures::audio(4000, 'AI-AUDIO'), ['status' => SessionStatus::Completed, 'title' => 'Acme kickoff',
        'duration_ms' => 900_000]);
    $this->transcript = $this->session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed,
        'language' => 'en', 'text' => 'x', 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 5_000, 'end_ms' => 9_000, 'text' => 'Let me share my screen', 'words' => [
                ['text' => 'Let', 'start_ms' => 5_000, 'end_ms' => 5_300], ['text' => 'me', 'start_ms' => 5_300, 'end_ms' => 5_500],
                ['text' => 'share', 'start_ms' => 5_500, 'end_ms' => 6_000], ['text' => 'my', 'start_ms' => 6_000, 'end_ms' => 6_200],
                ['text' => 'screen', 'start_ms' => 8_000, 'end_ms' => 9_000],
            ]],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 60_000, 'end_ms' => 64_000, 'text' => 'I see the invoice now'],
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 870_000, 'end_ms' => 875_000, 'text' => 'Click here to pay'],
        ]]);
    $this->session->update(['speaker_names' => ['Client' => 'Omar']]);
    $this->png = screenPicture('png', 1280, 720, seed: 1);
    $this->webp = screenPicture('webp', 1280, 720, seed: 2);
    // Before the first word, and while "Click here to pay" is being said.
    $this->first = keepScreen($this->session, $this->png, ['at_ms' => 1_500, 'app' => 'Chrome', 'window_title' => 'Invoice #42 [draft]']);
    $this->second = keepScreen($this->session, $this->webp, ['at_ms' => 872_400]);
    $this->second->forceFill(['ocr_text' => "Invoice #2041\nTotal PKR 85,000", 'description' => 'The invoice page'])->save();
});

function aiExport(object $test, string $format, ?string $token = null): TestResponse
{
    return $test->get("/api/transcripts/{$test->transcript->id}/export?format={$format}", ['Authorization' => 'Bearer '.($token ?? $test->token), 'Accept' => 'application/json']);
}

/** @return array<string, string> entry name => contents */
function aiZip(string $path): array
{
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();

    return $entries;
}

function aiFile(TestResponse $response): string
{
    return $response->baseResponse->getFile()->getPathname();
}

describe('zip', function () {
    it('holds the README, the transcript with each screen at its moment, the plain text, the manifest and the pictures', function () {
        $response = aiExport($this, 'ai_zip')->assertOk();
        $date = $this->session->started_at->format('Y-m-d');
        expect($response->headers->get('Content-Type'))->toBe('application/zip')
            ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain("filename=\"Acme kickoff {$date} for AI.zip\"")
            ->toContain("filename*=utf-8''Acme%20kickoff%20{$date}%20%28for%20AI%29.zip")
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
        $zip = aiZip(aiFile($response));

        expect(array_keys($zip))->toEqualCanonicalizing(['README.md', 'transcript.md', 'transcript.txt', 'manifest.json', 'screens/001_00m01s.png', 'screens/002_14m32s.webp'])
            ->and($zip['screens/001_00m01s.png'])->toBe($this->png)
            ->and($zip['screens/002_14m32s.webp'])->toBe($this->webp);

        $readme = explode("\n", trim($zip['README.md']));
        expect(count($readme))->toBeGreaterThanOrEqual(10)->toBeLessThanOrEqual(15)
            ->and($zip['README.md'])->toContain('mm:ss (hh:mm:ss past an hour)')->toContain('manifest.json')->toContain('screens/')
            ->toContain('This recording has 2 screens.');

        $md = $zip['transcript.md'];
        expect($md)->toStartWith("# Acme kickoff\n")
            ->and($md)->toContain('- **Speakers:** Me, Omar')
            ->and($md)->toContain('- **Length:** 15:00');
        // Screen 1 before the first word; screen 2 right after the line being said when it was taken.
        $order = [
            '![Screen 1 at 00:01. App: Chrome. Window: "Invoice #42 \[draft\]"](screens/001_00m01s.png)',
            '**[00:05] Me:** Let me share my screen',
            '**[01:00] Omar:** I see the invoice now',
            '**[14:30] Me:** Click here to pay',
            '![Screen 2 at 14:32](screens/002_14m32s.webp)',
            "> Text on screen: Invoice \\#2041\n> Total PKR 85,000",
        ];
        $at = array_map(fn (string $needle): int|false => strpos($md, $needle), $order);
        expect($at)->not->toContain(false);
        expect($at)->toBe(array_values(array_unique($at)))->and(array_values($at))->toBe(collect($at)->sort()->values()->all());

        expect($zip['transcript.txt'])->toContain("[00:05] Me: Let me share my screen\n")
            ->and($zip['transcript.txt'])->toContain("[Screen 2 at 14:32] screens/002_14m32s.webp\n    Text on screen: Invoice #2041\n    Total PKR 85,000\n");
    });

    it('gives exact milliseconds, the lines around each screen and what was said 10 s either side in the manifest', function () {
        $manifest = json_decode(aiZip(aiFile(aiExport($this, 'ai_zip')->assertOk()))['manifest.json'], true);

        expect($manifest['recording'])->toMatchArray(['id' => $this->session->id, 'title' => 'Acme kickoff', 'duration_ms' => 900_000, 'language' => 'en',
            'started_at' => $this->session->started_at->toAtomString()])
            ->and($manifest['segments'])->toBe([
                ['id' => 1, 'start_ms' => 5_000, 'end_ms' => 9_000, 'speaker' => 'Me', 'text' => 'Let me share my screen'],
                ['id' => 2, 'start_ms' => 60_000, 'end_ms' => 64_000, 'speaker' => 'Omar', 'text' => 'I see the invoice now'],
                ['id' => 3, 'start_ms' => 870_000, 'end_ms' => 875_000, 'speaker' => 'Me', 'text' => 'Click here to pay'],
            ]);
        [$one, $two] = $manifest['screens'];
        expect($one)->toBe(['n' => 1, 'file' => 'screens/001_00m01s.png', 'at_ms' => 1_500, 'app' => 'Chrome', 'window_title' => 'Invoice #42 [draft]',
            'ocr_text' => null, 'description' => null, 'segment_before' => null, 'segment_after' => 1, 'during_segment' => null,
            // 1.5 s + 10 s reaches into the first line up to "my"; "screen" starts at 8 s, inside the window too.
            'said_around' => 'Me: Let me share my screen'])
            ->and($two)->toMatchArray(['n' => 2, 'file' => 'screens/002_14m32s.webp', 'at_ms' => 872_400, 'app' => null, 'window_title' => null,
                'ocr_text' => "Invoice #2041\nTotal PKR 85,000", 'description' => 'The invoice page',
                'segment_before' => 3, 'segment_after' => null, 'during_segment' => 3, 'said_around' => 'Me: Click here to pay']);
    });

    it('still exports a recording without screens: the transcript, and a README that says so', function () {
        app(ScreenStore::class)->eraseFor($this->session);
        $zip = aiZip(aiFile(aiExport($this, 'ai_zip')->assertOk()));

        expect(array_keys($zip))->toEqualCanonicalizing(['README.md', 'transcript.md', 'transcript.txt', 'manifest.json'])
            ->and($zip['README.md'])->toContain('This recording has no screens: the package is the transcript only.')
            ->and($zip['transcript.md'])->toContain('**[00:05] Me:** Let me share my screen')
            ->and($zip['transcript.md'])->not->toContain('![Screen')
            ->and(json_decode($zip['manifest.json'], true)['screens'])->toBe([]);
    });

    it('keeps Urdu right-to-left lines whole, after their time and speaker', function () {
        $this->transcript->update(['language' => 'ur', 'segments' => [
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 3_661_500, 'end_ms' => 3_664_000, 'text' => 'قیمت ٹھیک ہے، ہم کل بات کریں گے'],
        ]]);
        $this->session->update(['speaker_names' => ['Client' => 'عمر']]);
        $zip = aiZip(aiFile(aiExport($this, 'ai_zip')->assertOk()));

        expect($zip['transcript.md'])->toContain("**[01:01:01] عمر:** قیمت ٹھیک ہے، ہم کل بات کریں گے\n")
            ->and($zip['transcript.txt'])->toContain("[01:01:01] عمر: قیمت ٹھیک ہے، ہم کل بات کریں گے\n")
            ->and(json_decode($zip['manifest.json'], true)['segments'][0]['text'])->toBe('قیمت ٹھیک ہے، ہم کل بات کریں گے');
    });

    it('marks a screen whose picture is gone instead of pointing at a missing file', function () {
        Storage::disk('recordings')->delete($this->second->image_path);
        $zip = aiZip(aiFile(aiExport($this, 'ai_zip')->assertOk()));

        expect($zip)->not->toHaveKey('screens/002_14m32s.webp')
            ->and($zip['transcript.md'])->toContain('**Screen 2 at 14:32** (the picture is no longer stored)')
            ->and(json_decode($zip['manifest.json'], true)['screens'][1]['file'])->toBeNull();
    });
});

describe('pdf', function () {
    it('is a PDF with every screen embedded and the title as its title', function () {
        $response = aiExport($this, 'ai_pdf')->assertOk();
        $pdf = (string) file_get_contents(aiFile($response));

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toContain('%28for%20AI%29.pdf')
            ->and($pdf)->toStartWith('%PDF-')
            ->and(preg_match_all('#/Subtype\s*/Image#', $pdf))->toBe(2)
            // The document title, as PDF keeps it: UTF-16 with its byte-order mark.
            ->and($pdf)->toContain('/Title ('.mb_convert_encoding("\u{FEFF}Acme kickoff", 'UTF-16BE', 'UTF-8').')')
            // A PDF never carries anything that runs.
            ->and($pdf)->not->toContain('/JavaScript');
    });

    it('sets Urdu in a font that joins its letters, right to left', function () {
        $this->transcript->update(['language' => 'ur', 'segments' => [
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 5_000, 'end_ms' => 8_000, 'text' => 'قیمت ٹھیک ہے'],
        ]]);
        $package = app(AiExportBuilder::class)->package($this->session, $this->transcript->fresh());
        $path = (string) tempnam(sys_get_temp_dir(), 'ai-pdf');
        try {
            app(AiExportPdf::class)->write($path, $package);
            $pdf = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        // XB Riyaz is mPDF's Arabic-script font; DejaVu Sans alone would leave Urdu letters unjoined.
        expect($pdf)->toStartWith('%PDF-')->and($pdf)->toMatch('#/BaseFont /[A-Z]{6}\+XBRiyaz#');
    });

    it('embeds each screen at most 1600 px as a JPEG, whatever size it was taken at', function () {
        $big = screenPicture('png', 3840, 2160, seed: 9);
        $source = (string) tempnam(sys_get_temp_dir(), 'ai-big');
        $target = (string) tempnam(sys_get_temp_dir(), 'ai-jpg');
        file_put_contents($source, $big);
        try {
            expect(AiExportPdf::toJpeg($source, $target))->toBe([1600, 900]);
            $size = getimagesize($target);
            expect($size[0] ?? 0)->toBe(1600)->and($size['mime'] ?? '')->toBe('image/jpeg');
            // A small one keeps its size.
            file_put_contents($source, screenPicture('png', 800, 600, seed: 3));
            expect(AiExportPdf::toJpeg($source, $target))->toBe([800, 600]);
        } finally {
            @unlink($source);
            @unlink($target);
        }
    });

    it('makes a two-hour meeting\'s PDF on the queue without running out of memory', function () {
        Queue::fake();
        $segments = [];
        for ($i = 0; $i < 1_440; $i++) {
            $segments[] = ['channel' => 1 + $i % 2, 'speaker' => $i % 2 ? 'Client' : 'Me', 'start_ms' => $i * 5_000, 'end_ms' => $i * 5_000 + 4_500,
                'text' => 'Line '.$i.' about the invoice, the totals and what to click next on the page.'];
        }
        $this->transcript->update(['segments' => $segments]);
        $this->session->update(['duration_ms' => 7_200_000]);
        // One screen a minute, each 2880 × 1800 (a Retina screen), besides the two of every test.
        for ($m = 2; $m < 120; $m++) {
            keepScreen($this->session, screenPicture('jpeg', 2880, 1800, seed: 100 + $m), ['at_ms' => $m * 60_000 + 2_500, 'width' => 2880 + $m, 'height' => 1800]);
        }

        $answer = aiExport($this, 'ai_pdf')->assertStatus(202)->assertJsonPath('status', 'making')->assertJsonPath('url', null);
        expect($answer->json('filename'))->toEndWith('(for AI).pdf');
        Queue::assertPushed(MakeAiExportJob::class);
        // Asking again while it is made answers the same export.
        expect(aiExport($this, 'ai_pdf')->assertStatus(202)->json('id'))->toBe($answer->json('id'));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        (new MakeAiExportJob($answer->json('id')))->handle(app(AiExports::class));
        $peak = memory_get_peak_usage() - $before;

        $export = AiExport::query()->findOrFail($answer->json('id'));
        expect($export->status)->toBe('ready', (string) $export->error)
            ->and($peak)->toBeLessThan(256 * 1024 * 1024);
        $status = $this->get('/api/ai-exports/'.$export->id, ['Authorization' => 'Bearer '.$this->token])->assertOk();
        expect($status->json('status'))->toBe('ready')->and($status->json('url'))->toContain('/ai-exports/'.$export->id.'/download')->toContain('signature=');

        $download = $this->get((string) $status->json('url'))->assertOk();
        $pdf = $download->streamedContent();
        expect($download->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($pdf)->toStartWith('%PDF-')
            ->and(preg_match_all('#/Subtype\s*/Image#', $pdf))->toBe(120)
            ->and(strlen($pdf))->toBeLessThan(60 * 1024 * 1024);
    });
});

describe('who may export', function () {
    it('is only for the person\'s own recordings: a teammate or viewer in the workspace gets 404', function () {
        $owner = User::query()->findOrFail($this->device->user_id);
        $team = Workspace::query()->findOrFail($this->device->workspace_id);
        foreach ([WorkspaceRole::Admin, WorkspaceRole::Member, WorkspaceRole::Viewer] as $role) {
            $mate = User::factory()->create();
            app(Workspaces::class)->addMember($team, $mate, $role);
            app(Workspaces::class)->switchTo($mate, $team);
            [$device, $token] = $this->enroll($mate->refresh());
            expect($device->workspace_id)->toBe($team->id);
            foreach (['ai_zip', 'ai_pdf'] as $format) {
                aiExport($this, $format, $token)->assertNotFound()->assertJsonPath('code', 'transcript_not_found');
            }
        }
        expect($owner->id)->toBe($this->device->user_id);
    });

    it('keeps an export made on the queue to its person, and its link to its signature and 24 hours', function () {
        Queue::fake();
        $export = app(AiExports::class)->start($this->device->user_id, $this->transcript, 'ai_zip');
        app(AiExports::class)->make($export);
        $export->refresh();
        [, $other] = $this->enroll();
        $this->get('/api/ai-exports/'.$export->id, ['Authorization' => 'Bearer '.$other])->assertNotFound();

        $this->get('/ai-exports/'.$export->id.'/download')->assertForbidden();
        $url = (string) $export->downloadUrl();
        expect(aiZip(tap(tempnam(sys_get_temp_dir(), 'ai-zip'), fn (string $p) => file_put_contents($p, $this->get($url)->assertOk()->streamedContent()))))
            ->toHaveKey('manifest.json');
        // A deleted recording's export is gone at once, and an expired one too.
        $this->session->delete();
        $this->get($url)->assertNotFound();
        $this->session->restore();
        $export->forceFill(['expires_at' => now()->subMinute()])->save();
        expect($export->downloadUrl())->toBeNull();
        expect(app(AiExports::class)->prune())->toBe(1)
            ->and(AiExport::query()->count())->toBe(0)
            ->and(Storage::disk('recordings')->allFiles('exports/ai'))->toBe([]);
    });

    it('answers 409 before the transcript is finished and 422 for an unknown format', function () {
        $this->transcript->update(['status' => TranscriptStatus::Processing]);
        aiExport($this, 'ai_zip')->assertStatus(409)->assertJsonPath('code', 'transcript_not_ready');
        aiExport($this, 'ai_docx')->assertStatus(422);
    });
});

describe('screen upload', function () {
    it('keeps the app and window a screen was taken from, one line each', function () {
        $picture = screenPicture('webp', 640, 360, seed: 44);
        $this->post("/api/sessions/{$this->session->id}/screens", [
            'image' => UploadedFile::fake()->createWithContent('s.webp', $picture),
            'at_ms' => 70_000, 'width' => 640, 'height' => 360, 'trigger' => 'manual', 'sha256' => hash('sha256', $picture),
            'app' => "  Google\nChrome ", 'window_title' => str_repeat('Invoice ', 60),
        ], ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'])->assertCreated();

        $screen = Screen::query()->where('capture_session_id', $this->session->id)->where('at_ms', 70_000)->firstOrFail();
        expect($screen->app)->toBe('Google Chrome')->and(mb_strlen((string) $screen->window_title))->toBe(255);
        expect(aiZip(aiFile(aiExport($this, 'ai_zip')->assertOk()))['transcript.md'])->toContain('![Screen 2 at 01:10. App: Google Chrome. Window: "Invoice Invoice');
    });
});

it('is the same builder for every app: the console and the API give the same package', function () {
    $session = CaptureSession::query()->findOrFail($this->session->id);
    $package = app(AiExportBuilder::class)->package($session, Transcript::query()->findOrFail($this->transcript->id));

    expect(AiExportBuilder::markdown($package))->toBe(aiZip(aiFile(aiExport($this, 'ai_zip')->assertOk()))['transcript.md'])
        ->and(Device::query()->count())->toBe(1);
});
