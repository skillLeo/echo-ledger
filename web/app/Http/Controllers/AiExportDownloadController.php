<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ExportController;
use App\Models\AiExport;
use App\Models\CaptureSession;
use App\Services\Storage\RecordingFiles;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A For AI export made on the queue (since 2.1, AIX-01), by its signed link: no token or session, like "Export my
 * data". Gone once it expires or the recording is deleted.
 */
final class AiExportDownloadController extends Controller
{
    public function __invoke(string $export, RecordingFiles $files): StreamedResponse
    {
        $model = AiExport::query()->find($export);
        abort_unless($model instanceof AiExport && $model->downloadable() && $model->path !== null && $files->exists($model->path), 404);
        $session = CaptureSession::query()->withoutGlobalScopes()->whereKey($model->capture_session_id)->whereNull('deleted_at')->exists();
        abort_unless($session, 404);
        $path = $model->path;

        return response()->stream(function () use ($files, $path, $model): void {
            $out = fopen('php://output', 'wb');
            if ($out !== false) {
                $files->decryptToStream($path, $out, $model->id);
                fclose($out);
            }
        }, 200, [
            'Content-Type' => $model->mime(),
            'Content-Disposition' => ExportController::disposition($model->filename),
            'Content-Length' => (string) $model->bytes,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
