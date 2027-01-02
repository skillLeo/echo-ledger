<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\DevicePlatform;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Http\Resources\TranscriptResource;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\RememberedNames;
use App\Services\TextReplacements;
use App\Services\TranscriptEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** docs/API.md "Editing transcripts" (since v1.1): edits, find and replace, restore, revisions and speaker names. */
final class TranscriptEditController extends Controller
{
    public function __construct(private readonly TranscriptEditor $editor, private readonly RememberedNames $names) {}

    /**
     * PATCH /api/transcripts/{id}: new text for some segments (timings stay). Since 2.0.0-dk `was`, the words that stood there in
     * front of the person: when others do by now, nothing is saved and the 409 has them (TranscriptEditor::assertSeen).
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'edits' => ['required', 'array', 'min:1', 'max:2000'],
            'edits.*' => ['array'],
            'edits.*.index' => ['required', 'integer', 'min:0'],
            'edits.*.text' => ['required', 'string', 'max:'.TranscriptEditor::MAX_SEGMENT_CHARS],
            'edits.*.was' => ['sometimes', 'nullable', 'string', 'max:'.TranscriptEditor::MAX_SEEN_CHARS],
        ]);
        $edits = $was = [];
        foreach ($data['edits'] as $edit) {
            $edits[(int) $edit['index']] = (string) $edit['text'];
            // Of two edits of one line the last text counts, and the words that stood there before the first one.
            if (array_key_exists('was', $edit)) {
                $was[(int) $edit['index']] ??= (string) $edit['was'];
            }
        }
        $transcript = $this->transcript($request, $id);
        $before = [];
        foreach (array_keys($edits) as $index) {
            $before[$index] = (string) (($transcript->segments ?? [])[$index]['text'] ?? '');
        }
        /** @var Device $device */
        $device = $request->user();
        $saved = $this->editor->edit($transcript, $edits, $this->author($request), was: $was, isAndroid: $device->platform === DevicePlatform::Android);
        // Since v1.4: for a client's recording, the words changed are offered as rules for that client.
        $client = $saved->captureSession->client;
        $learn = $client === null ? [] : TranscriptEditor::learnable($before, $edits, TextReplacements::rules($client->replacements));
        if ($client !== null && $this->names->isOn($device->user, (int) $client->workspace_id)) {
            $learn = $this->names->offered($client, $learn);
        }
        $learn = array_map(fn (array $rule): array => $rule + ['client_id' => $client?->id, 'client_name' => $client?->name], $learn);

