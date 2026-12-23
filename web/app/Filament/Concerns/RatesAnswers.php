<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Support\Notice as Notification;
use App\Models\AiFeedback;
use App\Models\User;
use App\Services\Feedback\AiFeedbacks;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;

/**
 * What a person can do with an Ask answer, on the Ask page and on a project's Ask tab, as in the apps' Ask (AskV2.tsx,
 * AnswerFeedback.tsx): Copy answer (in the browser), Clear the answer, a thumbs up or down, and "Report this answer"
 * with a reason and an optional note. Ratings and reports go where the apps' do (POST /api/v1/ai-feedback): one row
 * per answer, the person's own, in the same 30-a-minute bucket. The answer's text goes with a thumbs down or a report
 * only, never with a thumbs up.
 *
 * The page keeps the answer in a locked $answer (set only by its ask()), so a report always carries the answer that
 * was given, and its error in $askError.
 */
trait RatesAnswers
{
    /** The person's rating of this answer (`up`, `down`) or null. */
    #[Locked]
    public ?string $rating = null;

    /** Whether this answer was reported. */
    #[Locked]
    public bool $reported = false;

    /** This answer's feedback row, once there is one (always looked up among the person's own). */
    #[Locked]
    public ?string $feedbackId = null;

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

    /** Clear the answer: back to asking, the question kept. What was said about it stays said. */
    public function clearAnswer(): void
    {
        $this->answer = null;
        $this->askError = null;
        $this->forgetFeedback();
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

    private function feedbackRow(): ?AiFeedback
    {
        return $this->feedbackId === null ? null
            : AiFeedback::query()->where('user_id', self::person()->id)->find($this->feedbackId);
    }

    /** A new answer, another project or a cleared one: its rating and report start afresh. */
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
}
