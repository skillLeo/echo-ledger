<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Models\CaptureSession;
use App\Models\ClientFile;
use App\Models\Recording;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use Illuminate\Support\Collection;

/**
 * A submission as its maker's calls answer it (docs/API.md "Request messages", since 2.0.0-cc, "A submission"): the
 * sender, the message, its parts and where each one is now. The message is the part with the id `message`; a part
 * taken out to Trash carries `removed_at` and leaves `counts`. A list's messages are held to a budget (MessageBudget).
 */
final class RequestSubmissionView
{
    /** The message part's id: no upload has it (theirs are ULIDs). */
    public const MESSAGE_PART = 'message';

    private const COUNTED = ['voice_note' => 'voice_notes', 'recording' => 'recordings', 'screenshot' => 'screenshots', 'file' => 'files'];

    /**
     * With a [$budget] (a list), a message past it is cut: `message_cut`, no HTML and only the first words of its text.
     * The submission [$whole] keeps its message whole whatever is left.
     *
     * @param  Collection<int, RequestSubmission>  $submissions
     * @return list<array<string, mixed>>
     */
    public function many(Collection $submissions, ?MessageBudget $budget = null, ?string $whole = null): array
    {
        $ids = $submissions->pluck('id')->all();
        $uploads = RequestUpload::query()->whereIn('request_submission_id', $ids)->orderBy('created_at')->orderBy('id')->get()->groupBy('request_submission_id');
        $recordings = Recording::query()->withoutGlobalScopes()->whereIn('id', $uploads->flatten()->pluck('recording_id')->filter()->all())->pluck('capture_session_id', 'id');
        $sessions = CaptureSession::acrossPeople()->withTrashed()->whereIn('id', $recordings->values()->all())->get(['id', 'client_id', 'deleted_at'])->keyBy('id');
        $files = ClientFile::query()->withoutGlobalScopes()
            ->whereIn('id', [...$uploads->flatten()->pluck('client_file_id')->filter()->all(), ...$submissions->pluck('message_file_id')->filter()->all()])
            ->pluck('client_id', 'id');
        $links = RequestLink::query()->withoutGlobalScopes()->whereIn('id', $submissions->pluck('request_link_id')->unique()->all())->pluck('title', 'id');

        return $submissions->map(function (RequestSubmission $submission) use ($uploads, $recordings, $sessions, $files, $links, $budget, $whole): array {
            // Read once each, as every read decrypts it again; HTML too long for the list is not read at all.
            $text = $submission->message_text;
            $kept = $submission->getAttributes()['message_html'] ?? null;
            $held = $submission->id !== $whole ? $budget : null;
            $html = $kept !== null && ($held === null || $held->mayTake(strlen((string) $kept))) ? $submission->message_html : null;
            $cut = $kept !== null && $held !== null && ($html === null || ! $held->takes($html, $text));
            $parts = [];
            if ($text !== null) {
                $parts[] = self::part(self::MESSAGE_PART, 'message', RequestSubmissionFiling::messageName($submission->sender_name), 'text/plain',
                    strlen($text), $submission->message_file_id !== null ? $files[$submission->message_file_id] ?? null : null,
                    null, $submission->message_file_id, $submission->message_removed_at?->toAtomString());
            }
            $voice = 0;
            foreach ($uploads->get($submission->id, collect()) as $upload) {
                /** @var RequestUpload $upload */
                $kind = $upload->part ?? $upload->kind;
                $voice += $kind === 'voice_note' ? 1 : 0;
                $session = $upload->recording_id !== null ? $sessions->get($recordings[$upload->recording_id] ?? '') : null;
                $parts[] = self::part($upload->id, $kind, $kind === 'voice_note' ? 'Voice note '.$voice : $upload->name, (string) $upload->mime, $upload->size_bytes,
                    $session instanceof CaptureSession ? $session->client_id : ($upload->client_file_id !== null ? $files[$upload->client_file_id] ?? null : null),
                    $session instanceof CaptureSession ? $session->id : null, $upload->client_file_id,
                    ($session instanceof CaptureSession ? $session->deleted_at : $upload->removed_at)?->toAtomString());
            }
            $counts = array_fill_keys(array_values(self::COUNTED), 0);
            foreach ($parts as $part) {
                if ($part['removed_at'] === null && isset(self::COUNTED[$part['kind']])) {
                    $counts[self::COUNTED[$part['kind']]]++;
                }
            }

            return [
                'id' => $submission->id,
                'request_link_id' => $submission->request_link_id,
                'request_link_title' => $links[$submission->request_link_id] ?? null,
                'client_id' => $submission->client_id,
                'sender' => ['name' => $submission->sender_name, 'email' => $submission->sender_email],
                'message_html' => $cut ? null : $html,
                'message_text' => $cut ? MessageBudget::preview((string) $text) : $text,
                'message_cut' => $cut,
                'message_chars' => $submission->message_chars,
                'counts' => $counts,
                'parts' => $parts,
                'created_at' => $submission->created_at->toAtomString(),
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function one(RequestSubmission $submission): array
    {
        return $this->many(collect([$submission]))[0];
    }

    /** @return array<string, mixed> */
    private static function part(string $id, string $kind, string $name, string $mime, int $size, ?string $clientId, ?string $sessionId, ?string $fileId, ?string $removedAt): array
    {
        return ['id' => $id, 'kind' => $kind, 'name' => $name, 'mime' => $mime, 'size_bytes' => $size, 'client_id' => $clientId,
            'session_id' => $sessionId, 'file_id' => $fileId, 'removed_at' => $removedAt];
    }
}
