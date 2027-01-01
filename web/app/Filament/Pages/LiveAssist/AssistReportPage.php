<?php

declare(strict_types=1);

namespace App\Filament\Pages\LiveAssist;

use App\Exceptions\ApiError;
use App\Filament\Concerns\LiveAssistOnly;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\Refusal;
use App\Filament\Support\RtlIcons;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Services\Assist\AssistAsk;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\AssistReport;
use App\Services\SettingsRepository;
use App\Services\Usage\AskOnce;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\AssistName;
use App\Support\Limits;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One Call Assistant session's report (v1.9 L7/L8): the summary, the Q&A table, coaching, mistakes against the facts,
 * promises, action items and the follow-up email, as GET /api/assist/sessions/{id}/report gives them; Download as
 * Markdown, Print (or save as PDF from the browser), Delete; since V23-30 "Use again for the next round" copies the
 * session's prep and opens the copy. Only the person's own session in this workspace opens;
 * anyone else's id is the same 404 as an unknown one. While the report is being made, the page looks again every
 * few seconds. A report without the AI's part says why, and has "Try again" when the part does not come by itself.
 */
class AssistReportPage extends Page
{
    use LiveAssistOnly;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'live-assist/sessions/{session}';

    protected string $view = 'filament.pages.assist-report';

    #[Locked]
    public string $sessionId = '';

