<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ApiError;
use App\Filament\Pages\SubmissionsPage;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\Notice as Notification;
use App\Livewire\Submissions;
use App\Models\RequestSubmission;
use App\Services\Sharing\RequestSubmissionZip;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Download ZIP on a console submission (request messages, since 2.0.0-cc; flag request_messages): its message and
 * originals in one ZIP, as GET /api/request-submissions/{id}/zip sends it, for the link's maker only. The person's ZIP
 * turn is taken before the plan and let go when the plan refuses; a refusal comes back to where the submission is
 * shown, with a notice.
 */
final class AdminSubmissionZipController extends Controller
{
    public function __invoke(Request $request, string $submission, RequestSubmissionZip $zip): StreamedResponse|RedirectResponse
    {
        abort_unless(Submissions::shownTo(), 404);
        $model = RequestSubmission::acrossPeople()->where('workspace_id', (int) CurrentWorkspace::id())->where('user_id', (int) auth()->id())->find($submission);
        abort_unless($model instanceof RequestSubmission, 404);
        // A HEAD request sends no ZIP (its callback never runs), so it takes no turn.
        $turn = $request->isMethod('HEAD') ? null : RequestSubmissionZip::lock($model->user_id);
        if ($turn !== null && ! $turn->get()) {
            return $this->back($model, __('A ZIP of yours is being made already. Try again once it is done.'));
        }
        try {
            $plan = $zip->plan($model);
        } catch (ApiError $e) {
            $turn?->release();

            return $this->back($model, __($e->getMessage()));
        } catch (Throwable $e) {
            $turn?->release();

            throw $e;
        }
        // Kept running when the browser leaves, so the writer notices, stops and lets the next one go.
        ignore_user_abort(true);

        return response()->streamDownload(function () use ($zip, $model, $plan, $turn): void {
            try {
                @set_time_limit(600);
                $out = fopen('php://output', 'wb');
                if ($out !== false) {
                    $zip->write($model, $plan, $out);
                    fclose($out);
                }
            } finally {
                $turn?->release();
            }
        }, $plan['name'], ['Content-Type' => 'application/zip']);
    }

    /** Back to the submission's list (its project's Submissions tab, or the Library's), never to an address the request names. */
    private function back(RequestSubmission $submission, string $notice): RedirectResponse
    {
        Notification::make()->title($notice)->warning()->send();

        return redirect()->to($submission->client_id !== null
            ? ClientResource::getUrl('view', ['record' => $submission->client_id, 'tab' => 'submissions'])
            : SubmissionsPage::getUrl());
    }
}
