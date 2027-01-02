<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Support\RecordingRow;
use App\Filament\Support\V2RecordingRow;
use App\Models\CaptureSession;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A file that came in as a file (uploaded in the console, imported on a device, sent through a request link) is stored
 * as the apps store their imports (a voice note from where it came), and reads as the desktop's Library reads it:
 * Imported (a film Video), with a sign of its own, counted under Recordings, never as a voice note.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-23 11:42:00', 'UTC'));
    $this->owner = Fx::user();
    $device = Fx::device($this->owner, ['name' => 'Galaxy S25']);
    $this->note = Fx::session($this->owner, $device, ['title' => 'Ideas', 'source_app' => SourceApp::VoiceNote, 'source_device' => SourceDevice::Phone]);
    $this->upload = Fx::session($this->owner, null, ['title' => 'Client call 22 Dec', 'source_app' => SourceApp::VoiceNote, 'source_device' => SourceDevice::Web,
        'origin' => CaptureSession::ORIGIN_IMPORTED, 'file_name' => 'Client call 22 Dec.wav']);
    $this->requested = Fx::session($this->owner, null, ['title' => 'From the site', 'source_app' => SourceApp::VoiceNote, 'source_device' => SourceDevice::Web,
        'origin' => CaptureSession::ORIGIN_REQUESTED]);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

function importedSourceRow(string $html, string $id): string
{
    preg_match('~<div class="v2-lib-row" data-recording="'.preg_quote($id, '~').'".*?v2-row-meta.*?</span>~s', $html, $m);

    return $m[0] ?? '';
}

it('says Imported with its own sign for an uploaded or requested file, and Voice note for a voice note', function () {
    $upload = V2RecordingRow::for($this->upload->fresh());
    $note = V2RecordingRow::for($this->note->fresh());

    expect($upload['source'])->toBe('Imported')
        ->and($upload['line'])->toStartWith('Imported · Web upload')
        ->and($upload['source_words'])->toBe('Imported, on the web')
        ->and($upload['icon'])->toBe('wave')
        ->and($upload['app'])->toBeNull()
        ->and(V2RecordingRow::for($this->requested->fresh())['source'])->toBe('Imported')
        ->and($note['source'])->toBe('Voice note')
        ->and($note['icon'])->toBe('mic')
        ->and($note['app'])->toBe('voice_note')
        // The classic console's row says the same.
        ->and(RecordingRow::for($this->upload->fresh())['app'])->toBe('Imported')
        ->and(RecordingRow::for($this->note->fresh())['app'])->toBe('Voice note');
});

it('leads an uploaded file\'s Library row with a neutral mark, not the voice note\'s', function () {
    $html = Livewire::test(ListCaptureSessions::class)->html();
    $upload = importedSourceRow($html, (string) $this->upload->id);

    expect($upload)->toContain('aria-label="Imported, on the web"')->toContain('class="v2-source-fallback"')
        ->not->toContain('v2-source--voice')->toContain('Imported · Web upload')
        ->and(importedSourceRow($html, (string) $this->note->id))->toContain('v2-source--voice');
});

it('counts uploaded files under Recordings, not Voice notes', function () {
    $tabs = collect(Livewire::test(ListCaptureSessions::class)->instance()->libraryTabs())->keyBy('key');

    expect($tabs['voice_notes']['count'])->toBe(1)
        ->and($tabs['other']['count'])->toBe(2);
});

it('says Imported in Urdu when the console is in Urdu', function () {
    app()->setLocale('ur');

    expect(V2RecordingRow::for($this->upload->fresh())['source'])->toBe('امپورٹ شدہ')
        ->and(RecordingRow::for($this->upload->fresh())['app'])->toBe('امپورٹ شدہ');
});