    /**
     * This visit's questions and their answers (Ask over the session): shown, never stored.
     *
     * @var list<array{question: string, answer: string, citations: list<array{at_ms: int, channel: string, text: string}>}>
     */
    #[Locked]
    public array $answers = [];

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'live-assist.report';
    }

    public function mount(string $session): void
    {
        $this->sessionId = $this->own($session)->id;
    }

    public function getTitle(): string
    {
        $session = $this->session();
        $prep = $session->prep;

        return $prep instanceof AssistPrep && $prep->title !== null ? $prep->title : ($session->practice ? __('Practice report') : AssistName::t('Call Assistant report'));
    }

    public function getBreadcrumbs(): array
    {
        return [AssistSessions::getUrl() => AssistName::t('Call Assistant sessions'), __('Report')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ask')->label(__('Ask'))->icon(RtlIcons::icon(Heroicon::OutlinedChatBubbleLeftEllipsis))
                ->visible(fn (): bool => self::canChange() && $this->session()->ended() && $this->session()->turns()->exists())
                ->modalHeading(__('Ask about this session'))
                ->modalDescription(__("Answered from what was said, its summary and its facts, with the moments it rests on. It counts toward this month's allowance."))
                ->schema([Textarea::make('question')->label(__('Your question'))->required()->rows(3)->maxLength((int) config('assist.ask.question_chars', 500))
                    ->placeholder(__('What did they say about the budget?'))])
                ->modalSubmitActionLabel(__('Ask'))
                ->action(function (array $data): void {
                    $key = 'ask:'.self::personId();
                    if (! Limits::take($key, 20, 60)) {
                        Notification::make()->title(__('Too many questions. Try again in a minute.'))->danger()->send();

                        throw new Halt;
                    }
                    try {
                        $session = $this->session();
                        $answer = AskOnce::answer(['call', $session->user_id, $session->workspace_id, $session->id], (string) $data['question'], null,
                            fn (): array => app(AssistAsk::class)->ask($session, (string) $data['question']));
                    } catch (ApiError $e) {
                        Refusal::notice($e)->send();

                        throw new Halt;
                    }
                    array_unshift($this->answers, ['question' => trim((string) $data['question']), ...$answer]);
                }),
            Action::make('download')->label(__('Download'))->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->visible(fn (): bool => $this->session()->report !== null)
                ->action(function (): StreamedResponse {
                    $session = $this->session();
                    $markdown = AssistRecords::markdown(['session_id' => $session->id, ...(array) $session->report], app(SettingsRepository::class)->consoleTimezone());

                    return response()->streamDownload(fn () => print ($markdown), 'live-assist-report-'.$session->started_at->format('Y-m-d').'.md', ['Content-Type' => 'text/markdown; charset=UTF-8']);
                }),
            Action::make('print')->label(__('Print'))->icon(Heroicon::OutlinedPrinter)->color('gray')
                ->visible(fn (): bool => $this->session()->report !== null)
                ->alpineClickHandler('window.print()'),
            // A quiet danger button (outlined, as a recording's Delete): Ask stays the one filled button.
            Action::make('delete')->label(__('Delete'))->icon(Heroicon::OutlinedTrash)->color('danger')->outlined()
                ->visible(fn (): bool => self::canChange())
                ->requiresConfirmation()->modalHeading(__('Delete this session?'))
                ->modalDescription(__('Its words, suggestions and report go now. The time it used still counts this month.'))
                ->action(function (): void {
                    AssistRecords::eraseSession($this->session());
                    Notification::make()->title(__('Session deleted'))->success()->send();
                    $this->redirect(AssistSessions::getUrl());
                }),
        ];
    }

    /** "Use again for the next round": the session's prep copied (its messages' words), opened on its Get ready page. */
    public function useAgainAction(): Action
    {
        return Action::make('useAgain')->label(__('Use again for the next round'))->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')->size('sm')
            ->visible(fn (): bool => $this->ownPrep() instanceof AssistPrep)
            ->action(function (): void {
                $prep = $this->ownPrep();
                if (! $prep instanceof AssistPrep) {
                    return;
                }
                $copy = app(AssistPrepWork::class)->copy($prep);
                Notification::make()->title(__('A copy for the next round is ready'))->body(__('Add what changed, then press Get ready.'))->success()->send();
                $this->redirect(AssistPrepPage::getUrl(['prep' => $copy->id]));
            });
    }

    /** "Try again" beside the reason why the report, or the AI's part of it, is missing (MakeAssistReportJob::again()). */
    public function againAction(): Action
    {
        return Action::make('again')->label(__('Try again'))->icon(Heroicon::OutlinedArrowPath)->color('gray')->size('sm')
            ->visible(fn (): bool => self::canChange() && MakeAssistReportJob::canAskAgain($this->session()))
            ->action(function (): void {
                try {
                    MakeAssistReportJob::again($this->session());
                } catch (ApiError $e) {
                    Refusal::notice($e)->warning()->send();
                }
            });
    }

    /** The session's prep while it is still there and the person's own here, and they may change things. */
    private function ownPrep(): ?AssistPrep
    {
        $id = $this->session()->assist_prep_id;
        if (! self::canChange() || $id === null) {
            return null;
        }
        $prep = AssistPrep::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', self::personId())->find($id);

        return $prep instanceof AssistPrep ? $prep : null;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $session = $this->session();
        $prep = $session->prep;
        $own = $this->ownPrep();
        $reason = $session->report['ai']['reason'] ?? null;
        $waits = MakeAssistReportJob::waits($session);
        // It waits for another call of the same kind, and that one is on. When it is over, the report is on its way.
        $held = $waits && $reason === AssistBudget::HELD;
        $on = $held ? app(AssistPlans::class)->onNow($session->user_id) : null;
        $running = $on !== null && $on->practice === $session->practice;

        return [
            'session' => $session,
            'report' => $session->report,
            'making' => $session->ended() && ($session->report_status === 'queued' || ($held && ! $running)),
            'waitsForCall' => $running,
            'noAi' => AssistReport::lacksAi($session),
            // Nobody waits for the part of a call that is too old: then the AI could not.
            'reason' => ! $waits && in_array($reason, AssistReport::WAITS, true) ? 'unavailable' : $reason,
            'canAskAgain' => self::canChange() && MakeAssistReportJob::canAskAgain($session),
            'meetingType' => __(AssistRecords::MEETING_TYPES[$prep instanceof AssistPrep ? $prep->meeting_type : 'general']),
            'tz' => app(SettingsRepository::class)->consoleTimezone(),
            'answers' => $this->answers,
            'canUseAgain' => $session->report !== null && $own instanceof AssistPrep,
            // The prep the call used, named and linked under From your prep (the person's own, while it is there).
            'prepLink' => $own instanceof AssistPrep ? ['title' => filled($own->title) ? (string) $own->title : __(AssistRecords::MEETING_TYPES[$own->meeting_type] ?? 'Other meeting'),
                'url' => AssistPrepPage::getUrl(['prep' => $own->id])] : null,
        ];
    }

    public function session(): AssistSession
    {
        return $this->own($this->sessionId);
    }

    private function own(string $id): AssistSession
    {
        return AssistSession::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', self::personId())->whereKey($id)->firstOrFail();
    }
}
