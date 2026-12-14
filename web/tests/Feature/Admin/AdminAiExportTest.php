<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Jobs\MakeAiExportJob;
use App\Models\AiExport;
use App\Models\User;
use App\Services\AiExport\AiExports;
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
    $ready = $this->get(route('admin.sessions.ai-export', ['session' => $this->session->id, 'format' => 'pdf', 'export' => $export->id]));
    expect($ready->headers->get('Location'))->toContain('/ai-exports/'.$export->id.'/download')->toContain('signature=');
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
