<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Transcript;
use App\Services\Views\TranscriptViews;
use Illuminate\Support\Carbon;

/*
| A finished call with its Show as views, for the "Check amount" tests. Every line is an invented one from the shared
| table (resources/madad/data/translation_cases.json), never what somebody said.
*/

/** One invented line of the shared table and its translation. */
function translationCase(string $id): array
{
    static $cases = null;
    $cases ??= array_column(json_decode((string) file_get_contents(resource_path('madad/data/translation_cases.json')), true)['cases'], null, 'id');

    return $cases[$id] ?? throw new RuntimeException("No case {$id} in translation_cases.json");
}

/**
 * A call of [$device]'s with [$segments] ([speaker, text, words?]) in [$language] and its [$views] (view => lines) made;
 * [$more] goes into the stored views as it is (`check`, `kept`).
 *
 * @param  list<array{0: string, 1: string, 2?: list<array<string, mixed>>}>  $segments
 * @param  array<string, list<string|null>>  $views
 * @param  array<string, mixed>  $more
 */
function callWithViews(Device $device, string $language, array $segments, array $views, array $more = []): Transcript
{
    $session = CaptureSession::factory()->create([
        'user_id' => $device->user_id, 'device_id' => $device->id, 'title' => 'Budget call', 'source_app' => 'zoom', 'status' => SessionStatus::Completed,
        'started_at' => Carbon::parse('2026-11-16 11:30:00'), 'duration_ms' => 60_000, 'language' => $language, 'speaker_names' => ['Client' => 'Habib'],
    ]);
    $lines = [];
    foreach ($segments as $i => $segment) {
        $lines[] = ['channel' => $segment[0] === 'Me' ? 1 : 2, 'speaker' => $segment[0], 'start_ms' => $i * 5000, 'end_ms' => $i * 5000 + 4000,
            'text' => $segment[1], ...(isset($segment[2]) ? ['words' => $segment[2]] : [])];
    }
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed,
        'language' => $language, 'text' => implode("\n", array_column($lines, 'text')), 'segments' => $lines]);
    $transcript->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($transcript), 'model' => 'x',
        'made_at' => '2026-11-16T11:32:00+00:00', 'kept' => [], 'mended' => [], ...$more, ...$views]]])->save();

    return $transcript->setRelation('captureSession', $session);
}
