<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ApiError;
use App\Http\Middleware\SecurityHeaders;
use App\Jobs\FileRequestSubmissionJob;
use App\Models\RequestLink;
use App\Models\RequestSend;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\Accounts\Turnstile;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ConsoleUploads;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestSends;
use App\Services\Sharing\RequestSubmissionNotices;
use App\Services\Sharing\RequestSubmissions;
use App\Services\Workspaces\CurrentWorkspace;
use App\Stt\Audio\AudioPrep;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The public page of a request link (`/r/{token}`, since v1.5) and its chunked uploads: no account, throttled per
 * address, everything checked against the link (active, its size, its number of files, the types it takes). Answers
 * to the uploader are JSON `{"message", "code"}`, like the console's Upload.
 */
final class RequestLinkPageController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-store, private',
        'X-Frame-Options' => 'DENY',
    ];

    public function __construct(private readonly RequestLinks $links, private readonly RequestSends $sends) {}

    /** GET /r/{token}: the upload page, or the same "no longer available" page as a share link. */
    public function show(Request $request, string $token): Response
    {
        $link = $this->links->usable($token);
        if ($link === null) {
            return response()->view('share.gone', [], 404, self::HEADERS);
        }
        if ($this->sends->messagesOn($link)) {
            return $this->messagePage($request, $link, $token);
        }
        $project = $this->links->project($link);
        // The files page has English words only, so it stays English (left to right) whatever the visitor reads.
        App::setLocale('en');

        return response()->view('share.request', [
            'link' => $link,
            'takesDocuments' => $project !== null,
            'config' => [
                'store' => url('/r/'.$token.'/files'),
                'csrf' => csrf_token(),
                'maxBytes' => $link->max_mb * 1024 * 1024,
                'maxDocumentBytes' => ClientWorkspace::MAX_FILE_BYTES,
                'maxFiles' => $link->max_files,
                'audio' => array_keys(ConsoleUploads::EXTENSIONS),
                'documents' => $project !== null ? array_keys(RequestLinks::DOCUMENTS) : [],
                'nativeHashMaxBytes' => 100 * 1024 * 1024,
            ],
            'pageUrl' => url('/r/'.$token),
        ], 200, self::HEADERS);
    }

    /**
     * The page as a message (since 2.0.0-cc, while request_messages is on for the link's maker): message, voice notes,
     * screenshots and files sent together. It takes documents without a project, and voice notes while the server can
     * read their length.
     */
    private function messagePage(Request $request, RequestLink $link, string $token): Response
    {
        $siteKey = app(Turnstile::class)->siteKey();
        $request->attributes->set(SecurityHeaders::MESSAGE_PAGE, $siteKey !== null ? SecurityHeaders::MESSAGE_TURNSTILE : SecurityHeaders::MESSAGE_PLAIN);

        return response()->view('share.request-message', [
            'link' => $link,
            'takesDocuments' => true,
            'config' => [
                'store' => url('/r/'.$token.'/files'),
                'csrf' => csrf_token(),
                'maxBytes' => $link->max_mb * 1024 * 1024,
                'maxDocumentBytes' => ClientWorkspace::MAX_FILE_BYTES,
                'maxFiles' => $link->max_files,
                'audio' => array_keys(ConsoleUploads::EXTENSIONS),
                'documents' => array_keys(RequestLinks::DOCUMENTS),
                'nativeHashMaxBytes' => 100 * 1024 * 1024,
                'messageMaxChars' => $link->message_max_chars,
                'voiceMaxSeconds' => $link->voice_note_max_minutes * 60,
                'voiceNotes' => app(AudioPrep::class)->available(),
                'nameRequired' => $link->name_required,
                'emailRequired' => $link->email_required,
                'turnstileSiteKey' => $siteKey,
            ],
        ], 200, self::HEADERS);
    }

    /** POST /r/{token}/sends (since 2.0.0-cc, a message page only): the send token, after the anti-bot check. */
    public function send(Request $request, string $token): JsonResponse
    {
        return $this->forLink($token, function (RequestLink $link) use ($request): JsonResponse {
            if (! $this->sends->messagesOn($link)) {
                throw new ApiError(404, 'not_found', 'This link is no longer available.');
            }
            $answer = $request->input('turnstile');
            ['send' => $send, 'token' => $sendToken] = $this->sends->start($link, is_string($answer) ? $answer : null, $request->ip());

            return response()->json(['data' => ['send_token' => $sendToken, 'expires_at' => $send->expires_at->toAtomString()]], 201, self::HEADERS);
        }, sent: false);
    }

    /**
     * POST /r/{token}/submissions (since 2.0.0-cc, a message page only): the message and the send's finished uploads,
     * sent together; 201 the submission, 200 the same one sent again.
     */
    public function submit(Request $request, string $token): JsonResponse
    {
        return $this->forLink($token, function (RequestLink $link, ?RequestSend $send) use ($request): JsonResponse {
            if ($send === null) {
                throw new ApiError(404, 'not_found', 'This link is no longer available.');
            }
            $data = $request->validate([
                'message_html' => ['nullable', 'string'],
                'sender_name' => [$link->name_required ? 'required' : 'nullable', 'string', 'max:120'],
                'sender_email' => [$link->email_required ? 'required' : 'nullable', 'string', 'email', 'max:255'],
                'upload_ids' => ['nullable', 'array', 'max:'.RequestSubmissions::MAX_UPLOADS],
                'upload_ids.*' => ['string', 'max:64'],
            ], ['sender_name.required' => 'Add your name.', 'sender_email.required' => 'Add your email address.']);
            [$submission, $new] = app(RequestSubmissions::class)->submit($link, $send, $data);
            // A new one's parts are filed after the answer, and it rings the bell. Sent again, nothing is filed again: a part
            // its maker moved back to the submission meanwhile stays there.
            if ($new) {
                FileRequestSubmissionJob::dispatch($submission->id);
                app(RequestSubmissionNotices::class)->received($submission);
            }

            return response()->json(['data' => [
                'id' => $submission->id,
                'files' => $submission->voice_notes + $submission->screenshots + $submission->recordings + $submission->files,
                'voice_notes' => $submission->voice_notes,
                'owner_name' => (string) User::query()->whereKey($link->user_id)->value('name'),
            ]], $new ? 201 : 200, self::HEADERS);
        });
    }

    /** POST /r/{token}/files: 201 a new upload, 200 the same file's unfinished one (send its `missing_chunks`). */
    public function store(Request $request, string $token): JsonResponse
    {
        return $this->forLink($token, function (RequestLink $link, ?RequestSend $send) use ($request): JsonResponse {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:1000'],
                'size' => ['required', 'integer', 'min:1'],
                'sha256' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
                'type' => ['nullable', 'string', 'max:255'],
                // Since 2.0.0-cc, on a message page only.
                'part' => ['nullable', 'string', 'in:voice_note,screenshot'],
                'duration_ms' => ['nullable', 'integer', 'min:0'],
            ], ['size.min' => 'This file is empty.']);
            self::stillOpen($send);
            /** @var array{name: string, size: int, sha256: string, type?: string|null, part?: string|null, duration_ms?: int|null} $data */
            $upload = $this->links->start($link, $data, $send);

            return response()->json($this->links->state($upload), $upload->wasRecentlyCreated ? 201 : 200);
        });
    }

    /** POST /r/{token}/files/{upload}/chunks/{index}: raw bytes of one chunk, `Upload-Chunk-Sha256` header. */
    public function chunk(Request $request, string $token, string $upload, string $index): JsonResponse
    {
        return $this->forLink($token, function (RequestLink $link, ?RequestSend $send) use ($request, $upload, $index): JsonResponse {
            $body = $request->getContent(true);
            if (! is_resource($body)) {
                throw new ApiError(422, 'validation_failed', 'Empty chunk body.');
            }
            $stored = $this->links->chunk($this->upload($link, $send, $upload), (int) $index, (string) $request->header('Upload-Chunk-Sha256', ''), $body);

            return response()->json($this->links->state($stored));
        });
    }

    /** POST /r/{token}/files/{upload}/complete: `{"status": "ready"}`, or what is still missing. */
    public function complete(string $token, string $upload): JsonResponse
    {
        return $this->forLink($token, fn (RequestLink $link, ?RequestSend $send): JsonResponse => response()->json($this->links->complete($this->upload($link, $send, $upload))));
    }

    /**
     * Runs the action for a usable link, as its workspace; unknown, revoked and expired links are the same 404. On a
     * message page (since 2.0.0-cc) the file calls carry their send's token ([$sent]), and the action gets the send.
     *
     * @param  Closure(RequestLink, ?RequestSend): JsonResponse  $action
     */
    private function forLink(string $token, Closure $action, bool $sent = true): JsonResponse
    {
        $link = $this->links->usable($token);
        if ($link === null) {
            return response()->json(['message' => 'This link is no longer available.', 'code' => 'not_found'], 404, self::HEADERS);
        }
        try {
            return CurrentWorkspace::runAs($link->workspace_id, function () use ($link, $action, $sent): JsonResponse {
                $send = $sent && $this->sends->messagesOn($link) ? $this->sends->of($link, request()->header(RequestSends::HEADER)) : null;

                return $action($link, $send);
            });
        } catch (ApiError $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->apiCode(), ...$e->extra()], $e->getStatusCode(), self::HEADERS);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'validation_failed', 'errors' => $e->errors()], $e->status, self::HEADERS);
        } catch (HttpExceptionInterface $e) {
            // Fixed texts from the chunk checks (too large, already complete); never a trace.
            return response()->json(['message' => $e->getMessage() !== '' ? $e->getMessage() : 'The upload was refused.', 'code' => 'upload_refused'], $e->getStatusCode(), self::HEADERS);
        }
    }

    /** A send that made its submission takes no more files (`409 already_sent`): "Send more" starts a new send. */
    private static function stillOpen(?RequestSend $send): void
    {
        if ($send !== null && RequestSubmission::acrossPeople()->where('request_send_id', $send->id)->exists()) {
            throw new ApiError(409, 'already_sent', 'This message was sent already. Open the page again to send more.');
        }
    }

    private function upload(RequestLink $link, ?RequestSend $send, string $id): RequestUpload
    {
        self::stillOpen($send);
        $upload = $link->uploads()->where('request_send_id', $send?->id)->find($id);
        if (! $upload instanceof RequestUpload) {
            throw new ApiError(404, 'not_found', 'This upload is not here.');
        }

        return $upload;
    }
}
