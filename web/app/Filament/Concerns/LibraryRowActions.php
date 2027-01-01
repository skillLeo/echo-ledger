<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\OnTheWay;
use App\Filament\Support\Refusal;
use App\Models\CaptureSession;
use App\Services\FinalTranscriptCoordinator;
use App\Services\LibraryOrganiser;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\Limits;
use RuntimeException;

/**
 * What a Library row's own buttons do (filament.library.row, filament.v2.library-row), wherever the row is drawn: the
 * Library and a project's Recordings tab draw the same rows, so they answer the same way.
 */
trait LibraryRowActions
{
    /**
     * The v2.0 row's star: pins the recording to the top (its Pinned section), or unpins it, as the classic row's star
     * does. Only a recording of this Library, and never in a read-only console.
     */
    public function togglePin(string $id): void
    {
        if (! ConsoleV2::library() || ConsoleAccess::readOnly()) {
            return;
        }
        $session = CaptureSessionResource::getEloquentQuery()->find($id);
        if (! $session instanceof CaptureSession) {
            return;
        }
        app(LibraryOrganiser::class)->update($session, ['pinned' => ! $session->pinned]);
        $this->libraryRowChanged();
    }

    /**
     * Since U19: Try again beside a row's "Couldn't convert to Roman Urdu": the view it opens in is made again (the
     * person's own recording; never from a read-only console).
     */
    public function retryViews(string $id): void
    {
        if (ConsoleAccess::readOnly()) {
            return;
        }
        $session = CaptureSession::query()->where('workspace_id', (int) CurrentWorkspace::id())->ofPerson()->with('finalTranscript')->find($id);
        $final = $session instanceof CaptureSession ? $session->finalTranscript : null;
        if ($final === null) {
            return;
        }
        try {
            app(TranscriptViews::class)->request($final);
        } catch (RuntimeException $e) {
            Refusal::notice($e)->send();

            return;
        }
        $this->libraryRowChanged();
    }

    /**
     * Try again on the row of a recording that could not be transcribed, as the recording page's Retry: a new run of its
     * final transcript, where a second try can help (OnTheWay::canTryAgain). The person's own; never from a read-only console.
     */
    public function transcribeAgain(string $id): void
    {
        if (! ConsoleV2::library() || ConsoleAccess::readOnly()) {
            return;
        }
        $session = CaptureSession::query()->where('workspace_id', (int) CurrentWorkspace::id())->ofPerson()->with('finalTranscript')->find($id);
        if (! $session instanceof CaptureSession || ! OnTheWay::canTryAgain($session)) {
            return;
        }
        if (! Limits::take('transcribe-again:'.auth()->id(), 10, 60)) {
            Notification::make()->title(__('Too many requests. Try again in a minute.'))->warning()->send();

            return;
        }
        app(FinalTranscriptCoordinator::class)->start($session, $session->finalTranscript);
        $this->libraryRowChanged();
    }

    /** After a row's button changed it: the page draws it again (the Library forgets its cached rows first). */
    protected function libraryRowChanged(): void {}
}