        // The transcript stays flat at the top level (as before v1.4), with `learn` beside its fields.
        return response()->json([...(new TranscriptResource($saved))->resolve($request), 'learn' => $learn]);
    }

    /** POST /api/transcripts/{id}/suggestions/{suggestion} — accept (the words change) or dismiss a suggested fix. */
    public function suggestion(Request $request, string $id, string $suggestion): TranscriptResource
    {
        $data = $request->validate(['accept' => ['required', 'boolean']]);

        return new TranscriptResource(app(ClientWorkspace::class)->decideFix(
            $this->transcript($request, $id),
            (int) $suggestion,
            (bool) $data['accept'],
            $this->author($request),
        ));
    }

    /** POST /api/transcripts/{id}/replace */
    public function replace(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'find' => ['required', 'string', 'max:200'],
            'replace' => ['present', 'nullable', 'string', 'max:200'],
            'match_case' => ['sometimes', 'boolean'],
            'whole_word' => ['sometimes', 'boolean'],
        ]);
        [$transcript, $count, $left] = $this->editor->replace(
            $this->transcript($request, $id),
            (string) $data['find'],
            (string) ($data['replace'] ?? ''),
            (bool) ($data['match_case'] ?? false),
            (bool) ($data['whole_word'] ?? false),
            $this->author($request),
        );

        // `left` only when there is something to tell: lines that stay as they are because they would get too long.
        return response()->json(['replaced' => $count, ...($left > 0 ? ['left' => $left] : []), 'transcript' => (new TranscriptResource($transcript))->resolve($request)]);
    }

    /** POST /api/transcripts/{id}/restore: back to the provider's original text. */
    public function restore(Request $request, string $id): TranscriptResource
    {
        return new TranscriptResource($this->editor->restoreOriginal($this->transcript($request, $id), $this->author($request)));
    }

    /** GET /api/transcripts/{id}/revisions */
    public function revisions(Request $request, string $id): JsonResponse
    {
        $revisions = $this->editor->revisions($this->transcript($request, $id));

        return response()->json(['data' => $revisions->map(fn (TranscriptRevision $r): array => $r->toApi())->values()]);
    }

    /**
     * PUT /api/sessions/{id}/speakers: rename speakers, optionally remembered for the session's client. An empty name
     * removes the rename; null leaves that speaker as it is (BW-123): the desktop up to 2.2.0 sends every speaker, and null
     * for each blank field, also when it had not read the names yet. `transcript_id`: the version in front of the person, whose
     * voices the names are for; when the recording shows another one by now, nothing is saved.
     */
    public function speakers(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'transcript_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'names' => ['required', 'array', 'min:1', 'max:20'],
            'names.*' => ['present', 'nullable', 'string', 'max:'.TranscriptEditor::MAX_SPEAKER_CHARS],
            'remember_for_client' => ['sometimes', 'boolean'],
        ]);
        foreach (array_keys($data['names']) as $label) {
            if (! is_string($label) || mb_strlen($label) > TranscriptEditor::MAX_SPEAKER_CHARS) {
                throw new ApiError(422, 'validation_failed', 'Speaker labels are the names shown in the transcript, at most 60 characters.');
            }
        }
        $session = $this->session($request, $id);
        $blank = self::sentAsNull($request);
        $kept = count(array_intersect_key($this->editor->speakerNames($session), $blank));
        if ($kept > 0) {
            // How often this saves somebody's names: numbers only.
            Log::warning('Speaker names left as they are, the app sent null for them', ['kept' => $kept, 'sent' => count($data['names']), 'app' => $request->user()?->app_version]);
        }
        $rename = array_diff_key($data['names'], $blank);
        $version = $data['transcript_id'] ?? null;
        $names = $rename === [] && $version === null ? $this->editor->speakerNames($session)
            : $this->editor->renameSpeakers($session, $rename, (bool) ($data['remember_for_client'] ?? false), $version);

        return response()->json(['speaker_names' => (object) $names]);
    }

    /**
     * The speakers whose name came as null. Read from the body itself: the framework makes "" null before a controller
     * runs. A form cannot send null, so there every blank name is an empty one.
     *
     * @return array<int|string, null>
     */
    private static function sentAsNull(Request $request): array
    {
        $names = $request->isJson() ? (json_decode($request->getContent(), true)['names'] ?? null) : null;

        return is_array($names) ? array_filter($names, is_null(...)) : [];
    }

    private function transcript(Request $request, string $id): Transcript
    {
        /** @var Device $device */
        $device = $request->user();
        $transcript = Transcript::query()
            ->whereHas('captureSession', fn ($q) => $q->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->whereNull('deleted_at'))
            ->find($id);
        if (! $transcript instanceof Transcript) {
            throw new ApiError(404, 'transcript_not_found', 'Transcript not found.');
        }

        return $transcript;
    }

    private function session(Request $request, string $id): CaptureSession
    {
        /** @var Device $device */
        $device = $request->user();
        $session = CaptureSession::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->find($id);
        if (! $session instanceof CaptureSession) {
            throw new ApiError(404, 'session_not_found', 'Session not found.');
        }

        return $session;
    }

    private function author(Request $request): ?string
    {
        $device = $request->user();

        return $device instanceof Device ? mb_substr($device->name, 0, 120) : null;
    }
}
