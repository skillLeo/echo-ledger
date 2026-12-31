<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| The recordings an invented person already has
|--------------------------------------------------------------------------
|
| Only for a machine that an app comes to, when its start names a folder (MADAD_LIBRARY) with library.json and the sound
| it speaks of: people, firms and words are invented, the voices are a computer's. Without it the Library is empty.
| They stand in projects of their own, so that no call here hears or remembers anything of them.
*/

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChunkedUploadService;
use App\Services\Views\TranscriptViews;
use Illuminate\Support\Str;

return static function (string $folder, User $user, Workspace $workspace): int {
    ['projects' => $projects, 'recordings' => $recordings] = json_decode((string) file_get_contents("{$folder}/library.json"), true, flags: JSON_THROW_ON_ERROR);
    $of = ['workspace_id' => $workspace->id, 'user_id' => $user->id];
    $places = [];
    foreach ($projects as $project) {
        $places[$project['name']] = Client::query()->create([...$of, ...$project]);
    }
    $uploads = app(ChunkedUploadService::class);
    foreach ($recordings as $made) {
        // The person's own clock says "this morning"; a call of today never lies in the hours to come.
        $started = now('Asia/Karachi')->subDays($made['days_ago'])->setTimeFromTimeString($made['at'])->utc();
        $started = $started->isFuture() ? now()->subMinutes(20) : $started;
        $ended = $started->copy()->addMilliseconds($made['duration_ms']);
        $project = $made['project'] === null ? null : $places[$made['project']];
        $session = CaptureSession::query()->create([...$of, 'client_id' => $project?->id, 'client_ref' => (string) Str::uuid(), 'source_device' => SourceDevice::from($made['device']),
            'source_app' => SourceApp::from($made['app']), 'title' => $made['title'], 'title_auto' => false, 'language' => $made['language'], 'started_at' => $started, 'ended_at' => $ended,
            'duration_ms' => $made['duration_ms'], 'status' => SessionStatus::Completed, 'final_provider' => SttProviderKey::AssemblyAi->value]);

        $sound = "{$folder}/{$made['file']}";
        $recording = $uploads->createRecording($session, ['role' => RecordingRole::Primary->value, 'mime' => 'audio/wav', 'channels' => 1, 'sample_rate' => 16_000,
            'duration_ms' => $made['duration_ms'], 'size_bytes' => filesize($sound), 'sha256' => hash_file('sha256', $sound)], 1024 * 1024);
        $uploads->storeEncrypted($recording, $sound);

        $lines = $made['lines'];
        $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => SttProviderKey::AssemblyAi->value, 'status' => TranscriptStatus::Completed,
            'language' => $made['language'], 'text' => implode("\n", array_column($lines, 'text')), 'completed_at' => $ended->copy()->addMinute(),
            'segments' => array_map(static fn (array $line): array => ['channel' => $line['channel'], 'speaker' => $line['who'], 'start_ms' => $line['start_ms'], 'end_ms' => $line['end_ms'],
                'text' => $line['text'], 'words' => $line['words'], 'language' => $made['language']], $lines)]);
        if (isset($lines[0]['roman'])) {
            // The three ways to show an Urdu call, as the server writes them itself after a real one.
            $transcript->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($transcript), 'model' => 'claude-haiku-5-5',
                'made_at' => now()->toAtomString(), 'kept' => [], 'roman' => array_column($lines, 'roman'), 'urdu' => array_column($lines, 'urdu'), 'english' => array_column($lines, 'english')]]])->save();
        }
        if ($made['notes'] !== [] && $project !== null) {
            CallNote::query()->create(['workspace_id' => $workspace->id, 'client_id' => $project->id, 'capture_session_id' => $session->id, 'status' => 'ready',
                'language' => 'en', 'model' => 'claude-haiku-5-5', 'sections' => $made['notes']]);
        }
        foreach ($made['labels'] as $label) {
            $session->labels()->create(['label' => $label]);
        }
        if ($made['trash']) {
            $session->delete();
        }
    }

    return count($recordings);
};
