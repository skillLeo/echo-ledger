<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ApiError;
use App\Filament\Pages\SubmissionsPage;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\Refusal;
use App\Livewire\Submissions;
use App\Models\RequestSubmission;
use App\Services\Sharing\RequestSubmissionZip;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Download all on a console submission (request messages, since 2.0.0-cc; flag request_messages): its message and
 * originals in one ZIP, as GET /api/request-submissions/{id}/zip sends it, for the link's maker only. A refusal (one of
 * theirs is being made, too large) comes back to where the submission is shown, with a notice.
 */
final class AdminSubmissionZipController extends Controller
{
    public function __invoke(Request $request, string $submission, RequestSubmissionZip $zip): StreamedResponse|RedirectResponse
    {
        abort_unless(Submissions::shownTo(), 404);
        $model = RequestSubmission::acrossPeople()->where('workspace_id', (int) CurrentWorkspace::id())->where('user_id', (int) auth()->id())->find($submission);
        abort_unless($model instanceof RequestSubmission, 404);
        try {
            return $zip->download($model, $request->isMethod('HEAD'));
        } catch (ApiError $e) {
            return $this->back($request, $model, Refusal::words($e));
        }
    }

    /**
     * Back to the submission's list (its project's Submissions tab, or the Library's), never to an address the request
     * names, with a notice of why; a HEAD request (a link checker, a download manager) leaves no notice behind.
     */
    private function back(Request $request, RequestSubmission $submission, string $notice): RedirectResponse
    {
        if (! $request->isMethod('HEAD')) {
            Notification::make()->title($notice)->warning()->send();
        }

        return redirect()->to($submission->client_id !== null
            ? ClientResource::getUrl('view', ['record' => $submission->client_id, 'tab' => 'submissions'])
            : SubmissionsPage::getUrl());
    }
}
