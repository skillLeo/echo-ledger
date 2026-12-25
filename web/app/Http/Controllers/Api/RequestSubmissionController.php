<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\RequestSubmission;
use App\Services\InterfaceFlags;
use App\Services\Sharing\MessageBudget;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Sharing\RequestSubmissionView;
use App\Services\Sharing\RequestSubmissionZip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * docs/API.md "Request messages" (since 2.0.0-cc): the maker's own submissions. Only the link's maker sees and changes
 * them (anyone else's is `404 not_found`), and only while the flag is on for them.
 */
final class RequestSubmissionController extends Controller
{
    private const PAGE = 30;

    public function __construct(private readonly RequestSubmissionView $view, private readonly InterfaceFlags $flags) {}

    /** GET /api/request-submissions?client_id=&request_link_id=&cursor=: newest first, 30 a page, the longest messages cut. */
    public function index(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $data = $request->validate([
            'client_id' => ['nullable', 'string', 'max:26'],
            'request_link_id' => ['nullable', 'string', 'max:26'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $query = $this->own($device)->orderByDesc('created_at')->orderByDesc('id');
        // `none`: the Library's Submissions, in no project.
        match ($data['client_id'] ?? null) {
            null, '' => null,
            'none' => $query->whereNull('client_id'),
            default => $query->where('client_id', $data['client_id']),
        };
        if (! empty($data['request_link_id'])) {
            $query->where('request_link_id', $data['request_link_id']);
        }
        if (! empty($data['cursor'])) {
            [$at, $id] = self::decodeCursor((string) $data['cursor']);
            $query->where(fn (Builder $q) => $q->where('created_at', '<', $at)->orWhere(fn (Builder $r) => $r->where('created_at', $at)->where('id', '<', $id)));
        }
        $rows = $query->limit(self::PAGE + 1)->get();
        $page = $rows->take(self::PAGE);
        $last = $page->last();

        return response()->json([
            'data' => $this->view->many($page, new MessageBudget),
            'next_cursor' => $rows->count() > self::PAGE && $last instanceof RequestSubmission ? self::encodeCursor($last) : null,
        ]);
    }

    /** GET /api/request-submissions/{id} */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->view->one($this->find($request, $id))]);
    }

    /** DELETE /api/request-submissions/{id}: its recordings to Trash, the rest erased; parts moved elsewhere stay. */
    public function destroy(Request $request, string $id, RequestSubmissionChanges $changes): Response
    {
        $changes->delete($this->find($request, $id), $this->device($request)->user);

        return response()->noContent();
    }

    /**
     * GET /api/request-submissions/{id}/zip: the message and the originals in one ZIP, sent as it is made. One at a time
     * for each person (each holds a worker while it is sent, and its plan cleans the message again): another meanwhile
     * is `429 rate_limited`.
     */
    public function zip(Request $request, string $id, RequestSubmissionZip $zip): StreamedResponse
    {
        $submission = $this->find($request, $id);
        // The turn comes first, so a ZIP asked for meanwhile is answered before any of the work. A HEAD request sends no
        // ZIP (its callback never runs), so it takes no turn.
        $turn = $request->isMethod('HEAD') ? null : RequestSubmissionZip::lock($submission->user_id);
        if ($turn !== null && ! $turn->get()) {
            throw new ApiError(429, 'rate_limited', 'A ZIP of yours is being made already. Try again once it is done.', [],
                ['Retry-After' => (string) RequestSubmissionZip::BUSY_RETRY_SECONDS]);
        }
        try {
            // Planned before anything is sent: a submission too large is refused, and its turn let go at once.
            $plan = $zip->plan($submission);
            // Kept running when the client leaves, so the writer notices, stops and lets the next one go.
            ignore_user_abort(true);

            return response()->streamDownload(function () use ($zip, $submission, $plan, $turn): void {
                try {
                    @set_time_limit(600);
                    $out = fopen('php://output', 'wb');
                    if ($out !== false) {
                        $zip->write($submission, $plan, $out);
                        fclose($out);
                    }
                } finally {
                    $turn?->release();
                }
            }, $plan['name'], ['Content-Type' => 'application/zip']);
        } catch (Throwable $e) {
            $turn?->release();

            throw $e;
        }
    }

    /** POST /api/request-submissions/{id}/move: the whole submission, or only the parts named, to a project or none. */
    public function move(Request $request, string $id, RequestSubmissionChanges $changes): JsonResponse
    {
        $submission = $this->find($request, $id);
        $data = $request->validate([
            'client_id' => ['present', 'nullable', 'string', 'max:64'],
            'part_ids' => ['sometimes', 'array', 'min:1', 'max:1000'],
            'part_ids.*' => ['string', 'distinct', 'max:64'],
        ]);
        $changes->move($submission, $data['client_id'] ?? null, isset($data['part_ids']) ? array_values($data['part_ids']) : null, $this->device($request)->user);

        return response()->json(['data' => $this->view->one($submission->refresh())]);
    }

    /** DELETE /api/request-submissions/{id}/parts/{part}: one part out to Trash. */
    public function removePart(Request $request, string $id, string $part, RequestSubmissionChanges $changes): JsonResponse
    {
        $submission = $this->find($request, $id);
        $changes->removePart($submission, $part, $this->device($request)->user);

        return response()->json(['data' => $this->view->one($submission->refresh())]);
    }

    /** POST /api/request-submissions/{id}/parts/{part}/restore: a part taken out back where the submission is. */
    public function restorePart(Request $request, string $id, string $part, RequestSubmissionChanges $changes): JsonResponse
    {
        $submission = $this->find($request, $id);
        $changes->restorePart($submission, $part);

        return response()->json(['data' => $this->view->one($submission->refresh())]);
    }

    private function find(Request $request, string $id): RequestSubmission
    {
        $submission = $this->own($this->device($request))->find($id);
        if (! $submission instanceof RequestSubmission) {
            throw new ApiError(404, 'not_found', 'Submission not found.');
        }

        return $submission;
    }

    /**
     * The caller's own submissions in their workspace; while the flag is off for them there are none to see.
     *
     * @return Builder<RequestSubmission>
     */
    private function own(Device $device): Builder
    {
        if (! $this->flags->active(InterfaceFlags::REQUEST_MESSAGES, $device->user, $device->workspace_id)) {
            throw new ApiError(404, 'not_found', 'Not found.');
        }

        return RequestSubmission::acrossPeople()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id);
    }

    private static function encodeCursor(RequestSubmission $submission): string
    {
        $json = (string) json_encode(['c' => (string) $submission->getRawOriginal('created_at'), 'i' => $submission->id]);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Only cursors this call made: both fields with their shapes. Anything else is `422 invalid_cursor`.
     *
     * @return array{0: string, 1: string}
     */
    private static function decodeCursor(string $encoded): array
    {
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        $fields = $json === false ? null : json_decode($json, true);
        if (! is_array($fields) || ! is_string($fields['c'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $fields['c']) !== 1
            || ! is_string($fields['i'] ?? null) || preg_match('/^[0-9A-Za-z]{26}$/', $fields['i']) !== 1) {
            throw new ApiError(422, 'invalid_cursor', 'The cursor is invalid.', ['errors' => ['cursor' => ['The cursor is invalid.']]]);
        }

        return [$fields['c'], $fields['i']];
    }

    private function device(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->user();

        return $device;
    }
}
