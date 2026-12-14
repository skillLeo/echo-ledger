<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Workspace;
use App\Services\Storage\AudioBin;
use App\Services\Storage\FreeUp;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| STO-B (docs/PLAN_STORAGE.md §1–§2): audio Free up space sent to the Trash waits there. Until it is restored it does not
| play, export, copy or transcribe; the session says so in `audio_deleted_at`, and POST /api/sessions/{id}/audio/restore
| brings it back (the person's own recordings only), or answers 409 audio_gone once the Trash let go of it.
*/

uses(ApiClient::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

/** @return array{device: Device, token: string, session: CaptureSession} a transcribed recording whose audio is in Trash */
function binnedCall(array $attributes = []): array
{
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '2.2.0']);
    $session = Fx::session($user, $device, ['title' => 'Old call', 'status' => 'completed', 'started_at' => now()->subDays(40), ...$attributes]);
    Fx::readyRecording($session, 'BINNED-AUDIO-'.random_bytes(2048));
    Fx::transcript($session, 'Words that stay.');
    app(AudioBin::class)->trash($session->refresh());

    return ['device' => $device, 'token' => Fx::token($device), 'session' => $session->refresh()];
}

it('says the audio is in Trash in the session and the Library, and gives no playback', function () {
    ['token' => $token, 'session' => $session] = binnedCall();

    $this->api($token)->getJson("/api/sessions/{$session->id}")->assertOk()
        ->assertJsonPath('playback_url', null)
        ->assertJsonPath('audio_deleted_at', $session->audio_deleted_at->toAtomString());
    $item = collect($this->api($token)->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $session->id);
    expect($item['audio_deleted_at'])->toBe($session->audio_deleted_at->toAtomString());
});

it('stops a playback link given before the audio went to Trash', function () {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '2.2.0']);
    $session = Fx::session($user, $device, ['status' => 'completed']);
    Fx::readyRecording($session);
    $token = Fx::token($device);
    $playback = (string) $this->api($token)->getJson("/api/sessions/{$session->id}")->assertOk()->json('playback_url');
    $this->api(null, false)->get($playback)->assertSuccessful();

    app(AudioBin::class)->trash($session->refresh());

    $this->api(null, false)->get($playback)->assertNotFound();
});

it('refuses to transcribe audio in Trash again, and to start a transcript of it', function () {
    ['token' => $token, 'session' => $session] = binnedCall();
    $this->api($token)->postJson("/api/sessions/{$session->id}/retranscribe", ['language' => 'en'])
        ->assertStatus(409)->assertJson(['code' => 'audio_in_trash', 'message' => AudioBin::IN_TRASH_MESSAGE]);

    ['token' => $token, 'session' => $audioOnly] = binnedCall(['status' => SessionStatus::AudioOnly->value]);
    $this->api($token)->postJson("/api/sessions/{$audioOnly->id}/transcribe")
        ->assertStatus(409)->assertJsonPath('code', 'audio_in_trash');
    $this->api($token)->postJson('/api/sessions/transcribe', ['ids' => [$audioOnly->id]])
        ->assertJsonPath('skipped.0', ['id' => $audioOnly->id, 'code' => 'audio_in_trash']);
    expect($audioOnly->refresh()->status)->toBe(SessionStatus::AudioOnly);
});

it('leaves audio in Trash out of the account export and keeps its transcript', function () {
    ['token' => $token, 'session' => $session] = binnedCall();

    $started = $this->api($token)->postJson('/api/account/export')->assertStatus(202);
    $url = (string) $this->api($token)->getJson('/api/account/export/'.$started->json('id'))->assertOk()
        ->assertJsonPath('status', 'ready')->json('url');
    $path = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($path, $this->api(null, false)->get($url)->assertOk()->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = (string) $zip->getNameIndex($i);
    }
    $zip->close();
    @unlink($path);

    $folder = 'recordings/'.$session->started_at->format('Y-m-d').' Old call';
    expect($names)->toContain("{$folder}/transcript.txt")
        ->and(collect($names)->filter(fn (string $n): bool => str_contains($n, 'audio-'))->all())->toBe([]);
});

it('restores the person\'s own audio from Trash, and says when the Trash let go of it', function () {
    ['token' => $token, 'session' => $session] = binnedCall();
    $meter = app(StorageMeter::class);
    $trash = $meter->count($session->user_id)['trash'];
    expect($trash)->toBeGreaterThan(0);

    $this->api($token)->postJson("/api/sessions/{$session->id}/audio/restore")->assertOk()
        ->assertJsonPath('data.id', $session->id)
        ->assertJsonPath('data.audio_deleted_at', null)
        ->assertJsonPath('storage.breakdown.trash', 0)
        ->assertJsonPath('storage.breakdown.audio', $trash);
    expect($session->refresh()->audio_deleted_at)->toBeNull();
    expect($this->api($token)->getJson("/api/sessions/{$session->id}")->json('playback_url'))->toBeString();
    // Not in Trash: nothing to do, the same answer.
    $this->api($token)->postJson("/api/sessions/{$session->id}/audio/restore")->assertOk()->assertJsonPath('data.audio_deleted_at', null);

    app(AudioBin::class)->trash($session->refresh());
    app(FreeUp::class)->apply($session->user, ['empty_trash' => true]);
    $this->api($token)->postJson("/api/sessions/{$session->id}/audio/restore")
        ->assertStatus(409)->assertJson(['code' => 'audio_gone', 'message' => AudioBin::GONE_MESSAGE]);
});

it('restores nobody else\'s audio, a teammate\'s included, and needs sessions:write', function () {
    ['session' => $session] = binnedCall();
    $stranger = Fx::token(Fx::device(Fx::user(), ['app_version' => '2.2.0']));
    $this->api($stranger)->postJson("/api/sessions/{$session->id}/audio/restore")->assertNotFound()->assertJsonPath('code', 'session_not_found');

    $teammate = Fx::user();
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($session->workspace_id), $teammate, WorkspaceRole::Admin);
    $teammate->forceFill(['current_workspace_id' => $session->workspace_id])->save();
    $this->api(Fx::token(Fx::device($teammate, ['app_version' => '2.2.0', 'workspace_id' => $session->workspace_id])))
        ->postJson("/api/sessions/{$session->id}/audio/restore")->assertNotFound();

    $reader = Fx::token(Device::query()->findOrFail($session->device_id), ['library:read']);
    $this->api($reader)->postJson("/api/sessions/{$session->id}/audio/restore")->assertForbidden()->assertJsonPath('code', 'missing_ability');
    expect($session->refresh()->audio_deleted_at)->not->toBeNull();
});
