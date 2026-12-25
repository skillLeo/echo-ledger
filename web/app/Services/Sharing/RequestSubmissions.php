<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Exceptions\ApiError;
use App\Models\RequestLink;
use App\Models\RequestSend;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\Storage\StorageMeter;
use Illuminate\Support\Facades\DB;

/**
 * A request link's message page sends its message and the uploads of one send together (docs/API.md "Request
 * messages", since 2.0.0-cc): `POST /r/{token}/submissions`. One submission per send; sent again with the same
 * uploads (a retry after a dropped connection), it is the first one again.
 */
final class RequestSubmissions
{
    /** How many uploads one submission may name. */
    public const MAX_UPLOADS = 1000;

    /** Submissions a link takes in 24 hours, from everyone together; only those made count. */
    public const PER_LINK_PER_DAY = 100;

    /** Characters of list markers and link addresses the plain-text copy may have beyond the counted ones. */
    private const COPY_ALLOWANCE = 10_000;

    /**
     * Bytes of cleaned HTML a counted character may take (four in UTF-8, and its share of tags), and bytes beyond those:
     * room for the tags of the most elements a page may send (RequestMessage::MAX_ELEMENTS), a table's cells say.
     */
    private const HTML_PER_CHAR = 6;

    private const HTML_ALLOWANCE = 200_000;

    public function __construct(private readonly RequestMessage $message) {}

    /**
     * @param  array{message_html?: ?string, sender_name?: ?string, sender_email?: ?string, upload_ids?: ?list<string>}  $data
     * @return array{0: RequestSubmission, 1: bool} the submission, and whether it was made now (false: sent again)
     */
    public function submit(RequestLink $link, RequestSend $send, array $data): array
    {
        $ids = array_values(array_unique(array_map(strval(...), $data['upload_ids'] ?? [])));
        sort($ids);

        // The message is read and cleaned before anything is locked: it takes the longest of all this, and a retry or
        // another sender would otherwise wait on it.
        [$clean, $text, $chars] = $this->message($link, (string) ($data['message_html'] ?? ''));

        return DB::transaction(function () use ($link, $send, $data, $ids, $clean, $text, $chars): array {
            // One at a time for a link, then for a send: two retries at once cannot make two submissions, and the link's
            // counts below (its day, its files) see every submission made before. The link is locked before any plain
            // read, as on MariaDB the first plain read fixes what the whole transaction reads.
            RequestLink::acrossPeople()->whereKey($link->id)->lockForUpdate()->first();
            RequestSend::query()->whereKey($send->id)->lockForUpdate()->first();
            // Then the owner's storage, which the message's text needs room in (as RequestLinks::hold() keeps a file).
            User::query()->whereKey($link->user_id)->lockForUpdate()->first();
            $done = RequestSubmission::acrossPeople()->where('request_send_id', $send->id)->first();
            if ($done !== null) {
                $sent = $done->uploads()->pluck('id')->map(strval(...))->sort()->values()->all();
                if ($sent === $ids) {
                    return [$done, false];
                }
                throw new ApiError(409, 'already_sent', 'This message was sent already. Open the page again to send more.');
            }
            // Counted on the submissions made, after the send token: a stranger's refused calls never use the link's day.
            if (RequestSubmission::acrossPeople()->where('request_link_id', $link->id)->where('created_at', '>', now()->subDay())->count() >= self::PER_LINK_PER_DAY) {
                throw new ApiError(429, 'rate_limited', 'This link has taken all the messages it can today. Try again tomorrow.');
            }
            $uploads = $this->uploads($link, $send, $ids);
            // The link's number of files, again now that this send's files count for everyone (held, they counted only for it).
            if ($uploads !== [] && app(RequestLinks::class)->filesTaken($link) + count($uploads) > $link->max_files) {
                throw RequestLinks::tooManyFiles($link);
            }
            if (trim($text) === '' && $uploads === []) {
                throw new ApiError(422, 'empty_submission', 'Write a message or add a file to send.');
            }
            $count = fn (callable $is): int => count(array_filter($uploads, $is));
            $submission = RequestSubmission::acrossPeople()->create([
                'request_link_id' => $link->id,
                'request_send_id' => $send->id,
                'workspace_id' => $link->workspace_id,
                'user_id' => $link->user_id,
                'client_id' => app(RequestLinks::class)->project($link)?->id,
                'sender_name' => self::filled($data['sender_name'] ?? null),
                'sender_email' => self::filled($data['sender_email'] ?? null),
                'message_html' => $clean !== '' ? $clean : null,
                'message_text' => $text !== '' ? $text : null,
                'message_chars' => $chars,
                'voice_notes' => $count(fn (RequestUpload $u): bool => $u->part === 'voice_note'),
                'screenshots' => $count(fn (RequestUpload $u): bool => $u->part === 'screenshot'),
                'recordings' => $count(fn (RequestUpload $u): bool => $u->part === null && $u->kind === 'recording'),
                'files' => $count(fn (RequestUpload $u): bool => $u->part === null && $u->kind !== 'recording'),
            ]);
            // A message is kept as stored (encrypted, its HTML and its plain text): it needs room in the owner's storage
            // too, with the messages kept before it (RequestLinks::assertRoom); a refusal rolls the submission back.
            if ($clean !== '' || $text !== '') {
                app(RequestLinks::class)->assertMessageRoom($link, 0);
            }
            if ($ids !== []) {
                RequestUpload::query()->whereIn('id', $ids)->update(['request_submission_id' => $submission->id]);
            }
            RequestLink::acrossPeople()->whereKey($link->id)->incrementEach(['submissions' => 1, 'received' => count($ids)]);
            // Its files are the maker's from now (StorageMeter), kept with it until they are filed.
            DB::afterCommit(fn () => app(StorageMeter::class)->refresh($link->user_id));

            return [$submission, true];
        });
    }

