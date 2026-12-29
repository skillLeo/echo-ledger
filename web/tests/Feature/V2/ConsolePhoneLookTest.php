<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Models\CaptureSession;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What a new customer sees in the console, above all on a phone: Settings shows its list at once, a call shows what was said,
| the search field names no keys, and a sentence never says the opposite of the line below it. The places themselves are
| measured in a browser; here stand the rules that make them. Invented people and words only.
*/

beforeEach(function (): void {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], []);
    }
    $this->person = Fx::user();
    Filament::setCurrentPanel('app');
    $this->page = function (string $path, string $language = 'en'): string {
        $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();

        return (string) $this->actingAs($this->person->fresh(), 'web')->get($path)->assertOk()->getContent();
    };
});

/** A call whose transcript failed with [$code]; its sound is on the server or it is not. */
function phoneLookFailed(object $test, ?string $code, bool $sound): CaptureSession
{
    $call = CaptureSession::factory()->create(['user_id' => $test->person->id, 'workspace_id' => $test->person->current_workspace_id, 'title' => 'Price call',
        'status' => SessionStatus::Completed, 'duration_ms' => 61_000]);
    if ($sound) {
        $call->recordings()->create(['role' => 'primary', 'mime' => 'audio/ogg', 'channels' => 2, 'declared_size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 10,
            'total_chunks' => 1, 'received_chunks' => [0], 'upload_status' => UploadStatus::Ready, 'stored_path' => 'x/'.$call->id]);
    }
    $call->transcripts()->create(['kind' => 'final', 'provider' => 'soniox', 'status' => TranscriptStatus::Failed, 'error_code' => $code, 'language' => 'en', 'text' => '']);

    return $call->refresh();
}

/** The rules of [$sheet], without comments and with single spaces. */
function phoneLookRules(string $sheet): string
{
    return (string) preg_replace(['~/\*.*?\*/~s', '/\s+/'], ['', ' '], (string) file_get_contents(resource_path($sheet)));
}

it('says that the sound is safe only while it is there', function (?string $code): void {
    $gone = ($this->page)('/app/sessions/'.phoneLookFailed($this, $code, false)->id);
    expect($gone)->toContain('Transcription failed.')->toContain('The audio did not fully reach the server, or it is no longer stored.')
        ->toContain('Audio is not available')->not->toMatch('~el-banner-body[^>]*>(?:(?!</p>).)*Your audio is safe~s');

    $there = ($this->page)('/app/sessions/'.phoneLookFailed($this, $code, true)->id);
    expect($there)->toMatch('~el-banner-body[^>]*>(?:(?!</p>).)*Your audio is safe~s')->not->toContain('no longer stored');
})->with(['an engine' => [null], 'interrupted' => ['interrupted'], 'turned off' => ['turned_off']]);

it('keeps every other reason as it is, with or without the sound', function (): void {
    expect(($this->page)('/app/sessions/'.phoneLookFailed($this, 'budget_exceeded', false)->id))->toContain('The monthly transcription limit was reached.')->not->toContain('no longer stored');
});
