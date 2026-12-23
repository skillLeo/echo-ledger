<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Exceptions\ApiError;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\PlanLock;
use App\Models\AiFeedback;
use App\Models\Client;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Feedback\AiFeedbacks;
use App\Services\Usage\AskOnce;
use App\Services\Workspaces\CurrentWorkspace;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * Ask (v2.0, docs/v2/IA.md 4): the same Ask as the phone and computer apps, over one project's brief, memory, files
 * and transcripts (POST /api/clients/{id}/ask), with the recording moment or file page each answer comes from. The
 * server answers per project, so "All recordings" is not offered yet. Only under ui_v2.shell; the classic console
 * asks on a project's own page.
 *
 * Since PR-H08 each answer has a thumbs up and down and "Report this answer" (a reason and an optional note), the same
 * as the apps send to POST /api/v1/ai-feedback: one row per answer, the person's own, in the same 30-a-minute bucket.
 * The answer's text goes with a thumbs down or a report only, never with a thumbs up.
 */
class Ask extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'ask';

    protected string $view = 'filament.v2.ask';

    #[Url(as: 'project')]
    public string $project = '';

    public string $question = '';

    public string $askLanguage = 'en';

    /**
     * The answer, set only by ask() on the server: locked, so a report always carries the answer that was given.
     *
     * @var array{answer: string, citations: list<array<string, mixed>>}|null
     */
    #[Locked]
    public ?array $answer = null;

    public ?string $askError = null;

    /** The person's rating of this answer (`up`, `down`) or null. */
    #[Locked]
    public ?string $rating = null;

    /** Whether this answer was reported. */
    #[Locked]
    public bool $reported = false;

    /** This answer's feedback row, once there is one (always looked up among the person's own). */
    #[Locked]
    public ?string $feedbackId = null;

    public static function canAccess(): bool
    {
        return ConsoleV2::shell() && ClientResource::canAccess();
    }

    public function getTitle(): string|Htmlable
    {
        return __('Ask');
    }

    public function mount(): void
    {
        if ($this->project === '' || ! $this->projects()->contains('id', $this->project)) {
            $this->project = (string) ($this->projects()->first()->id ?? '');
        }
        // The palette's Ask about "…" (PARITY 98) opens here with the question filled in, as on the computer; it is asked
        // only when the person presses Ask. Not kept in the address as it changes.
        $q = request()->query('q');
        if (is_string($q)) {
            $this->question = mb_substr(trim($q), 0, 500);
        }
    }

    /** @return Collection<int, Client> the person's projects in this workspace, by name */
    public function projects(): Collection
    {
        return $this->ownProjects()->orderBy('name')->limit(500)->get(['id', 'name']);
    }

    /** @return Builder<Client> */
    private function ownProjects(): Builder
    {
        return Client::query()->where('workspace_id', CurrentWorkspace::id())->where('user_id', CurrentWorkspace::userId());
    }

    public function ask(): void
    {
        if (! PlanLock::allows('ai_notes')) {
            $this->mountAction('upgradeAsk');

            return;
        }
        $this->validate([
            'project' => ['required', 'string'],
            'question' => ['required', 'string', 'min:3', 'max:500'],
            'askLanguage' => ['required', 'in:en,roman_urdu'],
        ], [], ['question' => __('question'), 'project' => __('project')]);
        $client = $this->ownProjects()->find($this->project);
        if (! $client instanceof Client) {
            $this->addError('project', __('Pick one of your projects.'));

            return;
        }
        $this->askError = null;
        // The API's per-person limit (20 questions a minute), in the same bucket whichever app or the console asks.
        $wait = self::limit('ask', '/api/ask');
        if ($wait !== null) {
            $this->askError = __('Too many questions for now. Try again in :seconds seconds.', ['seconds' => $wait]);

            return;
        }
        $this->forgetFeedback();
        try {
            // The API's Ask of the same question by the same person (AskOnce): its answer, not a second request.
            $this->answer = AskOnce::answer(['project', $client->user_id, $client->workspace_id, $client->id, $this->askLanguage], $this->question, null,
                fn (): array => app(ClientWorkspace::class)->ask($client, trim($this->question), $this->askLanguage));
        } catch (ApiError $e) {
            $this->answer = null;
            $this->askError = $e->getMessage();
        }
    }

    /**
     * Counts one use of the API's [$limiter] for the person; the seconds to wait when it is used up. Keyed as
     * ThrottleRequests keys a named limiter, so the API and the console share the bucket.
     */
    private static function limit(string $limiter, string $uri): ?int
    {
        $user = auth()->user();
        $request = Request::create($uri, 'POST');
        $request->setUserResolver(fn (): mixed => $user);
        $limit = RateLimiter::limiter($limiter)($request);
        $limit = $limit instanceof Limit ? $limit : (is_array($limit) ? $limit[0] : null);
        if (! $limit instanceof Limit) {
            return null;
        }
        $key = md5($limiter.$limit->key);
        if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
            return max(1, RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, $limit->decaySeconds);

        return null;
    }

    /** Thumbs up or down on the answer; the same one again takes it back. */
    public function rate(string $value): void
    {
        if ($this->answer === null || ! in_array($value, AiFeedback::RATINGS, true) || ! $this->withinFeedbackLimit()) {
            return;
        }
        $rating = $this->rating === $value ? null : $value;
        $row = $this->feedbackRow();
        $feedback = app(AiFeedbacks::class);
        if ($row === null && $rating !== null) {
            $this->feedbackId = $feedback->record(self::person(), ['surface' => 'ask', 'client' => 'web', 'rating' => $rating,
                'answer_excerpt' => $rating === 'down' ? $this->answer['answer'] : null])->id;
        } elseif ($row !== null && $rating === null && $row->reason === null) {
            // Taken back with nothing reported: nothing is kept.
            $row->delete();
            $this->feedbackId = null;
        } elseif ($row !== null) {
            // A report keeps the answer's text; a thumbs up alone never does.
            $feedback->change($row, ['rating' => $rating, 'answer_excerpt' => AiFeedbacks::keepsAnswer($rating, $row->reason) ? $this->answer['answer'] : null]);
        }
        $this->rating = $rating;
    }

    /** Report this answer: what is wrong with it and, if they like, a few words; staff read it on Reported answers. */
    public function reportAnswerAction(): Action
    {
        return Action::make('reportAnswer')
            ->label(__('Report this answer'))
            ->modalHeading(__('Report this answer'))
            ->modalDescription(__('Tell us what went wrong. The answer is sent with your report, and we keep it for 90 days to review it.'))
            ->modalWidth('md')
            ->visible(fn (): bool => $this->answer !== null && ! $this->reported)
            ->schema([
                Radio::make('reason')->label(__('What is wrong with it?'))->required()
                    ->options([
                        'wrong' => __('It is wrong or made up'),
                        'harmful' => __('It is harmful or unsafe'),
                        'offensive' => __('It is offensive'),
                        'other' => __('Something else'),
                    ]),
                Textarea::make('note')->label(__('Anything to add? (optional)'))->rows(3)->maxLength(AiFeedback::NOTE_MAX)
                    ->extraInputAttributes(['dir' => 'auto']),
            ])
            ->modalSubmitActionLabel(__('Send report'))
            ->action(function (array $data): void {
                if ($this->answer === null || ! in_array($data['reason'] ?? null, array_keys(AiFeedback::REASONS), true)) {
                    return;
                }
                if (! $this->withinFeedbackLimit()) {
                    return;
                }
                $row = $this->feedbackRow();
                $fields = ['reason' => (string) $data['reason'], 'note' => isset($data['note']) ? (string) $data['note'] : null, 'answer_excerpt' => $this->answer['answer']];
                $this->feedbackId = $row === null
                    ? app(AiFeedbacks::class)->record(self::person(), ['surface' => 'ask', 'client' => 'web', 'rating' => $this->rating, ...$fields])->id
                    : app(AiFeedbacks::class)->change($row, $fields)->id;
                $this->reported = true;
                Notification::make()->title(__('Thanks. We\'ll review this answer.'))->success()->send();
            });
    }

    /** The 30-a-minute limit of ratings and reports, shared with the apps; says so when it is used up. */
    private function withinFeedbackLimit(): bool
    {
        $wait = self::limit('ai-feedback', '/api/v1/ai-feedback');
        if ($wait !== null) {
            Notification::make()->title(__('Too many for now. Try again in :seconds seconds.', ['seconds' => $wait]))->warning()->send();

            return false;
        }

        return true;
    }

    private function feedbackRow(): ?AiFeedback
    {
        return $this->feedbackId === null ? null
            : AiFeedback::query()->where('user_id', self::person()->id)->find($this->feedbackId);
    }

    private function forgetFeedback(): void
    {
        $this->rating = null;
        $this->reported = false;
        $this->feedbackId = null;
    }

    private static function person(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    public function updatedProject(): void
    {
        $this->answer = null;
        $this->askError = null;
        $this->forgetFeedback();
    }

    /** The upgrade sheet when the plan leaves AI notes (and so Ask) out. */
    public function upgradeAskAction(): Action
    {
        return PlanLock::sheet('upgradeAsk', 'ai_notes', 'Ask');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $service = app(ClientWorkspace::class);

        return [
            'projects' => $this->projects(),
            'configured' => $service->configured(),
            'locked' => ! PlanLock::allows('ai_notes'),
            'badge' => PlanLock::badge('ai_notes'),
        ];
    }
}