    /**
     * The message cleaned, its plain-text copy and its length; `422 message_too_long` past the link's limit, the HTML a
     * page may send or what a stored message may be (RequestMessage::storable).
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private function message(RequestLink $link, string $html): array
    {
        if (trim($html) === '') {
            return ['', '', 0];
        }
        $limit = $link->message_max_chars;
        if (! $this->message->fits($html)) {
            throw new ApiError(422, 'message_too_long', 'This message is too long to send.', ['limit' => $limit]);
        }
        $clean = $this->message->clean($html);
        // Cleaned again with every view (RequestMessage::shown), so what is kept is bounded as what a page sends is.
        if (! $this->message->storable($clean)) {
            throw new ApiError(422, 'message_too_long', 'This message is too long to send.', ['limit' => $limit]);
        }
        $length = $this->message->length($clean);
        $text = $this->message->plainText($clean);
        // What is kept is bounded too: markup and link addresses, which the count leaves out, at most so much more.
        if ($length > $limit || mb_strlen($text) > 2 * $limit + self::COPY_ALLOWANCE || strlen($clean) > self::HTML_PER_CHAR * $limit + self::HTML_ALLOWANCE) {
            throw new ApiError(422, 'message_too_long', 'Messages can have at most '.number_format($limit).' characters.', ['limit' => $limit, 'length' => $length]);
        }

        return [$clean, $text, $length];
    }

    /**
     * The finished uploads of [$send] named by [$ids]; `422 uploads_not_ready` with the ones that are not.
     *
     * @param  list<string>  $ids
     * @return list<RequestUpload>
     */
    private function uploads(RequestLink $link, RequestSend $send, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ready = RequestUpload::query()->where('request_link_id', $link->id)->where('request_send_id', $send->id)
            ->whereIn('id', $ids)->where('status', 'ready')->whereNotNull('path')->whereNull('request_submission_id')
            ->lockForUpdate()->get()->keyBy('id');
        $missing = array_values(array_filter($ids, fn (string $id): bool => ! $ready->has($id)));
        if ($missing !== []) {
            throw new ApiError(422, 'uploads_not_ready', 'Some files have not finished sending.', ['upload_ids' => $missing]);
        }

        return array_values($ready->all());
    }

    private static function filled(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
