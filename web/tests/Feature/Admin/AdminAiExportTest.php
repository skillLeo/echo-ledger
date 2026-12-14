<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Jobs\MakeAiExportJob;
use App\Models\AiExport;
use App\Models\User;
use App\Services\AiExport\AiExports;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

require_once __DIR__.'/../Api/Support/screen_helpers.php';

/*
 * Download → For AI, with screens on the console's recording page (since 2.1, AIX-01): the same package the apps get,
 * a ZIP or a PDF; a large recording's is made on the queue while a small page waits.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Http::preventStrayRequests();
    $this->admin = $this->signInAsAdmin();
    $this->isolatedStorage();
    $this->session = $this->sessionWithTranscript($this->admin, [
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 5000, 'end_ms' => 9000, 'text' => 'Let me share my screen'],
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 60_000, 'end_ms' => 64_000, 'text' => 'I see the invoice now'],
    ], ['title' => 'Acme kickoff', 'status' => SessionStatus::Completed, 'duration_ms' => 900_000]);
    $this->png = screenPicture('png', 1280, 720, seed: 1);
    keepScreen($this->session, $this->png, ['at_ms' => 61_000]);
});

it('offers For AI, with screens: a ZIP and a PDF', function () {
    $modal = $this->modalHtml($this->panelComponent(ViewCaptureSession::class, ['record' => $this->session->id])->mountAction('download'));

    expect($modal)->toContain('For AI, with screens')
        ->and($modal)->toContain(e(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip'])))
        ->and($modal)->toContain(e(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf'])));
});

it('downloads the same ZIP and PDF the apps get', function () {
    $zip = $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip']))->assertOk();
    $archive = new ZipArchive;
    expect($archive->open($zip->baseResponse->getFile()->getPathname()))->toBeTrue();
    $md = (string) $archive->getFromName('transcript.md');
    $archive->close();

    expect($zip->headers->get('Content-Disposition'))->toStartWith('attachment')->toContain('%28for%20AI%29.zip')
        ->and($md)->toContain("**[01:00] Client:** I see the invoice now\n\n![Screen 1 at 01:01](screens/001_01m01s.png)");
    $pdf = $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf']))->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and((string) file_get_contents($pdf->baseResponse->getFile()->getPathname()))->toStartWith('%PDF-');
    $this->get('/admin-export/sessions/'.$this->session->id.'/ai/docx')->assertNotFound();
});

it('waits on a page for a large recording\'s export, then downloads it', function () {
    Queue::fake();
    foreach (range(1, 26) as $i) {
        keepScreen($this->session, screenPicture('jpeg', 320, 200, seed: 10 + $i), ['at_ms' => 100_000 + $i * 1000, 'width' => 320 + $i]);
    }
    $start = $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf']));
    $export = AiExport::query()->sole();
    $start->assertRedirect(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]));
    Queue::assertPushed(MakeAiExportJob::class);

    $waiting = $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]))->assertOk();
    expect($waiting->getContent())->toContain('Preparing the export for AI…')->toContain('http-equiv="refresh"');

    app(AiExports::class)->make($export);
    // Ready: the page says so, starts the download and keeps a link to it (a fresh one, good for 15 minutes).
    $ready = $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]))->assertOk();
    $html = (string) $ready->getContent();
    expect($html)->toContain('Ready, downloading…')->toContain('Download the file')
        ->toContain('/ai-exports/'.$export->id.'/download')->toContain('signature=')
        ->not->toContain('Preparing the export for AI…');
});

it('opens For AI in a new tab, and its waiting page follows the light or dark look', function () {
    $modal = $this->modalHtml($this->panelComponent(ViewCaptureSession::class, ['record' => $this->session->id])->mountAction('download'));
    $zip = e(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip']));
    preg_match('#<a\b[^>]*href="'.preg_quote($zip, '#').'"[^>]*>#', $modal, $tag);
    expect($tag[0] ?? '')->toContain('target="_blank"')->toContain('rel="noopener"');

    Queue::fake();
    $export = app(AiExports::class)->start($this->admin->id, $this->session->finalTranscript()->firstOrFail(), 'ai_pdf');
    $page = (string) $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]))->getContent();
    expect($page)->toContain('<meta name="color-scheme" content="light dark">')->toContain('prefers-color-scheme: dark');

    // Still being made after 15 minutes: it says it is slow; a failure says to try again.
    $this->travel(16)->minutes();
    expect((string) $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]))->getContent())
        ->toContain('The export for AI is taking too long. Try again in a few minutes.');
    app(AiExports::class)->failed($export->refresh(), null);
    expect((string) $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]))->getContent())
        ->toContain('The export for AI could not be made. Try again.');
});

it('says it in the console\'s language: Urdu right to left', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->admin->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    Queue::fake();
    $export = app(AiExports::class)->start($this->admin->id, $this->session->finalTranscript()->firstOrFail(), 'ai_pdf');

    $page = (string) $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]))->getContent();

    expect($page)->toContain('dir="rtl"')->toContain("\u{200F}AI کے لیے ایکسپورٹ تیار ہو رہا ہے…")->not->toContain('Preparing the export for AI…');
});

it('counts every request that is not the waiting page looking again, however `export` is written', function () {
    $url = route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip']);
    // Not a waiting page's export id: refused, and counted like a start.
    $this->get($url.'?export[]=x')->assertStatus(422);
    $this->get($url.'?export=')->assertStatus(422);
    foreach (range(1, 4) as $i) {
        $this->get($url.'?export[]=x')->assertStatus(422);
        $this->get($url.'?export=')->assertStatus(422);
    }
    $this->get($url.'?export[]=x')->assertStatus(429);
    $this->get($url)->assertStatus(429);
});

it('limits how often one person starts a For AI export', function () {
    $url = route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip']);
    foreach (range(1, 10) as $i) {
        $this->get($url)->assertOk();
    }
    $this->get($url)->assertStatus(429);
});

it('answers 404 for someone else\'s recording, an export of theirs, or before the transcript is finished', function () {
    Queue::fake();
    $export = app(AiExports::class)->start($this->admin->id, $this->session->finalTranscript()->firstOrFail(), 'ai_zip');
    $other = User::factory()->create();
    $this->actingAs($other, 'web');
    $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip']))->assertNotFound();
    $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip', 'export' => $export->id]))->assertNotFound();

    $this->actingAs($this->admin, 'web');
    $this->session->finalTranscript()->update(['status' => 'processing']);
    $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'zip']))->assertNotFound();
});
