<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\AiExport;
use App\Models\Device;
use App\Models\Transcript;
use App\Services\AiExport\AiExportBuilder;
use App\Services\AiExport\AiExports;
use App\Services\AuditLog;
use App\Services\TranscriptExporter;
use App\Services\Views\TranscriptViews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** GET /api/transcripts/{id}/export (since v1.1): the transcript as a file; since 2.1 also For AI, with screens. */
final class ExportController extends Controller
{
    public function show(Request $request, string $id, TranscriptExporter $exporter): Response|JsonResponse|BinaryFileResponse
    {
        $data = $request->validate([
            // Since 2.1 (AIX-01): ai_zip and ai_pdf, For AI with screens.
            'format' => ['required', Rule::in([...TranscriptExporter::FORMATS, ...AiExportBuilder::FORMATS])],
            'timestamps' => ['sometimes', 'boolean'],
            'speakers' => ['sometimes', 'boolean'],
            // Since v1.2: a Show as view (Roman Urdu or English) instead of the original words, when it is ready.
            'view' => ['sometimes', 'nullable', Rule::in(array_keys(TranscriptViews::VIEWS))],
        ]);
        /** @var Device $device */
        $device = $request->user();
        $transcript = Transcript::query()
            ->whereHas('captureSession', fn ($q) => $q->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->whereNull('deleted_at'))
            ->find($id);
        if (! $transcript instanceof Transcript) {
            throw new ApiError(404, 'transcript_not_found', 'Transcript not found.');
        }
        if ($transcript->status !== TranscriptStatus::Completed) {
            throw new ApiError(409, 'transcript_not_ready', 'The transcript is not finished yet.');
        }
        if (in_array($data['format'], AiExportBuilder::FORMATS, true)) {
            return $this->forAi($transcript, $data['format'], $device);
        }
        $file = $exporter->export($transcript, $data['format'], [
            'timestamps' => $request->boolean('timestamps', true),
            'speakers' => $request->boolean('speakers', true),
            'view' => $data['view'] ?? null,
        ]);
        app(AuditLog::class)->record('transcript_exported', $device->user_id, $transcript->captureSession, "Transcript exported as {$data['format']}", ['format' => $data['format']]);

        return response($file['body'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => self::disposition($file['filename']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * For AI, with screens (AIX-01): the package while the app waits, or for a large recording `202` and an export made
     * on the queue (GET /api/ai-exports/{id}).
     */
    private function forAi(Transcript $transcript, string $format, Device $device): JsonResponse|BinaryFileResponse
    {
        // Counted here, on the format this export makes, wherever the request put it (AiExports::STARTS_PER_MINUTE).
        $wait = AiExports::startLimit($device->user_id);
        if ($wait !== null) {
            throw new ApiError(429, 'rate_limited', 'Too many exports for AI. Try again in a minute.', headers: ['Retry-After' => (string) $wait]);
        }
        app(AuditLog::class)->record('transcript_exported', $device->user_id, $transcript->captureSession, "Transcript exported for AI as {$format}", ['format' => $format]);
        if (AiExportBuilder::large($transcript, $format)) {
            return response()->json(app(AiExports::class)->start($device->user_id, $transcript, $format)->toApi(), 202);
        }

        $file = app(AiExportBuilder::class)->build($transcript, $format);

        return self::sendFile($file['path'], $file['name'], $file['mime']);
    }

    /** A written file as an attachment, deleted once it is sent. */
    public static function sendFile(string $path, string $name, string $mime): BinaryFileResponse
    {
        $response = response()->download($path, $name, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Content-Disposition', self::disposition($name));

        return $response->deleteFileAfterSend(true);
    }

    /** GET /api/ai-exports/{id} — `library:read` (since 2.1, AIX-01): a For AI export made on the queue. */
    public function aiExport(Request $request, string $id): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $export = AiExport::query()->where('user_id', $device->user_id)->where('workspace_id', $device->workspace_id)->find($id);
        if (! $export instanceof AiExport) {
            throw new ApiError(404, 'not_found', 'Not found.');
        }

        return response()->json($export->toApi());
    }

    /** `attachment` with the UTF-8 name and an ASCII fallback for old clients. */
    public static function disposition(string $filename): string
    {
        $fallback = Str::ascii($filename);
        $fallback = preg_replace('/[^A-Za-z0-9 ._-]+/', '', $fallback) ?: 'transcript';

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback);
    }
}
