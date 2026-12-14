<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Support\ConsoleV2;
use App\Http\Controllers\Api\ExportController;
use App\Models\AiExport;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\AiExport\AiExportBuilder;
use App\Services\AiExport\AiExports;
use App\Services\AuditLog;
use App\Services\Workspaces\CurrentWorkspace;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Download → For AI, with screens on the recording page (since 2.1, AIX-01; session + workspace-member middleware on
 * the route): the same package as the apps get (AiExportBuilder). A large recording's is made on the queue while a small
 * page waits for it and then downloads it. Nothing without a finished transcript.
 */
final class AdminAiExportController extends Controller
{
    public function __invoke(Request $request, string $session, string $format, AiExports $exports): Response
    {
        $format = 'ai_'.$format;
        abort_unless(in_array($format, AiExportBuilder::FORMATS, true), 404);
        // The waiting page's export id, one non-empty string. Every other request counts as a start
        // (AiExports::STARTS_PER_MINUTE), and anything else written as `export` is then refused.
        $waiting = $request->query('export');
        $isWaiting = is_string($waiting) && $waiting !== '';
        if (! $isWaiting && ($wait = AiExports::startLimit((int) auth()->id())) !== null) {
            abort(429, 'Too many exports for AI. Try again in a minute.', ['Retry-After' => (string) $wait]);
        }
        abort_if($request->query->has('export') && ! $isWaiting, 422);
        $model = CaptureSession::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', CurrentWorkspace::userId())->find($session);
        abort_if(! $model instanceof CaptureSession, 404);
        $transcript = $model->transcripts()->where('kind', TranscriptKind::Final->value)->where('status', TranscriptStatus::Completed->value)->first();
        abort_unless($transcript instanceof Transcript, 404);
        $transcript->setRelation('captureSession', $model);

        if ($isWaiting) {
            $export = AiExport::query()->where('user_id', (int) auth()->id())->where('capture_session_id', $model->id)->where('format', $format)->find($waiting);
            abort_unless($export instanceof AiExport, 404);
            // The page outside the panel speaks the console's language too (ConsoleLanguage does it inside).
            Filament::setCurrentPanel(Filament::getPanel('app'));
            App::setLocale(ConsoleV2::language());

            // Making: the page looks again every few seconds. Ready: it says so, starts the download and keeps a link
            // (fresh, 15 minutes). Failed or slow: it says so.
            return response()->view('exports.ai-waiting', ['export' => $export, 'title' => $model->outsideTitle(), 'url' => $export->downloadUrl()])
                ->header('Cache-Control', 'private, no-store');
        }

        app(AuditLog::class)->record('transcript_exported', (int) auth()->id(), $model, "Transcript exported for AI as {$format}", ['format' => $format]);
        if (AiExportBuilder::large($transcript, $format)) {
            $export = $exports->start((int) auth()->id(), $transcript, $format);

            return redirect()->route('admin.sessions.ai-export', ['session' => $model->id, 'format' => substr($format, 3), 'export' => $export->id]);
        }
        $file = app(AiExportBuilder::class)->build($transcript, $format);

        return ExportController::sendFile($file['path'], $file['name'], $file['mime']);
    }
}
